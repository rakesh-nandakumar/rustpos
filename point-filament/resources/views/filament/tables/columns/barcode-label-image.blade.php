@php
    $label = $getRecord();
@endphp

<img
    src="{{ route('barcode-labels.image', ['barcodeLabel' => $label, 'format' => 'svg']) }}"
    alt="{{ $label->code }}"
    title="{{ $label->code }}"
    style="height: 2.25rem; width: auto; display: block;"
>
