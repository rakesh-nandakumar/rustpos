<?php

namespace App\Filament\Resources\Concerns;

use App\Filament\Resources\GrnResource;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\SupplierPricing;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Renderless;

trait InteractsWithGrnProducts
{
    /**
     * Every product a GRN may take, for the editor to search and scan in the
     * browser — the way the POS terminal does (window.VellixCatalog), so a
     * keystroke or a scan never waits on the server. With a supplier, only
     * that supplier's own products; with none, every active product.
     *
     * Compact on purpose: no prices. The product picked is fetched with its
     * prices (grnProductOptions with its id).
     *
     * @return array{ok: bool, products: list<array<string, mixed>>}
     */
    #[Renderless]
    public function grnCatalogue(?int $supplierId = null): array
    {
        abort_unless(GrnResource::canCreate(), 403);

        $units = UnitOfMeasure::query()->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (UnitOfMeasure $unit): array => [$unit->id => ['label' => Quantity::unitLabel($unit), 'name' => $unit->name]]);

        $rows = Product::query()
            ->where('is_active', true)
            ->when($this->grnSupplierProducts($supplierId), fn ($q, $handled) => $q->whereIn('products.id', $handled))
            ->orderBy('name')
            ->toBase()
            ->get(['id', 'name', 'sku', 'barcode', 'base_unit_id', 'supplier_id', 'department_id', 'main_category_id', 'sub_category_id']);

        // A carton's own barcode receives the carton's size in base units.
        $codes = [];
        foreach (array_chunk($rows->pluck('id')->all(), 1000) as $chunk) {
            ProductUnit::query()->whereIn('product_id', $chunk)->whereNotNull('barcode')->where('conversion_factor', '>', 0)
                ->toBase()->get(['product_id', 'barcode', 'conversion_factor', 'unit_id'])
                ->each(function (object $unit) use (&$codes, $units): void {
                    $codes[(int) $unit->product_id][] = [
                        'code' => (string) $unit->barcode,
                        'factor' => (float) $unit->conversion_factor,
                        'unit' => $units[$unit->unit_id]['name'] ?? null,
                    ];
                });
        }

