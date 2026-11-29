<?php

namespace App\Filament\Agent\Pages;

use App\Models\CrmOncall;
use App\Models\CrmOncallCategory;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Services\Phone\WorkspaceService;
use App\Support\Jalali;
use App\Support\PhoneNormalizer;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/**
 * «شماره ها» — my call queue (spec 04 §3.7): rows uploaded by admins,
 * outcomes recorded as a call-status note + the row status.
 */
class Oncalls extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-list-bullet';

    protected static ?string $title = 'شماره ها';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.agent.pages.oncalls';

    public ?string $date_start = null;

    public ?string $date_end = null;

    public ?string $status = 'oncall'; // oncall | outcome id

    public array $rows = [];

    public ?int $outcome_row = null;

    public int $outcome_status = 1;

    public string $outcome_note = '';

    public function mount(): void
    {
        // No default date range (as legacy oncalls.php): the queue shows every uncalled number, matching the counts above it.
        $this->loadRows();
    }

    public function loadRows(): void
    {
        $operatorId = auth()->id();

        $query = CrmOncall::query()->where('operator_id', $operatorId);

        if ($this->status === 'oncall') {
            $query->whereNull('status');
        } elseif ($this->status !== null && $this->status !== '' && $this->status !== 'all') {
            $query->where('status', (int) $this->status);
        }

        if ($this->date_start !== null && $this->date_start !== '') {
            $query->where('queued_at', '>=', (Jalali::parse($this->date_start) ?? Carbon::parse($this->date_start))->startOfDay());
        }

        if ($this->date_end !== null && $this->date_end !== '') {
            $query->where('queued_at', '<=', (Jalali::parse($this->date_end) ?? Carbon::parse($this->date_end))->endOfDay());
        }

        $outcomes = CrmOncallCategory::query()->orderBy('id')->get();
        $outcomeNames = $outcomes->pluck('name', 'id');

        // One grouped query for every count (it was one query per outcome plus one for «تماس گرفته نشده»).
        $byStatus = CrmOncall::query()->where('operator_id', $operatorId)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $counts = [];
        foreach ($outcomes as $outcome) {
            $counts[$outcome->id] = (int) ($byStatus[$outcome->id] ?? 0);
        }
        $notCalled = (int) ($byStatus[''] ?? $byStatus[null] ?? 0);

        $oncalls = $query->orderByDesc('queued_at')->limit(300)->get();

        // Everything the rows need is fetched for just these rows, in three queries total
        // (it loaded all 77k lead contacts and ran ~550 queries for 300 rows).
        $canonical = $oncalls->mapWithKeys(fn (CrmOncall $r) => [$r->phone => PhoneNormalizer::canonical($r->phone) ?? $r->phone]);
        $contacts = LeadContact::query()->whereIn('phone', $canonical->unique()->values())->get(['phone', 'name', 'customer_id'])->keyBy('phone');
        $customerIds = Customer::query()->whereIn('id', $contacts->pluck('customer_id')->filter()->unique()->values())->pluck('id')->flip();
        $queueCounts = CrmOncall::query()->whereIn('phone', $oncalls->pluck('phone')->unique()->values())->selectRaw('phone, count(*) as c')->groupBy('phone')->pluck('c', 'phone');

        $this->rows = $oncalls->map(static function (CrmOncall $row) use ($canonical, $contacts, $customerIds, $queueCounts, $outcomeNames) {
            $contact = $contacts[$canonical[$row->phone]] ?? null;
            $hasCustomer = $contact?->customer_id !== null && isset($customerIds[$contact->customer_id]);

            return [
                'id' => $row->id,
                'phone' => $row->phone,
                'name' => $contact?->name ?? 'ناشناس',
                'has_customer' => $hasCustomer,
                'customer_url' => $hasCustomer ? CustomerFile::getUrl(['user' => $contact->customer_id], panel: 'agent') : null,
                'register_url' => CustomerFile::getUrl(['phone' => $canonical[$row->phone]], panel: 'agent'),
                'category' => $row->category,
                'queued_at' => $row->queued_at,
                'status' => $row->status === null ? 'تماس گرفته نشده' : ($outcomeNames[$row->status] ?? $row->status),
                'has_history' => ($queueCounts[$row->phone] ?? 0) > 1,
            ];
        })->values()->all();

        $this->outcomes = $outcomeNames->all();
        $this->outcomeCounts = $counts;
        $this->notCalledCount = $notCalled;
    }

    public array $outcomes = [];

    public array $outcomeCounts = [];

    public int $notCalledCount = 0;

    /** «ثبت وضعیت»: record the outcome (04 §3.7). */
    public function recordOutcome(): void
    {
        if ($this->outcome_row === null) {
            return;
        }

        $row = CrmOncall::query()->where('id', $this->outcome_row)->where('operator_id', auth()->id())->first();
        if ($row === null) {
            return; // ownership: only my queue rows
        }

        app(WorkspaceService::class)->recordOutcome(
            $row,
            auth()->user(),
            $this->outcome_status,
            $this->outcome_note,
        );

        $this->outcome_row = null;
        $this->outcome_note = '';
        $this->loadRows();
    }
}
