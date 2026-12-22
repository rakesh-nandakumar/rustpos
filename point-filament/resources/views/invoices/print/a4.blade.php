{{--
    A4 tax invoice — used identically by the Master Control live preview and
    the real tenant-side print. One blade, both call sites, so the preview is
    what prints. Widths and type sizes are tuned for 210×297mm.

    The live preview passes `preview => true`: the letterhead fields then
    render unconditionally behind data-* markers so the preview bridge can
    repaint them client-side as the landlord types (the print keeps its
    server-side @if guards so an empty field prints nothing, not a blank
    line). Amounts are wrapped in data-inv-amount spans in BOTH modes — the
    markup is shared, so what the bridge reformats is what prints.
--}}
@php
    $isPreview = $preview ?? false;
    $reg = $doc->business->registrationLines();
    $contacts = $doc->business->contactLines();
    $groups = $doc->groupedLines();
    // Keep bundle headings with their component rows and split the invoice
    // into predictable print pages. The last page reserves room for the full
    // invoice totals and payment block.
    $pageGroups = [];
    $currentPage = [];
    $currentRows = 0;
    $pageRowLimit = 8;
    foreach ($groups as $group) {
        $groupRows = count($group['lines']);
        if ($currentPage !== [] && $currentRows + $groupRows > $pageRowLimit) {
            $pageGroups[] = $currentPage;
            $currentPage = [];
            $currentRows = 0;
        }
        $currentPage[] = $group;
        $currentRows += $groupRows;
    }
    if ($currentPage !== [] || $pageGroups === []) {
        $pageGroups[] = $currentPage;
    }
    $pageSummaries = [];
    $runningGross = 0.0;
    $runningDiscount = 0.0;
    $runningInvoiceDiscount = 0.0;
    foreach ($pageGroups as $pageIndex => $pageGroup) {
        $pageGross = 0.0;
        $pageDiscount = 0.0;
        foreach ($pageGroup as $pageGroupItem) {
            foreach ($pageGroupItem['lines'] as $pageLine) {
                $pageGross += $pageLine->grossTotal;
                $pageDiscount += $pageLine->discountAmount;
            }
        }
        $pageNetBeforeInvoiceDiscount = $pageGross - $pageDiscount;
        $pageInvoiceDiscount = $pageIndex === array_key_last($pageGroups)
            ? round($doc->invoiceDiscountTotal - $runningInvoiceDiscount, 2)
            : ($doc->netSubtotal() > 0
                ? round($doc->invoiceDiscountTotal * $pageNetBeforeInvoiceDiscount / $doc->netSubtotal(), 2)
                : 0.0);
        $runningGross += $pageGross;
        $runningInvoiceDiscount += $pageInvoiceDiscount;
        $runningDiscount += $pageDiscount + $pageInvoiceDiscount;
        $pageSummaries[$pageIndex] = [
            'gross' => $pageGross,
            'item_discount' => $pageDiscount,
            'invoice_discount' => $pageInvoiceDiscount,
            'running_net' => $runningGross - $runningDiscount,
        ];
    }
    $paidLabel = $doc->isFullyPaid() ? 'Paid' : 'Paid to date';
    $showBalance = $doc->netTotal - $doc->paidAmount > 0.005;
    $branchAddress = $doc->printedBranches()[0]['address'] ?? null;
    $barcode = $doc->barcodeSvg();
    $sn = 0; // running serial number across all pages
@endphp

