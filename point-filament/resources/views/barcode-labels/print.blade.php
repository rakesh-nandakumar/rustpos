{{--
    Barcode label printing document.

    Roll labels:
    - The physical page remains at its real dimensions.
    - The screen/application preview remains upright.
    - During PRINT ONLY, the label content is rotated 90 degrees.

    A4:
    - Labels remain upright.
    - No rotation is applied.

    Barcode block size comes from BarcodeLabelPrintController::SIZES
    (`barcode_width` / `barcode_height`, in mm). The 100 × 50 label
    uses a 20 mm (2 cm) high barcode.
--}}

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Barcode labels</title>

    <style>
        @php
            $w = $size['width'];
            $h = $size['height'];
            $bw = $size['barcode_width'];
            $bh = $size['barcode_height'];
            $isSheet = $sizeKey === 'a4' || $sizeKey === 'zebra_gt800_3up';
            $pageW = $size['page_width'] ?? $w;
            $pageH = $size['page_height'] ?? $h;
        @endphp

        /*
         * IMPORTANT:
         * The physical paper/label remains its actual dimensions.
         *
         * Example:
         * 100 × 50 mm remains 100 × 50 mm.
         *
         * We do NOT rotate the @page itself.
         */
        @page {
            size: {{ $isSheet ? ($sizeKey === 'zebra_gt800_3up' ? $pageW.'mm '.$pageH.'mm' : 'A4') : $w.'mm '.$h.'mm' }};
            /* The A4 preset is exactly 3 × 70 mm by 8 × 37 mm. */
            margin: 0;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            background: #f3f4f6;
            font-family:
                ui-sans-serif,
                system-ui,
                -apple-system,
                "Segoe UI",
                Roboto,
                Arial,
                sans-serif;
            color: #111827;
        }

        /*
         * ---------------------------------------------------------
         * TOOLBAR
         * ---------------------------------------------------------
         */

        .toolbar {
            position: sticky;
            top: 0;
            display: flex;
            align-items: center;
            gap: .75rem;
            padding: .75rem 1rem;
            background: #111827;
            color: #fff;
            font-size: 13px;
        }

        .toolbar button {
            font: inherit;
            font-weight: 600;
            padding: .4rem .9rem;
            border: 0;
            border-radius: 6px;
            background: #f59e0b;
            color: #111827;
            cursor: pointer;
        }

        .toolbar .muted {
            opacity: .75;
        }

        /*
         * ---------------------------------------------------------
         * SHEET
         * ---------------------------------------------------------
         */

        .sheet {
            display: {{ $isSheet ? 'grid' : 'block' }};

            @if ($isSheet)
                grid-template-columns: repeat({{ $sizeKey === 'zebra_gt800_3up' ? '3' : '3' }}, {{ $w }}mm);
                gap: {{ $sizeKey === 'zebra_gt800_3up' ? '2mm' : '0' }};
                justify-content: center;
            @endif

            padding: {{ $isSheet ? '8mm 5mm' : '0' }};
        }

        /*
         * ---------------------------------------------------------
         * PHYSICAL LABEL
         * ---------------------------------------------------------
         *
         * This is the REAL physical label size (e.g. 100 mm × 50 mm).
         * We do NOT rotate this container.
         */

        .label {
            width: {{ $w }}mm;
            height: {{ $h }}mm;

            position: relative;

            overflow: hidden;

            background: #fff;

            /*
             * Screen-only guide.
             * Removed during printing.
             */
            outline: 1px dashed #d1d5db;
            outline-offset: -1px;

            /*
             * Never split one label across pages.
             */
            break-inside: avoid;
            page-break-inside: avoid;
        }

        /* Screen-only position in the print run; never part of the label. */
        .print-order {
            position: absolute;
            top: 1mm;
            right: 1mm;
            z-index: 1;
            padding: .2mm 1mm;
            border-radius: 2px;
            background: #111827;
            color: #fff;
            font: 600 9px/1.4 ui-sans-serif, system-ui, sans-serif;
        }

        /*
         * ---------------------------------------------------------
         * LABEL CONTENT
         * ---------------------------------------------------------
         *
         * The content is NOT rotated here, so the normal
         * application/HTML view remains upright.
         *
         * Items stack from the top with a small fixed gap.
         */

        .label-inner {
            width: 100%;
            height: 100%;

            padding: {{ $sizeKey === 'zebra_gt800_3up' ? '0.5mm 1mm 0.5mm 1mm' : ($h >= 40 ? '8mm 1mm 3mm 1mm' : '6mm 1mm') }};

            display: flex;
            flex-direction: column;

            justify-content: flex-start;
            align-items: flex-start;

            gap: {{ $sizeKey === 'zebra_gt800_3up' ? '0.5mm' : '2mm' }};

            overflow: hidden;

            @if ($sizeKey === 'zebra_gt800_3up')
                transform: translateY(4%) translateX(0);
            @endif
        }

        @if ($sizeKey === 'zebra_gt800_3up')
            /*
             * A thermal printhead prints black or nothing. Any other colour,
             * even the near-black used elsewhere on this sheet, is imitated
             * with a pattern of dots, which breaks small text up. Keep
             * everything on this label pure black.
             */
            .label-inner,
            .label-inner * {
                color: #000 !important;
            }
        @endif

        /*
         * ---------------------------------------------------------
         * ROLL LABEL PAGE BREAKS
         * ---------------------------------------------------------
         */

        @if (! $isSheet)

            /*
             * One physical label = one printed page.
             */
            .label {
                break-after: page;
                page-break-after: always;
            }

            .label:last-child {
                break-after: auto;
                page-break-after: auto;
            }

        @endif

        /*
         * ---------------------------------------------------------
         * PRODUCT NAME
         * ---------------------------------------------------------
         */

        .label-inner .name {
            width: 100%;

            flex: 0 0 auto;

            text-align: center;

            font-family: Arial, Helvetica, sans-serif;

            font-weight: {{ $sizeKey === 'zebra_gt800_3up' ? '700' : '1000' }};

            font-size:
                {{ $sizeKey === 'zebra_gt800_3up' ? '7pt' : ($h >= 40 ? '12pt' : '8pt') }};

            line-height: 1.1;

            /*
             * Maximum two lines.
             */
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;

            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;

            overflow: hidden;
        }

        /*
         * ---------------------------------------------------------
         * META INFORMATION
         * ---------------------------------------------------------
         */

        .label-inner .meta {
            width: 100%;

            flex: 0 0 auto;

            text-align: center;

            font-family: {{ $sizeKey === 'zebra_gt800_3up' ? 'Verdana, sans-serif' : 'Arial, Helvetica, sans-serif' }};

            font-size:
                {{ $sizeKey === 'zebra_gt800_3up' ? '5pt' : ($h >= 40 ? '10pt' : '7pt') }};
            font-weight: {{ $sizeKey === 'zebra_gt800_3up' ? '600' : '700' }};

            line-height: 1.2;

            color: #374151;

            white-space: nowrap;

            overflow: hidden;

            text-overflow: ellipsis;

            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /*
         * ---------------------------------------------------------
         * PRICE
         * ---------------------------------------------------------
         */

        .label-inner .price {
            flex: 0 0 auto;

            font-family: Arial, Helvetica, sans-serif;

            font-weight: {{ $sizeKey === 'zebra_gt800_3up' ? '700' : '800' }};

            font-size:
                {{ $sizeKey === 'zebra_gt800_3up' ? '9pt' : ($h >= 40 ? '13pt' : '9pt') }};

            line-height: 1;

            width: 100%;
            text-align: center;

            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /*
         * ---------------------------------------------------------
         * BARCODE CONTAINER
         * ---------------------------------------------------------
         *
         * FIXED size, centered. The numbers come from the controller
         * (SIZES[...]['barcode_width'] / ['barcode_height']).
         *
         * For the 100 × 50 label:  {{ $bw }} mm wide × {{ $bh }} mm high.
         */

        .label-inner .barcode {
            width: {{ $bw }}mm;
            height: {{ $bh }}mm;

            flex: 0 0 auto;

            margin: 0;
            padding: 0;

            display: flex;
            align-items: center;
            justify-content: {{ isset($size['dots_per_mm']) ? 'flex-start' : 'center' }};

            overflow: {{ isset($size['dots_per_mm']) ? 'visible' : 'hidden' }};
        }

        /*
         * Barcode SVG — fills the fixed barcode block above.
         * The SVG is told to stretch (preserveAspectRatio="none",
         * added in the PHP below), otherwise it would scale to fit
         * the width only and stay shorter than the box.
         */

        .label-inner .barcode svg {
            @if (isset($size['dots_per_mm']))
                /* Already drawn to the printer's dots: never resize it. */
                flex: none;
            @else
                width: {{ $bw }}mm;
                height: {{ $bh }}mm;
            @endif

            display: block;
            object-fit: fill;
        }

        /*
         * ---------------------------------------------------------
         * BARCODE CODE
         * ---------------------------------------------------------
         */

        .label-inner .code {
            flex: 0 0 auto;

            font-family: {{ $sizeKey === 'zebra_gt800_3up' ? 'Verdana, sans-serif' : 'Arial, Helvetica, sans-serif' }};

            font-size:
                {{ $sizeKey === 'zebra_gt800_3up' ? '5pt' : ($h >= 40 ? '10pt' : '7pt') }};
            font-weight: {{ $sizeKey === 'zebra_gt800_3up' ? '600' : '700' }};

            letter-spacing: .02em;

            text-align: center;

            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /*
         * =========================================================
         * PRINT STYLES
         * =========================================================
         */

        @media print {

            /*
             * Hide the application toolbar.
             */
            html,
            body {
                background: #fff;
            }

            .toolbar {
                display: none;
            }

            .print-order {
                display: none;
            }

            .sheet {
                padding: 0;
            }

            /*
             * Remove screen outline.
             */
            .label {
                outline: none;
            }

            /*
             * =====================================================
             * ROLL LABEL ROTATION
             * =====================================================
             *
             * The physical label stays {{ $w }} × {{ $h }} mm, but the
             * CONTENT is rotated.
             *
             * Keep each label's content in normal flow. Absolutely positioned
             * content is fragmented differently on earlier pages of a bulk
             * print, clipping the barcode and code. The horizontal translation
             * retains the position of the individual label preset.
             */

            @if (! $isSheet)

                .label-inner {
                    position: static;

                    width: {{ $w }}mm;
                    height: {{ $h }}mm;

                    @if ($sizeKey === '50x25_windows10')
                        transform: translateX(10%) rotate(180deg);
                    @elseif ($sizeKey === '38x25')
                        transform: translateX(-10%) rotate(360deg);
                    @elseif ($sizeKey === '50x25')
                        transform: translateX(-10%) rotate(180deg);
                    @elseif ($sizeKey === 'zebra_gt800_3up')
                        transform: translateY(4%) translateX(0);
                    @else
                        transform: translateX(-10%) rotate(90deg);
                    @endif

                    transform-origin: center center;

                    padding: {{ $sizeKey === '50x25_windows10' ? '0 1.5mm' : '0' }};

                    display: flex;

                    flex-direction: column;

                    justify-content: flex-start;

                    align-items: center;

                    @if ($sizeKey === '50x25' || $sizeKey === '50x25_windows10')
                        margin-top: -3mm;
                    @endif

                    gap: 1mm;

                    overflow: hidden;
                }

            @endif
        }
    </style>
</head>

<body>

    <!--
        =========================================================
        SCREEN TOOLBAR
        =========================================================
    -->

    <div class="toolbar">

        <button
            type="button"
            onclick="window.print()"
        >
            Print
        </button>

        <span class="muted">
            @if ($copiesByLabelId !== null)
                {{ $labels->count() }} products &mdash; {{ array_sum($copiesByLabelId) }} labels
            @else
                {{ $labels->count() }}
                {{ Str::plural('label', $labels->count()) }}

                &times;

                {{ $copies }}
                {{ Str::plural('copy', $copies) }}
            @endif

            &mdash;

            {{ $size['label'] }}
        </span>

        <span class="muted">
            Set your printer's paper to the same size,
            and scale to 100%.
        </span>

    </div>


    <!--
        =========================================================
        LABEL SHEET
        =========================================================
    -->

    <div class="sheet">

        @php
            $printOrder = 0;
        @endphp

        @foreach ($labels as $label)

            @php

                /*
                 * Precomputed in the controller:
                 *
                 * - Batch-tracked product:
                 *   price comes from the pinned lot.
                 *
                 * - Non-batch product:
                 *   price comes from the branch's unified pool.
                 */

                $linePrice =
                    $priceByLabelId[$label->id] ?? null;

                /*
                 * Let the barcode SVG fill its fixed box exactly
                 * ({{ $bw }} × {{ $bh }} mm). All bars are scaled by the
                 * same horizontal factor, so their relative widths
                 * (the part a scanner reads) are unchanged; only the
                 * bar height is stretched to reach the full height.
                 */
                $barcodeSvg = isset($size['dots_per_mm'])
                    ? $svgByCode[$label->code]
                    : preg_replace(
                        '/<svg\b/',
                        '<svg preserveAspectRatio="none"',
                        $svgByCode[$label->code],
                        1
                    );

            @endphp


            @for ($copy = 0; $copy < ($copiesByLabelId[$label->id] ?? $copies); $copy++)

                <!--
                    =================================================
                    ONE PHYSICAL LABEL
                    =================================================
                -->

                <div class="label">

                    <span class="print-order" aria-label="Print order {{ ++$printOrder }}">{{ $printOrder }}</span>

                    <!--
                        Normal screen orientation.

                        Rotation is applied ONLY inside @media print.
                    -->

                    <div class="label-inner">

                        @if ($sizeKey === 'zebra_gt800_3up')
                            <!-- Business name at top for Zebra GT800 -->
                            <div class="name">
                                {{ $label->branch?->name ?? 'VISVAM TRADERS' }}
                            </div>

                            <!-- Barcode -->
                            <div class="barcode">
                                {!! $barcodeSvg !!}
                            </div>

                            <!-- Barcode code with cost price inline -->
                            <div class="code" style="display: flex; align-items: center; width: 100%; position: relative;">
                                <span>{{ $label->code }}</span>
                                @if (isset($costByLabelId[$label->id]) && $costByLabelId[$label->id] !== null)
                                    <span style="position: absolute; right: 0; font-size: 4pt; font-weight: 600; font-family: Verdana, sans-serif;">{{ str_pad(floor($costByLabelId[$label->id]), 6, '0', STR_PAD_LEFT) }}</span>
                                @endif
                            </div>

                            <!-- Product name with separator lines -->
                            <div style="width:100%;border-top:1px solid #000;"></div>
                            <div class="meta">
                                {{ $label->displayName() }}
                            </div>
                            <div style="width:100%;border-bottom:1px solid #000;"></div>

                            <!-- Price at bottom -->
                            @if ($showPrice && $linePrice !== null)
                                <div class="price">
                                    {{ $currency }} {{ number_format($linePrice, 2) }}
                                </div>
                            @endif
                        @else
                            <!-- Original layout for other templates -->
                            <!-- Product name -->
                            <div class="name">
                                {{ $label->displayName() }}
                            </div>

                            <!-- Serial / expiry -->
                            <div class="meta">
                                @if ($label->serial)
                                    SN {{ $label->serial->serial_number }}
                                @endif

                                @if ($label->batch?->expiry_date)
                                    exp {{ $label->batch->expiry_date->format('Y-m-d') }}
                                @endif
                            </div>

                            <!-- Price -->
                            @if ($showPrice && $linePrice !== null)
                                <div class="price">
                                    {{ $currency }} {{ number_format($linePrice, 2) }}
                                </div>
                            @endif

                            <!-- Barcode -->
                            <div class="barcode">
                                {!! $barcodeSvg !!}
                            </div>

                            <!-- Barcode code -->
                            <div class="code">
                                {{ $label->code }}
                            </div>
                        @endif

                    </div>

                </div>

            @endfor

        @endforeach

    </div>


    <!--
        =========================================================
        AUTO PRINT
        =========================================================
    -->

    <script>

        /*
         * Wait for the page to finish laying out before
         * opening the browser print dialog.
         */

        window.addEventListener('load', () => {

            requestAnimationFrame(() => {

                window.print();

            });

        });

    </script>

</body>
</html>
