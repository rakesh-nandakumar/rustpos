<article class="spm-alert-card spm-alert-card--{{ $cheque['tone'] }}">
    <div class="spm-alert-card-top">
        <div>
            <div class="spm-alert-supplier" title="{{ $cheque['supplier'] }}">{{ $cheque['supplier'] }}</div>
            <div class="spm-alert-number">{{ $cheque['payment_number'] }}</div>
        </div>
        <span class="spm-alert-badge">{{ $cheque['badge'] }}</span>
    </div>
    <div class="spm-alert-card-meta">
        <div class="spm-alert-details">{{ $cheque['details'] ?: 'Cheque details not recorded' }}</div>
        <div class="spm-alert-amount">{{ $cheque['amount'] }}</div>
    </div>
    <div class="spm-alert-maturity">Maturity: {{ $cheque['maturity_date'] }}</div>
</article>
