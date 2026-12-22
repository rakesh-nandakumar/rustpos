<?php

namespace App\Http\Controllers;

use App\Filament\Support\Perm;
use App\Models\Inventory\BarcodeLabel;
use App\Services\BarcodeLabelService;
use App\Services\BatchService;
use App\Services\CurrentContext;
use App\Support\BarcodeGenerator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Renders a run of labels as a bare print document.
 *
 * A plain controller rather than a Filament page for the same reason invoice
 * printing is one: a label sheet needs its own `@page` size and nothing else on
 * it — no sidebar, no topbar, nothing that would land on the roll.
 *
 * Barcodes are inlined as SVG rather than hot-linked. A sheet of 200 labels
 * would otherwise fire 200 image requests, and browsers routinely start
 * printing before late images land — a label that prints without its barcode is
 * worse than one that never printed.
 */
class BarcodeLabelPrintController extends Controller
{
    /**
     * Physical label stock, in millimetres. Keys are what the print action
     * submits; the CSS in the view derives `@page` from the same numbers.
     *
     * `barcode_width` / `barcode_height` are the printed size of the barcode
     * block itself. On roll stock the label content is rotated 90 degrees, so
     * `barcode_width` must fit inside the label's SHORT side (its `height`).
     * The 100 × 50 label is set to a 20 mm (2 cm) high barcode.
     *
     * `dots_per_mm` is the printhead's resolution (a 203 dpi Zebra prints 8 dots
     * to the mm). Where it is set, bars are whole dots wide and centred in
     * `barcode_width`, not stretched to fill it.
     *
     * @var array<string, array{width: float, height: float, label: string, barcode_width: float, barcode_height: float, page_width?: float, page_height?: float, dots_per_mm?: int}>
     */
    public const SIZES = [
        '38x25' => [
            'width' => 38, 'height' => 25, 'label' => '38 × 25 mm roll',
            'barcode_width' => 24, 'barcode_height' => 6,
        ],
        '50x25' => [
            'width' => 50, 'height' => 25, 'label' => '50 × 25 mm roll',
            'barcode_width' => 35, 'barcode_height' => 9,
        ],
        '50x25_windows10' => [
            'width' => 50, 'height' => 25, 'label' => '50 × 25 mm roll and windows 10',
            'barcode_width' => 35, 'barcode_height' => 9,
        ],
        '60x40' => [
            'width' => 60, 'height' => 40, 'label' => '60 × 40 mm roll',
            'barcode_width' => 55, 'barcode_height' => 20,
        ],
        '100x50' => [
            'width' => 100, 'height' => 50, 'label' => '100 × 50 mm roll',
            'barcode_width' => 50, 'barcode_height' => 20,
        ],
        'zebra_gt800_3up' => [
            'width' => 30, 'height' => 20, 'label' => 'Zebra GT800 (3 per row)',
            'barcode_width' => 28, 'barcode_height' => 4,
            'page_width' => 114, 'page_height' => 20,
            'dots_per_mm' => 8,
        ],
        'a4' => [
            'width' => 70, 'height' => 37, 'label' => 'A4 sheet (3 × 8)',
            'barcode_width' => 60, 'barcode_height' => 12,
        ],
    ];

    public const DEFAULT_SIZE = '38x25';

    /** One run is one operator's batch — a runaway `copies` is a jammed printer. */
    public const MAX_COPIES = 200;

    /** Guards the URL against a hand-typed `ids` list long enough to time out. */
    public const MAX_LABELS = 500;

    /**
     * A requested copy count, forced into 1..MAX_COPIES.
     *
     * Shared by every place that asks "how many of each?" - this print run and
     * the Products list's print - so both honour the same ceiling and treat a
     * blank, zero, negative or non-numeric entry the same way: as one copy.
     */
    public static function clampCopies(mixed $copies): int
    {
        return max(1, min((int) $copies, self::MAX_COPIES));
    }

    /**
     * What a print request asks for: the label stock, how many copies of each,
     * and which records. An unknown stock or an empty id list is a 404, exactly
     * as it always was here.
     *
     * Shared with ProductBarcodePrintController, so the two screens validate a
     * request identically.
     *
     * @return array{size: string, copies: int, ids: Collection<int, int>}
     */
    public static function parse(Request $request): array
    {
        $size = $request->string('size')->toString();
        abort_unless(isset(self::SIZES[$size]), 404);

        $ids = collect(explode(',', $request->string('ids')->toString()))
            ->map(fn (string $id): int => (int) trim($id))
            ->filter()
            ->unique()
            ->take(self::MAX_LABELS);

        abort_if($ids->isEmpty(), 404, 'No labels to print.');

        return [
            'size' => $size,
            'copies' => self::clampCopies($request->integer('copies', 1)),
            'ids' => $ids,
        ];
    }

