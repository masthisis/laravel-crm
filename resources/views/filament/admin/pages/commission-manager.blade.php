<x-filament-panels::page>
    <div class="flex flex-wrap items-end gap-3">
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">ماه (شمسی)</label>
            <input type="text" wire:model.live.debounce.500ms="month" wire:change="loadRows" placeholder="1405-09" dir="ltr"
                   class="mt-1 w-40 an-input">
        </div>
        <x-filament::button wire:click="syncNow" color="gray">همگام‌سازی</x-filament::button>
    </div>

    @php $t = fn ($v) => \App\Support\Persian::toman($v); $n = fn ($v) => \App\Support\Persian::toPersian((string) $v); @endphp
    <h3 class="an-section-title mt-6">به تفکیک کارشناس</h3>
    <div class="an-panel mt-2 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-200 text-right dark:border-gray-700">
                <th class="px-3 py-2">کارشناس</th><th class="px-3 py-2">تعداد فروش</th><th class="px-3 py-2">مبلغ</th><th class="px-3 py-2">پورسانت</th>
                <th class="px-3 py-2">پرداخت شده</th><th class="px-3 py-2">مانده</th><th class="px-3 py-2">نیاز به بررسی</th><th class="px-3 py-2"></th>
            </tr></thead>
            <tbody>
            @forelse ($perAgent as $row)
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="px-3 py-2">{{ $row['agent'] }}</td>
                    <td class="px-3 py-2">{{ $n($row['sales']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['sales_amount']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['commission']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['paid']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['remaining']) }}</td>
                    <td class="px-3 py-2">{{ $row['review'] > 0 ? $n($row['review']) : '—' }}</td>
                    <td class="px-3 py-2">
                        <x-filament::button size="xs" wire:click="$set('payout_agent', {{ $row['agent_id'] }})">ثبت پرداخت</x-filament::button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-3 py-4 text-center text-gray-500">تراکنشی نیست</td></tr>
            @endforelse
            @if ($perAgent !== [])
                <tr class="font-bold">
                    <td class="px-3 py-2">جمع کل</td>
                    <td class="px-3 py-2">{{ $n($agentTotal['sales']) }}</td>
                    <td class="px-3 py-2">{{ $t($agentTotal['sales_amount']) }}</td>
                    <td class="px-3 py-2">{{ $t($agentTotal['commission']) }}</td>
                    <td class="px-3 py-2">{{ $t($agentTotal['paid']) }}</td>
                    <td class="px-3 py-2">{{ $t($agentTotal['commission'] - $agentTotal['paid']) }}</td>
                    <td colspan="2"></td>
                </tr>
            @endif
            </tbody>
        </table>
    </div>

    <h3 class="an-section-title mt-6">به تفکیک منبع لید</h3>
    <div class="an-panel mt-2 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-200 text-right dark:border-gray-700">
                <th class="px-3 py-2">منبع لید</th><th class="px-3 py-2">تعداد فروش</th><th class="px-3 py-2">مبلغ</th><th class="px-3 py-2">پورسانت</th>
            </tr></thead>
            <tbody>
            @forelse ($perSource as $row)
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="px-3 py-2">{{ $row['source'] }}</td>
                    <td class="px-3 py-2">{{ $n($row['sales']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['sales_amount']) }}</td>
                    <td class="px-3 py-2">{{ $t($row['commission']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">داده‌ای نیست</td></tr>
            @endforelse
            @if ($perSource !== [])
                <tr class="font-bold">
                    <td class="px-3 py-2">جمع کل</td>
                    <td class="px-3 py-2">{{ $n($sourceTotal['sales']) }}</td>
                    <td class="px-3 py-2">{{ $t($sourceTotal['sales_amount']) }}</td>
                    <td class="px-3 py-2">{{ $t($sourceTotal['commission']) }}</td>
                </tr>
            @endif
            </tbody>
        </table>
    </div>

    <h3 class="an-section-title mt-6">جزئیات تراکنش‌ها</h3>
    <div class="an-panel mt-2 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-200 text-right dark:border-gray-700">
                <th class="px-3 py-2">مشتری</th><th class="px-3 py-2">کد تخفیف</th><th class="px-3 py-2">منبع</th>
                <th class="px-3 py-2">درصد</th><th class="px-3 py-2">مبلغ پرداخت</th><th class="px-3 py-2">پورسانت</th>
                <th class="px-3 py-2">وضعیت</th><th class="px-3 py-2">ماه</th>
            </tr></thead>
            <tbody>
            @forelse ($transactions as $row)
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="px-3 py-2">{{ $row['customer'] }}</td>
                    <td class="px-3 py-2" dir="ltr">{{ $row['code'] }}</td>
                    <td class="px-3 py-2">{{ $row['source'] }}</td>
                    <td class="px-3 py-2">{{ $row['rate'] }}</td>
                    <td class="px-3 py-2">{{ $row['paid_amount'] }}</td>
                    <td class="px-3 py-2">{{ $row['amount'] }}</td>
                    <td class="px-3 py-2">{{ $row['status'] }}</td>
                    <td class="px-3 py-2" dir="ltr">{{ $row['month'] }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-3 py-4 text-center text-gray-500">—</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <h3 class="an-section-title mt-6">سوابق پرداخت</h3>
    <div class="an-panel mt-2 overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-200 text-right dark:border-gray-700">
                <th class="px-3 py-2">کارشناس</th><th class="px-3 py-2">ماه</th><th class="px-3 py-2">مبلغ</th><th class="px-3 py-2">تاریخ</th><th class="px-3 py-2">ارجاع</th>
            </tr></thead>
            <tbody>
            @forelse ($payouts as $row)
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="px-3 py-2">{{ $row['agent'] }}</td>
                    <td class="px-3 py-2" dir="ltr">{{ $row['month'] }}</td>
                    <td class="px-3 py-2">{{ $row['amount'] }}</td>
                    <td class="px-3 py-2">{{ $row['paid_on'] }}</td>
                    <td class="px-3 py-2">{{ $row['reference'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-3 py-4 text-center text-gray-500">—</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <x-filament::modal wire:model="payout_agent">
        <x-slot name="heading">ثبت پرداخت پورسانت — {{ $month }}</x-slot>
        <label class="text-sm font-medium text-gray-950 dark:text-white ">مبلغ (تومان)</label>
        <input type="text" wire:model="payout_amount" dir="ltr" class="mt-1 w-full an-input">
        <label class="text-sm font-medium text-gray-950 dark:text-white mt-3">تاریخ پرداخت</label>
        <x-jalali-date wire:model="payout_paid_on" class="mt-1 w-full an-input" />
        <label class="text-sm font-medium text-gray-950 dark:text-white mt-3">شماره پیگیری / مرجع</label>
        <input type="text" wire:model="payout_reference" class="mt-1 w-full an-input">
        <x-slot name="footer">
            <div class="flex gap-2">
                <x-filament::button wire:click="recordPayout">ثبت</x-filament::button>
                <x-filament::button wire:click="$set('payout_agent', null)" color="gray">انصراف</x-filament::button>
            </div>
        </x-slot>
    </x-filament::modal>
</x-filament-panels::page>
