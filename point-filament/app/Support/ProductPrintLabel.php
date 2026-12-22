<?php

namespace App\Support;

use App\Models\Catalog\Product;

/**
 * A product, shaped as the label print sheet expects its labels.
 *
 * The sheet (resources/views/barcode-labels/print.blade.php) was written for
 * BarcodeLabel records and reads exactly five things off each one: an `id` to
 * look its price up by, the `code` it draws as a barcode, the name to print
 * above it, and a `serial` and `batch` for the small line under the name.
 * Printing a product's own barcode needs the same sheet, drawn the same way,
 * and none of that line - so a product answers those five and the sheet cannot
 * tell the difference. Nothing is saved: this is a view of a product for the
 * length of one print, not a label record.
 *
 * The code is the product's barcode, or its SKU when it was never given one:
 * the value the till matches a scan against, and the one the barcode images in
 * the Products list already draw (see BarcodeController::show()).
 */
final class ProductPrintLabel
{
    public readonly int $id;

    public readonly string $code;

    /** A product has no serial of its own: that is a property of one physical item. */
    public readonly null $serial;

    /** ... nor a lot: which lot a unit came from is not part of the product's barcode. */
    public readonly null $batch;

    public function __construct(public readonly Product $product)
    {
        $this->id = (int) $product->getKey();
        $this->code = (string) ($product->barcode ?: $product->sku);
        $this->serial = null;
        $this->batch = null;
    }

    /** The caption printed above the barcode. */
    public function displayName(): string
    {
        return (string) $this->product->name;
    }

    /** Whether there is anything to draw, including the SKU fallback. */
    public static function isPrintable(Product $product): bool
    {
        return filled($product->barcode ?: $product->sku);
    }
}
