<?php

namespace App\Services\Intake;

use App\Models\LeadLegacyCursor;
use App\Services\Legacy\LegacyCursorReader;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyLeadReader;
use App\Services\Legacy\LegacyLeadRegistry;
use App\Services\Legacy\LegacyReferenceSync;
use App\Services\Legacy\Repositories\LegacyCommerceRepository;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Polling fallback (spec 03 §4): every producer table is polled by id
 * cursor; status changes (which an id cursor cannot see) are polled by
 * update time with a few-minute overlap. Events and polls share the
 * idempotency key, so both paths can run together safely.
 *
 * Lead tables come from LegacyLeadRegistry, so a polled lead carries
 * the same fields as a copied one.
 */
class PollLegacyService
{
    /**
     * Non-lead producer tables polled by id cursor: [key, table, event type, source].
     * The assignment history (rayan_lead_referal) is not polled: it is a
     * one-time import, after which the CRM is the only assigner (L5).
     */
    public const OTHER_CURSORS = [
        ['users', 'rayan_users', EventIntakeService::TYPE_ACCOUNT_CREATED, 'users'],
        ['orders', 'rayan_prefactor_group', EventIntakeService::TYPE_INVOICE_CREATED, 'orders'],
        ['calls', 'rayan_crm_call_log', EventIntakeService::TYPE_CALL_LOGGED, 'pbx'],
    ];

    /** Id cursors whose history comes in through a one-time import first; until it ends they are not polled. */
    public const IMPORT_GATED = ['users', 'orders'];

    /** Status-change windows: [key, table, column, value, update column, event type, source]. */
    public const STATUS_WINDOWS = [
        ['starttraining_status', 'rayan_starttraining', 'status', 1, 'date_update', EventIntakeService::TYPE_LEAD_VERIFIED, 'starttraining'],
        ['requestcall_status', 'rayan_requestcall', 'status', 2, 'date_update', EventIntakeService::TYPE_LEAD_VERIFIED, 'requestcall'],
        ['consult_status', 'rayan_consult_users', 'consult_status', 2, 'date_update', EventIntakeService::TYPE_LEAD_PAID, 'consult_users'],
        ['orders_paid', 'rayan_prefactor_group', 'status', 2, 'update_date', EventIntakeService::TYPE_INVOICE_PAID, 'orders'],
        ['users_verified', 'rayan_users', 'status', 'verified', 'date_update', EventIntakeService::TYPE_ACCOUNT_VERIFIED, 'users'],
        ['calls_cdr', 'rayan_crm_call_log', 'cdr_verify', 1, 'date_update', EventIntakeService::TYPE_CALL_COMPLETED, 'pbx'],
    ];

    public function __construct(
        private readonly EventIntakeService $intake,
        private readonly LegacyGateway $legacy,
        private readonly LegacyLeadRegistry $registry,
        private readonly LegacyLeadReader $leads,
        private readonly LegacyCursorReader $rows,
        private readonly LegacyReferenceSync $reference,
        private readonly int $chunk = 1000,
        private readonly int $overlapMinutes = 5,
        // shortcut: status changes are looked for only on rows created in the last N days (bounded by the indexed `date`); raise CRM_POLL_STATUS_LOOKBACK_DAYS if older rows change status.
        private readonly ?int $statusLookbackDays = null,
        private readonly ?LegacyCommerceRepository $commerce = null,
        private readonly ?UtmLinkSync $utm = null,
    ) {}

    /**
     * One poll pass over every cursor and status window.
     *
     * @return array<string, int>
     */
    public function pollAll(): array
    {
        $this->legacy->ensureEnabled();
        $counts = [];

        foreach ($this->registry->all() as $key => $table) {
            $counts[$key] = $this->pollLeadTable($key);
        }

        foreach (self::OTHER_CURSORS as [$key, $table, $type, $source]) {
            $counts[$key] = in_array($key, self::IMPORT_GATED, true) && ! LeadLegacyCursor::importFinished($key)
                ? 0
                : $this->pollIdCursor($key, $table, $type, $source);
        }

        $counts['oncall_queue'] = $this->pollOncalls();
        $counts['discounts'] = $this->syncDiscounts();

        $utm = $this->utm ?? app(UtmLinkSync::class);
        $counts['utm_links'] = LeadLegacyCursor::importFinished('utm_links') ? $utm->syncLinks($this->chunk) : 0;
        $counts['utm_visits'] = LeadLegacyCursor::importFinished('utm_visits') ? $utm->pollIdentified() : 0;

        foreach (self::STATUS_WINDOWS as [$key, $table, $column, $value, $updateColumn, $type, $source]) {
            $counts[$key] = $this->pollStatusWindow($key, $table, $column, $value, $updateColumn, $type, $source);
        }

        return $counts;
    }

