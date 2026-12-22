<?php

namespace App\Filament\Resources\SupplierPaymentResource\Pages;

use App\Filament\Resources\SupplierPaymentResource;
use App\Models\Purchasing\SupplierPayment;
use App\Services\SupplierPaymentService;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Url;

class CreateSupplierPayment extends CreateRecord
{
    protected static string $resource = SupplierPaymentResource::class;

    #[Url]
    public ?string $supplier = null;

    #[Url]
    public ?string $grns = null;

    #[Url]
    public ?string $amount = null;

    protected function handleRecordCreation(array $data): SupplierPayment
    {
        return app(SupplierPaymentService::class)->save(new SupplierPayment, $data);
    }

    public function mount(): void
    {
        parent::mount();

        // Pre-fill the form with URL parameters
        $fillData = [];

        // Supplier
        if ($this->supplier) {
            $fillData['supplier_id'] = (int) $this->supplier;
        }

        // Amount
        $amount = null;

        // Single amount parameter
        if ($this->amount) {
            $amount = (float) $this->amount;
        }

        // Sum of per-GRN amounts
        if ($this->grns) {
            $grnIds = explode(',', $this->grns);
            $total = 0;
            foreach ($grnIds as $grnId) {
                $amountKey = "amount_{$grnId}";
                if (request()->has($amountKey)) {
                    $total += (float) request()->input($amountKey);
                }
            }
            if ($total > 0) {
                $amount = $total;
            }
        }

        if ($amount !== null) {
            $fillData['amount'] = $amount;
        }

        if (! empty($fillData)) {
            $this->form->fill($fillData);
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if ($this->grns) {
            $grnIds = explode(',', $this->grns);
            $data['grn_ids'] = $grnIds;
            $data['grn_amounts'] = [];
            foreach ($grnIds as $grnId) {
                $amountKey = "amount_{$grnId}";
                if (request()->has($amountKey)) {
                    $data['grn_amounts'][$grnId] = (float) request()->input($amountKey);
                }
            }
        }

        return $data;
    }
}
