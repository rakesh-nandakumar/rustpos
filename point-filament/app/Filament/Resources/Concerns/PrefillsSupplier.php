<?php

namespace App\Filament\Resources\Concerns;

use App\Filament\Support\Perm;
use App\Models\Purchasing\Supplier;
use Livewire\Attributes\Url;

/**
 * Lets the supplier page open a create form with the supplier already chosen
 * (?supplier=ID). Only a supplier of the current workspace that the user may
 * access is accepted; anything else leaves the form empty.
 */
trait PrefillsSupplier
{
    #[Url]
    public ?string $supplier = null;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $this->form->fill();
        $this->data = array_merge($this->data ?? [], $this->prefilledSupplierState());

        $this->callHook('afterFill');
    }

    protected function canPrefillSupplier(): bool
    {
        return Perm::can('isms_suppliers', 'access');
    }

    /** @return array<string, int> */
    protected function prefilledSupplierState(): array
    {
        if (! $this->canPrefillSupplier() || ! ctype_digit((string) $this->supplier)) {
            return [];
        }

        $supplier = Supplier::query()->whereNull('deleted_at')->find((int) $this->supplier);

        return $supplier ? ['supplier_id' => $supplier->id] : [];
    }
}
