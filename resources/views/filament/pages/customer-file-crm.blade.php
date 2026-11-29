<div class="grid gap-4 md:grid-cols-2">
    <div class="{{ $box }}">
        <h3 class="an-panel-title">منبع لید</h3>
        <p class="text-xs text-gray-500">این شماره از کدام فرم‌ها و منابع وارد سیستم لیدها شده و چند بار.</p>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">منبع</th><th class="{{ $th }}">اولین بار</th><th class="{{ $th }}">آخرین بار</th><th class="{{ $th }}">دفعات</th></tr></thead>
            <tbody>
            @forelse ($crm['sources'] as $s)
                <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $s['source'] }}</td><td class="{{ $td }}">{{ $d($s['first_at']) }}</td><td class="{{ $td }}">{{ $d($s['last_at']) }}</td><td class="{{ $td }}">{{ $s['entries'] }}</td></tr>
            @empty
                <tr><td class="{{ $td }} text-gray-500" colspan="4">داده‌ای یافت نشد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="{{ $box }}">
        <h3 class="an-panel-title">ارجاع‌های لید و توضیح کارشناس</h3>
        <p class="text-xs text-gray-500">هر بار که این شماره به یک کارشناس ارجاع شده، با توضیحی که کارشناس نوشته است.</p>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">نوع لید</th><th class="{{ $th }}">کارشناس</th><th class="{{ $th }}">تاریخ</th><th class="{{ $th }}">توضیح کارشناس</th></tr></thead>
            <tbody>
            @forelse ($crm['referrals'] as $r)
                <tr class="border-b border-gray-100 dark:border-gray-800">
                    <td class="{{ $td }}">{{ $r['lead_type'] }}</td><td class="{{ $td }}">{{ $r['operator'] }}</td><td class="{{ $td }}">{{ $d($r['referred_at']) }}</td>
                    <td class="{{ $td }}">{{ $r['open'] ? '—' : trim(($r['course'] ? $r['course'].' — ' : '').($r['agent_description'] ?? '')) }}</td>
                </tr>
            @empty
                <tr><td class="{{ $td }} text-gray-500" colspan="4">داده‌ای یافت نشد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="{{ $box }}">
    <h3 class="an-panel-title">یادداشت ها</h3>
    @forelse ($crm['notes'] as $n)
        <div class="mt-3 border-t pt-2 text-sm dark:border-gray-800">
            <div class="flex justify-between"><span class="font-medium">{{ $n['subject'] ?: 'بدون موضوع' }}</span><span class="text-gray-500">{{ $n['operator'] }} — {{ $d($n['created_at'], 'Y/m/d H:i') }}</span></div>
            @foreach ($n['messages'] as $m)<p class="mt-1 text-gray-700 dark:text-gray-300">{{ $m }}</p>@endforeach
        </div>
    @empty
        <p class="mt-2 text-sm text-gray-500">داده‌ای یافت نشد.</p>
    @endforelse
</div>
<div class="{{ $box }}">
    <h3 class="an-panel-title">تماس‌ها</h3>
    <p class="text-xs text-gray-500">تماس‌های تلفنی با همه شماره‌های این کاربر (سیستم تلفنی CRM). کارشناس از روی داخلی تماس پیدا می‌شود.</p>
    <table class="mt-3 w-full text-sm">
        <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">زمان</th><th class="{{ $th }}">ورودی / خروجی</th><th class="{{ $th }}">کارشناس</th><th class="{{ $th }}">مدت</th></tr></thead>
        <tbody>
        @forelse ($crm['calls'] as $c)
            <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $d($c['called_at'], 'Y/m/d H:i') }}</td><td class="{{ $td }}">{{ $c['direction'] }}</td><td class="{{ $td }}">{{ $c['operator'] }}</td><td class="{{ $td }}">{{ $c['duration'] }}</td></tr>
        @empty
            <tr><td class="{{ $td }} text-gray-500" colspan="4">داده‌ای یافت نشد.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
