<?php

namespace App\Http\Controllers;

use App\Models\Catalog\Product;
use App\Models\Inventory\BarcodeLabel;
use App\Support\BarcodeGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Renders a product's barcode as an image.
 *
 * A bare controller rather than a Filament page/action because the barcode
 * grid thumbnails in the Products table and the "View Barcode" modal both hot-
 * link images off this endpoint, and an authenticated Filament request is not
 * the right shape for an <img src>. The route is auth-guarded (see web.php),
 * so the same cookies the panel uses keep it private.
 *
 * The value rendered is the product's barcode when set, falling back to its
 * SKU (every product is auto-assigned a SKU at creation, so every row can show
 * a scannable code). ?download=1 returns Content-Disposition: attachment for
 * the "Download barcode" action.
 */
class BarcodeController extends Controller
{
    public const FORMATS = ['png', 'svg'];

    public function show(mixed $product, mixed $format, Request $request): Response
    {
        // With path tenancy the {workspace} prefix parameter is the first
        // route parameter and the dispatcher assigns method arguments
        // positionally, so typed model parameters receive the workspace slug.
        // Untyped on purpose; resolved through the tenant-scoped query below
        // (docs/path-based-tenancy-plan.md Phase 4).
        $product = Product::query()->findOrFail((int) $request->route('product'));
        $format = (string) ($request->route('format') ?? 'svg');

        $value = $product->barcode ?: $product->sku;

        if (blank($value)) {
            abort(SymfonyResponse::HTTP_NOT_FOUND, 'This product has no barcode value to render.');
        }

        // If downloading with text labels, create composite image
        if ($request->query->has('download') && $format === 'png') {
            return $this->renderWithLabels($product, $value, $request);
        }

        return $this->render($value, $format, $request);
    }

