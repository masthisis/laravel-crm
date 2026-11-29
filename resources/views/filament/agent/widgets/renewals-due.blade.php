<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot:heading>تمدید اشتراک</x-slot:heading>
        @if ($renewals === [])
            <p class="crm-empty">داده‌ای یافت نشد.</p>
        @else
            <table class="crm-table">
                <tbody>
                @foreach ($renewals as $row)
                    <tr>
                        <td><x-filament::link :href="$row['url']">{{ $row['customer'] }}</x-filament::link></td>
                        <td class="text-end text-gray-600 dark:text-gray-400">{{ $row['text'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
