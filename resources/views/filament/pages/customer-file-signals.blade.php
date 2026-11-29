<div class="{{ $box }}">
    <h3 class="an-panel-title">پاسخ به سیگنال‌ها</h3>
    <p class="text-xs text-gray-500">«انجام دادم/ندادم» پاسخی است که خود کاربر در اپ زده. «دیده، بدون پاسخ» = سیگنال را باز کرده ولی پاسخ نداده. «ندیده» = در دوره اشتراکش منتشر شده ولی بازش نکرده.</p>
    <div class="mt-3 flex flex-wrap gap-3 text-sm">
        @foreach (\App\Models\CrmCodeList::labels('signal_state') as $state => $label)
            <span class="an-badge">{{ $label }}: {{ $signals['counts'][$state] ?? 0 }}</span>
        @endforeach
    </div>
    <table class="mt-3 w-full text-sm">
        <thead><tr class="border-b dark:border-gray-700"><th class="{{ $th }}">سیگنال</th><th class="{{ $th }}">نماد</th><th class="{{ $th }}">انتشار</th><th class="{{ $th }}">بازدید</th><th class="{{ $th }}">وضعیت</th></tr></thead>
        <tbody>
        @forelse ($signals['items'] as $sig)
            <tr class="border-b border-gray-100 dark:border-gray-800">
                <td class="{{ $td }}">{{ $sig['title'] ?: 'بدون عنوان' }}</td><td class="{{ $td }}" dir="ltr">{{ $sig['asset'] }}</td>
                <td class="{{ $td }}">{{ $d($sig['published_at']) }}</td><td class="{{ $td }}">{{ $sig['views'] }}</td><td class="{{ $td }}">{{ $sig['state_label'] }}</td>
            </tr>
        @empty
            <tr><td class="{{ $td }} text-gray-500" colspan="5">سیگنالی برای این کاربر نیست.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
