@php
    $trend = $profit['trend'];
    $colors = ['#3b82f6', '#f97316', '#0d9488'];
    $axis = fn ($v) => ($v < 0 ? '−' : '').(abs($v) >= 1000000 ? number_format(abs($v) / 1000000, 1).'m' : (abs($v) >= 1000 ? number_format(abs($v) / 1000, 1).'k' : number_format(abs($v), 0)));
@endphp
<section class="profit-card" x-data="{ visible: [true, true, true] }">
    <div class="profit-card-heading"><div><p class="profit-eyebrow">PERFORMANCE OVER TIME</p><h3>{{ $profit['kind'] === 'net' ? 'Monthly Net Profit' : 'Daily Gross Profit' }}</h3></div></div>
    <div class="profit-chart-legend">
        @foreach ($trend['datasets'] as $index => $dataset)
            <button type="button" x-on:click="visible[{{ $index }}] = ! visible[{{ $index }}]" :aria-pressed="visible[{{ $index }}]" :class="{ 'profit-series-muted': ! visible[{{ $index }}] }"><i style="background: {{ $colors[$index] }}"></i>{{ $dataset['label'] }}</button>
        @endforeach
    </div>
    @if ($trend['count'] > 0)
        <div class="profit-chart-scroll"><svg viewBox="0 0 640 226" class="profit-trend-svg" role="img" aria-label="Sales, COGS and profit trend. Negative values represent losses or net return credits.">
            @foreach ($trend['ticks'] as $tick)<line x1="62" x2="610" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" class="profit-grid-line"/><text x="53" y="{{ $tick['y'] + 4 }}" text-anchor="end" class="profit-axis-text">{{ $axis($tick['value']) }}</text>@endforeach
            <line x1="62" x2="610" y1="{{ $trend['zero'] }}" y2="{{ $trend['zero'] }}" class="profit-zero-line" />
            @foreach ($trend['datasets'] as $index => $dataset)
                <g x-show="visible[{{ $index }}]">
                    <polyline points="{{ collect($dataset['points'])->map(fn ($p) => $p['x'].','.$p['y'])->implode(' ') }}" fill="none" stroke="{{ $colors[$index] }}" stroke-width="2.5" stroke-linejoin="round" />
                    @foreach ($dataset['points'] as $point)<circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="3.5" fill="{{ $colors[$index] }}" tabindex="0" aria-label="{{ $dataset['label'].' '.$point['label'].': '.$money($point['value']) }}"><title>{{ $dataset['label'].' · '.$point['label'].' · '.$money($point['value']) }}</title></circle>@endforeach
                </g>
            @endforeach
            @foreach ($trend['datasets'][0]['points'] as $index => $point)
                @if ($index % max(1, (int) ceil($trend['count'] / 5)) === 0 || $loop->last)<text x="{{ $point['x'] }}" y="213" text-anchor="middle" class="profit-axis-text">{{ $point['label'] }}</text>@endif
            @endforeach
        </svg></div>
    @else
        <p class="profit-empty">No sales or returns in this period.</p>
    @endif
    <p class="profit-footnote">Toggle a legend to compare series; hover a point for its value. Long daily ranges are grouped by month. Values are in {{ $currency }}.</p>
</section>
