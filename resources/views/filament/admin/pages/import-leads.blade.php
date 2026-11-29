<x-filament-panels::page>
    @if ($batch = $this->getActiveBatch())
        <x-filament::section>
            <x-slot:heading>در حال ورود {{ $batch->file_name }}</x-slot:heading>
            <progress class="w-full" style="accent-color:var(--accent)" max="{{ max($batch->total, 1) }}" value="{{ $batch->row_offset }}"></progress>
            <p class="mt-2 text-sm">{{ $batch->row_offset }} از {{ $batch->total }} ردیف — لید: {{ $batch->inserted }}، بازگشتی: {{ $batch->returning_leads }}، تکراری: {{ $batch->duplicates }}، نامعتبر: {{ $batch->invalid }}</p>
            @if ($batch->last_error)
                <p class="mt-2 text-sm text-danger-600">{{ $batch->last_error }}</p>
                <x-filament::button wire:click="step" class="mt-2">تلاش دوباره</x-filament::button>
            @else
                {{-- re-mounted after every chunk (new key) so chunks run one after another --}}
                <div wire:key="step-{{ $batch->row_offset }}" wire:init="step"></div>
            @endif
        </x-filament::section>
    @endif
    <x-filament::section>
        <x-slot:heading>سوابق ورود فایل</x-slot:heading>
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b text-right dark:border-gray-700">
                    <th class="px-3 py-2">تاریخ</th>
                    <th class="px-3 py-2">فایل</th>
                    <th class="px-3 py-2">منبع</th>
                    <th class="px-3 py-2">لید</th>
                    <th class="px-3 py-2">بازگشتی</th>
                    <th class="px-3 py-2">تکراری</th>
                    <th class="px-3 py-2">نامعتبر</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->getBatches() as $batch)
                    <tr class="border-b border-gray-100 dark:border-gray-800">
                        <td class="px-3 py-2">{{ \App\Support\Jalali::format($batch->created_at, 'Y/m/d H:i') }}</td>
                        <td class="px-3 py-2">{{ $batch->file_name }}</td>
                        <td class="px-3 py-2">{{ $batch->source?->name ?? '—' }}</td>
                        <td class="px-3 py-2">{{ $batch->inserted }}</td>
                        <td class="px-3 py-2">{{ $batch->returning_leads }}</td>
                        <td class="px-3 py-2">{{ $batch->duplicates }}</td>
                        <td class="px-3 py-2">{{ $batch->invalid }}</td>
                    </tr>
                @empty
                    <tr><td class="px-3 py-2 text-gray-500" colspan="7">داده‌ای یافت نشد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
