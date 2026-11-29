@php $sub = $subscription['summary']; @endphp
<div class="grid gap-4 md:grid-cols-2">
    <div class="{{ $box }}">
        <h3 class="an-panel-title">نکات تماس</h3>
        <p class="text-xs text-gray-500">خلاصه خودکار مهم‌ترین نکته‌ها برای همین تماس: فرصت تمدید، سبد رهاشده، قسط معوق، یادآوری و آخرین یادداشت.</p>
        <ul class="mt-3 list-disc space-y-1 pe-4 text-sm">
            @forelse ($points as $point)
                <li>{{ $point }}</li>
            @empty
                <li class="list-none text-gray-500">داده‌ای یافت نشد.</li>
            @endforelse
        </ul>
    </div>
    <div class="{{ $box }}">
        <h3 class="an-panel-title">اشتراک</h3>
        <p class="text-xs text-gray-500">آخرین اشتراک اپلیکیشن. وضعیت از تاریخ پایان حساب می‌شود.</p>
        @if ($sub['state'] === 'none')
            <p class="mt-3 text-sm text-gray-500">هیچ اشتراکی نخریده است.</p>
        @else
            <dl class="mt-3 grid grid-cols-2 gap-2 text-sm">
                <dt class="text-gray-500">وضعیت</dt><dd>{{ $sub['state'] === 'active' ? 'اشتراک فعال' : 'اشتراک منقضی' }}</dd>
                <dt class="text-gray-500">طرح</dt><dd>{{ $sub['plan'] }}</dd>
                <dt class="text-gray-500">پایان اشتراک</dt><dd>{{ $d($sub['end_date']) }}</dd>
                <dt class="text-gray-500">روزهای باقی‌مانده</dt><dd>{{ $sub['days_left'] }}</dd>
                <dt class="text-gray-500">دفعات خرید اشتراک</dt><dd>{{ $sub['count'] }} ({{ $sub['renewals'] }} تمدید)</dd>
                <dt class="text-gray-500">اولین اشتراک</dt><dd>{{ $d($sub['first_start']) }}</dd>
            </dl>
        @endif
    </div>
</div>