<style>
    .inv-a4 { --ink: #111827; --muted: #4b5563; --line: #d1d5db; --grid: #9ca3af; --strong-line: #111827;
        --head-bg: #1f2937; --head-ink: #ffffff; --zebra: #f9fafb; --bundle-bg: #e5e7eb;
        width: 210mm; min-height: 297mm; margin: 0 auto; background: #fff; color: var(--ink);
        font-family: "Segoe UI", system-ui, -apple-system, Arial, sans-serif;
        font-size: 10pt; line-height: 1.45; }
    .inv-a4 * { box-sizing: border-box; }
    .inv-a4 p { margin: 0; }

    /* Letterhead */
    .inv-a4 .header { display: flex; justify-content: space-between; align-items: flex-start;
        gap: 16px; margin: 0 16mm; padding: 12mm 0 5mm; border-bottom: 2px solid var(--strong-line); }
    .inv-a4 .brand { display: flex; gap: 12px; align-items: flex-start; }
    .inv-a4 .logo { width: 22mm; height: 22mm; object-fit: contain; }
    .inv-a4 .monogram { width: 22mm; height: 22mm; display: flex; align-items: center; justify-content: center;
        font-size: 16pt; font-weight: 700; color: #fff; }
    .inv-a4 .brand-name { font-size: 15pt; font-weight: 700; line-height: 1.2; }
    .inv-a4 .tagline { margin-top: 1px; color: var(--muted); font-size: 8.5pt; font-style: italic; }
    .inv-a4 .address { margin-top: 2px; color: var(--muted); font-size: 9pt; }
    .inv-a4 .contact { margin-top: 1px; color: var(--muted); font-size: 8.5pt; }
    .inv-a4 .title-col { text-align: right; }
    .inv-a4 .title { font-size: 17pt; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; }
    .inv-a4 .id-box { margin-top: 6px; margin-left: auto; border-collapse: collapse; text-align: left; font-size: 9pt;
        border: 1px solid var(--grid); }
    .inv-a4 .id-box td { padding: 1mm 3mm; vertical-align: top; border-bottom: 1px solid var(--line); }
    .inv-a4 .id-box tr:last-child td { border-bottom: 0; }
    .inv-a4 .id-box td.k { color: var(--muted); background: var(--zebra); border-right: 1px solid var(--line); }
    .inv-a4 .barcode { margin-top: 3mm; text-align: right; }

    /* Customer / details boxes */
    .inv-a4 .meta { display: flex; gap: 5mm; justify-content: space-between; margin: 5mm 16mm 0; }
    .inv-a4 .meta-box { flex: 1; border: 1px solid var(--grid); font-size: 8.5pt; }
    .inv-a4 .meta-box h3 { margin: 0; padding: 1.2mm 3.5mm; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.05em;
        background: var(--bundle-bg); color: var(--ink); font-weight: 700; border-bottom: 1px solid var(--grid); }
    .inv-a4 .meta-box .body { padding: 2.5mm 3.5mm; min-height: 14mm; }
    .inv-a4 .meta-box .lbl { color: var(--muted); }

    /* Product table — full grid */
    .inv-a4 .table-wrap { margin: 5mm 16mm 0; }
    .inv-a4 table.items { width: 100%; border-collapse: collapse; font-size: 8.5pt;
        border: 1.5px solid var(--strong-line); table-layout: fixed; }
    .inv-a4 table.items thead th { background: var(--head-bg); color: var(--head-ink);
        border: 1px solid var(--head-bg); border-right-color: #4b5563;
        padding: 2mm 2mm; text-align: left; font-size: 8pt; font-weight: 600;
        text-transform: uppercase; letter-spacing: 0.04em; }
    .inv-a4 table.items thead th:last-child { border-right-color: var(--head-bg); }
    .inv-a4 table.items thead th.r, .inv-a4 table.items tbody td.r { text-align: right; }
    .inv-a4 table.items thead th.c, .inv-a4 table.items tbody td.c { text-align: center; }
    .inv-a4 table.items tbody td { padding: 1.8mm 2mm; border: 1px solid var(--grid); vertical-align: top; }
    .inv-a4 table.items tbody tr:nth-child(even) td { background: var(--zebra); }
    .inv-a4 table.items tbody td.sn { color: var(--muted); text-align: center; }
    .inv-a4 table.items tbody td.num { white-space: nowrap; font-variant-numeric: tabular-nums; }
    .inv-a4 table.items tr.bundle-row td { background: var(--bundle-bg); font-weight: 700; font-size: 8.5pt;
        border-top: 1.5px solid var(--strong-line); }
    .inv-a4 .line-name { font-weight: 600; overflow-wrap: anywhere; }
    .inv-a4 .line-sub { color: var(--muted); font-size: 7.5pt; }

    /* Per-page product summary */
    .inv-a4 .page-summary { margin: 3mm 16mm 5mm; padding: 2mm 3mm; border: 1px solid var(--grid); background: var(--zebra);
        display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1mm 4mm; font-size: 8.5pt; }
    .inv-a4 .page-summary strong { white-space: nowrap; }

    /* Totals */
    .inv-a4 .bottom { margin: 0 16mm; }
    .inv-a4 .totals { margin-top: 2mm; display: flex; gap: 10mm; justify-content: flex-end; align-items: flex-start; }
    .inv-a4 .totals table { border-collapse: collapse; font-size: 9pt; min-width: 80mm; border: 1px solid var(--grid); }
    .inv-a4 .totals td { padding: 1.3mm 3mm; border-bottom: 1px solid var(--line); }
    .inv-a4 .totals td.k { color: var(--muted); text-align: left; background: var(--zebra); }
    .inv-a4 .totals td.v { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .inv-a4 .totals tr.disc td.v { color: #b91c1c; }
    .inv-a4 .totals .grand td { border-top: 2px solid var(--strong-line); border-bottom: 0; background: var(--head-bg);
        color: #fff; font-size: 11.5pt; font-weight: 700; }
    .inv-a4 .totals .grand td.k { color: #fff; background: var(--head-bg); }
    .inv-a4 .amount-words { margin-top: 4mm; padding: 2mm 3mm; border: 1px solid var(--grid); font-size: 8.5pt; color: var(--muted); }
    .inv-a4 .amount-words b { color: var(--ink); }

    /* Payments */
    .inv-a4 .pay { margin-top: 5mm; border: 1px solid var(--grid); }
    .inv-a4 .pay h3 { margin: 0; padding: 1.5mm 4mm; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.05em;
        color: var(--ink); background: var(--bundle-bg); font-weight: 700; border-bottom: 1px solid var(--grid); }
    .inv-a4 .pay table { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
    .inv-a4 .pay td { padding: 1.8mm 4mm; border-bottom: 1px solid var(--line); }
    .inv-a4 .pay td.amt { text-align: right; white-space: nowrap; }
    .inv-a4 .pay .pending { color: #b45309; }
    .inv-a4 .balance-box { display: flex; justify-content: space-between; align-items: center; padding: 2.2mm 4mm;
        background: #f8fafc; font-size: 10pt; font-weight: 700; border-top: 1px solid var(--line); }

    /* Notes, sample strip, footer */
    .inv-a4 .note { margin: 5mm 16mm 0; border-top: 1px solid var(--line); padding-top: 3mm; font-size: 8pt; color: var(--muted); }
    .inv-a4 .note b { color: var(--ink); }
    .inv-a4 .sign-row { display: flex; justify-content: space-between; gap: 20mm; margin: 14mm 16mm 0; font-size: 8pt; color: var(--muted); }
    .inv-a4 .sign-row div { flex: 1; border-top: 1px solid var(--ink); padding-top: 1.5mm; text-align: center; }
    .inv-a4 .sample-strip { background: #fff7ed; border-top: 2px solid #fb923c; padding: 2.5mm 16mm; font-size: 8pt; margin-top: 5mm; }
    .inv-a4 .sample-strip p { margin: 0; color: #9a3412; }
    .inv-a4 .footer { margin: 5mm 16mm 0; border-top: 1px solid var(--line); padding-top: 2.5mm;
        text-align: center; font-size: 7.5pt; color: var(--muted); page-break-inside: avoid; }
    .inv-a4 .footer p { margin: 0; }

    .inv-a4 .page { page-break-after: always; break-after: page; }
    .inv-a4 .page.last { page-break-after: auto; break-after: auto; }
    @media print {
        @page { size: A4; margin: 0; }
        .inv-a4 { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .inv-a4 .page { position: relative; }
        .inv-a4 table.items thead { display: table-header-group; }
        .inv-a4 table.items tr { break-inside: avoid; page-break-inside: avoid; }
        .inv-a4 .header, .inv-a4 .footer { break-inside: avoid; page-break-inside: avoid; }
        .inv-a4 .footer { position: fixed; left: 16mm; right: 16mm; bottom: 5mm; margin: 0;
            background: #fff; }
        .inv-a4 .business-footer-note { display: none !important; }
    }
    /* The barcode sizes itself (InvoiceBarcode). */
</style>

<div class="inv-a4">
    <?php foreach ($pageGroups as $pageIndex => $pageGroup): ?>
    <section class="page {{ $pageIndex === array_key_last($pageGroups) ? 'last' : '' }}">
    <div class="header">
        <div class="brand">
            @if ($doc->business->logo !== null)
                <img class="logo" src="{{ $doc->business->logo }}" alt="" />
            @else
                <div class="monogram" style="background: #2563eb">{{ $doc->business->monogram() }}</div>
            @endif

            <div>
                <p class="brand-name" data-inv-bind="business_name">{{ $doc->business->displayName() }}</p>
                @if ($isPreview || $doc->business->description !== null)
                    <p class="tagline" data-inv-bind="business_description">{{ $doc->business->description }}</p>
                @endif
                @if ($isPreview || $doc->business->address !== null)
                    <p class="address" data-inv-bind="business_address">{{ $doc->business->address }}</p>
                @endif
                @if (! empty($branchAddress))
                    <p class="address">{{ $branchAddress }}</p>
                @endif
                @if ($isPreview)
                    <p class="contact" data-inv-bind="business_phone" data-inv-prefix="Tel: ">Tel: {{ $doc->business->phone }}</p>
                    <p class="contact" data-inv-bind="business_email" data-inv-prefix="Email: ">Email: {{ $doc->business->email }}</p>
                    <p class="contact" data-inv-bind="business_website" data-inv-prefix="Web: ">Web: {{ $doc->business->website }}</p>
                @else
                    @foreach ($contacts as $contact)
                        <p class="contact">{{ $contact['label'] }}: {{ $contact['value'] }}</p>
                    @endforeach
                @endif
                @if ($isPreview)
                    {{-- One line in the print, rebuilt whole by the bridge so
                         the " · " separator only shows when both sides exist. --}}
                    <p class="contact" data-inv-reg="1">
                        Reg. No: {{ $doc->business->registrationNo }} · TIN: {{ $doc->business->tin }} · VAT No: {{ $doc->business->taxRegistrationNo }}
                    </p>
                @elseif ($reg !== [])
                    <p class="contact">
                        @foreach ($reg as $line)
                            {{ $line['label'] }}: {{ $line['value'] }}@if (! $loop->last) &nbsp;·&nbsp; @endif
                        @endforeach
                    </p>
                @endif
            </div>
        </div>

        <div class="title-col">
            <p class="title" data-inv-title="1">{{ $doc->title() }}</p>
            <table class="id-box">
                @if ($doc->physicalReference !== null)
                    <tr><td class="k">Book ref</td><td>{{ $doc->physicalReference }}</td></tr>
                @endif
                <tr><td class="k">Date</td><td>{{ $doc->issuedAt }}</td></tr>
                @if (! empty($doc->meta['offlineReference']))
                    <tr><td class="k">Receipt No</td><td>{{ $doc->meta['offlineReference'] }}</td></tr>
                    @if (! empty($doc->meta['offlineSoldAt']))
                        <tr><td class="k">Sold</td><td>{{ $doc->meta['offlineSoldAt'] }}</td></tr>
                    @endif
                @endif
                <tr><td class="k">Invoice No.</td><td><b>{{ $doc->number }}</b></td></tr>
            </table>
            @if ($barcode !== '')
                <div class="barcode">{!! $barcode !!}</div>
            @endif
        </div>
    </div>

    <div class="meta">
        @if (! empty($doc->customer['isRegistered']))
            <div class="meta-box">
                <h3>Sold To</h3>
                <div class="body">
                    <p><b>{{ $doc->customer['name'] }}</b></p>
                    @if (! empty($doc->customer['address']))
                        <p>{{ $doc->customer['address'] }}</p>
                    @endif
                    @foreach (['phone' => 'Tel', 'email' => 'Email', 'nic' => 'NIC'] as $key => $label)
                        @if (! empty($doc->customer[$key]))
                            <p><span class="lbl">{{ $label }}:</span> {{ $doc->customer[$key] }}</p>
                        @endif
                    @endforeach
                </div>
            </div>

            @if (! empty($doc->customer['deliveryAddress']))
                <div class="meta-box">
                    <h3>Deliver To</h3>
                    <div class="body">
                        <p><b>{{ $doc->customer['name'] }}</b></p>
                        <p>{{ $doc->customer['deliveryAddress'] }}</p>
                    </div>
                </div>
            @endif
        @endif

        <div class="meta-box">
            <h3>Details</h3>
            <div class="body">
                @if (! empty($doc->meta['branch']))
                    <p><span class="lbl">Branch:</span> {{ $doc->meta['branch'] }}</p>
                @endif
                @if (! empty($doc->meta['rep']))
                    <p><span class="lbl">Sales rep:</span> {{ $doc->meta['rep'] }}</p>
                @endif
                @if ($doc->paymentStatus !== null)
                    <p><span class="lbl">Payment:</span> {{ $doc->paymentStatus }}</p>
                @endif
            </div>
        </div>
    </div>

    <div class="table-wrap">
        <table class="items">
            <thead>
                <tr>
                    <th class="c" style="width:7%">#</th>
                    <th style="width:42%">Description</th>
                    <th class="c" style="width:9%">Qty</th>
                    <th class="r" style="width:14%">Unit Price</th>
                    <th class="r" style="width:13%">Discount</th>
                    <th class="r" style="width:15%">Amount</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($pageGroup as $group)
                    @if ($group['bundle'] !== null)
                        <tr class="bundle-row">
                            <td colspan="6">{{ $group['bundle'] }}</td>
                        </tr>
                    @endif

                    @foreach ($group['lines'] as $line)
                        @php $sn++; @endphp
                        <tr>
                            <td class="sn">{{ $sn }}</td>
                            <td>
                                <p class="line-name">{{ $line->name }}</p>
                                @if ($line->sku !== null)
                                    <p class="line-sub">SKU {{ $line->sku }}</p>
                                @endif
                                @foreach ($line->traceLines() as $trace)
                                    <p class="line-sub">{{ $trace }}</p>
                                @endforeach
                            </td>
                            <td class="c">{{ $line->quantityLabel() }}</td>
                            <td class="r num"><span data-inv-amount="{{ $line->unitPrice }}" data-inv-symbol="1">{{ $doc->money($line->unitPrice) }}</span></td>
                            <td class="r num">
                                @if ($line->hasDiscount())
                                    {{ $line->discountLabel() }}
                                    <span class="line-sub" data-inv-amount="{{ $line->discountAmount }}" data-inv-symbol="1">{{ $doc->money($line->discountAmount) }}</span>
                                @endif
                            </td>
                            <td class="r num"><b><span data-inv-amount="{{ $line->lineTotal }}" data-inv-symbol="1">{{ $doc->money($line->lineTotal) }}</span></b></td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="page-summary">
        <span>Page {{ $pageIndex + 1 }} of {{ count($pageGroups) }} product summary</span>
        <span>Products before discounts: <strong>{{ $doc->money($pageSummaries[$pageIndex]['gross']) }}</strong></span>
        <span>Item discounts: <strong>− {{ $doc->money($pageSummaries[$pageIndex]['item_discount']) }}</strong></span>
        @if ($pageSummaries[$pageIndex]['invoice_discount'] > 0)
            <span>Allocated invoice discounts: <strong>− {{ $doc->money($pageSummaries[$pageIndex]['invoice_discount']) }}</strong></span>
        @endif
        <span>Products after discounts: <strong>{{ $doc->money($pageSummaries[$pageIndex]['gross'] - $pageSummaries[$pageIndex]['item_discount'] - $pageSummaries[$pageIndex]['invoice_discount']) }}</strong></span>
        <span>Accumulated after discounts: <strong>{{ $doc->money($pageSummaries[$pageIndex]['running_net']) }}</strong></span>
    </div>
    </section>
    <?php endforeach; ?>

    <div class="bottom">
        <div class="totals">
            <table>
                <tr>
                    <td class="k">Subtotal (gross)</td>
                    <td class="v"><span data-inv-amount="{{ $doc->grossSubtotal }}" data-inv-symbol="1">{{ $doc->money($doc->grossSubtotal) }}</span></td>
                </tr>
                @if ($doc->lineDiscountTotal > 0)
                    <tr class="disc">
                        <td class="k">Line discounts</td>
                        <td class="v">− <span data-inv-amount="{{ $doc->lineDiscountTotal }}" data-inv-symbol="1">{{ $doc->money($doc->lineDiscountTotal) }}</span></td>
                    </tr>
                @endif
                @if ($doc->invoiceDiscountTotal > 0)
                    @forelse ($doc->discountBreakdown as $discount)
                        <tr class="disc">
                            <td class="k">{{ $discount['label'] }}</td>
                            <td class="v">− <span data-inv-amount="{{ $discount['amount'] }}" data-inv-symbol="1">{{ $doc->money($discount['amount']) }}</span></td>
                        </tr>
                    @empty
                        <tr class="disc">
                            <td class="k">Invoice discount</td>
                            <td class="v">− <span data-inv-amount="{{ $doc->invoiceDiscountTotal }}" data-inv-symbol="1">{{ $doc->money($doc->invoiceDiscountTotal) }}</span></td>
                        </tr>
                    @endforelse
                @endif
                @if ($doc->hasVatBreakdown())
                    @foreach ($doc->vatBreakdown as $vat)
                        <tr>
                            <td class="k">VAT @ {{ rtrim(rtrim(number_format($vat['rate'], 2, '.', ''), '0'), '.') }}%</td>
                            <td class="v"><span data-inv-amount="{{ $vat['vat'] }}" data-inv-symbol="1">{{ $doc->money($vat['vat']) }}</span></td>
                        </tr>
                    @endforeach
                @elseif ($doc->business->vatEnabled && $doc->vatTotal > 0)
                    <tr>
                        <td class="k">VAT</td>
                        <td class="v"><span data-inv-amount="{{ $doc->vatTotal }}" data-inv-symbol="1">{{ $doc->money($doc->vatTotal) }}</span></td>
                    </tr>
                @endif
                <tr class="grand">
                    <td class="k">Total Payable</td>
                    <td class="v"><span data-inv-amount="{{ $doc->netTotal }}" data-inv-symbol="1">{{ $doc->money($doc->netTotal) }}</span></td>
                </tr>
            </table>
            @include('invoices.print.partials.exchange', ['doc' => $doc, 'wide' => true])
        </div>

        <div class="amount-words">
            Amount in words: <b>{{ $doc->amountInWords() }}</b>
        </div>

        @if ($doc->payments !== [])
            <div class="pay">
                <h3>Payments</h3>
                <table>
                    @foreach ($doc->payments as $payment)
                        <tr>
                            <td>
                                {{ $payment['method'] }}
                                @if ($payment['reference'] !== null)
                                    <span style="color:var(--muted)"> — {{ $payment['reference'] }}</span>
                                @endif
                            </td>
                            <td class="amt">
                                <span data-inv-amount="{{ $payment['amount'] }}" data-inv-symbol="1">{{ $doc->money($payment['amount']) }}</span>
                                @if ($payment['pending'])
                                    <span class="pending">(pending)</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
                <div class="balance-box">
                    <span>{{ $paidLabel }}</span>
                    <span><span data-inv-amount="{{ $doc->paidAmount }}" data-inv-symbol="1">{{ $doc->money($doc->paidAmount) }}</span></span>
                </div>
                @if ($doc->hasChangeReturned())
                    <div class="balance-box">
                        <span>Tendered</span>
                        <span><span data-inv-amount="{{ $doc->tenderedAmount }}" data-inv-symbol="1">{{ $doc->money((float) $doc->tenderedAmount) }}</span></span>
                    </div>
                    <div class="balance-box">
                        <span>Change given</span>
                        <span><span data-inv-amount="{{ $doc->changeAmount }}" data-inv-symbol="1">{{ $doc->money((float) $doc->changeAmount) }}</span></span>
                    </div>
                @endif
                @if ($showBalance)
                    <div class="balance-box">
                        <span>Balance due</span>
                        <span><span data-inv-amount="{{ $doc->balance }}" data-inv-symbol="1">{{ $doc->money($doc->balance) }}</span></span>
                    </div>
                @endif
            </div>
        @endif
    </div>

    {{-- Invoice footer --}}
    @if ($doc->business->footerNote !== null)
        <div class="note business-footer-note" style="text-align: center; border-top: 1px solid var(--line); padding-top: 3mm; margin-top: 5mm;">
            <div style="font-weight: 600;">{{ $doc->business->footerNote }}</div>
        </div>
    @endif

    {{-- Loyalty information for members --}}
    @if ($doc->loyalty !== null)
        <div class="note" style="margin-top: 4mm;">
            <b>Loyalty Points:</b>
            <ul style="margin: 2mm 0; padding-left: 4mm;">
                <li>Points earned: {{ number_format($doc->loyalty['earned'], 2) }}</li>
                @if ($doc->loyalty['balance'] !== null)
                    <li>Points balance: {{ number_format($doc->loyalty['balance'], 2) }}</li>
                @endif
                @if ($doc->loyalty['tier'] !== null)
                    <li>Member tier: {{ $doc->loyalty['tier'] }}</li>
                @endif
                @if ($doc->loyalty['expires_at'] !== null)
                    <li>Points expire: {{ $doc->loyalty['expires_at'] }}</li>
                @endif
            </ul>
        </div>
    @endif

    <div class="sign-row">
        <div>Customer signature</div>
        <div>Authorised signature</div>
    </div>

    @if ($doc->isSample)
        <div class="sample-strip">
            <p>SAMPLE — this is a worst-case example invoice shown as a live preview. Nothing on it was sold.</p>
        </div>
    @endif

    <div class="footer">
        @if ($doc->business->footerNote !== null)
            <p style="font-weight:600; margin-bottom:1mm">{{ $doc->business->footerNote }}</p>
        @endif
        <p>Software by Vellix Global &middot; Call Us: +94 77 320 8478 &middot; +94 76 375 5374</p>
    </div>
</div>
