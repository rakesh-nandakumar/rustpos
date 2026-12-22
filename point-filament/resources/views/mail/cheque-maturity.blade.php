@php /** @var \App\Models\Sales\Transaction $txn */ @endphp
<!doctype html>
<html><body style="font-family:Arial,sans-serif;color:#222;">
    <p>Dear {{ $customer->business_name ?? 'Customer' }},</p>

    <p>This is a reminder that your cheque
        <strong>{{ $txn->cheque_number }}</strong>
        for <strong>Rs. {{ number_format((float) $txn->amount, 2) }}</strong>
        issued to <strong>Vellix Point</strong>
        is due for clearance on <strong>{{ optional($txn->cheque_date)->format('d M Y') }}</strong>.
    </p>

    @if($invoiceRefs)
        <p>This cheque settles invoice(s): <strong>{{ $invoiceRefs }}</strong>.</p>
    @endif

    <p>Please ensure sufficient funds are available.</p>

    <p>For queries, contact us at info@leomotorparts.com.</p>

    <p>— Vellix Point</p>
</body></html>
