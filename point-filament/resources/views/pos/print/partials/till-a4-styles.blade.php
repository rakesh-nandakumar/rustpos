{{--
    Styles for the A4 till reports (one session, or a date range of them).

    The same markup is rendered by the browser (print page) and by DomPDF (the
    PDF download), so this sticks to what DomPDF supports: tables for layout
    (no flex or grid), no CSS variables, and a font DomPDF ships (DejaVu Sans)
    ahead of the browser fallbacks.
--}}
<style>
    .till-a4 { color: #111827; background: #fff;
        font-family: "DejaVu Sans", "Segoe UI", Arial, sans-serif; font-size: 8.5pt; line-height: 1.4; }
    .till-a4 * { box-sizing: border-box; }
    .till-a4 p { margin: 0; }
    .till-a4 table { border-collapse: collapse; width: 100%; }
    .till-a4 td, .till-a4 th { vertical-align: top; }
    .till-a4 .r { text-align: right; }
    .till-a4 .c { text-align: center; }
    .till-a4 .b { font-weight: bold; }
    .till-a4 .muted { color: #6b7280; }
    .till-a4 .nowrap { white-space: nowrap; }

    .till-a4 .letterhead td { padding: 0; }
    .till-a4 .brand-name { font-size: 14pt; font-weight: bold; line-height: 1.2; }
    .till-a4 .brand-sub { color: #4b5563; font-size: 8pt; margin-top: 1px; }
    .till-a4 .doc-title { font-size: 15pt; font-weight: bold; letter-spacing: 0.04em; text-transform: uppercase; }
    .till-a4 .doc-sub { color: #4b5563; font-size: 8.5pt; margin-top: 2px; }
    .till-a4 .logo { max-width: 32mm; max-height: 16mm; }
    .till-a4 .rule { border-top: 2px solid #111827; margin: 4mm 0 0; height: 0; }

    .till-a4 h2 { font-size: 11pt; margin: 0; }
    .till-a4 h3 { font-size: 7.5pt; margin: 0 0 1.5mm; text-transform: uppercase; letter-spacing: 0.06em;
        color: #4b5563; font-weight: bold; }
    .till-a4 .section { margin-top: 5mm; }

    .till-a4 .session-head td { padding: 0; }
    .till-a4 .badge { display: inline-block; padding: 0.6mm 2.5mm; border: 1px solid #111827; font-size: 7.5pt;
        font-weight: bold; text-transform: uppercase; letter-spacing: 0.05em; }
    .till-a4 .badge.open { border-color: #b45309; color: #b45309; }

    .till-a4 .box { border: 1px solid #d1d5db; }
    .till-a4 .kv td { padding: 1.2mm 3mm; border-bottom: 1px solid #f3f4f6; }
    .till-a4 .kv td.k { color: #4b5563; }
    .till-a4 .kv td.v { text-align: right; white-space: nowrap; }
    .till-a4 .kv tr.total td { border-top: 1px solid #111827; font-weight: bold; }
    .till-a4 .kv tr.sub td { font-size: 7.5pt; color: #4b5563; padding-top: 0.5mm; padding-bottom: 0.5mm; }
    .till-a4 .kv tr.sub td.k { padding-left: 6mm; }

    .till-a4 .info td { padding: 1mm 3mm 1mm 0; width: 25%; }
    .till-a4 .info .lbl { color: #6b7280; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.04em; }

    .till-a4 td.col { width: 48%; padding: 0; }
    .till-a4 td.col-gap { width: 4%; padding: 0; }

    .till-a4 .variance { margin-top: 2mm; padding: 2mm 3mm; border: 1px solid #111827; }
    .till-a4 .variance.short { border-color: #b91c1c; color: #b91c1c; }
    .till-a4 .variance.over { border-color: #b45309; color: #b45309; }
    .till-a4 .note { margin-top: 1.5mm; font-size: 7.5pt; color: #374151; }

    .till-a4 table.grid { font-size: 7.5pt; }
    .till-a4 table.grid thead th { border-top: 1.5px solid #111827; border-bottom: 1px solid #111827;
        padding: 1.5mm 1.5mm; text-align: left; font-size: 7pt; text-transform: uppercase; letter-spacing: 0.04em; }
    .till-a4 table.grid thead th.r { text-align: right; }
    .till-a4 table.grid td { padding: 1.2mm 1.5mm; border-bottom: 1px solid #e5e7eb; }
    .till-a4 table.grid tr.event td { background: #f3f4f6; font-weight: bold; }
    .till-a4 table.grid tr.totals td { border-top: 1.5px solid #111827; border-bottom: 0; font-weight: bold; }
    .till-a4 .neg { color: #b91c1c; }
    .till-a4 .pos { color: #047857; }

    .till-a4 .signatures { margin-top: 12mm; }
    .till-a4 .signatures td { width: 45%; padding: 0; }
    .till-a4 .signatures td.gap { width: 10%; }
    .till-a4 .signatures .line { border-top: 1px solid #111827; padding-top: 1mm; font-size: 7.5pt; color: #4b5563; }

    .till-a4 .footer { margin-top: 6mm; font-size: 7pt; color: #6b7280; }
    .till-a4 .page-break { page-break-before: always; }
    .till-a4 .avoid-break { page-break-inside: avoid; }
</style>
