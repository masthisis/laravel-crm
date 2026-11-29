<?php

namespace App\Services\Intake;

use App\Jobs\RunInitialImport;
use App\Models\LeadContact;
use App\Models\LeadLegacyCursor;
use App\Models\LeadSource;
use App\Services\Commission\CommissionSyncService;
use App\Services\Leads\LegacyCopyService;
use App\Services\Leads\LegacyLeadPurchaseSync;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyLeadRegistry;
use App\Services\Legacy\LegacyOperatorImporter;
use App\Services\Legacy\LegacyReferralImporter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * The one-time imports run after a deployment («ورود اولیه داده‌ها»): the
 * whole legacy history of leads, accounts, invoices, the assignment
 * history and the UTM dashboard links with their leads. Each step runs in
 * chunks from a queued job and keeps its state on the `import:<step>`
 * cursor row. The minute poll waits for a step to finish, then continues
 * from where it stopped, so it never walks the whole history.
 */
class InitialImportService
{
    public const CHUNK = 1000;

    public function __construct(
        private readonly LegacyGateway $legacy,
        private readonly LegacyLeadRegistry $registry,
        private readonly LegacyCopyService $copy,
        private readonly PollLegacyService $poll,
        private readonly LegacyReferralImporter $referrals,
        private readonly UtmLinkSync $utm,
        private readonly LegacyOperatorImporter $operators,
        private readonly LegacyLeadPurchaseSync $purchases,
        private readonly CommissionSyncService $commission,
    ) {}

    /**
     * Steps in the order they should run: key => [label, legacy table].
     *
     * @return array<string, array{label: string, table: string}>
     */
    public function steps(): array
    {
        $names = LeadSource::query()->pluck('name', 'slug');
        // Old CRM users first: their extensions link the leads, referrals and codes imported after them.
        $steps = ['operators' => ['label' => 'کاربران CRM قدیمی', 'table' => 'rayan_crmoperator']];
        foreach ($this->registry->all() as $key => $table) {
            $steps[$key] = ['label' => 'لید: '.($names[$table->source] ?? $key), 'table' => $table->table];
        }

        return $steps + [
            'users' => ['label' => 'حساب‌های کاربری', 'table' => 'rayan_users'],
            'orders' => ['label' => 'فاکتورها', 'table' => 'rayan_prefactor_group'],
            'referrals' => ['label' => 'سوابق ارجاع', 'table' => 'rayan_lead_referal'],
            // What each lead bought and whether after its referral: «خرید» on the boards, conversion report.
            'purchases' => ['label' => 'خریدهای لیدها', 'table' => 'lead_contacts'],
            'utm_links' => ['label' => 'لینک‌های UTM', 'table' => 'utm_link'],
            'utm_visits' => ['label' => 'لیدهای لینک UTM', 'table' => 'utm_record'],
            // Last: commission needs the agents, invoices, payment times and assignments above.
            'commission' => ['label' => 'محاسبه پورسانت', 'table' => 'crm_invoices'],
        ];
    }

    public function state(string $step): ?LeadLegacyCursor
    {
        return LeadLegacyCursor::query()->where('adapter', 'import:'.$step)->first();
    }

    /** When the step last reached the end; a lead table also counts when the CLI copy finished it. */
    public function finishedAt(string $step): ?Carbon
    {
        $state = $this->state($step);
        if ($state?->started_at !== null || ! isset($this->registry->all()[$step])) {
            return $state?->finished_at;
        }

        return LeadLegacyCursor::query()->where('adapter', $step)->first()?->finished_at;
    }

    public function isRunning(string $step): bool
    {
        $state = $this->state($step);

        return $state?->started_at !== null && $state->finished_at === null && $state->last_error === null;
    }

    /** The last legacy id this step has read. */
    public function position(string $step): int
    {
        $adapter = match (true) {
            isset($this->registry->all()[$step]) => $step,
            in_array($step, ['users', 'orders', 'utm_links'], true) => 'poll:'.$step,
            default => 'import:'.$step,
        };

        return (int) LeadLegacyCursor::query()->where('adapter', $adapter)->value('last_origin_id');
    }

    /** Highest id in the legacy table: progress is position / max id (a count would scan the big tables). */
    public function maxId(string $step): ?int
    {
        if ($step === 'commission') {
            return null; // progress is the earnings count, not an id
        }
        if ($step === 'purchases') {
            return (int) LeadContact::query()->whereNotNull('customer_id')->max('id'); // a CRM table: progress is over linked contacts
        }
        $table = $this->steps()[$step]['table'] ?? throw new InvalidArgumentException("مرحله ناشناخته: {$step}");
        if (! $this->legacy->hasTable($table)) {
            return null;
        }

        return (int) ($this->legacy->first($this->legacy->table($table)->selectRaw('MAX(id) AS m'))->m ?? 0);
    }