    public function pollLeadTable(string $key): int
    {
        $table = $this->registry->get($key);
        if (! $this->legacy->hasTable($table->table)) {
            return 0; // partial deployment: a missing producer table is skipped
        }

        // History comes in through the one-time copy («ورود اولیه داده‌ها»); the
        // poll waits for it, then continues from where the copy stopped.
        if (! LeadLegacyCursor::query()->where('adapter', 'poll:'.$key)->exists()) {
            $copy = LeadLegacyCursor::query()->where('adapter', $key)->whereNotNull('finished_at')->first();
            if ($copy === null) {
                return 0;
            }
            $this->cursor($key, (int) $copy->last_origin_id);
        }

        $cursor = $this->cursor($key);
        $records = $this->leads->after($table, (int) $cursor->last_origin_id, $this->chunk);

        foreach ($records as $record) {
            $this->intake->accept($this->envelope(EventIntakeService::TYPE_LEAD_CAPTURED, $table->source, $table->table, $record['id'], $record['captured_at'], [
                'phone_raw' => $record['phone_raw'],
                'phone' => PhoneNormalizer::canonical(is_string($record['phone_raw']) ? $record['phone_raw'] : null),
                'name' => $record['name'],
                'family' => $record['family'],
                'user_id' => $record['user_id'],
                'payload' => $record['payload'],
            ]));
        }

        return $this->advance($cursor, $records === [] ? null : end($records)['id'], count($records));
    }

