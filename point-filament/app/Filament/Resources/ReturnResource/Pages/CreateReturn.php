<?php

namespace App\Filament\Resources\ReturnResource\Pages;

use App\Filament\Resources\Concerns\InteractsWithReturnFlow;
use App\Filament\Resources\ReturnResource;
use App\Filament\Support\Perm;
use App\Models\Customers\Customer;
use App\Models\Lookups\ReturnReason;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\PosSession;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\Returns\ReturnableSale;
use App\Services\ReturnService;
use App\Support\Returns\InvoiceSearchRange;
use App\Support\Returns\RefundOptions;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use RuntimeException;

class CreateReturn extends CreateRecord
{
    use InteractsWithReturnFlow;

    protected string $view = 'filament.resources.returns.create';

    public ?int $returnBranchId = null;

    #[Renderless]
    public function returnNamingCustomers(string $search): array
    {
        $this->authorizeReturnAccess();
        if (! app(PosSettings::class)->hasCustomers()) {
            return [];
        }
        $search = mb_substr(trim($search), 0, 100);
        if ($search === '') {
            return [];
        }

        return Customer::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('business_name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%'))
            ->orderBy('business_name')->limit(12)->get(['id', 'business_name', 'phone', 'nic'])->toArray();
    }

    public function mount(): void
    {
        parent::mount();
        $context = app(CurrentContext::class);
        $this->returnBranchId = $context->branchId();
        if (! $this->returnBranchId && $context->branches()->count() === 1) {
            $this->returnBranchId = $context->branches()->first()->id;
        }
    }

    private function resolveActiveSession(): ?PosSession
    {
        return app(PosSessionService::class)->activeSessionForDevice();
    }

    private function resolveBranchId(?PosSession $session): ?int
    {
        return $this->returnBranchId;
    }

    private function bindContextToBranch(?int $branchId): void
    {
        if ($branchId !== null) {
            ReturnResource::assertBranchAccessible($branchId);
            app(CurrentContext::class)->setBranch($branchId);
        }
    }

    protected static string $resource = ReturnResource::class;

    protected static bool $canCreateAnother = false;

    public function findProduct(): void
    {
        $this->authorizeAccess();
        $this->resetValidation();
        $field = $this->form->getComponentByStatePath('product_code', withHidden: true);
        $set = $field->getSetCallback();
        ReturnResource::clearInvoice($set);
        $set('product_id', null);
        $product = ReturnableSale::productByCode((string) ($this->data['product_code'] ?? ''));

        if (! $product) {
            $this->addError('data.product_code', 'No sold product matches this code. Check the code or search by name.');

            return;
        }

        $set('product_id', $product->id);
    }

    public function findInvoice(): void
    {
        $this->authorizeAccess();
        $this->resetValidation();
        $field = $this->form->getComponentByStatePath('invoice_code', withHidden: true);
        ReturnResource::clearInvoice($field->getSetCallback());

        $invoice = ReturnableSale::byCode((string) ($this->data['invoice_code'] ?? ''));

        if (! $invoice || ! ReturnResource::invoiceQuery()->whereKey($invoice->id)->exists()) {
            $this->addError('data.invoice_code', 'No invoice found. Check the number or use customer or product search.');

            return;
        }

        ReturnResource::loadInvoice($field->getSetCallback(), (int) $invoice->id);
    }

    public function setReturnQuantities(bool $all): void
    {
        $this->authorizeAccess();

        foreach ($this->data['items'] ?? [] as $key => $item) {
            $this->data['items'][$key]['quantity'] = $all ? (float) ($item['returnable'] ?? 0) : 0;
        }
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label('Process return')
            ->disabled(fn (): bool => blank($this->data['sale_invoice_id'] ?? null)
                || ! collect($this->data['items'] ?? [])->contains(fn (array $item): bool => (float) ($item['quantity'] ?? 0) > 0));
    }

    protected function handleRecordCreation(array $data): ReturnDoc
    {
        try {
            return DB::transaction(function () use ($data): ReturnDoc {
                $invoice = ReturnResource::invoiceQuery()->lockForUpdate()->find($data['sale_invoice_id'] ?? null);

                if (! $invoice) {
                    throw ValidationException::withMessages(['data.sale_invoice_id' => 'Select an invoice first.']);
                }

                ReturnResource::assertBranchAccessible((int) $invoice->branch_id);

                if (($data['return_basis'] ?? null) === ReturnResource::BASIS_CUSTOMER
                    && (int) $invoice->customer_id !== (int) ($data['search_customer_id'] ?? 0)) {
                    throw ValidationException::withMessages(['data.sale_invoice_id' => 'Choose an invoice belonging to the selected customer.']);
                }

                if (($data['return_basis'] ?? null) === ReturnResource::BASIS_PRODUCT
                    && (! $invoice->items()->where('product_id', $data['product_id'] ?? null)->exists()
                        || ! InvoiceSearchRange::contains($invoice->created_at, $data['invoice_from'] ?? null, $data['invoice_until'] ?? null))) {
                    throw ValidationException::withMessages(['data.sale_invoice_id' => 'Choose an invoice matching the product and date range.']);
                }

                $items = collect($data['items'] ?? [])->filter(fn (array $item): bool => (float) ($item['quantity'] ?? 0) > 0);

                if ($items->isEmpty()) {
                    throw ValidationException::withMessages(['data.items' => 'Enter a return quantity for at least one item.']);
                }

                if ($items->pluck('invoice_item_id')->duplicates()->isNotEmpty()) {
                    throw ValidationException::withMessages(['data.items' => 'Each invoice line can appear only once.']);
                }

                $sources = $invoice->items()->get()->keyBy('id');
                $reason = ReturnReason::findOrFail($data['return_reason_id']);
                $lines = $items->map(function (array $item) use ($invoice, $sources, $reason, $data): array {
                    /** @var InvoiceItem|null $source */
                    $source = $sources->get((int) ($item['invoice_item_id'] ?? 0));

                    if (! $source) {
                        throw ValidationException::withMessages(['data.items' => 'Choose items from the selected invoice.']);
                    }

                    return [
                        'invoice_id' => (int) $invoice->id,
                        'invoice_item_id' => (int) $source->id,
                        'product_id' => $source->product_id,
                        'unit_id' => $source->unit_id,
                        'quantity' => (float) $item['quantity'],
                        'unit_price' => (float) $source->unit_price,
                        'discount_type' => Perm::can('isms_returns', 'discount') ? ($item['discount_type'] ?? null) : null,
                        'discount_value' => Perm::can('isms_returns', 'discount') ? (float) ($item['discount_value'] ?? 0) : 0,
                        'return_reason_code' => $reason->code,
                        'is_add_back_to_stock' => (bool) ($data['add_back_to_stock'] ?? true),
                        'is_in_return_box' => ! ($data['add_back_to_stock'] ?? true),
                        'reason_note' => ! ($data['add_back_to_stock'] ?? true) ? trim((string) ($data['stock_reason'] ?? '')) : null,
                    ];
                })->values()->all();

                $customerId = $invoice->customer_id;

                if (! $customerId && ! empty($data['name_customer_id'])) {
                    $customer = Customer::query()->where('is_active', true)->findOrFail($data['name_customer_id']);
                    $customerId = $customer->id;
                    $invoice->update(['customer_id' => $customerId]);
                    AuditLog::record('invoice.customer_named', $invoice, [
                        'reference' => $invoice->invoice_number,
                        'customer' => $customer->business_name,
                    ]);
                }

                if ($refusal = RefundOptions::refusal($data['refund_method'], $customerId !== null)) {
                    throw ValidationException::withMessages(['data.refund_method' => $refusal]);
                }

                return app(ReturnService::class)->create(
                    header: [
                        'request_key' => $data['request_key'] ?? null,
                        'customer_id' => $customerId,
                        'branch_id' => (int) $invoice->branch_id,
                        'refund_method' => $data['refund_method'],
                        'card_machine_id' => $data['card_machine_id'] ?? null,
                        'note' => $data['note'] ?? null,
                    ],
                    lines: $lines,
                );
            });
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['data.items' => $exception->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return ReturnResource::getUrl('index');
    }
}