    /** Mark the step started and queue it. Refused while it already runs. */
    public function start(string $step): bool
    {
        if (! isset($this->steps()[$step]) || $this->isRunning($step)) {
            return false;
        }

        $this->legacy->ensureEnabled();
        $state = LeadLegacyCursor::query()->firstOrCreate(['adapter' => 'import:'.$step], ['last_origin_id' => 0]);
        $state->fill([
            'started_at' => now(),
            'finished_at' => null,
            'last_error' => null,
            'copied' => 0,
            // Rescanned from the start, so earlier rows refresh (close status, invoice totals and payment times).
            'last_origin_id' => in_array($step, ['referrals', 'purchases', 'commission'], true) ? 0 : $state->last_origin_id,
        ])->save();
        if ($step === 'orders') {
            LeadLegacyCursor::query()->where('adapter', 'poll:orders')->update(['last_origin_id' => 0]);
        }

        RunInitialImport::dispatch($step);

        return true;
    }

    /**
     * Run one chunk of a step.
     *
     * @return array{processed: int, done: bool}
     */
    public function runChunk(string $step): array
    {
        if (isset($this->registry->all()[$step])) {
            $r = $this->copy->step($step, self::CHUNK);

            return ['processed' => $r['copied'], 'done' => $r['done']];
        }

        $state = $this->state($step);

        return match ($step) {
            'operators' => $this->operatorsChunk($state),
            'users', 'orders' => $this->idCursorChunk($step),
            'commission' => $this->commissionChunk($state),
            'purchases' => $this->positioned($state, $this->purchases->syncAfter((int) $state?->last_origin_id, 500), 'processed'),
            'referrals' => $this->positioned($state, $this->referrals->importChunk((int) $state?->last_origin_id, 500), 'read'),
            'utm_links' => (fn (int $n) => ['processed' => $n, 'done' => $n < self::CHUNK])($this->utm->syncLinks(self::CHUNK)),
            'utm_visits' => $this->positioned($state, $this->utm->importVisitsChunk((int) $state?->last_origin_id, 500), 'processed'),
            default => throw new InvalidArgumentException("مرحله ناشناخته: {$step}"),
        };
    }

    public function recordProgress(string $step, int $processed, bool $done): void
    {
        $state = $this->state($step);
        $state?->fill(['copied' => $state->copied + $processed, 'finished_at' => $done ? now() : null])->save();
    }

    public function recordError(string $step, string $message): void
    {
        $this->state($step)?->fill(['last_error' => mb_substr($message, 0, 1000)])->save();
    }

    /** Old CRM users whose import was refused, with the reason: username => reason. */
    public function skippedOperators(): array
    {
        return Cache::get('initial-import:operators:skipped', []);
    }

    /**
     * Earnings not yet paid out are recomputed from the imported data (first
     * chunk), then the sync runs until no owned invoice is left.
     *
     * @return array{processed: int, done: bool}
     */
    private function commissionChunk(?LeadLegacyCursor $state): array
    {
        if (! $this->commission->enabled()) {
            return ['processed' => 0, 'done' => true]; // CRM_COMMISSION_START_AT not set yet
        }
        if ((int) $state?->last_origin_id === 0) {
            $this->commission->resetUnpaid();
            $state?->fill(['last_origin_id' => 1])->save();
        }
        $r = $this->commission->sync();

        return ['processed' => $r['processed'], 'done' => $r['processed'] === 0];
    }

    /** @return array{processed: int, done: bool} */
    private function operatorsChunk(?LeadLegacyCursor $state): array
    {
        $r = $this->operators->import();
        Cache::forever('initial-import:operators:skipped', $r['skipped']);
        $state?->fill(['last_origin_id' => $r['last_id']])->save();

        return ['processed' => $r['created'] + $r['linked'], 'done' => true];
    }

    /** @return array{processed: int, done: bool} */
    private function idCursorChunk(string $step): array
    {
        [$key, $table, $type, $source] = collect(PollLegacyService::OTHER_CURSORS)->firstWhere(0, $step);
        $n = $this->poll->pollIdCursor($key, $table, $type, $source, self::CHUNK, bulk: true);

        return ['processed' => $n, 'done' => $n < self::CHUNK];
    }

    /**
     * Save a chunk's resume point on the step's own row.
     *
     * @param  array{last_id: int, done: bool}&array<string, mixed>  $r
     * @return array{processed: int, done: bool}
     */
    private function positioned(?LeadLegacyCursor $state, array $r, string $countKey): array
    {
        $state?->fill(['last_origin_id' => $r['last_id']])->save();

        return ['processed' => (int) $r[$countKey], 'done' => $r['done']];
    }
}
