<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <div class="flex gap-3">
            <x-filament::button type="submit">ذخیره</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