    /** $bulk (one-time import): skip the per-invoice purchase refresh; the «خریدهای لیدها» step does it once. */
    public function pollIdCursor(string $key, string $table, string $type, string $source, ?int $chunk = null, bool $bulk = false): int
    {
        if (! $this->legacy->hasTable($table)) {
            return 0;
        }

        $cursor = $this->cursor($key);
        $rows = $this->rows->afterId($table, (int) $cursor->last_origin_id, $chunk ?? $this->chunk);
        $lines = $this->linesFor($table, $rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        foreach ($rows as $row) {
            $this->intake->accept($this->envelope($type, $source, $table, (int) $row->id, $row->date ?? $row->created_at ?? null, $this->rowToData($table, $row, $lines) + ($bulk ? ['bulk' => true] : [])));
        }

        return $this->advance($cursor, $rows->isEmpty() ? null : (int) $rows->last()->id, $rows->count());
    }

    /** Call queue: new rows by id cursor, copied insert-only (outcomes are set locally). */
    public function pollOncalls(): int
    {
        if (! $this->legacy->hasTable('rayan_oncalls') || ! $this->legacy->hasTable('rayan_crmoperator')) {
            return 0;
        }

        $this->reference->relinkOncalls();
        $cursor = $this->cursor('oncall_queue'); // not 'oncalls': that cursor belongs to the lead poll of the same table
        $rows = $this->rows->afterId('rayan_oncalls', (int) $cursor->last_origin_id, $this->chunk);
        $this->reference->copyOncalls($rows);

        return $this->advance($cursor, $rows->isEmpty() ? null : (int) $rows->last()->id, $rows->count());
    }

    /** Agent discount codes: edited in legacy, so the whole (small) table is upserted each pass, paged by id. */
    public function syncDiscounts(): int
    {
        if (! $this->legacy->hasTable('rayan_discount') || ! $this->legacy->hasTable('rayan_crmoperator')) {
            return 0;
        }

        $last = 0;
        $total = 0;
        do {
            $rows = $this->rows->afterId('rayan_discount', $last, $this->chunk);
            $this->reference->upsertDiscounts($rows);
            $total += $rows->count();
            $last = $rows->isEmpty() ? $last : (int) $rows->last()->id;
        } while ($rows->count() === $this->chunk);

        return $total;
    }

    /**
     * Status changes cannot be found by id cursor: read the whole window
     * [last high-water mark − overlap, now] by update time, then move the
     * mark to now (03 §4). The cursor stores the mark as a unix time.
     */
    public function pollStatusWindow(string $key, string $table, string $column, int|string $value, string $updateColumn, string $type, string $source): int
    {
        if (! $this->legacy->hasTable($table)) {
            return 0;
        }

        $cursor = $this->cursor($key);
        $until = now();
        $createdSince = $until->copy()->subDays($this->statusLookbackDays ?? (int) config('crm.events.status_lookback_days', 90));
        // A fresh cursor starts at the lookback, not 1970: older rows came in through the id cursors already.
        $from = Carbon::createFromTimestamp(max((int) $cursor->last_origin_id, $createdSince->timestamp))->subMinutes($this->overlapMinutes);

        // The update columns run on the legacy DB clock (may be UTC): the window is shifted onto it.
        $seen = $this->rows->eachChangedWithin($table, $column, $value, $updateColumn, $this->legacy->toDbClock($from), $this->legacy->toDbClock($until), $this->chunk,
            fn (object $row) => $this->intake->accept($this->envelope(
                $type, $source, $table, (int) $row->id,
                // A verification happens at the update; an invoice keeps its creation date.
                $type === EventIntakeService::TYPE_ACCOUNT_VERIFIED ? $this->legacy->toAppTime($row->{$updateColumn}) : ($row->date ?? $row->created_at ?? null),
                $this->windowData($table, $row, $value),
            )),
            $createdSince,
        );

        $cursor->fill(['last_origin_id' => $until->timestamp])->save();

        return $seen;
    }

    private function cursor(string $key, int $startAt = 0): LeadLegacyCursor
    {
        return LeadLegacyCursor::query()->firstOrCreate(['adapter' => 'poll:'.$key], ['last_origin_id' => $startAt]);
    }

    /**
     * Event data of a status-window row. Orders and accounts send the whole
     * row (a status-only event would blank the invoice total).
     *
     * @return array<string, mixed>
     */
    private function windowData(string $table, object $row, int|string $value): array
    {
        return match ($table) {
            'rayan_prefactor_group' => $this->rowToData($table, $row, $this->linesFor($table, [(int) $row->id])),
            'rayan_users' => $this->rowToData($table, $row),
            // call.completed needs the call id and the CDR result, not just the flag (else: missing_uniqueid).
            'rayan_crm_call_log' => [
                'uniqueid' => $row->uniqueid ?? null,
                'duration_seconds' => isset($row->call_time) ? (int) $row->call_time : null,
                'disposition' => $row->status_asterisk ?? null,
            ],
            default => ['status' => $value],
        };
    }

    /**
     * Invoice lines for a page of orders, one query per page.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{product_id: int, name: string, price: int}>>
     */
    private function linesFor(string $table, array $ids): array
    {
        if ($table !== 'rayan_prefactor_group' || $ids === [] || ! $this->legacy->hasTable('rayan_prefactor_sub')) {
            return [];
        }

        return ($this->commerce ?? app(LegacyCommerceRepository::class))->linesFor($ids);
    }

    private function advance(LeadLegacyCursor $cursor, ?int $lastId, int $processed): int
    {
        if ($lastId !== null) {
            $cursor->fill(['last_origin_id' => $lastId, 'copied' => $cursor->copied + $processed])->save();
        }

        return $processed;
    }

    /**
     * Event envelope for a polled row (spec 03 §1): occurred_at is the
     * row's own date, idempotency_key = <source>:<origin_id>.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function envelope(string $type, string $source, string $table, int $originId, mixed $occurredAt, array $data): array
    {
        return [
            'event_id' => Str::uuid()->toString(),
            'type' => $type,
            'occurred_at' => $occurredAt !== null ? Carbon::parse($occurredAt)->toIso8601String() : now()->toIso8601String(),
            'producer' => 'legacy-site',
            'source' => $source,
            'origin_table' => $table,
            'origin_id' => $originId,
            'idempotency_key' => $source.':'.$originId,
            'data' => $data,
        ];
    }

    /**
     * Event data for the non-lead producer tables (phones raw + canonical).
     *
     * @param  array<int, list<array{product_id: int, name: string, price: int}>>  $lines  invoice lines by order id
     * @return array<string, mixed>
     */
    private function rowToData(string $table, object $row, array $lines = []): array
    {
        $orderLines = $lines[(int) $row->id] ?? [];

        $rawPhone = $row->phone ?? null;
        $data = [
            // Calls keep the PBX's own notation as raw when it has one.
            'phone_raw' => $table === 'rayan_crm_call_log' && filled($row->phone_asterisk_cdr ?? null) ? $row->phone_asterisk_cdr : $rawPhone,
            'phone' => PhoneNormalizer::canonical(is_string($rawPhone) ? $rawPhone : null),
        ];

        return $data + match ($table) {
            'rayan_users' => [
                'user_id' => (int) $row->id,
                'name' => $row->name ?? null,
                'family' => $row->family ?? null,
                'status' => $row->status ?? null,
                'add_from' => $row->add_from ?? null,
                'crm' => $row->crm ?? null,
                'operator_id' => $row->operator_id ?? null,
                'blocked' => $row->blocked ?? null,
            ],
            'rayan_prefactor_group' => [
                'user_id' => isset($row->user_id) ? (int) $row->user_id : null,
                'invoice_id' => (int) $row->id,
                'total' => $row->total ?? null,
                'discount' => $row->discount ?? null,
                'reagent_code' => $row->reagent_code ?? null,
                'pay_type' => $row->pay_type ?? null,
                'status' => $row->status ?? null,
                'trackingcode' => $row->trackingcode ?? null,
                // Paid = status 2 (09 §2.1); paid at = update_date on the DB clock, else the creation date (09 §2 step 1).
                'paid_at' => (int) ($row->status ?? 0) === 2 ? ($this->legacy->toAppTime($row->update_date ?? null)?->toDateTimeString() ?? $row->date ?? null) : null,
                'products' => array_column($orderLines, 'product_id'),
                'product_names' => array_column($orderLines, 'name', 'product_id'),
            ],
            'rayan_crm_call_log' => [
                'uniqueid' => $row->uniqueid ?? null,
                'exten' => $row->exten ?? null,
                'direction' => $row->type ?? 'incoming',
            ],
            default => [
                'name' => $row->name ?? null,
                'family' => $row->family ?? null,
                'user_id' => isset($row->user_id) ? (int) $row->user_id : null,
                'sub_source' => isset($row->lead_type) && is_string($row->lead_type) ? $row->lead_type : null,
            ],
        };
    }
}
