<?php

namespace App\Filament\Resources\GrnResource\Pages;

use App\Filament\Resources\Concerns\InteractsWithGrnProducts;
use App\Filament\Resources\GrnResource;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Services\ApprovalPasswords;
use App\Services\GrnDiscountCalculator;
use App\Services\GrnPaymentService;
use App\Services\GrnService;
use App\Services\PosSettings;
use App\Services\SupplierPricing;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditGrn extends EditRecord
{
    use InteractsWithGrnProducts;

    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = Width::Full;

    protected static string $resource = GrnResource::class;

    public bool $hasApprovalPasswordAccess = false;

    public function mount(string|int $record): void
    {
        parent::mount($record);
        $this->hasApprovalPasswordAccess = GrnResource::hasApprovalPasswordAccess();
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->getRecord()->items->map(fn (GrnItem $item): array => [
            'product_id' => $item->product_id,
            'source_item_id' => $item->id,
            ...GrnResource::paidLine($item),
            'discounts' => $item->discounts ?? [],
            'unit_cost' => $item->batch_cost ?? $item->unit_cost,
            'cost_override' => $item->cost_override === null ? null : (float) $item->cost_override,
            'sale_price' => $item->sale_price,
            'discount_limit_price' => $item->discount_limit_price,
            // Only an entered minimum is the operator's to edit; one worked
            // out from the cost is shown beside the field instead.
            'min_sale_price' => $item->min_sale_price_entered ? $item->min_sale_price : null,
            'expiry_date' => $item->expiry_date?->toDateString(),
            'manufacture_date' => $item->manufacture_date?->toDateString(),
            'serial_numbers' => $item->serial_numbers ?? [],
        ])->all();
        $data['free_goods_allocation'] = GrnDiscountCalculator::freeGoodsMethod($data['free_goods_allocation'] ?? null);

        $data['expenses'] = $this->getRecord()->expenses ?? [];
        $data['prn_credit_details'] = $this->getRecord()->prn_credit_details ?? [];
        $data = array_merge($data, app(GrnPaymentService::class)->formState($this->getRecord()->payment_details));

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        GrnResource::assertBranchAccessible((int) $data['branch_id']);

        if (GrnResource::supplierAvailable() && ! array_key_exists('prn_credit_details', $data)) {
            $data['prn_credit_details'] = $this->data['prn_credit_details'] ?? [];
        }

        if (! GrnResource::supplierAvailable()) {
            $data['supplier_id'] = null;
            $data['purchase_order_id'] = null;
            $data['prn_credit_details'] = [];
        }

        $mainCategoryId = isset($data['main_category_id']) ? (int) $data['main_category_id'] : null;
        $departmentId = isset($data['department_id']) ? (int) $data['department_id'] : null;

        GrnResource::assertItemsMatchDepartment($departmentId, $data['items']);
        GrnResource::assertItemsMatchCategory($mainCategoryId, $data['items']);

        $data['items'] = array_map(fn (array $line): array => GrnResource::cleanLine($line), $data['items']);

        // Mark items with cost_override flag if prices were changed from original values
        $this->markPriceOverrides($data, $record);

        GrnResource::assertPricingValid($data);

        try {
            $data['payment_details'] = app(GrnPaymentService::class)->detailsFromForm(
                isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                $data,
            );

            /** @var Grn $record */
            return app(GrnService::class)->updateDraft($record, $data, $data['items'], $data['expenses'] ?? []);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.items' => $e->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return GrnResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /** As on CreateGrn: one save, in a bar that stays on screen, Ctrl+S or F10. */
    public static bool $formActionsAreSticky = true;

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Save GRN')->keyBindings(['mod+s', 'f10']);
    }

    protected function getSavedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('GRN saved as a draft')
            ->body(app(PosSettings::class)->allowNegativeStock()
                ? 'You can sell these goods at the POS now, even with no stock yet. Confirm the GRN to add the stock.'
                : 'Confirm it to add the stock.');
    }

    /**
     * Verify approval password from Alpine component
     */
    public function verifyApprovalPassword(string $code, string $purpose): array
    {
        try {
            $password = app(ApprovalPasswords::class)->approverFor($purpose, $code);

            if ($password === null) {
                return ['success' => false, 'message' => 'Invalid password'];
            }

            // Mark as used
            app(ApprovalPasswords::class)->markUsed($password);

            return ['success' => true];
        } catch (\RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Mark items with cost_override flag when prices are changed from original values
     */
    protected function markPriceOverrides(array $data, Grn $record): void
    {
        foreach ($data['items'] as &$item) {
            $sourceItemId = $item['source_item_id'] ?? null;

            if (! $sourceItemId) {
                // New item - check against supplier prefill
                $prefill = app(SupplierPricing::class)->prefill(
                    [(int) $item['product_id']],
                    $record->supplier_id ?? null,
                    $record->branch_id ?? 0,
                );

                $originalCost = $prefill[$item['product_id']]['unit_cost'] ?? null;
                $originalSalePrice = $prefill[$item['product_id']]['sale_price'] ?? null;
            } else {
                // Existing item - check against original GRN item values
                $originalItem = $record->items->firstWhere('id', $sourceItemId);
                if (! $originalItem) {
                    continue;
                }

                $originalCost = $originalItem->batch_cost ?? $originalItem->unit_cost;
                $originalSalePrice = $originalItem->sale_price;
            }

            $newCost = isset($item['unit_cost']) && $item['unit_cost'] !== '' ? (float) $item['unit_cost'] : null;
            $newSalePrice = isset($item['sale_price']) && $item['sale_price'] !== '' ? (float) $item['sale_price'] : null;

            $itemPriceChanged = false;

            // Check if cost price was changed (both values must be numeric to compare)
            if ($originalCost !== null && $newCost !== null && (float) $originalCost !== (float) $newCost) {
                $itemPriceChanged = true;
            }

            // Check if selling price was changed
            if ($originalSalePrice !== null && $newSalePrice !== null && (float) $originalSalePrice !== (float) $newSalePrice) {
                $itemPriceChanged = true;
            }

            // Set cost_override flag if prices were changed
            if ($itemPriceChanged) {
                $item['cost_override'] = true;
            }
        }
    }
}
