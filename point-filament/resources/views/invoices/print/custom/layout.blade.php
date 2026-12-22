@php
    /**
     * Custom layout-based invoice renderer.
     *
     * Renders a drag-and-drop designed invoice template. Elements are positioned
     * absolutely (in mm) on a sheet sized to the template's paper_size
     * (thermal80 = 72mm wide roll; a4 = 210x297mm sheet).
     *
     * Variables resolve against the InvoiceDocument ($doc) and its business.
     */
    use App\Models\Central\CustomInvoiceTemplate;

    $isPreview = $preview ?? false;
    $paper = $template->paper_size ?? 'thermal80';
    $sheetWidth = $paper === 'a4' ? 210 : 72;
    $sheetHeight = $paper === 'a4' ? 297 : 'auto';
    $layout = $template->layout ?? [];

    $sym = $doc->currencySymbol;
    $fmt = fn($v) => $sym . ' ' . number_format((float) $v, 2);
    $b = $doc->business;

    // ── Variable resolver ──────────────────────────────────────────────
    $resolve = function (string $variable) use ($doc, $b, $fmt) {
        return match ($variable) {
            // Business
            'business_name' => $b->name ?? '',
            'business_description' => $b->description ?? '',
            'business_address' => $b->address ?? '',
            'business_phone' => $b->phone ?? '',
            'business_email' => $b->email ?? '',
            'business_website' => $b->website ?? '',
            'business_registration_no' => $b->registrationNo ?? '',
            'tax_registration_no' => $b->taxRegistrationNo ?? '',
            'tin' => $b->tin ?? '',
            'logo' => $b->logo ?? '',

            // Invoice
            'invoice_number' => $doc->number ?? '',
            'invoice_date' => $doc->issuedAt ?? '',
            'physical_reference' => $doc->physicalReference ?? '',
            'invoice_title' => $doc->title() ?? 'Invoice',

            // Customer
            'customer_name' => $doc->customer['name'] ?? '',
            'customer_address' => $doc->customer['address'] ?? '',
            'customer_phone' => $doc->customer['phone'] ?? '',
            'customer_email' => $doc->customer['email'] ?? '',
            'customer_nic' => $doc->customer['nic'] ?? '',
            'customer_delivery_address' => $doc->customer['deliveryAddress'] ?? '',

            // Meta
            'branch' => $doc->meta['branch'] ?? '',
            'branch_address' => $doc->meta['branchAddress'] ?? '',
            'branch_phone' => $doc->meta['branchPhone'] ?? '',
            'till' => $doc->meta['till'] ?? '',
            'rep' => $doc->meta['rep'] ?? '',
            'channel' => $doc->meta['channel'] ?? '',

            // Totals
            'subtotal' => $fmt($doc->grossSubtotal),
            'line_discount' => '-' . $fmt($doc->lineDiscountTotal),
            'invoice_discount' => '-' . $fmt($doc->invoiceDiscountTotal),
            'vat' => $fmt($doc->vatTotal),
            'total' => $fmt($doc->netTotal),
            'paid' => $fmt($doc->paidAmount),
            'balance' => $fmt($doc->balance),
            'tendered' => $doc->tenderedAmount !== null ? $fmt($doc->tenderedAmount) : '',
            'change' => $doc->changeAmount !== null ? $fmt($doc->changeAmount) : '',

            default => $variable,
        };
    };
@endphp

@if ($paper === 'a4')
    <style>
        .inv-layout-a4 {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto;
            background: #fff;
            position: relative;
            box-sizing: border-box;
            font-family: "Segoe UI", system-ui, -apple-ui, Arial, sans-serif;
        }
    </style>
    <div class="inv-layout-a4" style="position: relative; width: 210mm; min-height: 297mm; background: #fff;">
@else
    <style>
        .inv-layout-thermal {
            width: 72mm;
            margin: 0 auto;
            background: #fff;
            position: relative;
            box-sizing: border-box;
            font-family: "Courier New", monospace;
        }
    </style>
    <div class="inv-layout-thermal" style="width: 72mm; margin: 0 auto; background: #fff; position: relative;">
