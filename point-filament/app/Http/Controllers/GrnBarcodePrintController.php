<?php

namespace App\Http\Controllers;

use App\Filament\Resources\GrnResource;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Support\ProductPrintLabel;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * Prints barcode labels for GRN items.
 */
class GrnBarcodePrintController extends Controller
{
    public function __invoke(Request $request, mixed $grn): View
    {
        // With path tenancy the route's {workspace} prefix parameter is the
        // FIRST route parameter: the framework's controller dispatcher assigns
        // method arguments positionally, so a typed `Grn $grn` here
        // receives the workspace slug and throws. The model is resolved
        // through the tenant-scoped query instead.
        $grnId = (int) $request->route('grn');

        try {
            $grn = Grn::findOrFail($grnId);
        } catch (ModelNotFoundException $e) {
            abort(404, 'GRN not found.');
        }
        abort_unless(GrnResource::canView($grn), 403, 'Permission denied.');

        ['size' => $size, 'copies' => $copies, 'ids' => $ids] = BarcodeLabelPrintController::parse($request);

        $quantityMode = $request->string('quantity_mode', 'grn')->toString();
        abort_unless(in_array($quantityMode, ['grn', 'one', 'fixed', 'custom']), 404, 'Invalid quantity mode.');

        $counts = null;
        $labelPrices = null;

        // Parse label prices from request
        if ($request->has('label_prices')) {
            $rawLabelPrices = explode(',', $request->string('label_prices')->toString());
            abort_unless(count($rawLabelPrices) === $ids->count(), 404, 'Invalid label prices.');
            $labelPrices = [];
            foreach ($ids->values() as $index => $id) {
                $raw = trim($rawLabelPrices[$index]);
                abort_unless(is_numeric($raw), 404, 'Invalid label prices.');
                $price = (float) $raw;
                abort_unless($price >= 0, 404, 'Invalid label prices.');
                $labelPrices[$id] = $price;
            }
        }

        if ($quantityMode === 'fixed') {
            $counts = [];
            foreach ($ids->values() as $id) {
                $counts[$id] = $copies;
            }
        } elseif ($quantityMode === 'grn') {
            $items = $grn->items()->whereIn('id', $ids)->get();
            $counts = [];
            foreach ($items as $item) {
                $counts[$item->id] = (int) $item->quantity;
            }
        } elseif ($quantityMode === 'custom') {
            $rawCounts = explode(',', $request->string('counts')->toString());
            abort_unless(count($rawCounts) === $ids->count(), 404, 'Invalid label counts.');

            $counts = [];
            foreach ($ids->values() as $index => $id) {
                $raw = trim($rawCounts[$index]);
                abort_unless(ctype_digit($raw), 404, 'Invalid label counts.');
                $count = (int) $raw;
                abort_unless($count >= 0, 404, 'Invalid label counts.');
                $counts[$id] = $count;
            }
        }

        $items = $grn->items()
            ->whereIn('id', $ids)
            ->with('product')
            ->get()
            ->filter(fn (GrnItem $item): bool => $item->product && ProductPrintLabel::isPrintable($item->product));

        abort_if($items->isEmpty(), 404, 'No items to print.');

        $labels = $items
            ->map(fn (GrnItem $item): ProductPrintLabel => new ProductPrintLabel($item->product))
            ->values();

        // Re-key counts by product ID instead of GRN item ID
        $countsByProductId = null;
        if ($counts !== null) {
            $countsByProductId = [];
            foreach ($items as $item) {
                $countsByProductId[$item->product->id] = $counts[$item->id] ?? 0;
            }
        }

        $totalLabels = $countsByProductId === null ? $labels->count() * $copies : array_sum($countsByProductId);
        abort_if($totalLabels > 1000, 404, 'Too many labels.');

        $prices = [];
        $costs = [];
        foreach ($items as $item) {
            $product = $item->product;

            // Selling price for bottom price (all label sizes): ignore label_price, use selling price
            $price = $item->sale_price ?? $product->default_selling_price;
            $prices[$item->product->id] = $price !== null ? (float) $price : null;

            // Cost price for Zebra GT800 inline: use custom label price from modal if provided
            $customLabelPrice = $labelPrices[$item->id] ?? null;
            if ($customLabelPrice !== null && $customLabelPrice > 0) {
                // Save the label price to the product for Zebra inline display
                $product->label_price = $customLabelPrice;
                $product->save();
                $cost = $customLabelPrice;
            } else {
                // Use existing label_price or cost
                $cost = $product->label_price ?? ($item->unit_cost ?? $product->default_supplier_price);
            }
            $costs[$item->product->id] = $cost !== null ? (float) $cost : null;
        }

        return BarcodeLabelPrintController::sheet(
            $labels,
            $size,
            $copies,
            $request->boolean('show_price', true),
            $prices,
            $countsByProductId,
            $costs,
        );
    }
}
