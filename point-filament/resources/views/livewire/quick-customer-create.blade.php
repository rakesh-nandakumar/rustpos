<div x-data="{ open: false, checkoutOnly: @js($context === 'pos-checkout') }"
    @if ($context === 'pos-checkout') data-pos-checkout-customer-modal @endif
    x-on:open-quick-customer.window="if (! checkoutOnly) { open = true; $nextTick(() => $refs.customerName.focus()) }"
    x-on:open-quick-customer-checkout.window="if (checkoutOnly) { open = true; $nextTick(() => $refs.customerName.focus()) }"
    x-on:quick-customer-saved.window="open = false"
    x-on:keydown.escape.window="if (open) { open = false; $dispatch('quick-customer-closed') }">
    <div x-show="open" x-cloak class="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/60 p-4" x-on:click.self="open = false; $dispatch('quick-customer-closed')" role="dialog" aria-modal="true" aria-label="New customer">
        <form wire:submit="createCustomer" class="max-h-full w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
            <div class="mb-4 flex items-center justify-between">
                <h2 class="text-lg font-semibold">New customer</h2>
                <button type="button" class="text-gray-500 hover:text-gray-800 dark:text-gray-400" x-on:click="open = false; $dispatch('quick-customer-closed')" aria-label="Close">✕</button>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <label class="sm:col-span-2 text-sm font-medium">Customer name
                    @if ($context === 'pos-checkout')
                        <span class="text-gray-500">(optional)</span>
                    @else
                        <span class="text-red-600">*</span>
                    @endif
                    <input x-ref="customerName" wire:model="business_name" type="text" maxlength="200"
                        @if ($context === 'pos-checkout')
                            placeholder="Defaults to the phone number if left blank"
                        @else
                            required
                        @endif
                        class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                    @error('business_name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-medium">Phone <span class="text-red-600">*</span>
                    <input wire:model="phone" type="tel" maxlength="30" required class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                    @error('phone') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-medium">NIC
                    <input wire:model="nic" type="text" maxlength="20" class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                    @error('nic') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>
                <label class="sm:col-span-2 text-sm font-medium">Email
                    <input wire:model="email" type="email" maxlength="150" class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                    @error('email') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>
                <div class="sm:col-span-2">
                    <label for="quick-customer-city-search" class="text-sm font-medium">City (optional)</label>
                    <input id="quick-customer-city-search" wire:model.live.debounce.300ms="citySearch" type="search" placeholder="Search city" class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                    @if ($cities->isNotEmpty())
                        <select wire:model="city_id" class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800" aria-label="Select city">
                            <option value="">Select city</option>
                            @foreach ($cities as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    @endif
                    @error('city_id') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
                {{-- The same credit rules as the full customer form. --}}
                <div class="sm:col-span-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <label class="flex items-center gap-2 text-sm font-medium">
                        <input wire:model="allow_credit" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-primary-600">
                        Allow credit purchases
                    </label>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">On: this customer may leave a sale partly or fully unpaid, up to the credit limit below. Off: every sale to them must be paid in full.</p>
                    @error('allow_credit') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    <label x-show="$wire.allow_credit" class="mt-3 block text-sm font-medium">Credit limit
                        <input wire:model="credit_limit" type="number" min="0" max="99999999.99" step="0.01" inputmode="decimal" placeholder="No limit" class="fi-input mt-1 block w-full rounded-md border-gray-300 dark:bg-gray-800">
                        <span class="mt-1 block text-xs font-normal text-gray-500 dark:text-gray-400">The most they may owe across unpaid sales at one time. Leave blank or 0 for no limit.</span>
                        @error('credit_limit') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </label>
                </div>
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" x-on:click="open = false; $dispatch('quick-customer-closed')" class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium dark:border-white/20">Cancel</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="createCustomer" class="rounded-md bg-primary-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create</button>
            </div>
        </form>
    </div>
</div>
