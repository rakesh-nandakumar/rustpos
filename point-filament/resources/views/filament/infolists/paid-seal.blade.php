{{--
    The ink PAID seal inside the Filament invoice view. Renders the exact same
    shared partial the A4 and 80mm print layouts use, so what the cashier sees
    on screen is what comes out of the printer.
--}}
@php
    $record = $getRecord();
@endphp

<div style="display: flex; justify-content: center; padding: 1rem 0 .25rem;">
    <div style="width: 240px; max-width: 100%;">
        @include('invoices.print.partials.paid-seal', [
            // A legacy invoice keyed in without a time sits at 00:00:00 — show the date alone.
            'sealDate' => $record->created_at === null
                ? ''
                : ($record->is_legacy && $record->created_at->format('H:i:s') === '00:00:00'
                    ? $record->created_at->format('d M Y')
                    : $record->created_at->format('d M Y, H:i')),
        ])
    </div>
</div>