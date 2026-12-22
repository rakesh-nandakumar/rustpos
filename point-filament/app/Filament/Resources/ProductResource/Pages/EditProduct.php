<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Filament\Support\Perm;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Services\AuditLog;
use App\Services\BatchService;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\LotPricingService;
use App\Services\NewLotAdjustment;
use App\Services\PriceSettings;
use App\Services\VatSettings;
use App\Support\ProductAttributeSync;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * What the lot table held when the form was saved (see ProductResource::lotRows()),
     * and the new lots added under it. Applied together with the product, in
     * handleRecordUpdate(), so one Save does everything on this page.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $pendingLotRows = [];

    /** @var array<int, array<string, mixed>> */
    protected array $pendingNewLots = [];

    /**
     * @var array<string, mixed>
     */
    protected array $originalValues = [];

    /**
     * @var array<int, array{key?: string, value?: string|null}>
     */
    protected array $pendingAttributes = [];

    /** The image this save orphaned, deleted only once the save has committed. */
    protected ?string $replacedImagePath = null;

    /**
     * The selling price this save should push onto the product's unified
     * lot(s), or null when the form did not offer the field (batch-tracked
     * product, no lot yet) or the operator left it blank.
     */
    protected ?float $pendingUnifiedPrice = null;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['attributes'] = $this->record->attributes()
            ->orderBy('sort_order')
            ->get(['key', 'value'])
            ->map(fn ($a) => ['key' => $a->key, 'value' => $a->value])
            ->all();

        // Not a products column — a non-batch product's price lives on the
        // unified lot the last GRN wrote to. Shown here so the operator edits
        // the number they actually see at the POS.
        $data['unified_sale_price'] = ProductResource::unifiedLots($this->record)->first()?->sale_price;

        $data['lot_rows'] = ProductResource::lotRows($this->record);
        $data['new_lots'] = [];

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->originalValues = $this->record->only([
            'name', 'sku', 'department_id', 'main_category_id', 'sub_category_id', 'supplier_id', 'base_unit_id', 'is_active',
        ]);

        $this->pendingAttributes = array_values($data['attributes'] ?? []);
        unset($data['attributes']);

        // Not columns either: the lot table's boxes and the lots added under it.
        $this->pendingLotRows = is_array($data['lot_rows'] ?? null) ? $data['lot_rows'] : [];
        $this->pendingNewLots = collect(is_array($data['new_lots'] ?? null) ? $data['new_lots'] : [])
            ->filter(fn (mixed $lot): bool => is_array($lot))
            ->values()
            ->all();
        unset($data['lot_rows'], $data['new_lots']);

        // Same reason as attributes: not a column on this model. Held back
        // until afterSave(), where the product's own is_batch_tracked value
        // has been persisted and can decide whether the write is legal at all.
        $price = $data['unified_sale_price'] ?? null;
        unset($data['unified_sale_price']);
        $this->pendingUnifiedPrice = is_numeric($price) ? (float) $price : null;

        /** @var Product $product */
        $product = $this->record;
        $previousImage = $product->image_url;

        $data = ProductResource::applyImageInput($data, $product);

        // Only once the save has actually committed does the old file become
        // unreferenced — deleting it here would lose the image on a save that
        // then fails validation downstream. Stashed for afterSave().
        $this->replacedImagePath = array_key_exists('image_url', $data) && $data['image_url'] !== $previousImage
            ? $previousImage
            : null;

        // The form field is hidden while VAT is off, but a hidden field can
        // still dehydrate a stale value — force it back to 0 server-side too.
        if (! app(VatSettings::class)->enabled()) {
            $data['vat_rate'] = 0;
        }

        // The "Tracking" choice (offered when only some shapes are allowed)
        // becomes the three tracking columns before the rule below reads them.
        $data = ProductResource::applyTrackingProfile($data);
        $data = ProductResource::applyLockedTracking($data, creating: false);

        // Expiry and serial tracking only apply to batch-tracked products —
        // a serial number is a fact about one item inside a lot, and cannot
        // exist without one. Only when the form carried the tracking at all: it
        // does not while Master Control locks the shape, and then the product's
        // own values are left as they are.
        if (array_key_exists('is_batch_tracked', $data) && empty($data['is_batch_tracked'])) {
            $data['is_expiry_tracked'] = false;
            $data['is_serial_tracked'] = false;
        }

        return $data;
    }

    /**
     * The product, its lots' prices and any new lot, in one transaction: a lot that
     * is refused (a price above another, a missing expiry date) leaves the product
     * as it was, instead of half of the page saved.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $updated = parent::handleRecordUpdate($record, $data);

            $this->applyLotRows($updated);
            $this->applyNewLots($updated);

            return $updated;
        });
    }

    /**
     * Writes the lot table's boxes onto the lots that actually changed - the same
     * rules and the same audit entry as the lot pricing the table used to save row
     * by row (LotPricingService).
     */
    private function applyLotRows(Product $product): void
    {
        $rows = $this->pendingLotRows;
        $this->pendingLotRows = [];

        if ($rows === []) {
            return;
        }

        abort_unless(ProductResource::canEdit($product), 403);

        $costs = app(CostTracking::class)->enabled();
        $levels = ProductResource::costCalculated();
        $lastPrices = app(PriceSettings::class)->lastPrices();
        $number = static fn (mixed $value): ?float => is_numeric($value) ? round((float) $value, 6) : null;
        $blank = static fn (mixed $value): mixed => ($value === null || $value === '') ? '' : $value;
        $changed = 0;

        foreach ($product->lots()->whereKey(collect(array_keys($rows))->map(fn (string $key): int => (int) substr($key, 1))->all())->get() as $lot) {
            $row = $rows['l'.$lot->id] ?? null;

            if (! is_array($row)) {
                continue;
            }

            $same = $number($row['price'] ?? null) === $number($lot->sale_price)
                && (! $costs || $number($row['cost'] ?? null) === $number($lot->batch_cost))
                && (! ($levels || $lastPrices) || $number($row['limit'] ?? null) === $number($lot->discount_limit_price))
                && (! $levels || $number($row['minimum'] ?? null) === $number($lot->min_sale_price));

            if ($same) {
                continue;
            }

            try {
                app(LotPricingService::class)->update(
                    $lot,
                    $blank($row['cost'] ?? null),
                    $row['price'] ?? null,
                    fromProduct: true,
                    discountLimit: $levels || $lastPrices ? $blank($row['limit'] ?? null) : false,
                    minimum: $levels ? $blank($row['minimum'] ?? null) : false,
                );
            } catch (ValidationException $error) {
                throw ValidationException::withMessages([
                    'data.lot_rows' => 'Lot '.$lot->internal_batch_number.': '.collect($error->errors())->flatten()->implode(' '),
                ]);
            }

            $changed++;
        }

        if ($changed > 0) {
            Notification::make()->title($changed === 1 ? 'Lot pricing updated' : $changed.' lots repriced')->success()->send();
        }
    }

    /**
     * Each new lot added under the table becomes a stock adjustment that creates
     * the lot and puts its stock in (NewLotAdjustment).
     */
    private function applyNewLots(Product $product): void
    {
        $lots = $this->pendingNewLots;
        $this->pendingNewLots = [];

        if ($lots === []) {
            return;
        }

        abort_unless(ProductResource::canEdit($product) && Perm::can('isms_stock_adjustment', 'create'), 403);

        $branches = app(CurrentContext::class);

        foreach (array_values($lots) as $index => $lot) {
            // A row left empty is not a lot: nothing to add.
            if (blank($lot['quantity'] ?? null) && blank($lot['sale_price'] ?? null)) {
                continue;
            }

            $branchId = (int) ($lot['branch_id'] ?? 0) ?: (int) ($branches->soleBranchId() ?? $branches->branchId());

            try {
                app(NewLotAdjustment::class)->add($product, $branchId, [
                    'quantity' => $lot['quantity'] ?? null,
                    'sale_price' => $lot['sale_price'] ?? null,
                    'batch_cost' => $lot['batch_cost'] ?? null,
                    'expiry_date' => $lot['expiry_date'] ?? null,
                    'manufacture_date' => $lot['manufacture_date'] ?? null,
                    'note' => $lot['note'] ?? null,
                ]);
            } catch (ValidationException $error) {
                throw ValidationException::withMessages([
                    'data.new_lots' => 'New lot '.($index + 1).': '.collect($error->errors())->flatten()->implode(' '),
                ]);
            }

            Notification::make()->title('New lot added')->body('Recorded as a stock adjustment.')->success()->send();
        }
    }

    protected function afterSave(): void
    {
        /** @var Product $product */
        $product = $this->record;

        ProductAttributeSync::apply($product, $this->pendingAttributes);

        ProductResource::deleteStoredImage($this->replacedImagePath);
        $this->replacedImagePath = null;

        $this->applyUnifiedPrice();

        // The table shows what is stored now, and the lots just added are lots.
        $this->data['lot_rows'] = ProductResource::lotRows($product);
        $this->data['new_lots'] = [];

        $changes = [];
        foreach ($this->originalValues as $field => $old) {
            if ($old !== $product->{$field}) {
                $changes[$field] = ['from' => $old, 'to' => $product->{$field}];
            }
        }

        AuditLog::record('product.updated', $product, [
            'name' => $product->name,
            'code' => $product->sku,
            'changed' => array_keys($changes),
            'changes' => $changes,
        ]);
    }

    /**
     * Push the "Selling price" field onto the product's unified lot(s).
     *
     * A non-batch product has no price of its own to save: the number the POS
     * reads is stock_batches.sale_price on the unified pool, which every GRN
     * overwrites with that receipt's price. Editing it here is the manual
     * version of the same overwrite and carries no more weight than a receipt
     * does — the next GRN wins again, by design. Nothing is stamped as
     * "manually priced", precisely so no later receipt has to decide whether
     * to respect it.
     */
    private function applyUnifiedPrice(): void
    {
        $price = $this->pendingUnifiedPrice;
        $this->pendingUnifiedPrice = null;

        /** @var Product $product */
        $product = $this->record;

        // Re-read from the record the save just wrote, never from the form: a
        // save that switched batch tracking ON must not flatten the
        // per-consignment prices the product now keeps, whatever value the
        // (by then stale) field submitted alongside the toggle.
        if ($price === null || $product->is_batch_tracked) {
            return;
        }

        $lots = ProductResource::unifiedLots($product);

        if ($lots->isEmpty()) {
            return;
        }

        $previous = $lots->first()->sale_price;
        $previous = $previous === null ? null : (float) $previous;

        // A price the lots already carry is not an edit. Checked across every
        // lot, not just the newest: with two branches at different prices this
        // form is how they get squared up, and matching one of them must not
        // read as "nothing to do".
        $alreadyPriced = $lots->every(
            fn (StockBatch $lot): bool => $lot->sale_price !== null && abs((float) $lot->sale_price - $price) < 0.005,
        );

        if ($alreadyPriced) {
            return;
        }

        $repriced = app(BatchService::class)->setUnifiedSalePrice($product, $price);

        AuditLog::record('product.price_updated', $product, [
            'name' => $product->name,
            'code' => $product->sku,
            'from' => $previous,
            'to' => $price,
            'lots_repriced' => $repriced,
        ]);

        Notification::make()
            ->title('Selling price updated')
            ->body('The next GRN received for this product will overwrite it with the price on that receipt.')
            ->success()
            ->send();
    }

    /**
     * Deactivate or reactivate a lot from the "Pricing & lots" table on this
     * page — the same transition StockBatchResource's row actions perform,
     * just reached from the product it belongs to. Only a lot that still has
     * available_quantity to sell gets the button in the view, but the check
     * is repeated here since the button's wire:click reaches this method
     * directly, not through a Filament action's own ->visible() gate.
     */
    public function toggleLotStatus(int $lotId): void
    {
        abort_unless(Perm::can('inventory_batches', 'deactivate'), 403);

        /** @var Product $product */
        $product = $this->record;

        /** @var StockBatch|null $lot */
        $lot = $product->lots()->whereKey($lotId)->first();

        abort_unless($lot, 404);

        if (! $lot->hasAvailableStock()) {
            Notification::make()
                ->title('This batch has no available stock to sell')
                ->warning()
                ->send();

            return;
        }

        $service = app(BatchService::class);

        if ($lot->isActive()) {
            $service->deactivate($lot);
            AuditLog::record('batch.deactivated', $lot, [
                'internal_batch_number' => $lot->internal_batch_number,
            ]);
            Notification::make()->title('Batch deactivated.')->success()->send();

            return;
        }

        if ($lot->isInactive()) {
            $service->reactivate($lot);
            AuditLog::record('batch.reactivated', $lot->refresh(), [
                'internal_batch_number' => $lot->internal_batch_number,
                'status' => $lot->status?->name,
            ]);
            Notification::make()->title('Batch reactivated.')->success()->send();
        }
    }
}
