<?php

namespace App\Filament\Admin\Pages;

use App\Models\CommissionEarning;
use App\Models\CommissionPayout;
use App\Models\Customer;
use App\Models\User;
use App\Services\Commission\AgentSalesReport;
use App\Services\Commission\CommissionSyncService;
use App\Support\Jalali;
use App\Support\Persian;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Commission manager page (spec 09 §2.5): per-agent and per-source
 * breakdowns, transactions and the payout modal (one per agent/month).
 */
class CommissionManager extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $title = 'پورسانت';

    protected static ?int $navigationSort = 10;

    protected static string $view = 'filament.admin.pages.commission-manager';

    public string $month = '';

    public array $perAgent = [];

    public array $perSource = [];

    /** «جمع کل» of the per-agent and per-source tables. */
    public array $agentTotal = [];

    public array $sourceTotal = [];

    public array $transactions = [];

    public array $payouts = [];

    public ?int $payout_agent = null;

    public string $payout_amount = '';

    public string $payout_paid_on = '';

    public string $payout_reference = '';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('commission.manage');
    }

    public function mount(): void
    {
        $this->month = Jalali::monthKey(now());
        $this->loadRows();
    }

    public function loadRows(): void
    {
        // The latest 100 only (totals come from the report queries below).
        $earnings = CommissionEarning::query()
            ->when($this->month !== '', fn ($q) => $q->where('month', $this->month))
            ->orderByDesc('paid_at')->limit(100)->get();
        $names = Customer::query()->whereIn('id', $earnings->pluck('customer_id')->filter()->unique()->values())->pluck('name', 'id');

        $paidByAgent = CommissionPayout::query()
            ->when($this->month !== '', fn ($q) => $q->where('month', $this->month))
            ->get()->groupBy('agent_id')
            ->map(static fn ($rows) => (int) $rows->sum('amount'));

        $report = app(AgentSalesReport::class);
        $this->perAgent = array_map(static fn (array $row) => $row + [
            'paid' => $paidByAgent[$row['agent_id']] ?? 0,
            'remaining' => $row['commission'] - ($paidByAgent[$row['agent_id']] ?? 0),
        ], $report->byAgent($this->month ?: null));
        $this->perSource = $report->bySource($this->month ?: null);
        $this->agentTotal = AgentSalesReport::total($this->perAgent) + ['paid' => array_sum(array_column($this->perAgent, 'paid'))];
        $this->sourceTotal = AgentSalesReport::total($this->perSource);

        $this->transactions = $earnings
            ->map(static fn (CommissionEarning $e) => [
                'customer' => $names[$e->customer_id] ?? 'ناشناس',
                'code' => $e->discount_code,
                'source' => $e->source_name ?? '—',
                'rate' => Persian::toPersian((string) $e->rate).'٪',
                'paid_amount' => Persian::toman($e->paid_amount),
                'amount' => Persian::toman($e->amount),
                'status' => $e->status === 'ok' ? 'تایید' : 'بررسی',
                'month' => $e->month,
            ])
            ->values()
            ->all();

        $this->payouts = CommissionPayout::query()
            ->when($this->month !== '', fn ($q) => $q->where('month', $this->month))
            ->orderByDesc('id')
            ->get()
            ->map(static fn (CommissionPayout $p) => [
                'agent' => User::find($p->agent_id)->name ?? '#'.$p->agent_id,
                'month' => $p->month,
                'amount' => Persian::toman($p->amount),
                'paid_on' => Jalali::format($p->paid_on),
                'reference' => $p->reference,
            ])
            ->all();
    }

    /** Payout modal submit: one lump-sum per agent per month (09 §2.5). */
    public function recordPayout(): void
    {
        $data = $this->validatePayout();
        if ($data === null) {
            return;
        }

        $exists = CommissionPayout::query()
            ->where('agent_id', $this->payout_agent)
            ->where('month', $this->month)
            ->exists();

        if ($exists) {
            Notification::make()->title('برای این کارشناس در این ماه پرداختی ثبت شده است.')->danger()->send();

            return;
        }

        CommissionPayout::create([
            'agent_id' => $this->payout_agent,
            'month' => $this->month,
            'amount' => $data['amount'],
            'paid_on' => $data['paid_on'],
            'reference' => $this->payout_reference ?: null,
            'recorded_by' => auth()->id(),
        ]);

        $this->payout_agent = null;
        $this->payout_amount = '';
        $this->payout_paid_on = '';
        $this->payout_reference = '';
        $this->loadRows();
    }

    /** @return array{amount: int, paid_on: string}|null */
    private function validatePayout(): ?array
    {
        if ($this->payout_agent === null || ! User::query()->whereKey($this->payout_agent)->exists()) {
            Notification::make()->title('کارشناس انتخاب نشده است.')->danger()->send();

            return null;
        }

        $amount = Persian::toInt($this->payout_amount);
        if ($amount <= 0) {
            Notification::make()->title('مبلغ باید بزرگ‌تر از صفر باشد.')->danger()->send();

            return null;
        }

        $paidOn = Jalali::parse($this->payout_paid_on);
        if ($paidOn === null) {
            Notification::make()->title('تاریخ پرداخت نامعتبر است.')->danger()->send();

            return null;
        }

        return ['amount' => $amount, 'paid_on' => $paidOn->toDateString()];
    }

    /** Manual sync trigger (09 §2.3): on-page, behind the manager view. */
    public function syncNow(): void
    {
        $result = app(CommissionSyncService::class)->sync();
        Notification::make()->title($result['skipped'] ? 'همگام‌سازی در حال اجراست' : 'تراکنش‌های جدید ثبت شد')->success()->send();
        $this->loadRows();
    }
}
