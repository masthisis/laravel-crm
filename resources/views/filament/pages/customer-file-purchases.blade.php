@php $s = $purchases['summary']; @endphp
<div class="{{ $box }}">
    <h3 class="an-panel-title">سفارش‌ها</h3>
    <p class="text-xs text-gray-500">همه سفارش‌های کاربر، پرداخت‌شده و پرداخت‌نشده. ردیف‌های کم‌رنگ پرداخت نشده‌اند. کارشناس = کد معرف ثبت‌شده روی سفارش.</p>
    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
        <div><dt class="text-gray-500">خرید موفق</dt><dd>{{ $s['paid_count'] }}</dd></div>
        @if ($amounts)<div><dt class="text-gray-500">مبلغ خریدهای موفق</dt><dd>{{ $money($s['spent']) }}</dd></div>@endif
        <div><dt class="text-gray-500">آخرین خرید</dt><dd>{{ $d($s['last_paid_at']) }}</dd></div>
        <div><dt class="text-gray-500">سبد پرداخت‌نشده</dt><dd>{{ $s['unpaid_count'] }}</dd></div>
        <div class="col-span-2 md:col-span-4"><dt class="text-gray-500">کد تخفیف استفاده‌شده</dt><dd>{{ implode('، ', $s['discount_codes']) ?: 'در خریدهای موفق کد تخفیفی استفاده نکرده است.' }}</dd></div>
    </dl>
    <div class="mt-4 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700">
                <th class="{{ $th }}">تاریخ</th><th class="{{ $th }}">محصول</th><th class="{{ $th }}">وضعیت</th>
                @if ($amounts)<th class="{{ $th }}">مبلغ</th>@endif
                <th class="{{ $th }}">کد تخفیف</th><th class="{{ $th }}">پرداخت</th><th class="{{ $th }}">کارشناس</th><th class="{{ $th }}">کد پیگیری</th>
            </tr></thead>
            <tbody>
            @forelse ($purchases['orders'] as $o)
                <tr class="border-b border-gray-100 dark:border-gray-800 {{ $o['paid'] ? '' : 'opacity-50' }}" wire:key="o-{{ $o['id'] }}">
                    <td class="{{ $td }}">{{ $d($o['date']) }}</td>
                    <td class="{{ $td }}">{{ implode('، ', array_column($o['items'], 'name')) ?: '—' }}</td>
                    <td class="{{ $td }}">{{ $o['status_label'] }}</td>
                    @if ($amounts)<td class="{{ $td }}">{{ $money($o['total']) }}</td>@endif
                    <td class="{{ $td }}">{{ $o['discount_code'] ?? '—' }}</td>
                    <td class="{{ $td }}">{{ $o['pay_type'] }}</td>
                    <td class="{{ $td }}">{{ $o['operator_code'] ?? '—' }}</td>
                    <td class="{{ $td }}" dir="ltr">{{ $o['tracking_code'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td class="{{ $td }} text-gray-500" colspan="8">هنوز هیچ خریدی نداشته است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="{{ $box }}">
    <h3 class="an-panel-title">اقساط</h3>
    <p class="text-xs text-gray-500">اقساط خرید اقساطی کاربر. «معوق» یعنی سررسید گذشته و پرداخت نشده.</p>
    <table class="mt-3 w-full text-sm">
        <thead><tr class="border-b dark:border-gray-700">
            <th class="{{ $th }}">محصول</th><th class="{{ $th }}">سررسید</th>
            @if ($amounts)<th class="{{ $th }}">مبلغ قسط</th>@endif
            <th class="{{ $th }}">وضعیت</th><th class="{{ $th }}">کد پیگیری</th>
        </tr></thead>
        <tbody>
        @forelse ($installments as $i)
            <tr class="border-b border-gray-100 dark:border-gray-800" wire:key="i-{{ $i['id'] }}">
                <td class="{{ $td }}">{{ $i['product'] }}</td>
                <td class="{{ $td }}">{{ $d($i['due_date']) }}</td>
                @if ($amounts)<td class="{{ $td }}">{{ $money($i['amount']) }}</td>@endif
                <td class="{{ $td }}">{{ $i['paid'] ? 'پرداخت شده' : ($i['overdue'] ? 'معوق' : 'پرداخت نشده') }}</td>
                <td class="{{ $td }}" dir="ltr">{{ $i['tracking_code'] ?? '—' }}</td>
            </tr>
        @empty
            <tr><td class="{{ $td }} text-gray-500" colspan="5">داده‌ای یافت نشد.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="{{ $box }}">
    <h3 class="an-panel-title">تاریخچه اشتراک</h3>
    <table class="mt-3 w-full text-sm">
        <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">طرح</th><th class="{{ $th }}">شروع</th><th class="{{ $th }}">پایان</th><th class="{{ $th }}">تمدید</th></tr></thead>
        <tbody>
        @forelse ($subscription['rows'] as $row)
            <tr class="border-b border-gray-100 dark:border-gray-800">
                <td class="{{ $td }}">{{ $row['plan'] }}</td><td class="{{ $td }}">{{ $d($row['start_date']) }}</td>
                <td class="{{ $td }}">{{ $d($row['end_date']) }}</td><td class="{{ $td }}">{{ $row['is_renewal'] ? 'بله' : 'خیر' }}</td>
            </tr>
        @empty
            <tr><td class="{{ $td }} text-gray-500" colspan="4">هیچ اشتراکی نخریده است.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
