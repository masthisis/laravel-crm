@php $risk = $portfolio['risk_test']; @endphp
<div class="grid gap-4 md:grid-cols-2">
    <div class="{{ $box }}">
        <h3 class="an-panel-title">تیپ ریسک</h3>
        <p class="text-xs text-gray-500">نتیجه آخرین تست شخصیت‌شناسی در اپ، از ۱ (بسیار کم‌ریسک) تا ۹ (فوق پرریسک). سیگنال‌ها بر اساس همین سطح به کاربر نشان داده می‌شوند.</p>
        <p class="mt-3 text-lg">{{ $risk ? ('سطح '.$risk['level'].' از ۹ — '.$risk['label']) : 'تست نداده' }}</p>
    </div>
    <div class="{{ $box }}">
        <h3 class="an-panel-title">ریسک: فعلی در برابر پیشنهادی</h3>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">ریسک</th><th class="{{ $th }}">سهم فعلی</th><th class="{{ $th }}">سهم پیشنهادی (تست شخصیت)</th></tr></thead>
            <tbody>
            @foreach (\App\Models\CrmCodeList::labels('risk_level') as $label)
                @php $value = $portfolio['by_risk'][$label] ?? 0; @endphp
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="{{ $td }}">{{ $label }}</td>
                    <td class="{{ $td }}">{{ $portfolio['total'] > 0 ? round($value * 100 / $portfolio['total'], 1).'٪' : '—' }}</td>
                    <td class="{{ $td }}">{{ isset($portfolio['target'][$label]) ? $portfolio['target'][$label].'٪' : '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
<div class="{{ $box }}">
    <h3 class="an-panel-title">دارایی‌ها</h3>
    <p class="text-xs text-gray-500">دارایی‌هایی که خود کاربر در اپ ثبت کرده، با آخرین قیمت ثبت‌شده هر دارایی. ممکن است با قیمت لحظه‌ای کمی فرق داشته باشد.</p>
    <table class="mt-3 w-full text-sm">
        <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">دارایی</th><th class="{{ $th }}">دسته</th><th class="{{ $th }}">ریسک</th><th class="{{ $th }}">مقدار</th>@if ($amounts)<th class="{{ $th }}">ارزش</th>@endif</tr></thead>
        <tbody>
        @forelse ($portfolio['holdings'] as $hld)
            <tr class="border-b border-gray-100 dark:border-gray-800">
                <td class="{{ $td }}">{{ $hld['asset'] }}</td><td class="{{ $td }}">{{ $hld['type'] }}</td><td class="{{ $td }}">{{ $hld['risk'] }}</td>
                <td class="{{ $td }}" dir="ltr">{{ rtrim(rtrim(number_format($hld['amount'], 6, '.', ''), '0'), '.') }} {{ $hld['unit'] }}</td>
                @if ($amounts)<td class="{{ $td }}">{{ $money($hld['value']) }}</td>@endif
            </tr>
        @empty
            <tr><td class="{{ $td }} text-gray-500" colspan="5">کاربر هنوز دارایی‌ای در پرتفوی اپ ثبت نکرده است.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
