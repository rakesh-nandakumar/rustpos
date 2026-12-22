<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 10px; color: #111827; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        .meta { color: #6b7280; margin: 0 0 12px; font-size: 9px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #e5e7eb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #f9fafb; font-weight: bold; }
        tr:nth-child(even) td { background: #fafafa; }
        .summary { margin: 0 0 12px; padding: 8px 10px; border: 1px solid #e5e7eb; background: #f9fafb; }
        .summary strong { display: inline-block; margin-right: 18px; font-size: 10px; }
        .export-section { margin-top: 18px; }
        .export-section h2 { font-size: 13px; margin: 0 0 6px; }
        .profit-negative { color: #b91c1c; }
        .profit-statement { margin-bottom: 18px; }
        .profit-statement td:last-child { text-align: right; width: 25%; }
        .profit-statement small { display: block; color: #64748b; font-size: 8px; margin-top: 3px; }
        .profit-statement .profit-detail td { padding-left: 20px; font-size: 9px; }
        .profit-statement .profit-subtotal td { font-weight: bold; border-top: 2px solid #94a3b8; }
        .profit-statement .profit-result td { font-weight: bold; border-bottom: 3px double #0f172a; background: #eff6ff; }
        .profit-statement tr { page-break-inside: avoid; }
        @if (! empty($profit)) body { font-family: 'DejaVu Sans', sans-serif; } @endif
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="meta">Generated {{ $generatedAt }} · Period: {{ $period }} · {{ count($rows) }} {{ str('row')->plural(count($rows)) }}</p>

    @if (! empty($profit))
        <h2>{{ $profit['title'] }} Statement · {{ $profit['estimated'] ? 'Estimated / Provisional' : 'Recorded costs verified' }}</h2>
        @include('filament.pages.reports.profit-statement', ['profit' => $profit])
        <p>Amounts exclude VAT. Parentheses indicate deductions or losses. COGS detail lines are included in the COGS total and are not additional deductions. N/A indicates no meaningful positive base; cost shares also require non-negative components.</p>
        <table style="margin-bottom: 18px;">
            <thead><tr><th>Financial measure</th><th>Result</th><th>Calculation</th></tr></thead>
            <tbody>@foreach ($profit['metrics'] as $metric)
                <tr><td>{{ $metric['label'] }}</td><td @class(['profit-negative' => $metric['value'] !== null && $metric['value'] < 0])>{{ \App\Support\Reports\ProfitPresentation::measure($metric['value'], $metric['unit']) }}</td><td>{{ $metric['formula'] }}</td></tr>
            @endforeach</tbody>
        </table>
        @foreach ($profit['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach
        <h2>Report detail</h2>
    @elseif (count($summary))
        <div class="summary">
            @foreach ($summary as $label => $value)
                <strong>{{ $label }}: {{ $value }}</strong>
            @endforeach
        </div>
    @endif

    <table>
        <thead>
            <tr>
                @foreach ($headings as $heading)
                    <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $cellKey => $cell)
                        @php
                            $isProfitNumber = ! empty($profit) && in_array($cellKey, ['net_sales', 'cogs', 'verified_cogs', 'assumed_cogs', 'gross_profit', 'gross_margin', 'amount'], true) && is_numeric($cell);
                            $displayValue = $isProfitNumber && in_array($cellKey, ['cogs', 'verified_cogs', 'assumed_cogs'], true) ? -(float) $cell : $cell;
                        @endphp
                        <td @class(['profit-negative' => $isProfitNumber && $displayValue < 0])>{{ $isProfitNumber ? \App\Support\Reports\ProfitPresentation::amount((float) $displayValue) : $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($headings) }}">No records.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @foreach ($sections as $section)
        <div class="export-section">
            <h2>{{ $section['title'] }}</h2>
            @if (! empty($section['description']))
                <p>{{ $section['description'] }}</p>
            @endif
            <table>
                <thead>
                    <tr>
                        @foreach ($section['columns'] as $heading)
                            <th>{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($section['rows'] as $sectionRow)
                        <tr>
                            @foreach ($section['columns'] as $column => $heading)
                                <td>{{ $sectionRow[$column] ?? '' }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($section['columns']) }}">No records.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach
</body>
</html>
