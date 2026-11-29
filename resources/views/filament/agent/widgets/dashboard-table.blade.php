@php($rows = $this->rows())
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot:heading>{{ $this->getHeading() }}</x-slot:heading>
        @if ($link = $this->fullPage())
            <x-slot:headerEnd>
                <x-filament::link :href="$link['url']" size="sm">{{ $link['label'] }}</x-filament::link>
            </x-slot:headerEnd>
        @endif

        @if ($rows === [])
            <p class="crm-empty">داده‌ای یافت نشد.</p>
        @else
            {{-- Spec keeps the last 40; the box shows about six rows and scrolls, so the dashboard stays short. --}}
            <div class="-mx-6 -mb-6 max-h-80 overflow-auto">
                <table class="crm-table">
                    <thead class="sticky top-0 bg-white dark:bg-gray-900">
                    <tr>
                        @foreach ($this->headers() as $header)
                            <th>{{ $header }}</th>
                        @endforeach
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($row as $key => $cell)
                                @continue($key === 'unknown_url')
                                <td @if (str_contains((string) $key, 'phone')) dir="ltr" class="text-end" @endif>
                                    @if ($key === 'name' && ($row['unknown_url'] ?? null))
                                        <x-filament::link :href="$row['unknown_url']">{{ $cell }}</x-filament::link>
                                    @else
                                        {{ $cell }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
