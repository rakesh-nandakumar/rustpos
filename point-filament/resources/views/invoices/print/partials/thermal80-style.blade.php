{{--
    The 80mm thermal receipt's stylesheet, shared by the real receipt
    (invoices.print.thermal80) and the provisional one a terminal builds in the
    browser while a sale is waiting for the server (PosOutbox). One copy, so the
    receipt a customer is handed at a dead connection looks like the one they
    would have been handed at a live one.
--}}
<style>
    .inv-80 { width: 72mm; margin: 0 auto; background: #fff; color: #000;
        font-family: "Cascadia Mono", "DejaVu Sans Mono", "Liberation Mono", Consolas, monospace;
        font-size: 8.5pt; line-height: 1.35; padding: 3mm 2mm 6mm; }
    .inv-80 * { box-sizing: border-box; }
    .inv-80 p { margin: 0; }
    .inv-80 .c { text-align: center; }
    .inv-80 .r { text-align: right; }
    .inv-80 .b { font-weight: 700; }
    .inv-80 .logo { display: block; margin: 0 auto 2mm; max-width: 34mm; max-height: 16mm; object-fit: contain;
        filter: grayscale(1) contrast(1.4); }
    .inv-80 .shop { font-size: 11pt; font-weight: 700; line-height: 1.2; }
    .inv-80 .tagline { font-size: 7.5pt; }
    .inv-80 .small { font-size: 7.5pt; }
    .inv-80 .rule { border-top: 1px dashed #000; margin: 0; }
    .inv-80 .rule-solid { border-top: 1px solid #000; margin: 2mm 0; }
    .inv-80 .kv { display: flex; justify-content: space-between; gap: 4mm; }
    .inv-80 .kv span:last-child { text-align: right; white-space: nowrap; }
    .inv-80 .item { margin-top: 1.5mm; }
    .inv-80 .item-name { font-weight: 700; word-break: break-word; }
    .inv-80 .item-sub { font-size: 7pt; padding-left: 2mm; }
    .inv-80 .grand { font-size: 11pt; font-weight: 700; }
    .inv-80 .note { font-size: 7pt; margin-top: 2mm; }
    .inv-80 .sample { margin-top: 3mm; border: 1px dashed #000; padding: 1.5mm; font-size: 7pt; text-align: center; }
    .inv-80 .barcode { margin: 0; text-align: center; }
    /* The barcode sizes itself (InvoiceBarcode). */
</style>
