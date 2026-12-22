<?php

namespace App\Filament\Resources\RepairResource\Pages;

use App\Filament\Resources\RepairResource;
use App\Models\Sales\Repair;
use App\Services\RepairService;
use App\Services\Returns\ReturnableSale;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateRepair extends CreateRecord
{
    protected static string $resource = RepairResource::class;

    protected static bool $canCreateAnother = false;

    public function findInvoice(): void
    {
        $this->authorizeAccess();
        $this->resetValidation();
        $field = $this->form->getComponentByStatePath('invoice_code', withHidden: true);
        $set = $field->getSetCallback();
        RepairResource::clearInvoice($set);

        $invoice = ReturnableSale::byCode((string) ($this->data['invoice_code'] ?? ''));

        if (! $invoice || ! RepairResource::invoiceQuery()->whereKey($invoice->id)->exists()) {
            $this->addError('data.invoice_code', 'No invoice found. Check the number or use customer or product search.');

            return;
        }

        $set('invoice_id', $invoice->id);
    }

    public function findProduct(): void
    {
        $this->authorizeAccess();
        $this->resetValidation();
        $field = $this->form->getComponentByStatePath('product_code', withHidden: true);
        $set = $field->getSetCallback();
        RepairResource::clearInvoice($set);
        $set('product_id', null);

        $product = ReturnableSale::productByCode((string) ($this->data['product_code'] ?? ''));

        if (! $product || ! RepairResource::productQuery()->whereKey($product->id)->exists()) {
            $this->addError('data.product_code', 'No sold product matches this code. Check the code or search by name.');

            return;
        }

        $set('product_id', $product->id);
    }

    protected function handleRecordCreation(array $data): Repair
    {
        try {
            return app(RepairService::class)->createFromInvoice(
                invoiceId: (int) $data['invoice_id'],
                invoiceItemId: (int) $data['invoice_item_id'],
                note: $data['repair_note'] ?? null,
                searchCustomerId: ($data['repair_basis'] ?? null) === RepairResource::BASIS_CUSTOMER && filled($data['search_customer_id'] ?? null)
                    ? (int) $data['search_customer_id']
                    : null,
                productId: ($data['repair_basis'] ?? null) === RepairResource::BASIS_PRODUCT && filled($data['product_id'] ?? null)
                    ? (int) $data['product_id']
                    : null,
                invoiceFrom: ($data['repair_basis'] ?? null) === RepairResource::BASIS_PRODUCT ? ($data['invoice_from'] ?? null) : null,
                invoiceUntil: ($data['repair_basis'] ?? null) === RepairResource::BASIS_PRODUCT ? ($data['invoice_until'] ?? null) : null,
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])
                ->all());
        }
    }

    protected function getRedirectUrl(): string
    {
        return RepairResource::getUrl('index');
    }
}
