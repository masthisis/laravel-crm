<?php

namespace App\Services\Agent;

use App\Models\CrmNote;
use App\Models\CrmReferral;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\LeadSource;
use App\Models\User;
use App\Support\Persian;
use App\Support\TehranDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One agent's agenda: their customer reminders plus their open referral follow-ups, one row per phone
 * (the earlier time wins), done reminders left out. Page, dashboard widget and morning digest all read it,
 * so the numbers agree. Every query is set-based: the count does not grow with the number of rows.
 */
class ReminderAgenda
{
    /**
     * @return Collection<int, array{phone: string, name: ?string, at: Carbon, bucket: string, note: ?string, source_id: ?int, customer_id: ?int}>
     */
    public function load(User $agent, string $search = '', ?CarbonInterface $from = null, ?CarbonInterface $to = null): Collection
    {
        $term = trim($search);
        $digits = ltrim((string) Persian::digits($term), '0');
        $phoneLike = $digits !== '' && ctype_digit($digits) ? "%{$digits}%" : null;
        $db = fn (CarbonInterface $d) => $d->copy()->setTimezone(config('app.timezone'));

        $customers = Customer::query()
            ->where('reminder_operator_id', $agent->id)->whereNotNull('reminder_at')->whereNull('reminder_done_at')->whereNotNull('phone')
            ->when($from, fn ($q) => $q->where('reminder_at', '>=', $db($from)))
            ->when($to, fn ($q) => $q->where('reminder_at', '<=', $db($to)))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->when($phoneLike, fn ($w) => $w->orWhere('phone', 'like', $phoneLike))))
            ->get(['id', 'name', 'phone', 'reminder_at', 'reminder_note']);

        $exten = $agent->operatorCode();
        $referrals = $exten === null ? collect() : CrmReferral::query()
            ->where('reagent_code', $exten)->where('status', CrmReferral::STATUS_OPEN)->whereNotNull('follow_up_at')
            ->when($from, fn ($q) => $q->where('follow_up_at', '>=', $db($from)))
            ->when($to, fn ($q) => $q->where('follow_up_at', '<=', $db($to)))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('family', 'like', "%{$term}%")->when($phoneLike, fn ($w) => $w->orWhere('phone', 'like', $phoneLike))))
            ->get(['id', 'phone', 'name', 'family', 'follow_up_at', 'source_id']);

        $rows = [];
        foreach ($customers as $c) {
            $rows[$c->phone] = ['phone' => $c->phone, 'name' => $c->name !== $c->phone ? $c->name : null, 'at' => $c->reminder_at, 'note' => $c->reminder_note, 'source_id' => null, 'customer_id' => $c->id];
        }
        foreach ($referrals as $r) {
            $row = $rows[$r->phone] ?? ['phone' => $r->phone, 'name' => null, 'at' => $r->follow_up_at, 'note' => null, 'source_id' => null, 'customer_id' => null];
            $row['name'] ??= trim($r->name.' '.$r->family) ?: null;
            $row['source_id'] = $r->source_id;
            $row['at'] = $row['at']->lt($r->follow_up_at) ? $row['at'] : $r->follow_up_at;
            $rows[$r->phone] = $row;
        }

        return collect($rows)->map(fn (array $r) => $r + ['bucket' => TehranDay::bucket($r['at'])])->sortBy(fn ($r) => $r['at']->timestamp)->values();
    }

    /** Overdue + today, not done: the one number the widget, the digest and the page header share. */
    public function dueCount(User $agent): int
    {
        return $this->load($agent, '', null, TehranDay::end())->count();
    }

    /**
     * Add what the rows are about: the customer id (referral-only rows), the latest note subject and the
     * lead source name. Three queries however many rows.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    public function withContext(Collection $rows, User $viewer): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $byPhone = Customer::query()->whereIn('phone', $rows->pluck('phone'))->pluck('id', 'phone');
        $ids = $rows->map(fn ($r) => $r['customer_id'] ?? $byPhone[$r['phone']] ?? null)->filter()->unique()->values();
        // The newest note I may see, by lead (notes written before they carried a lead fall back to the customer).
        $leads = LeadContact::query()->whereIn('phone', $rows->pluck('phone'))->pluck('id', 'phone');
        $latest = fn (string $key, $keys, bool $legacy) => $keys->isEmpty() ? collect() : CrmNote::query()->visibleTo($viewer)
            ->whereIn('id', CrmNote::query()->visibleTo($viewer)->whereIn($key, $keys->all())->when($legacy, fn ($q) => $q->whereNull('lead_contact_id'))->selectRaw('max(id)')->groupBy($key))
            ->pluck('subject', $key);
        $leadSubjects = $latest('lead_contact_id', $leads->values()->unique()->values(), false);
        $subjects = $latest('customer_id', $ids, true);
        $sources = LeadSource::query()->whereIn('id', $rows->pluck('source_id')->filter()->unique())->pluck('name', 'id');

        return $rows->map(function (array $r) use ($byPhone, $leads, $leadSubjects, $subjects, $sources) {
            $r['customer_id'] ??= $byPhone[$r['phone']] ?? null;
            $r['why'] = $r['note'] ?: $leadSubjects->get($leads[$r['phone']] ?? 0) ?: $subjects->get($r['customer_id']) ?: $sources->get($r['source_id']);

            return $r;
        });
    }
}
