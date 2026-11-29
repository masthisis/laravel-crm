<?php

namespace App\Services\Legacy;

use App\Models\CrmReferral;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadReferralContext;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\EngagementService;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Copies the whole legacy assignment history (rayan_lead_referal) into
 * crm_referrals + lead_assignments + referral contexts, and sets each
 * phone's owner from its latest referral. Idempotent on legacy_id; an
 * existing row only takes the legacy close fields, never its local
 * stage / follow-up.
 */
class LegacyReferralImporter
{
    public function __construct(
        private readonly LegacyGateway $legacy,
        private readonly EngagementService $engagement,
    ) {}

    public function legacyTotal(): int
    {
        return (int) ($this->legacy->first($this->legacy->table('rayan_lead_referal')->selectRaw('count(*) as c'))->c ?? 0);
    }

    public function importedCount(): int
    {
        return CrmReferral::query()->whereNotNull('legacy_id')->count();
    }

    public function lastImportedId(): int
    {
        return (int) CrmReferral::query()->max('legacy_id');
    }

    /** Imported referrals whose extension has no local user: exten => count. @return array<string, int> */
    public function unmappedExtens(): array
    {
        return CrmReferral::query()->whereNotNull('legacy_id')
            ->whereNotIn('reagent_code', User::query()->whereNotNull('exten')->select('exten'))
            ->selectRaw('reagent_code, count(*) as c')->groupBy('reagent_code')->orderByDesc('c')
            ->pluck('c', 'reagent_code')->map(fn ($c) => (int) $c)->all();
    }

    /** @return array{read: int, inserted: int, updated: int, last_id: int, done: bool} */
    public function importChunk(int $afterId = 0, int $limit = 500): array
    {
        $this->legacy->ensureEnabled();
        $rows = $this->legacy->get($this->legacy->table('rayan_lead_referal')->where('id', '>', $afterId)->orderBy('id')->limit($limit));
        if ($rows->isEmpty()) {
            return ['read' => 0, 'inserted' => 0, 'updated' => 0, 'last_id' => $afterId, 'done' => true];
        }

        $stats = ['inserted' => 0, 'updated' => 0];
        DB::transaction(function () use ($rows, &$stats) {
            $existing = CrmReferral::query()->whereIn('legacy_id', $rows->pluck('id'))->get()->keyBy('legacy_id');
            $referrals = collect();
            foreach ($rows as $row) {
                $referral = $existing[(int) $row->id] ?? null;
                if ($referral === null) {
                    $referral = $this->insert($row);
                    $stats['inserted']++;
                } elseif ($this->refresh($referral, $row)) {
                    $stats['updated']++;
                }
                $referrals->push($referral);
            }
            $this->linkReferrals($referrals);
        });

        $lastId = (int) $rows->last()->id;

        return ['read' => $rows->count(), 'inserted' => $stats['inserted'], 'updated' => $stats['updated'], 'last_id' => $lastId, 'done' => $rows->count() < $limit];
    }

    /**
     * Link the referrals of one extension that have no assignment yet: run
     * when an agent gets that extension after the history was imported
     * (old CRM users import, or a «داخلی» set by hand).
     *
     * @return int referrals linked to the agent
     */
    public function linkExten(string $exten): int
    {
        $exten = trim($exten);
        if ($exten === '' || ! User::query()->where('exten', $exten)->exists()) {
            return 0;
        }

        $before = LeadAssignment::query()->whereNotNull('crm_referral_id')->count();
        CrmReferral::query()->where('reagent_code', $exten)
            ->whereNotIn('id', LeadAssignment::query()->whereNotNull('crm_referral_id')->select('crm_referral_id'))
            ->orderBy('id')
            ->chunkById(500, fn ($chunk) => DB::transaction(fn () => $this->linkReferrals($chunk)));

        return LeadAssignment::query()->whereNotNull('crm_referral_id')->count() - $before;
    }

