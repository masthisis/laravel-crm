@php $n = fn ($v) => \App\Support\Persian::toPersian((string) $v); $t = fn ($v) => \App\Support\Persian::toman($v); @endphp
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot:heading>به تفکیک کارشناس — این ماه</x-slot:heading>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b text-right dark:border-gray-700">
                        <th class="px-3 py-2">کارشناس</th>
                        <th class="px-3 py-2">لیدهای ارجاع‌شده</th>
                        <th class="px-3 py-2">خریداران</th>
                        <th class="px-3 py-2">نرخ تبدیل</th>
                        <th class="px-3 py-2">کل تماس‌ها</th>
                        @if ($withMoney)
                            <th class="px-3 py-2">تعداد فروش</th>
                            <th class="px-3 py-2">مبلغ</th>
                            <th class="px-3 py-2">پورسانت</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($agents as $a)
                        <tr class="border-b border-gray-100 dark:border-gray-800">
                            <td class="px-3 py-2">{{ $a['name'] }}</td>
                            <td class="px-3 py-2">{{ $n($a['referred']) }}</td>
                            <td class="px-3 py-2">{{ $n($a['converted']) }}</td>
                            <td class="px-3 py-2">{{ $n($a['rate']) }}٪</td>
                            <td class="px-3 py-2">{{ $n($a['calls']) }}</td>
                            @if ($withMoney)
                                <td class="px-3 py-2">{{ $n($a['sales']) }}</td>
                                <td class="px-3 py-2">{{ $t($a['sales_amount']) }}</td>
                                <td class="px-3 py-2">{{ $t($a['commission']) }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-3 py-4 text-gray-500">داده‌ای نیست</td></tr>
                    @endforelse
                    @if ($withMoney && $agents !== [])
                        <tr class="font-bold">
                            <td class="px-3 py-2" colspan="5">جمع کل</td>
                            <td class="px-3 py-2">{{ $n($total['sales']) }}</td>
                            <td class="px-3 py-2">{{ $t($total['sales_amount']) }}</td>
                            <td class="px-3 py-2">{{ $t($total['commission']) }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
