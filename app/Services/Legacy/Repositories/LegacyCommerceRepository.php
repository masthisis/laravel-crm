<?php

namespace App\Services\Legacy\Repositories;

use App\Models\CrmCodeList;
use App\Services\Legacy\LegacyGateway;
use App\Support\Persian;

/**
 * Orders (rayan_prefactor_group + _sub), installments and discount
 * codes, per customer. Paid = status 2/3/4, except status 3 on
 * BazaarPay/Myket (pay_type 8/9), which is a failed checkout start
 * (spec 01 §2.5). Amounts are toman, stored as text.
 */
class LegacyCommerceRepository
{
    private const ORDER_COLUMNS = ['id', 'user_id', 'date', 'update_date', 'status', 'total', 'real_price', 'discount', 'discountdeducted',
        'discountdeducted_wallet', 'reagent_code', 'pay_type', 'trackingcode', 'is_installment', 'count_installment'];

    public function __construct(
        private readonly LegacyGateway $legacy,
        private readonly LegacyProductRepository $products,
    ) {}

    public static function isPaid(object $order): bool
    {
        $status = (int) $order->status;

        return in_array($status, CrmCodeList::codes('order_status_purchase'), true)
            && ! ($status === 3 && in_array((int) $order->pay_type, CrmCodeList::codes('pay_type_failed_checkout'), true));
    }

    public static function amount(mixed $value): int
    {
        return Persian::toInt(is_scalar($value) ? (string) $value : null);
    }

    /**
     * The newest orders of a user with their lines (product names from
     * the line, else the catalog).
     *
     * @return list<array<string, mixed>>
     */
    public function ordersForUser(int $userId, int $limit = 50): array
    {
        $orders = $this->legacy->get($this->legacy->table('rayan_prefactor_group')->select(self::ORDER_COLUMNS)
            ->where('user_id', $userId)->orderByDesc('id')->limit(min($limit, 50)));

        $lines = $this->linesFor($orders->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $orders->map(fn (object $o) => [
            'id' => (int) $o->id,
            'date' => $o->date,
            'paid_at' => self::isPaid($o) ? ($o->update_date ?: $o->date) : null,
            'status' => (int) $o->status,
            'status_label' => CrmCodeList::label('order_status', (int) $o->status, (string) $o->status),
            'paid' => self::isPaid($o),
            'total' => self::amount($o->total),
            'price_before_discount' => self::amount($o->real_price),
            'discount_code' => filled($o->discount) ? $o->discount : null,
            'discount_amount' => self::amount($o->discountdeducted),
            'wallet_used' => self::amount($o->discountdeducted_wallet),
            'operator_code' => filled($o->reagent_code) ? (string) $o->reagent_code : null,
            'pay_type' => CrmCodeList::label('pay_type', (int) $o->pay_type) ?? CrmCodeList::label('pay_type', 'default', '—'),
            'tracking_code' => $o->trackingcode ?: null,
            'installments' => (int) $o->count_installment,
            'items' => $lines[(int) $o->id] ?? [],
        ])->all();
    }

    /**
     * Purchase facts per user for the lead list (one query per batch):
     * paid orders, first/last paid date and what the last one bought.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{paid_orders: int, first_paid_at: ?string, last_paid_at: ?string, paid_dates: list<string>, last_items: list<string>, last_order_id: ?int}>
     */
    public function purchaseSummaryForUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds === []) {
            return [];
        }

        $orders = $this->legacy->get($this->legacy->table('rayan_prefactor_group')
            ->select(['id', 'user_id', 'date', 'update_date', 'status', 'pay_type'])
            ->whereIn('user_id', $userIds)->whereIn('status', CrmCodeList::codes('order_status_purchase'))->orderBy('id'))
            ->filter(fn (object $o) => self::isPaid($o));

        $summary = [];
        foreach ($orders as $o) {
            // update_date is on the legacy DB clock (may be UTC); the creation date is the fallback (09 §2).
            $paidAt = $this->legacy->toAppTime($o->update_date)?->toDateTimeString() ?? $o->date;
            $s = $summary[(int) $o->user_id] ?? ['paid_orders' => 0, 'first_paid_at' => null, 'last_paid_at' => null, 'paid_dates' => [], 'last_items' => [], 'last_order_id' => null];
            $s['paid_orders']++;
            $s['paid_dates'][] = $paidAt;
            $s['first_paid_at'] ??= $paidAt;
            $s['last_paid_at'] = $paidAt;
            $s['last_order_id'] = (int) $o->id;
            $summary[(int) $o->user_id] = $s;
        }

        $lines = $this->linesFor(array_values(array_filter(array_column($summary, 'last_order_id'))));
        foreach ($summary as $userId => $s) {
            $summary[$userId]['last_items'] = array_column($lines[$s['last_order_id']] ?? [], 'name');
        }

        return $summary;
    }

    /** @return list<array<string, mixed>> */
    public function installmentsForUser(int $userId): array
    {
        return $this->legacy->get($this->legacy->table('rayan_installment')
            ->select(['id', 'product_id', 'amount', 'status', 'trackingcode', 'type', 'is_wallet', 'dodate', 'date'])
            ->where('user_id', (string) $userId)->orderBy('dodate')->limit(100)) // user_id is text here
            ->map(fn (object $i) => [
                'id' => (int) $i->id,
                'product' => implode('، ', array_filter(array_map(fn ($id) => $this->products->name($id), self::productIds($i->product_id)))) ?: '—',
                'amount' => (int) round((float) $i->amount),
                'due_date' => $i->dodate,
                // Legacy: any status other than '0' is paid.
                'paid' => (string) $i->status !== '0',
                'overdue' => (string) $i->status === '0' && $i->dodate !== null && $i->dodate < now()->format('Y-m-d H:i:s'),
                'tracking_code' => $i->trackingcode ?: null,
            ])->all();
    }

    /** @return list<int> an installment's product ids (the column may hold a comma-separated list) */
    public static function productIds(mixed $value): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $value))));
    }

    public function installment(int $id): ?object
    {
        return $this->legacy->first($this->legacy->table('rayan_installment')
            ->select(['id', 'product_id', 'user_id', 'amount', 'status', 'trackingcode', 'type', 'dodate'])->where('id', $id));
    }

    /** @return array{code: string, operatorid: int}|null */
    public function discountByCode(string $code): ?array
    {
        $row = $this->legacy->first($this->legacy->table('rayan_discount')->select(['code', 'operatorid'])->where('code', $code));

        return $row === null ? null : ['code' => (string) $row->code, 'operatorid' => (int) $row->operatorid];
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, list<array{product_id: int, name: string, price: int}>>
     */
    public function linesFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $lines = [];
        foreach ($this->legacy->get($this->legacy->table('rayan_prefactor_sub')
            ->select(['prefactor_group', 'prodcut_id', 'product_name', 'price'])->whereIn('prefactor_group', $orderIds)) as $line) {
            $lines[(int) $line->prefactor_group][] = [
                'product_id' => (int) $line->prodcut_id,
                // Subscription lines keep the plan name as it was at purchase.
                'name' => trim((string) $line->product_name) ?: ($this->products->name((int) $line->prodcut_id) ?? '—'),
                'price' => self::amount($line->price),
            ];
        }

        return $lines;
    }
}
