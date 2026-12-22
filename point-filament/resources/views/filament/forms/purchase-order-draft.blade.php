{{--
    Draft keeper for the purchase order create form — see items-draft.blade.php.
    The AI Recommendations hand-off link (?ai=1) opens the form pre-filled, so a
    draft left over from earlier must not be restored over it.
--}}
@include('filament.forms.items-draft', [
    'surface' => 'purchase-order.create',
    'skipRestore' => request()->query('ai') === '1',
])