        return [
            'ok' => true,
            'products' => $rows->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'sku' => $row->sku,
                'barcode' => $row->barcode,
                'unit_label' => $units[$row->base_unit_id]['label'] ?? null,
                'codes' => $codes[(int) $row->id] ?? [],
                // For the supplier and category filters above the grid.
                'supplier_id' => $row->supplier_id !== null ? (int) $row->supplier_id : null,
                'department_id' => $row->department_id !== null ? (int) $row->department_id : null,
                'main_category_id' => $row->main_category_id !== null ? (int) $row->main_category_id : null,
                'sub_category_id' => $row->sub_category_id !== null ? (int) $row->sub_category_id : null,
            ])->values()->all(),
        ];
    }

    /**
     * Products with the prices they start from on this GRN: those with the
     * given ids (the one just picked, or the lines already on it), or a
     * search narrowed to the supplier's products.
     */
    #[Renderless]
    public function grnProductOptions(string $search = '', array $ids = [], ?int $branchId = null, ?int $supplierId = null): array
    {
        abort_unless(GrnResource::canCreate(), 403);
        $branchId ??= app(CurrentContext::class)->branchId();
        if ($branchId !== null) {
            GrnResource::assertBranchAccessible($branchId);
        }
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 500);
        $products = Product::query()->with('baseUnit');
        if ($ids !== []) {
            $products->withTrashed()->whereIn('id', $ids);
        } else {
            $products->where('is_active', true)
                ->whereNull('deleted_at')
                ->when($this->grnSupplierProducts($supplierId), fn ($q, $handled) => $q->whereIn('products.id', $handled));
            $search = mb_substr(trim($search), 0, 100);
            if ($search !== '') {
                $products->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', 'like', "%{$search}%"));
            }
        }
        $found = $products->orderBy('name')->limit($ids !== [] ? 500 : 30)->get();

        return $this->grnProductPayload($found, $supplierId, $branchId);
    }

    /**
     * One scanned code, matched exactly: the product's barcode, then its SKU,
     * then the barcode of one of its other units (a carton), which receives
     * that unit's size in base units per scan, then a label the shop printed,
     * then the one product a near code points to (grnNearCode()). The editor
     * matches exact codes in the browser first (grnCatalogue()); this answers
     * the ones it cannot, and says why a product is refused.
     *
     * $filterSupplierId is the filter-only supplier of an account without
     * supplier access: it narrows like a supplier, but prices nothing.
     *
     * @return array{ok: bool, reason?: string, message?: string, product?: array<string, mixed>, quantity?: float, unit?: string|null}
     */
    #[Renderless]
    public function grnScanProduct(string $code, ?int $branchId = null, ?int $supplierId = null, ?int $filterSupplierId = null): array
    {
        abort_unless(GrnResource::canCreate(), 403);
        $branchId ??= app(CurrentContext::class)->branchId();
        if ($branchId !== null) {
            GrnResource::assertBranchAccessible($branchId);
        }

        $code = mb_substr(trim($code), 0, 100);
        $quantity = 1.0;
        $unit = null;
        $product = $code === '' ? null
            : (Product::query()->where('barcode', $code)->first() ?? Product::query()->where('sku', $code)->first());

        if ($product === null && $code !== '') {
            $packed = ProductUnit::query()->with('unit')->where('barcode', $code)->whereHas('product')->first();
            if ($packed !== null && (float) $packed->conversion_factor > 0) {
                $product = $packed->product;
                $quantity = (float) $packed->conversion_factor;
                $unit = $packed->unit?->name;
            }
        }

        // A label the shop printed itself (BarcodeLabel::CODE_PREFIX) names its product.
        if ($product === null && $code !== '') {
            $product = BarcodeLabel::query()->withoutGlobalScope(BranchScope::class)
                ->where('code', $code)->where('is_active', true)->first()?->product;
        }

        $narrowTo = $supplierId ?: $filterSupplierId;
        $handled = $this->grnSupplierProducts($narrowTo);

        if ($product === null && $code !== '') {
            [$product, $several] = $this->grnNearCode($code, $handled);
            if ($product === null && $several) {
                return ['ok' => false, 'message' => "\"{$code}\" is part of the code of more than one product. Type it into the product search and pick the right one."];
            }
        }

        if ($product === null) {
            return ['ok' => false, 'message' => "No product has the barcode or code \"{$code}\"."];
        }
        if (! $product->is_active) {
            return ['ok' => false, 'message' => "\"{$product->name}\" is switched off. Turn it on under Products to receive it."];
        }

        if ($handled !== null && ! $handled->whereKey($product->id)->exists()) {
            $supplier = (string) Supplier::query()->whereKey($narrowTo)->value('name');
            $owner = $product->supplier_id
                ? Supplier::withTrashed()->whereKey($product->supplier_id)->value('name') ?? 'another supplier'
                : null;

            return ['ok' => false, 'reason' => 'supplier', 'message' => GrnService::wrongSupplierMessage($product->name, $owner, $supplier)];
        }

        return [
            'ok' => true,
            'product' => $this->grnProductPayload(new Collection([$product->load('baseUnit')]), $supplierId, $branchId)[0],
            'quantity' => $quantity,
            'unit' => $unit,
        ];
    }

    /**
     * A scanned code that is no product's code exactly, matched the way the
     * till does (VellixCatalog: a scan lands when it narrows the list to one
     * product): the one product whose barcode or SKU, spaces aside, contains
     * it, or whose code is the scan less one or two characters at either end.
     * The legacy item codes carry both: codes with extra digits after the
     * printed barcode (479600045283847 for 4796000452838) and codes cut short
     * (692800183882), and a 12-digit UPC scans with a leading 0.
     *
     * The supplier's products first; then every product, so a product of
     * another supplier is refused by name rather than "not found". Never a
     * guess: two or more candidates is no match.
     *
     * @return array{0: Product|null, 1: bool} the product, and whether several matched
     */
    private function grnNearCode(string $code, ?Builder $handled): array
    {
        $compact = preg_replace('/\s+/u', '', $code) ?? $code;
        if (mb_strlen($compact) < 3) {
            return [null, false];
        }

        $like = '%'.addcslashes($compact, '!%_').'%';
        $trimmed = [];
        for ($cut = 1; $cut <= 2 && mb_strlen($compact) - $cut >= 8; $cut++) {
            $trimmed[] = mb_substr($compact, 0, -$cut);
            $trimmed[] = mb_substr($compact, $cut);
        }

        $find = fn (?Builder $scope) => Product::query()
            ->where('is_active', true)
            ->when($scope, fn ($q, $s) => $q->whereIn('products.id', $s))
            ->where(fn ($q) => $q
                ->whereRaw("REPLACE(COALESCE(barcode, ''), ' ', '') LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("REPLACE(COALESCE(sku, ''), ' ', '') LIKE ? ESCAPE '!'", [$like])
                ->when($trimmed !== [], fn ($q) => $q->orWhereIn('barcode', $trimmed)->orWhereIn('sku', $trimmed)))
            ->limit(2)
            ->get();

        $found = $find($handled);
        if ($found->isEmpty() && $handled !== null) {
            $found = $find(null);
        }

        return $found->count() === 1 ? [$found->first(), false] : [null, $found->count() > 1];
    }

    /**
     * The products a GRN from this supplier may take, as a query: the
     * supplier's own, nothing else — not another supplier's, nor one with no
     * supplier set. Null when the GRN has no supplier: every product.
     */
    private function grnSupplierProducts(?int $supplierId): ?Builder
    {
        if (! $supplierId || ! Supplier::query()->whereKey($supplierId)->exists()) {
            return null;
        }

        return Product::query()->where('supplier_id', $supplierId)->select('products.id');
    }

    /**
     * What the GRN editor knows of a product: its units, tracking and the
     * prices it starts from with the chosen supplier.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array<string, mixed>>
     */
    private function grnProductPayload(Collection $products, ?int $supplierId, ?int $branchId): array
    {
        // No branch chosen yet: no branch's prices, not just any branch's.
        $prefill = app(SupplierPricing::class)->prefill($products->modelKeys(), $supplierId, $branchId ?? 0);

        return $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            // Whose it is: a line of another supplier's is marked on the grid.
            'supplier_id' => $product->supplier_id !== null ? (int) $product->supplier_id : null,
            'base_unit_id' => $product->base_unit_id,
            'unit_label' => Quantity::unitLabel($product->baseUnit),
            'is_batch_tracked' => (bool) $product->is_batch_tracked,
            'is_serial_tracked' => (bool) $product->is_serial_tracked,
            'is_expiry_tracked' => (bool) $product->is_expiry_tracked,
            'markup_percentage' => $product->markup_percentage !== null ? (float) $product->markup_percentage : null,
            ...$prefill[$product->id],
        ])->values()->all();
    }

    /** Handle barcode printing from GRN items. */
    #[Renderless]
    public function printGrnBarcodes(array $productData, string $quantityMode, int $fixedCopies = 1, string $size = '38x25', bool $showPrice = true): void
    {
        abort_unless(GrnResource::canCreate(), 403);

        // Extract product IDs and counts from the passed data
        $productIds = [];
        $counts = [];

        foreach ($productData as $data) {
            $productId = $data['product_id'] ?? null;
            if (!$productId) {
                continue;
            }

            $productIds[] = $productId;

            // Calculate copies based on mode
            $copies = match ($quantityMode) {
                'grn' => (int) ($data['quantity'] ?? 1),
                'one' => 1,
                'fixed' => $fixedCopies,
                default => 1,
            };

            $counts[] = $copies;
        }

        if (empty($productIds)) {
            return;
        }

        // Get products for validation
        $products = Product::query()
            ->whereKey($productIds)
            ->get();

        // Check if products are printable and build printable list
        $printableIds = [];
        $printableCounts = [];

        foreach ($products as $product) {
            if (!\App\Support\ProductPrintLabel::isPrintable($product)) {
                continue;
            }
            $printableIds[] = $product->id;
        }

        if (empty($printableIds)) {
            return;
        }

        // Build URL for print controller with calculated counts
        $url = route('products.barcodes.print', [
            'ids' => implode(',', $printableIds),
            'size' => $size,
            'copies' => 1,
            'show_price' => $showPrice ? 1 : 0,
            'counts' => implode(',', $counts),
        ]);

        $this->js('window.open('.\Illuminate\Support\Js::from($url).", '_blank')");
    }
}
