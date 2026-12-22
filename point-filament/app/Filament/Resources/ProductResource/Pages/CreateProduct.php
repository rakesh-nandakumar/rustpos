<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Services\AuditLog;
use App\Services\InHouseBarcodes;
use App\Services\OpeningStockService;
use App\Services\ProductBarcodes;
use App\Services\VatSettings;
use App\Support\ProductAttributeSync;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * @var array<int, array{key?: string, value?: string|null}>
     */
    protected array $pendingAttributes = [];

    protected ?array $pendingOpeningStock = null;

    protected function beforeValidate(): void
    {
        if (! empty($this->data['add_opening_stock'])) {
            abort_unless(ProductResource::canAddOpeningStock(), 403);
        } else {
            // Ignore incomplete or invalid draft stock when the option is off.
            $this->data['opening_stock'] = [];
        }
    }

    /**
     * "Create & create another" keeps what a run of similar products shares -
     * supplier, department, categories, unit, tracking and tax/markup - so it
     * is not picked again for every product. Everything that identifies one
     * product (name, barcode, prices, image, description, attributes, opening
     * stock) starts blank, as on a fresh form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function preserveFormDataWhenCreatingAnother(array $data): array
    {
        return Arr::only($data, [
            'supplier_id',
            'department_id',
            'main_category_id',
            'sub_category_id',
            'base_unit_id',
            'is_active',
            'tracking_profile',
            'is_batch_tracked',
            'is_serial_tracked',
            'is_expiry_tracked',
            'vat_rate',
            'markup_percentage',
        ]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingOpeningStock = ! empty($data['add_opening_stock'])
            ? ($data['opening_stock'] ?? []) : null;
        unset($data['add_opening_stock'], $data['opening_stock']);

        $this->pendingAttributes = array_values($data['attributes'] ?? []);
        unset($data['attributes']);

        // The upload control is not the column — one shared place turns it into
        // an `image_url` path (see ProductResource::applyImageInput()).
        $data = ProductResource::applyImageInput($data);

        // The form field is hidden while VAT is off, but a hidden field can
        // still dehydrate a stale value — force it back to 0 server-side too.
        if (! app(VatSettings::class)->enabled()) {
            $data['vat_rate'] = 0;
        }

        // The "Tracking" choice (offered when only some shapes are allowed)
        // becomes the three tracking columns before the rule below reads them.
        $data = ProductResource::applyTrackingProfile($data);
        $data = ProductResource::applyLockedTracking($data, creating: true);

        // Expiry and serial tracking only apply to batch-tracked products —
        // a serial number is a fact about one item inside a lot, and cannot
        // exist without one.
        if (empty($data['is_batch_tracked'])) {
            $data['is_expiry_tracked'] = false;
            $data['is_serial_tracked'] = false;
        }

        return $data;
    }

    /**
     * Generate the SKU, insert the product and receive any opening stock in
     * one transaction, so a failed receipt leaves neither product nor stock.
     *
     * CategorySkuService locks the selected category while choosing the next
     * number. Keeping the insert in this outer transaction makes that lock
     * live until the new SKU is committed, so two quick submits cannot both
     * choose the same SKU and expose a database exception to the user.
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $main = MainCategory::find($data['main_category_id']);
            $sub = ! empty($data['sub_category_id'])
                ? SubCategory::with('mainCategory')->find($data['sub_category_id'])
                : null;

            $data['sku'] = ProductResource::generateSku($sub, $main);

            // Every product gets a scannable barcode. Blank = the next code in
            // the series its category's products already carry (the form's
            // placeholder), issued under a tenant lock this transaction holds
            // until the product is in. A category with no series yet gets the
            // SKU - unless a live product already carries exactly that code as
            // a custom barcode, in which case this one is found by SKU instead
            // of the insert failing on the unique index.
            $data['barcode'] = ProductBarcodes::normalize($data['barcode'] ?? null)
                ?? app(InHouseBarcodes::class)->issue(
                    $main?->id,
                    $sub?->id,
                    filled($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null,
                )
                ?? app(ProductBarcodes::class)->autoFor($data['sku']);

            /** @var Product $product */
            $product = parent::handleRecordCreation($data);

            if ($this->pendingOpeningStock !== null) {
                // Received from the product's own supplier (Details), if it has one.
                app(OpeningStockService::class)->create($product, [
                    ...$this->pendingOpeningStock,
                    'supplier_id' => $product->supplier_id ? (int) $product->supplier_id : null,
                ], (int) auth()->id());
            }

            return $product;
        });
    }

    protected function afterCreate(): void
    {
        /** @var Product $product */
        $product = $this->record;

        ProductAttributeSync::apply($product, $this->pendingAttributes);

        AuditLog::record('product.created', $product, [
            'name' => $product->name,
            'code' => $product->sku,
        ]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->pendingOpeningStock !== null
            ? 'Product created with opening stock.' : parent::getCreatedNotificationTitle();
    }
}