@endif

    @foreach ($layout as $el)
        @php
            $id = $el['id'] ?? 'el';
            $type = $el['type'] ?? 'text';
            $variable = $el['variable'] ?? null;
            $content = $el['content'] ?? null;
            $x = (float) ($el['x'] ?? 0);
            $y = (float) ($el['y'] ?? 0);
            $w = (float) ($el['width'] ?? 40);
            $h = (float) ($el['height'] ?? 6);
            $style = $el['style'] ?? [];

            $fontFamily = $style['fontFamily'] ?? 'Courier New';
            $fontSize = $style['fontSize'] ?? 10;
            $fontWeight = $style['fontWeight'] ?? 'normal';
            $color = $style['color'] ?? '#000000';
            $textAlign = $style['textAlign'] ?? 'left';

            $displayContent = $content;
            if ($variable) {
                $resolved = $resolve($variable);
                if ($variable === 'logo' && $resolved) {
                    $displayContent = '<img src="' . e($resolved) . '" style="width:100%;height:auto;">';
                } else {
                    $displayContent = e($resolved);
                }
            } elseif ($type === 'divider') {
                $displayContent = '';
            } elseif ($type === 'spacer') {
                $displayContent = '';
            } elseif ($type === 'items_table') {
                $displayContent = '';
            } else {
                $displayContent = e($content ?? '');
            }

            $css = "left:{$x}mm;top:{$y}mm;width:{$w}mm;height:{$h}mm;";
            $css .= "font-family:{$fontFamily},monospace;font-size:{$fontSize}px;font-weight:{$fontWeight};color:{$color};text-align:{$textAlign};";
            $css .= "position:absolute;box-sizing:border-box;overflow:hidden;white-space:pre-wrap;word-wrap:break-word;";

            $extraClass = '';
            if ($type === 'divider') {
                $css .= "border-bottom:1px solid #000;display:flex;align-items:flex-end;padding-bottom:1px;";
                $extraClass = 'layout-divider';
            }
            if ($type === 'items_table') {
                $css .= "border:1px solid #999;font-size:8px;padding:1px;";
                $extraClass = 'layout-items';
            }
            if ($type === 'image') {
                $css .= "display:flex;align-items:center;justify-content:center;";
                $extraClass = 'layout-image';
            }
        @endphp

        <div class="{{ $extraClass }}" style="{{ $css }}">
            @if ($type === 'items_table')
                @php
                    $itemCols = $template->item_columns ?? [];
                    $visibleCols = collect($itemCols)->where('visible', true)->keys()->toArray();
                    $showSku = in_array('sku', $visibleCols);
                    $showQty = in_array('quantity', $visibleCols);
                    $showPrice = in_array('unit_price', $visibleCols);
                    $showDisc = in_array('discount', $visibleCols);
                    $showTotal = in_array('total', $visibleCols);
                @endphp
                <table style="width:100%;border-collapse:collapse;font-size:8px;">
                    <thead>
                        <tr style="border-bottom:1px solid #000;">
                            <th style="text-align:left;padding:1px;">Item</th>
                            @if ($showSku)<th style="text-align:center;padding:1px;">SKU</th>@endif
                            @if ($showQty)<th style="text-align:center;padding:1px;">Qty</th>@endif
                            @if ($showPrice)<th style="text-align:right;padding:1px;">Price</th>@endif
                            @if ($showDisc)<th style="text-align:right;padding:1px;">Disc</th>@endif
                            @if ($showTotal)<th style="text-align:right;padding:1px;">Total</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($doc->lines as $line)
                            <tr style="border-bottom:1px solid #ddd;">
                                <td style="text-align:left;padding:1px;">{{ $line->name }}</td>
                                @if ($showSku)<td style="text-align:center;padding:1px;">{{ $line->sku ?? '' }}</td>@endif
                                @if ($showQty)<td style="text-align:center;padding:1px;">{{ $line->quantity }}</td>@endif
                                @if ($showPrice)<td style="text-align:right;padding:1px;">{{ $fmt($line->unitPrice) }}</td>@endif
                                @if ($showDisc)<td style="text-align:right;padding:1px;">{{ $line->discountAmount > 0 ? '-' . $fmt($line->discountAmount) : '' }}</td>@endif
                                @if ($showTotal)<td style="text-align:right;padding:1px;">{{ $fmt($line->grossTotal) }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @elseif ($type === 'image' && $variable === 'logo' && $b->logo)
                <img src="{{ $b->logo }}" alt="Logo" style="width:100%;height:auto;max-width:{{ $w }}mm;max-height:{{ $h }}mm;">
            @else
                {!! $displayContent !!}
            @endif
        </div>
    @endforeach

    {{-- Items table fallback: only if the design has no items_table element --}}
    @if (collect($layout)->where('type', 'items_table')->isEmpty() && $doc->lines->isNotEmpty())
        <div style="position:absolute;top:100mm;left:2mm;width:{{ $sheetWidth - 4 }}mm;font-family:Courier New,monospace;font-size:8px;">
            @foreach ($doc->lines as $line)
                <div style="white-space:nowrap;">{{ $line->name }} {{ $fmt($line->grossTotal) }}</div>
            @endforeach
        </div>
    @endif

</div>
