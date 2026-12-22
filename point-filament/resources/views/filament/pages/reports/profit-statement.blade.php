<table class="profit-statement" aria-label="{{ $profit['title'] }} calculation statement">
    <thead><tr><th scope="col">Income &amp; deductions</th><th scope="col">Amount · {{ app(\App\Services\CurrentContext::class)->currencyCode() }}</th></tr></thead>
    <tbody>
        @foreach ($profit['statement'] as $row)
            <tr class="profit-{{ $row['kind'] }}">
                <td>
                    <span>{{ $row['label'] }}</span>
                    <small>{{ $row['formula'] }}</small>
                    @if ($row['components'] !== [])
                        <small class="profit-equation">@foreach ($row['components'] as $component)@if (! $loop->first) + @endif<span @class(['profit-negative' => $component < 0])>{{ \App\Support\Reports\ProfitPresentation::amount($component) }}</span>@endforeach = <span @class(['profit-negative' => $row['amount'] < 0])>{{ \App\Support\Reports\ProfitPresentation::amount($row['amount']) }}</span></small>
                    @endif
                </td>
                <td @class(['profit-negative' => $row['amount'] < 0 || ($row['deduction'] && $row['amount'] == 0)])>
                    {{ \App\Support\Reports\ProfitPresentation::amount($row['amount'], $row['deduction']) }}
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
