{{-- A GRN line's cost breakdown, on the GRN's own page (see ViewGrn). --}}
@php
    $state = $getState();
@endphp
@if (is_array($state))
    @include('filament.partials.cost-breakdown', ['breakdown' => $state['breakdown'], 'currency' => $state['currency']])
@endif
