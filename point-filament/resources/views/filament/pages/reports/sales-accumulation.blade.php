<div class="overflow-x-auto">
    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
        Recorded Expenses / Cash-outs totals Expenses and manual till cash-outs. Supplier Payments stay in the outflow details and are totaled separately; the same transaction entered in multiple places may be counted more than once.
    </p>
    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
        Net Profit / Loss subtracts Recorded Expenses / Cash-outs from Gross Profit / Loss. Supplier Payments are excluded from that subtotal and from this calculation.
    </p>
    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
        Payments and outstanding balances reflect the current status of invoices grouped by sale date, not daily collections. Payment amounts can include VAT and non-cash tenders. Pending and voided payments are excluded; returns are not deducted. A split payment counts the sale under each method.
    </p>
    <table class="w-full text-left text-sm">
        <thead class="bg-gray-50 text-gray-700 dark:bg-white/5 dark:text-gray-200">
            <tr>
                <th scope="col" class="p-3">Period</th>
                <th scope="col" class="p-3">Net Sales</th>
                <th scope="col" class="p-3">Total Cost</th>
                <th scope="col" class="p-3">Gross Profit / Loss</th>
                <th scope="col" class="p-3">Recorded Expenses / Cash-outs</th>
                <th scope="col" class="p-3">Supplier Payments</th>
                <th scope="col" class="p-3">Net Profit / Loss</th>
                <th scope="col" class="p-3">Invoices</th>
                <th scope="col" class="p-3">Pieces Sold</th>
            </tr>
        </thead>
        @forelse ($days as $date => $day)
            <tbody class="border-t-2 border-primary-300 dark:border-primary-500/50">
                <tr class="bg-primary-50 align-top text-gray-800 dark:bg-primary-500/15 dark:text-gray-100">
                    <th scope="row" class="p-3 font-semibold whitespace-nowrap">{{ $date }}</th>
                    <td class="p-3 whitespace-nowrap">{{ number_format($day['net_sales'], 2) }}</td>
                    <td class="p-3 whitespace-nowrap">{{ number_format($day['cogs'], 2) }}</td>
                    <td @class([
                        'p-3 whitespace-nowrap font-semibold',
                        'text-green-600 dark:text-green-400' => $day['gross_profit'] > 0,
                        'text-red-600 dark:text-red-400' => $day['gross_profit'] < 0,
                    ])>
                        {{ number_format($day['gross_profit'], 2) }}
                        @if ($day['estimated']) <span class="text-amber-600 dark:text-amber-400">(Estimated)</span> @endif
                    </td>
                    <td class="p-3 whitespace-nowrap">{{ number_format($day['expense_total'], 2) }}</td>
                    <td class="p-3 whitespace-nowrap">{{ number_format($day['supplier_payment_total'], 2) }}</td>
                    <td @class([
                        'p-3 whitespace-nowrap font-semibold',
                        'text-green-600 dark:text-green-400' => $day['net_profit'] > 0,
                        'text-red-600 dark:text-red-400' => $day['net_profit'] < 0,
                    ])>{{ number_format($day['net_profit'], 2) }}</td>
                    <td class="p-3">{{ $day['invoice_count'] }}</td>
                    <td class="p-3 whitespace-nowrap">{{ \App\Support\Quantity::format($day['pieces_sold'], null) }}</td>
                </tr>
                <tr class="text-gray-700 dark:text-gray-200">
                    <td colspan="9" class="space-y-3 p-3">
                        <div>
                            <span class="font-medium">Payments:</span>
                            @forelse ($day['payment_methods'] as $method)
                                <span class="inline-block mr-4">{{ $method['name'] }} · {{ $method['sales'] }} {{ $method['sales'] === 1 ? 'sale' : 'sales' }} · Rs. {{ number_format($method['amount'], 2) }}</span>
                            @empty
                                <span>No approved payments</span>
                            @endforelse
                            <span class="inline-block mr-4">Total paid: Rs. {{ number_format(array_sum(array_column($day['payment_methods'], 'amount')), 2) }}</span>
                            <span class="inline-block">Outstanding: Rs. {{ number_format($day['outstanding'], 2) }}</span>
                        </div>
                        @if ($grouping !== 'monthly')
                            @if (count($day['products']))
                                <details class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-gray-800/50">
                                    <summary class="cursor-pointer font-medium text-primary-600 dark:text-primary-400">View {{ count($day['products']) }} {{ count($day['products']) === 1 ? 'product line' : 'product lines' }} for {{ $date }}</summary>
                                    <div class="mt-2 max-h-80 overflow-auto">
                                        <table aria-label="Products for {{ $date }}" class="w-full min-w-[640px] text-left text-sm">
                                            <thead class="bg-white text-gray-700 dark:bg-white/5 dark:text-gray-200">
                                                <tr>
                                                    <th scope="col" class="p-2">Product</th>
                                                    <th scope="col" class="p-2">Barcode</th>
                                                    <th scope="col" class="p-2">Attributes</th>
                                                    <th scope="col" class="p-2">Unit</th>
                                                    <th scope="col" class="p-2">Sold</th>
                                                    <th scope="col" class="p-2">Returned</th>
                                                </tr>
                                            </thead>
                                            <tbody data-sales-variants class="divide-y divide-gray-200 dark:divide-white/10">
                                                @foreach ($day['products'] as $product)
                                                    <tr>
                                                        <td class="p-2">{{ $product['product'] }}</td>
                                                        <td class="p-2">{{ $product['barcode'] ?: '—' }}</td>
                                                        <td class="p-2">{{ $product['attributes'] ?: '—' }}</td>
                                                        <td class="p-2">{{ $product['unit'] ?: '—' }}</td>
                                                        <td class="p-2">{{ \App\Support\Quantity::format($product['sold'], null) }}</td>
                                                        <td class="p-2">{{ \App\Support\Quantity::format($product['returned'], null) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                            @else
                                No product details recorded
                            @endif
                        @endif
                        @if (count($day['expenses']))
                            <details class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-gray-800/50">
                                <summary class="cursor-pointer font-medium text-primary-600 dark:text-primary-400">View {{ count($day['expenses']) }} recorded {{ count($day['expenses']) === 1 ? 'outflow' : 'outflows' }} for {{ $date }} — Expenses / Cash-outs: {{ number_format($day['expense_total'], 2) }}; Supplier Payments: {{ number_format($day['supplier_payment_total'], 2) }}; All outflows: {{ number_format($day['expense_total'] + $day['supplier_payment_total'], 2) }}</summary>
                                <div class="mt-2 max-h-80 overflow-auto">
                                    <table aria-label="Recorded expenses and cash-outs for {{ $date }}" class="w-full min-w-[900px] text-left text-sm">
                                        <thead class="bg-white text-gray-700 dark:bg-white/5 dark:text-gray-200">
                                            <tr>
                                                @if ($grouping !== 'daily')
                                                    <th scope="col" class="p-2">Date</th>
                                                @endif
                                                <th scope="col" class="p-2">Source</th>
                                                <th scope="col" class="p-2">Details</th>
                                                <th scope="col" class="p-2">Reference</th>
                                                <th scope="col" class="p-2">Status</th>
                                                <th scope="col" class="p-2">Payment method / till</th>
                                                <th scope="col" class="p-2">Branch</th>
                                                <th scope="col" class="p-2">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody data-day-book-expenses class="divide-y divide-gray-200 dark:divide-white/10">
                                            @foreach ($day['expenses'] as $expense)
                                                <tr>
                                                    @if ($grouping !== 'daily')
                                                        <td class="p-2 whitespace-nowrap">{{ $expense['date'] }}</td>
                                                    @endif
                                                    <td class="p-2">{{ $expense['source'] }}</td>
                                                    <td class="p-2">{{ $expense['details'] ?: '—' }}</td>
                                                    <td class="p-2">{{ $expense['reference'] }}</td>
                                                    <td class="p-2">{{ $expense['status'] }}</td>
                                                    <td class="p-2">{{ $expense['method'] }}</td>
                                                    <td class="p-2">{{ $expense['branch'] }}</td>
                                                    <td class="p-2 whitespace-nowrap">{{ number_format($expense['amount'], 2) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @else
                            No recorded expenses or cash-outs
                        @endif
                        @if (isset($day['cash_outs_accumulated']) && count($day['cash_outs_accumulated']))
                            <details class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-gray-800/50">
                                <summary class="cursor-pointer font-medium text-primary-600 dark:text-primary-400">View cash-outs accumulated by note for {{ $date }}</summary>
                                <div class="mt-2 max-h-80 overflow-auto">
                                    <table aria-label="Cash-outs accumulated by note for {{ $date }}" class="w-full min-w-[400px] text-left text-sm">
                                        <thead class="bg-white text-gray-700 dark:bg-white/5 dark:text-gray-200">
                                            <tr>
                                                <th scope="col" class="p-2">Note / Details</th>
                                                <th scope="col" class="p-2">Total Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                            @foreach ($day['cash_outs_accumulated'] as $note => $total)
                                                <tr>
                                                    <td class="p-2">{{ $note }}</td>
                                                    <td class="p-2 whitespace-nowrap">{{ number_format($total, 2) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endif
                    </td>
                </tr>
            </tbody>
        @empty
            <tbody>
                <tr><td colspan="9" class="p-6 text-center text-gray-500">No sales, returns, or recorded expenses.</td></tr>
            </tbody>
        @endforelse
    </table>
</div>
