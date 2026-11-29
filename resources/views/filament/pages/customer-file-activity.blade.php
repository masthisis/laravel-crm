@php $max = max(1, ...array_values($activity['weekly_logins'] ?: [0])); @endphp
<div class="{{ $box }}">
    <h3 class="an-panel-title">فعالیت هفتگی در اپ</h3>
    <p class="text-xs text-gray-500">ورود به حساب در هر هفته (۲۶ هفته اخیر)</p>
    <div class="an-cols mt-3 h-24" dir="ltr">
        @foreach ($activity['weekly_logins'] as $week => $count)
            <div style="height: {{ max(2, $count * 100 / $max) }}%" title="{{ $d($week) }}: {{ $count }}"></div>
        @endforeach
    </div>
</div>
<div class="grid gap-4 md:grid-cols-2">
    <div class="{{ $box }}">
        <h3 class="an-panel-title">ورودهای اخیر</h3>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">زمان</th><th class="{{ $th }}">دستگاه</th></tr></thead>
            <tbody>
            @forelse ($activity['logins'] as $l)
                <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $d($l['date'], 'Y/m/d H:i') }}</td><td class="{{ $td }}" dir="ltr">{{ \Illuminate\Support\Str::limit((string) $l['browser'], 40) }}</td></tr>
            @empty
                <tr><td class="{{ $td }} text-gray-500" colspan="2">رویدادی ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="{{ $box }}">
        <h3 class="an-panel-title">تغییرات از پنل</h3>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">زمان</th><th class="{{ $th }}">کاربر</th><th class="{{ $th }}">کار</th></tr></thead>
            <tbody>
            @forelse ($activity['audit'] as $a)
                <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $d($a['at'], 'Y/m/d H:i') }}</td><td class="{{ $td }}">{{ $a['admin'] }}</td><td class="{{ $td }}">{{ \App\Services\Customers\LegacyCustomerWriter::ACTION_LABELS[$a['action']] ?? $a['action'] }}</td></tr>
            @empty
                <tr><td class="{{ $td }} text-gray-500" colspan="3">رویدادی ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
