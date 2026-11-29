<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <div class="flex gap-3">
            <x-filament::button type="submit">ذخیره</x-filament::button>
        </div>
    </form>
    <p class="text-sm text-gray-500">مقدار ذخیره‌شده اینجا بر فایل .env مقدم است؛ فیلد خالی یعنی همان مقدار .env. صف پس‌زمینه بعد از ذخیره خودکار راه‌اندازی مجدد می‌شود.</p>
</x-filament-panels::page>
