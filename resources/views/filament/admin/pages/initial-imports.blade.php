<x-filament-panels::page>
    @php
        $rows = $this->getRows();
        $anyRunning = collect($rows)->contains('running', true);
        $th = 'px-3 py-2 text-right';
        $td = 'px-3 py-2';
    @endphp
    <div @if ($anyRunning) wire:poll.5s @endif>
        <x-filament::section>
            <x-slot:heading>مرحله‌ها</x-slot:heading>
            <p class="text-sm text-gray-500">بعد از هر استقرار یک بار اجرا کنید، به همین ترتیب. هماهنگ‌سازی دقیقه‌ای هر مرحله را بعد از پایانش ادامه می‌دهد.</p>
            <table class="mt-3 w-full text-sm">
                <thead><tr class="border-b dark:border-gray-700">
                    <th class="{{ $th }}">مرحله</th><th class="{{ $th }}">پیشرفت (شناسه)</th><th class="{{ $th }}">ردیف خوانده‌شده</th>
                    <th class="{{ $th }}">وضعیت</th><th class="{{ $th }}"></th>
                </tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    <tr class="border-b border-gray-100 dark:border-gray-800" wire:key="step-{{ $r['key'] }}">
                        <td class="{{ $td }}">{{ $r['label'] }}</td>
                        <td class="{{ $td }}">
                            <progress class="w-32 align-middle" max="{{ max($r['max'] ?? 0, 1) }}" value="{{ min($r['position'], $r['max'] ?? $r['position']) }}"></progress>
                            <span dir="ltr">{{ $r['position'] }} / {{ $r['max'] ?? '—' }}</span>
                        </td>
                        <td class="{{ $td }}">{{ $r['copied'] }}</td>
                        <td class="{{ $td }}">
                            @if ($r['error'])
                                <span class="text-danger-600">خطا: {{ $r['error'] }}</span>
                            @elseif ($r['running'])
                                در حال اجرا
                            @elseif ($r['finished_at'])
                                تمام شد ({{ \App\Support\Jalali::format($r['finished_at']) }})
                            @else
                                اجرا نشده
                            @endif
                        </td>
                        <td class="{{ $td }}">
                            @unless ($r['running'])
                                <x-filament::button size="sm" wire:click="run('{{ $r['key'] }}')">{{ $r['finished_at'] ? 'اجرای دوباره' : 'اجرا' }}</x-filament::button>
                            @endunless
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </x-filament::section>
    </div>
    @if ($skipped = $this->getSkippedOperators())
        <x-filament::section>
            <x-slot:heading>کاربران CRM قدیمی با ملاحظه</x-slot:heading>
            <p class="text-sm text-gray-500">کاربران منتقل‌شده با همان نام کاربری و رمز CRM قدیمی وارد می‌شوند. این موارد را در «کاربران» بررسی کنید.</p>
            <table class="mt-3 w-full text-sm">
                <thead><tr class="border-b text-right dark:border-gray-700"><th class="{{ $th }}">نام کاربری</th><th class="{{ $th }}">توضیح</th></tr></thead>
                <tbody>
                    @foreach ($skipped as $username => $reason)
                        <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}" dir="ltr">{{ $username }}</td><td class="{{ $td }}">{{ $reason }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif
    <x-filament::section>
        <x-slot:heading>داخلی‌های بدون کاربر</x-slot:heading>
        <p class="text-sm text-gray-500">ارجاع‌های قدیمی که داخلی کارشناسشان هنوز به هیچ کاربری داده نشده است. داخلی را در «کاربران» ثبت کنید و سوابق ارجاع را دوباره اجرا کنید.</p>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="border-b text-right dark:border-gray-700"><th class="{{ $th }}">داخلی</th><th class="{{ $th }}">ارجاع</th></tr></thead>
            <tbody>
                @forelse ($this->getUnmappedExtens() as $exten => $count)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $exten }}</td><td class="{{ $td }}">{{ $count }}</td></tr>
                @empty
                    <tr><td class="{{ $td }} text-gray-500" colspan="2">داده‌ای یافت نشد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
