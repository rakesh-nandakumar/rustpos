<?php

namespace App\Filament\Resources\GrnResource\Pages;

use App\Filament\Resources\Concerns\InteractsWithGrnProducts;
use App\Filament\Resources\Concerns\PrefillsSupplier;
use App\Filament\Resources\GrnResource;
use App\Models\Inventory\Grn;
use App\Services\ApprovalPasswords;
use App\Services\GrnPaymentService;
use App\Services\GrnService;
use App\Services\PosSettings;
use App\Services\SupplierPricing;
use App\Support\DraftKey;
use App\Support\SerialInput;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;

class CreateGrn extends CreateRecord
{
    use InteractsWithGrnProducts;
    use PrefillsSupplier;

    protected function canPrefillSupplier(): bool
    {
        return GrnResource::supplierAvailable();
    }

    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = Width::Full;

    protected static string $resource = GrnResource::class;

    public bool $hasApprovalPasswordAccess = false;

    public function mount(): void
    {
        parent::mount();
        $this->hasApprovalPasswordAccess = GrnResource::hasApprovalPasswordAccess();
    }

    /**
     * The form keeps a draft in the browser while it is being filled (see
     * items-draft.blade.php). It has served its purpose the moment the GRN is
     * saved, and only the next page can delete it — this one is about to be
     * redirected away from, and a clear issued from here could lose the race
     * with the form's own last debounced save.
     */
    protected function afterCreate(): void
    {
        DraftKey::clearOnNextPage(DraftKey::for('grn.create'));
    }

    /**
     * One way to save, always in reach: the bar sticks to the foot of the
     * screen however long the receipt runs, and Ctrl+S or F10 saves from
     * anywhere on it. A GRN is only ever saved as a draft, so there is no
     * separate "Save Draft" — what it used to say comes with the save.
     */
    public static bool $formActionsAreSticky = true;

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Save GRN')->keyBindings(['mod+s', 'f10']);
    }

    protected function getCreatedNotification(): ?Notification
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
     * Mark items with cost_override flag when prices are changed from supplier prefill
     */
    protected function markPriceOverrides(array $data, ?int $supplierId, ?int $branchId): void
    {
        // Get supplier prefill to compare against
        $prefill = app(SupplierPricing::class)->prefill(
            array_column($data['items'], 'product_id'),
            $supplierId,
            $branchId ?? 0,
        );

        foreach ($data['items'] as &$item) {
            $productId = (int) $item['product_id'];
            $originalCost = $prefill[$productId]['unit_cost'] ?? null;
            $originalSalePrice = $prefill[$productId]['sale_price'] ?? null;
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

    /**
     * Routed entirely through GrnService::create() — matches the source
     * controller's store(), which never calls Grn::create() directly.
     */
    protected function handleRecordCreation(array $data): Grn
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

        // Mark items with cost_override flag if prices were changed from supplier prefill
        $this->markPriceOverrides($data, $data['supplier_id'] ?? null, $data['branch_id'] ?? null);

        GrnResource::assertPricingValid($data);

        return app(GrnService::class)->create(
            header: [
                'branch_id' => (int) $data['branch_id'],
                'supplier_id' => isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'purchase_order_id' => isset($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null,
                'reference' => $data['reference'] ?? null,
                'grn_date' => $data['grn_date'] ?? null,
                'note' => $data['note'] ?? null,
                'discounts' => $data['discounts'] ?? [],
                'free_goods_allocation' => $data['free_goods_allocation'] ?? null,
                'expenses' => $data['expenses'] ?? [],
                'payment_details' => app(GrnPaymentService::class)->detailsFromForm(
                    isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                    $data,
                ),
                'prn_credit_details' => array_values($data['prn_credit_details'] ?? []),
            ],
            lines: array_map(fn (array $item): array => [
                'product_id' => (int) $item['product_id'],
                'unit_id' => isset($item['unit_id']) ? (int) $item['unit_id'] : null,
                'quantity' => (float) $item['quantity'],
                'free_quantity' => $item['free_quantity'] ?? 0,
                'discounts' => $item['discounts'] ?? [],
                'unit_cost' => isset($item['unit_cost']) && $item['unit_cost'] !== null ? (float) $item['unit_cost'] : null,
                'cost_override' => $item['cost_override'],
                'sale_price' => isset($item['sale_price']) && $item['sale_price'] !== null ? (float) $item['sale_price'] : null,
                'discount_limit_price' => $item['discount_limit_price'],
                'min_sale_price' => $item['min_sale_price'],
                'expiry_date' => $item['expiry_date'] ?? null,
                'manufacture_date' => $item['manufacture_date'] ?? null,
                'batch_cost' => null,
                'serial_numbers' => ! empty($item['serial_numbers'])
                    ? SerialInput::numbers($item['serial_numbers'])
                    : null,
            ], $data['items']),
        );
    }
}
