@php $barMax = max([1, ...array_map('abs', array_values($chartValues))]); @endphp
<section class="profit-card">
    <div class="profit-card-heading"><div><p class="profit-eyebrow">PERFORMANCE DRIVERS</p><h3>{{ $chartTitle }}</h3></div></div>
    <div class="profit-bars" role="img" aria-label="{{ $chartTitle }}. Deductions and losses are shown in red parentheses.">
        @forelse ($chartValues as $label => $value)
            <div class="profit-bar-row"><div><span>{{ $label }}</span><strong @class(['profit-negative' => $value < 0])>{{ $money($value) }}</strong></div><div class="profit-bar-track"><i class="{{ $value < 0 ? 'profit-bar-negative' : 'profit-bar-positive' }}" style="width: {{ abs($value) / $barMax * 100 }}%"></i></div></div>
        @empty<p class="profit-empty">No recorded entries in this period.</p>@endforelse
    </div>
    <p class="profit-footnote">{{ $chartNote }}</p>
</section>