    /**
     * Assignment, source link, referral context and owner for imported referrals.
     *
     * @param  Collection<int, CrmReferral>  $referrals
     */
    private function linkReferrals(Collection $referrals): void
    {
        $users = User::query()->whereNotNull('exten')->get(['id', 'exten'])->pluck('id', 'exten');
        $sources = $this->sourceByLeadType();
        $contacts = LeadContact::query()->whereIn('phone', $referrals->pluck('phone')->unique())->get()->keyBy('phone');
        $latest = []; // phone => [referral, userId, at]

        foreach ($referrals as $referral) {
            $exten = trim((string) $referral->reagent_code);
            $contact = $contacts[$referral->phone] ?? ($contacts[$referral->phone] = $this->contactFor($referral));
            if ($contact === null) {
                continue; // phone is not a valid mobile: kept as a referral only
            }

            $this->link($referral, $contact, $sources);
            $userId = $users[$exten] ?? null;
            if ($userId !== null && ! LeadAssignment::query()->where('crm_referral_id', $referral->id)->exists()) {
                LeadAssignment::query()->forceCreate([
                    'contact_id' => $contact->id, 'source_id' => $referral->source_id, 'entry_id' => $referral->entry_id,
                    'operator_id' => $userId, 'operator_code' => $exten, 'crm_lead_type' => $referral->lead_type,
                    'note' => $referral->description, 'crm_referral_id' => $referral->id,
                    'created_at' => $referral->referred_at, 'updated_at' => $referral->referred_at,
                ]);
            }
            if (! LeadReferralContext::query()->where('crm_referral_id', $referral->id)->exists()) {
                $this->engagement->rebuildReferralContext($referral, $contact);
            }

            $prev = $latest[$referral->phone] ?? null;
            if ($prev === null || $referral->referred_at->gte($prev['at'])) {
                $latest[$referral->phone] = ['contact' => $contact, 'referral' => $referral, 'user' => $userId, 'at' => $referral->referred_at];
            }
        }

        foreach ($latest as $l) {
            // Only an open latest referral owns the lead; a local release/close must not be undone.
            $c = $l['contact'];
            if ($l['user'] !== null && $l['referral']->status === CrmReferral::STATUS_OPEN
                && ($c->owner_assigned_at === null || $c->owner_assigned_at->lt($l['at']))) {
                $c->fill(['owner_operator_id' => $l['user'], 'owner_code' => $l['referral']->reagent_code, 'owner_assigned_at' => $l['at']])->save();
            }
        }
    }

    private function phone(object $row): string
    {
        return PhoneNormalizer::canonical(is_string($row->phone) ? $row->phone : null) ?? mb_substr(trim((string) $row->phone), 0, 12);
    }

    private function date(mixed $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function insert(object $row): CrmReferral
    {
        $at = $this->date($row->date_refer_to) ?? now();
        $closed = (string) $row->status === CrmReferral::STATUS_CLOSED;

        return CrmReferral::create([
            'legacy_id' => (int) $row->id,
            'name' => $row->name !== null ? mb_substr((string) $row->name, 0, 100) : null,
            'family' => $row->family !== null ? mb_substr((string) $row->family, 0, 100) : null,
            'reagent_code' => mb_substr(trim((string) $row->reagent_code), 0, 16),
            'phone' => $this->phone($row),
            'lead_type' => mb_substr((string) ($row->lead_type ?: 'lead_from_admin'), 0, 64),
            'status' => $closed ? CrmReferral::STATUS_CLOSED : CrmReferral::STATUS_OPEN,
            'description' => $row->description !== null ? mb_substr((string) $row->description, 0, 100) : null,
            'course' => $row->course !== null ? mb_substr((string) $row->course, 0, 100) : null,
            'agent_description' => $row->agent_description !== null ? mb_substr((string) $row->agent_description, 0, 100) : null,
            'referred_by' => null,
            'referred_at' => $at,
            'closed_at' => $closed ? $at : null, // legacy keeps no close time
        ]);
    }

    /** Legacy close fields only; a local close is never reopened. */
    private function refresh(CrmReferral $referral, object $row): bool
    {
        if ((string) $row->status === CrmReferral::STATUS_CLOSED && $referral->status !== CrmReferral::STATUS_CLOSED) {
            $referral->status = CrmReferral::STATUS_CLOSED;
            $referral->closed_at ??= $referral->referred_at;
        }
        $referral->course = $row->course !== null ? mb_substr((string) $row->course, 0, 100) : $referral->course;
        $referral->agent_description = $row->agent_description !== null ? mb_substr((string) $row->agent_description, 0, 100) : $referral->agent_description;

        $dirty = $referral->isDirty();
        $referral->save();

        return $dirty;
    }

    private function contactFor(CrmReferral $referral): ?LeadContact
    {
        if (! PhoneNormalizer::isValid($referral->phone)) {
            return null;
        }

        return LeadContact::query()->firstOrCreate(['phone' => $referral->phone], [
            'name' => $referral->name, 'family' => $referral->family,
            'first_seen_at' => $referral->referred_at, 'last_seen_at' => $referral->referred_at,
        ]);
    }

    /** lead_type => source id, only where exactly one source can produce it. @return array<string, int> */
    private function sourceByLeadType(): array
    {
        $by = [];
        foreach (LeadSource::query()->get(['id', 'crm_lead_type', 'crm_lead_type_map']) as $s) {
            $types = array_filter([$s->crm_lead_type, ...array_column((array) $s->crm_lead_type_map, 'lead_type')]);
            foreach (array_unique($types) as $t) {
                $by[$t][] = $s->id;
            }
        }

        return collect($by)->filter(fn ($ids) => count($ids) === 1)->map(fn ($ids) => $ids[0])->all();
    }

    /** @param  array<string, int>  $sources */
    private function link(CrmReferral $referral, LeadContact $contact, array $sources): void
    {
        if ($referral->source_id !== null || ! isset($sources[$referral->lead_type])) {
            return;
        }
        $entry = LeadEntry::query()->where('contact_id', $contact->id)->where('source_id', $sources[$referral->lead_type])
            ->where('captured_at', '<=', $referral->referred_at)->orderByDesc('captured_at')->orderByDesc('id')->first();
        if ($entry !== null) {
            $referral->update(['source_id' => $entry->source_id, 'entry_id' => $entry->id]);
        }
    }
}
