<x-filament-panels::page>
    <div x-data="returnDocument($wire, @js([
        'walkinOnly' => app(\App\Services\PosSettings::class)->walkinOnly(),
        'indexUrl' => \App\Filament\Resources\ReturnResource::getUrl('index'),
    ]))" x-on:return-customer-created.window="customers = [...customers, $event.detail.customer]; retNameCustomer($event.detail.customer.id)">
        <label class="mb-4 block max-w-sm text-sm font-medium">Branch
            <select wire:model.live="returnBranchId" x-bind:disabled="retBusy || retLoading" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-white/15 dark:bg-white/5">
                <option value="">Select a branch</option>
                @foreach (app(\App\Services\CurrentContext::class)->branches() as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                @endforeach
            </select>
        </label>
        <div wire:ignore>
            @include('filament.pos.return-panel', ['standalone' => true])
        </div>
        @if (app(\App\Services\PosSettings::class)->hasCustomers())
            <livewire:quick-customer-create context="return" />
        @endif
    </div>
</x-filament-panels::page>