    /**
     * The print document for a run of labels.
     *
     * The one place the sheet is assembled, shared by every screen that prints
     * labels (Barcode Labels, and the Products list), so the copies, the layout
     * and the barcode drawing are the same by construction rather than by care.
     *
     * @param  Collection<int, object>  $labels  anything answering `id`, `code`, `serial`, `batch` and displayName(): a BarcodeLabel, or a ProductPrintLabel
     * @param  array<int|string, float|null>  $priceByLabelId  the price printed under each label, by its id; a missing or null price prints none
     * @param  array<int, int>|null  $copiesByLabelId  per-label copies for a bulk product run
     * @param  array<int|string, float|null>|null  $costByLabelId  the cost price for Zebra GT800 labels (label_price first, then cost)
     */
    public static function sheet(Collection $labels, string $sizeKey, int $copies, bool $showPrice, array $priceByLabelId, ?array $copiesByLabelId = null, ?array $costByLabelId = null): View
    {
        $generator = app(BarcodeGenerator::class);
        $size = self::SIZES[$sizeKey];

        return view('barcode-labels.print', [
            'labels' => $labels,
            'copies' => $copies,
            'copiesByLabelId' => $copiesByLabelId,
            'size' => $size,
            'sizeKey' => $sizeKey,
            'currency' => app(CurrentContext::class)->currencySymbol(),
            'showPrice' => $showPrice,
            // Rendered once per distinct code, then reused across its copies —
            // a 200-copy run must not re-encode the same barcode 200 times.
            'svgByCode' => $labels->mapWithKeys(fn (object $label): array => [
                $label->code => isset($size['dots_per_mm'])
                    ? $generator->svgForPrinter($label->code, $size['barcode_width'], $size['barcode_height'], $size['dots_per_mm'])
                    : $generator->svg($label->code),
            ])->all(),
            'priceByLabelId' => $priceByLabelId,
            'costByLabelId' => $costByLabelId,
        ]);
    }

    /**
     * Size options as the print action's Select needs them.
     *
     * @return array<string, string>
     */
    public static function sizeOptions(): array
    {
        return array_map(fn (array $size): string => $size['label'], self::SIZES);
    }

    /**
     * Rough pixel dimensions for a size preset, for a single bare barcode
     * image download (BarcodeController) to visibly scale with the chosen
     * label size. Not a physical print calibration — the label-run print
     * (resources/views/barcode-labels/print.blade.php) already does that
     * properly via mm-based CSS `@page`; this is just a proportional scale so
     * a bigger preset downloads a visibly bigger barcode. 38mm (the smallest
     * preset) is the baseline for the module width factor.
     *
     * @return array{widthFactor: int, height: int}
     */
    public static function pixelDimensionsFor(string $sizeKey): array
    {
        $size = self::SIZES[$sizeKey] ?? self::SIZES[self::DEFAULT_SIZE];

        return [
            'widthFactor' => max(1, min(6, (int) round(2 * $size['width'] / 38))),
            'height' => max(30, min(500, (int) round($size['height'] * 8))),
        ];
    }

    public function __invoke(Request $request): View
    {
        abort_unless(Perm::can('inventory_barcode_labels', 'print'), 403);

        ['size' => $size, 'copies' => $copies, 'ids' => $ids] = self::parse($request);

        // Tenant-scoped by the model's own global scope, so an id from another
        // workspace simply is not found. Branch scope is deliberately NOT
        // bypassed: an operator prints the stock they can see.
        $labels = BarcodeLabel::query()
            ->with(['product.baseUnit', 'batch', 'serial', 'unit', 'branch'])
            ->whereIn('id', $ids)
            ->orderBy('code')
            ->get();

        abort_if($labels->isEmpty(), 404, 'No labels to print.');

        app(BarcodeLabelService::class)->markPrinted($labels);

        $batches = app(BatchService::class);

        $priceByLabelId = $labels->mapWithKeys(function (BarcodeLabel $label) use ($batches): array {
            $unitPrice = $label->batch?->sale_price;

            if ($unitPrice === null && $label->product && ! $label->product->is_batch_tracked && $label->branch_id) {
                $unitPrice = $batches->unifiedBatchFor((int) $label->product_id, (int) $label->branch_id)?->sale_price;
            }

            return [
                $label->id => $unitPrice !== null
                    ? (float) $unitPrice * (float) $label->base_quantity
                    : null,
            ];
        })->all();

        // Cost price for Zebra GT800: label_price first, then cost
        $costByLabelId = $labels->mapWithKeys(function (BarcodeLabel $label) use ($batches): array {
            // Priority: label_price (product override)
            if ($label->product && $label->product->label_price !== null) {
                return [
                    $label->id => (float) $label->product->label_price * (float) $label->base_quantity,
                ];
            }

            // Fallback: cost from batch or default_supplier_price
            $unitCost = $label->batch?->batch_cost;
            if ($unitCost === null && $label->product && ! $label->product->is_batch_tracked && $label->branch_id) {
                $unitCost = $batches->unifiedBatchFor((int) $label->product_id, (int) $label->branch_id)?->batch_cost;
            }
            if ($unitCost === null && $label->product) {
                $unitCost = $label->product->default_supplier_price;
            }

            return [
                $label->id => $unitCost !== null
                    ? (float) $unitCost * (float) $label->base_quantity
                    : null,
            ];
        })->all();

        return self::sheet(
            $labels,
            $size,
            $copies,
            $request->boolean('show_price', true),
            $priceByLabelId,
            null,
            $costByLabelId,
        );
    }
}
