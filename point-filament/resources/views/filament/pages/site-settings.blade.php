<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        @if (\App\Filament\Pages\SiteSettings::canEditAnySection())
            <div class="flex justify-end">
                <x-filament::button type="submit" icon="heroicon-o-check">
                    Save business settings
                </x-filament::button>
            </div>
        @endif
    </form>
</x-filament-panels::page>
