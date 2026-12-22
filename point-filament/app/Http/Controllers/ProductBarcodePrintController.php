<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ProductResource;
use App\Models\Catalog\Product;
use App\Support\BulkProductBarcodePrint;
use App\Support\ProductPrintLabel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Prints products' own barcodes on the label sheet.
 *
 * This is the Products list's "Print", and it is the Barcode Labels "Print"
 * (Inventory) pointed at products: the same dialog asks the same three
 * questions (label size, copies of each, show the price), and the answers go to
 * the very same code - BarcodeLabelPrintController parses the request and
 * assembles the sheet, the same Blade view draws it. The only thing this class
 * decides is which labels there are: one per product, carrying the product's
 * barcode (or its SKU) and its name.
 *
 * A plain controller rather than a Filament page for the reason the label print
 * is one: the sheet needs its own `@page` size and nothing else on it.
 */
class ProductBarcodePrintController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless(ProductResource::canViewAny(), 403);

        ['size' => $size, 'copies' => $copies, 'ids' => $ids] = BarcodeLabelPrintController::parse($request);

        $counts = null;

        if ($request->has('counts')) {
            $rawCounts = explode(',', $request->string('counts')->toString());
            abort_unless(count($rawCounts) === $ids->count(), 404, 'Invalid label counts.');

            $counts = [];
            foreach ($ids->values() as $index => $id) {
                $raw = trim($rawCounts[$index]);
                abort_unless(ctype_digit($raw), 404, 'Invalid label counts.');
                $count = (int) $raw;
                abort_unless($count >= 1 && $count <= BarcodeLabelPrintController::MAX_COPIES, 404, 'Invalid label counts.');
                $counts[$id] = $count;
            }

            abort_if(array_sum($counts) > BulkProductBarcodePrint::MAX_TOTAL_LABELS, 404, 'Too many labels.');
        }

        // The Products list's own query: tenant-scoped, Packaging & Add-ons
        // left out, deleted products not found - so an id the list would never
        // show cannot be printed by guessing it. Load the newest available
        // lot with a cost, independently of whether it has a selling price.
        $products = ProductResource::getEloquentQuery()
            ->whereIn('id', $ids)
            ->with(['supplierPrice', 'lots' => fn ($query) => $query
                ->active()
                ->where('available_quantity', '>', 0)
                ->where(fn ($q) => $q->whereNotNull('batch_cost')->orWhereNotNull('sale_price'))
                ->orderByDesc('created_at')])
            ->orderBy('name')
            ->get()
            ->filter(fn (Product $product): bool => ProductPrintLabel::isPrintable($product));

        abort_if($products->isEmpty(), 404, 'No products to print.');
        abort_if(($counts === null ? $products->count() * $copies : array_sum($counts)) > BulkProductBarcodePrint::MAX_TOTAL_LABELS, 404, 'Too many labels.');

        // A bulk preview must be exactly the confirmed run. Never silently
        // drop a product that became unavailable after the modal was submitted.
        abort_if($counts !== null && $products->count() !== $ids->count(), 404, 'The product selection changed. Review the filtered list and try again.');

        $labels = $products
            ->map(fn (Product $product): ProductPrintLabel => new ProductPrintLabel($product))
            ->values();

        // An explicit product label price wins on every size. Below it
        // all sizes use the selling price (newest lot's sale_price, then the
        // supplier price row's sale_price, then the product's default
        // selling price). No price means there is no price to print.
        $priceByLabelId = $labels->mapWithKeys(function (ProductPrintLabel $label): array {
            $product = $label->product;

            $price = $product->label_price
                ?? $product->lots->first()?->sale_price
                ?? $product->supplierPrice?->sale_price
                ?? $product->default_selling_price;

            return [
                $label->id => $price !== null ? (float) $price : null,
            ];
        })->all();

        // Cost price for Zebra GT800: label_price first, then cost
        $costByLabelId = $labels->mapWithKeys(function (ProductPrintLabel $label): array {
            $product = $label->product;

            // Priority: label_price (product override)
            if ($product->label_price !== null) {
                return [
                    $label->id => (float) $product->label_price,
                ];
            }

            // Fallback: cost from batch or default_supplier_price
            $cost = $product->lots->first()?->batch_cost ?? $product->default_supplier_price;

            return [
                $label->id => $cost !== null ? (float) $cost : null,
            ];
        })->all();

        return BarcodeLabelPrintController::sheet(
            $labels,
            $size,
            $copies,
            $request->boolean('show_price', true),
            $priceByLabelId,
            $counts,
            $costByLabelId,
        );
    }
}