    /**
     * Renders a barcode for any code (receipt numbers, etc.)
     */
    public function generate(Request $request): Response
    {
        $code = $request->query->get('code');
        $format = $request->query->get('format', 'svg');

        if (blank($code)) {
            abort(SymfonyResponse::HTTP_BAD_REQUEST, 'No code provided.');
        }

        $rendered = app(BarcodeGenerator::class)->render($code, $format);

        return response($rendered['bytes'], SymfonyResponse::HTTP_OK, [
            'Content-Type' => $rendered['content-type'],
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * The same image for a label the shop printed itself — its own code, not
     * the product's, because that code is what carries the lot, the serial and
     * the quantity through a scan.
     */
    public function label(mixed $barcodeLabel, mixed $format, Request $request): Response
    {
        // Same positional-dispatcher note as show().
        $barcodeLabel = BarcodeLabel::query()->findOrFail((int) $request->route('barcodeLabel'));

        return $this->render($barcodeLabel->code, (string) ($request->route('format') ?? 'svg'), $request);
    }

    private function render(string $value, string $format, Request $request): Response
    {
        // `size` is opt-in: every existing hot-linked <img> (table
        // thumbnails, the label print's inline SVGs) never sends it and must
        // keep rendering at its original, unscaled size. Only a request that
        // explicitly names a label preset (the product "Download barcode"
        // flow) gets the proportional scale.
        $sizeKey = $request->string('size')->toString();
        $hasPreset = $sizeKey !== '' && isset(BarcodeLabelPrintController::SIZES[$sizeKey]);
        $dimensions = $hasPreset ? BarcodeLabelPrintController::pixelDimensionsFor($sizeKey) : null;

        $rendered = app(BarcodeGenerator::class)->render(
            $value,
            $format,
            $dimensions['widthFactor'] ?? null,
            $dimensions['height'] ?? null,
        );

        $headers = [
            'Content-Type' => $rendered['content-type'],
            'Cache-Control' => 'public, max-age=86400',
        ];

        if ($request->query->has('download')) {
            $suffix = $hasPreset ? '-'.$sizeKey : '';
            $filename = 'barcode-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $value).$suffix.'.'.$format;
            $headers['Content-Disposition'] = 'attachment; filename="'.$filename.'"';
        }

        return response($rendered['bytes'], SymfonyResponse::HTTP_OK, $headers);
    }

    /**
     * Creates a composite PNG image with product name, barcode, and code.
     */
    private function renderWithLabels(\App\Models\Catalog\Product $product, string $value, Request $request): Response
    {
        $barcodeGenerator = app(BarcodeGenerator::class);
        $barcodePng = $barcodeGenerator->png($value, 2, 80);

        // Load barcode image
        $barcodeImage = imagecreatefromstring($barcodePng);
        $barcodeWidth = imagesx($barcodeImage);
        $barcodeHeight = imagesy($barcodeImage);

        // Calculate text parameters
        $productName = $product->name;
        $padding = 20;
        $textHeight = 30;

        // Get price from request if provided
        $showPrice = $request->query->has('show_price') && $request->query->get('show_price') === '1';
        $manualPrice = $request->query->get('manual_price');

        // If show_price is true but no manual price, use product's existing price
        $priceToShow = null;
        if ($showPrice) {
            if ($manualPrice !== null && $manualPrice !== '') {
                $priceToShow = (float) $manualPrice;
            } else {
                // Use the product's latest price from lots
                $activeLots = $product->lots;
                if ($activeLots->isNotEmpty()) {
                    $priceToShow = (float) $activeLots->first()->sale_price;
                }
            }
        }

        // Adjust canvas height if showing price
        $priceHeight = ($showPrice && $priceToShow !== null) ? 25 : 0;
        $totalHeight = $padding + $textHeight + $barcodeHeight + $textHeight + $priceHeight + $padding;
        $canvasWidth = max($barcodeWidth + 40, 300);
        $canvas = imagecreatetruecolor($canvasWidth, $totalHeight);

        // White background
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);

        // Black for text
        $black = imagecolorallocate($canvas, 0, 0, 0);

        // Draw product name at top (bolder - draw twice for bold effect)
        $fontSize = 5;
        $productNameWidth = imagefontwidth($fontSize) * strlen($productName);
        $nameX = ($canvasWidth - $productNameWidth) / 2;
        // Draw twice for bold effect
        imagestring($canvas, $fontSize, max(0, $nameX) + 1, $padding, $productName, $black);
        imagestring($canvas, $fontSize, max(0, $nameX), $padding + 1, $productName, $black);
        imagestring($canvas, $fontSize, max(0, $nameX), $padding, $productName, $black);

        // Draw barcode in middle
        $barcodeX = ($canvasWidth - $barcodeWidth) / 2;
        imagecopy($canvas, $barcodeImage, $barcodeX, $padding + $textHeight, 0, 0, $barcodeWidth, $barcodeHeight);

        // Draw price if enabled
        if ($showPrice && $priceToShow !== null) {
            $priceText = 'Rs. ' . number_format($priceToShow, 2);
            $priceWidth = imagefontwidth($fontSize) * strlen($priceText);
            $priceX = ($canvasWidth - $priceWidth) / 2;
            // Draw price bold
            imagestring($canvas, $fontSize, max(0, $priceX) + 1, $padding + $textHeight + $barcodeHeight + 10, $priceText, $black);
            imagestring($canvas, $fontSize, max(0, $priceX), $padding + $textHeight + $barcodeHeight + 11, $priceText, $black);
            imagestring($canvas, $fontSize, max(0, $priceX), $padding + $textHeight + $barcodeHeight + 10, $priceText, $black);
        }

        // Draw barcode code at bottom
        $codeY = $padding + $textHeight + $barcodeHeight + $priceHeight + 10;
        $codeWidth = imagefontwidth($fontSize) * strlen($value);
        $codeX = ($canvasWidth - $codeWidth) / 2;
        imagestring($canvas, $fontSize, max(0, $codeX), $codeY, $value, $black);

        // Capture output
        ob_start();
        imagepng($canvas);
        $imageData = ob_get_clean();

        // Clean up
        imagedestroy($canvas);
        imagedestroy($barcodeImage);

        $headers = [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
            'Content-Disposition' => 'attachment; filename="barcode-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $value).'.png"',
        ];

        return response($imageData, SymfonyResponse::HTTP_OK, $headers);
    }
}
