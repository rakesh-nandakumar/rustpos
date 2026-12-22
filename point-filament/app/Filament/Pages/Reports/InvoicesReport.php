<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\ProvidesInvoiceViewModal;
use App\Filament\Support\ReportDateRange;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Customers\Customer;
use App\Models\Lookups\Status;
use App\Models\People\Employee;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use App\Services\VatSettings;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Comprehensive Invoice Report - Shows invoice-level and item-level data.
 * Includes filters for date, branch, customer, payment status, order status, salesperson, category, and product.
 * Toggle between Invoice View (summary) and Item View (line-item details).
 */
class InvoicesReport extends ReportPage
{
    use ProvidesInvoiceViewModal;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Invoice Report';

    protected static ?string $slug = 'reports/invoices';

    protected static ?string $title = 'Invoice Report';

    public string $viewMode = 'invoice'; // 'invoice' or 'item'

    public static function moduleKey(): string
    {
        return 'reports_invoices';
    }

    public function csvFilename(): string
    {
        return $this->viewMode === 'invoice' ? 'invoices-report.csv' : 'invoice-items-report.csv';
    }

    public function columns(): array
    {
        if ($this->viewMode === 'invoice') {
            $columns = [
                'date' => 'Date',
                'reference' => 'Invoice #',
                'branch' => 'Branch',
                'customer' => 'Customer',
                'subtotal' => 'Subtotal',
                'discount' => 'Discount',
                'vat' => app(VatSettings::class)->enabled() ? 'VAT' : null,
                'total' => 'Total',
                'paid' => 'Paid',
                'balance' => 'Balance',
                'payment_status' => 'Payment Status',
                'order_status' => 'Order Status',
                'channel' => 'Channel',
            ];

            if (app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser()) {
                $columns['ta'] = 'Archived';
            }

            return array_filter($columns);
        }

        // Item view columns
        return [
            'date' => 'Date',
            'invoice_number' => 'Invoice #',
            'branch' => 'Branch',
            'customer' => 'Customer',
            'product' => 'Product',
            'sku' => 'SKU',
            'barcode' => 'Barcode',
            'quantity' => 'Quantity',
            'unit_price' => 'Unit Price',
            'discount' => 'Discount',
            'vat' => 'VAT',
            'line_total' => 'Line Total',
            'status' => 'Status',
        ];
    }

    public function reportDescription(): string
    {
        return $this->viewMode === 'invoice'
            ? 'This report lists every invoice in the period you choose — the customer, the breakdown of the amount (subtotal, discount, tax and final total), what has been paid and what is still owed. Use the date range and filters to narrow the list.'
            : 'This report shows detailed line-item information for all invoices. It displays each item sold with product name, SKU, barcode, quantity, unit price, discount, VAT, and line total. Use the date range and filters to narrow the list.';
    }

    public function columnLegend(): array
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        if ($this->viewMode === 'invoice') {
            $legend = [
                'date' => 'The day the invoice was created.',
                'reference' => 'The invoice number.',
                'customer' => 'The customer the invoice is made out to.',
                'subtotal' => 'The price of everything on the invoice, before any discount or tax.',
                'discount' => 'The discount taken off the invoice.',
                'vat' => app(VatSettings::class)->enabled()
                    ? 'The tax charged on this invoice.'
                    : null,
                'total' => 'The final invoice amount: subtotal minus discount, plus tax.',
                'paid' => 'How much of the invoice has been paid so far.',
                'balance' => 'How much of the invoice is still unpaid.',
                'payment_status' => 'Where the invoice stands for payment — for example paid, part-paid or unpaid.',
                'order_status' => 'Where the order stands — for example fulfilled or cancelled.',
                'channel' => 'Where the sale came from, for example the counter or an online order.',
            ];

            if ($isTaUser) {
                $legend['ta'] = 'Whether this is an archived invoice (Yes) or a normal invoice (No).';
            }

            return array_filter($legend);
        }

        return [
            'date' => 'The date the invoice was created.',
            'invoice_number' => 'The unique invoice number.',
            'customer' => 'The customer who made the purchase (Walk-in if no customer).',
            'product' => 'The product name.',
            'sku' => 'The product SKU.',
            'barcode' => 'The product barcode.',
            'quantity' => 'The quantity sold.',
            'unit_price' => 'The price per unit before discount.',
            'discount' => 'The discount amount for this line item.',
            'vat' => 'The VAT/tax amount for this line item.',
            'line_total' => 'The total for this line (quantity × unit price - discount + VAT).',
            'status' => 'The payment status of the invoice (e.g., Paid, Part-paid, Unpaid).',
        ];
    }

    protected function reportQuery(): Builder
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        if ($this->viewMode === 'invoice') {
            $query = Invoice::query()
                ->when($this->branchFilter(), fn ($q, $branchId) => $q->where('branch_id', $branchId))
                ->with(['customer:id,business_name', 'branch:id,name', 'paymentStatus:id,code,name', 'orderStatus:id,code,name', 'creator:id,name'])
                ->orderByDesc('created_at');

            if ($isTaUser) {
                $query->where('is_ta_invoice', false);
            }

            return $query;
        }

        // Item view query
        $query = InvoiceItem::query()
            ->when($this->branchFilter(), fn ($q, $branchId) => $q->whereHas('invoice', fn ($query) => $query->where('branch_id', $branchId)))
            ->with([
                'invoice:id,invoice_number,customer_id,created_at,balance,payment_status_id,is_ta_invoice',
                'invoice.customer:id,business_name',
                'invoice.branch:id,name',
                'invoice.paymentStatus:id,code,name',
                'product:id,name,sku,barcode',
            ])
            ->orderByDesc('created_at');

        if ($isTaUser) {
            $query->whereHas('invoice', fn ($q) => $q->where('is_ta_invoice', false));
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        $filters = [
            ReportDateRange::filter('created_at', allowAll: true),
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(function () {
                    $branches = Branch::query()->orderBy('name')->get(['id', 'name']);
                    $options = ['all' => 'All branches'];
                    foreach ($branches as $branch) {
                        $options[$branch->id] = $branch->name;
                    }

                    return $options;
                })
                ->default('all')
                ->query(fn (Builder $query): Builder => $query),
        ];

        $filters[] = TillFilter::make(fn (Builder $query, int $till) => $this->viewMode === 'invoice'
            ? $query->where('till_id', $till)
            : $query->whereIn('invoice_id', TillFilter::invoiceIds($till)));

        if ($isTaUser) {
            $filters[] = SelectFilter::make('ta')
                ->label('Archived Invoice')
                ->options([
                    'ta' => 'Archived invoices only',
                    'normal' => 'Normal invoices only',
                ])
                ->query(fn (Builder $query, array $data): Builder => $query->when(
                    $data['value'] ?? null,
                    fn (Builder $q, $value) => match ($value) {
                        'ta' => $q->where('is_ta_invoice', true),
                        'normal' => $q->where('is_ta_invoice', false),
                        default => $q,
                    },
                ));
        }

        $filters[] = SelectFilter::make('payment_status')
            ->label('Invoice Payment Status')
            ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_PAYMENT))
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $q, $code) => $q->when(
                    $this->viewMode === 'invoice',
                    fn (Builder $q) => $q->whereHas('paymentStatus', fn (Builder $s) => $s->where('code', $code)),
                    fn (Builder $q) => $q->whereHas('invoice', fn (Builder $s) => $s->whereHas('paymentStatus', fn (Builder $p) => $p->where('code', $code))),
                ),
            ));

        $filters[] = SelectFilter::make('order_status')
            ->label('Order Status')
            ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_ORDER))
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $q, $code) => $q->when(
                    $this->viewMode === 'invoice',
                    fn (Builder $q) => $q->whereHas('orderStatus', fn (Builder $s) => $s->where('code', $code)),
                    fn (Builder $q) => $q->whereHas('invoice', fn (Builder $s) => $s->whereHas('orderStatus', fn (Builder $p) => $p->where('code', $code))),
                ),
            ));

        $filters[] = SelectFilter::make('customer')
            ->label('Customer')
            ->options(Customer::query()->pluck('business_name', 'id')->toArray())
            ->searchable()
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $q, $customerId) => $q->when(
                    $this->viewMode === 'invoice',
                    fn (Builder $q) => $q->where('customer_id', $customerId),
                    fn (Builder $q) => $q->whereHas('invoice', fn (Builder $s) => $s->where('customer_id', $customerId)),
                ),
            ));

        $filters[] = SelectFilter::make('salesperson')
            ->label('Salesperson')
            ->visible(fn (): bool => Employee::tenantHasEmployees())
            ->options(Employee::options())
            ->searchable()
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $q, $salespersonId) => $q->when(
                    $this->viewMode === 'invoice',
                    fn (Builder $q) => $q->where('created_by', $salespersonId),
                    fn (Builder $q) => $q->whereHas('invoice', fn (Builder $s) => $s->where('created_by', $salespersonId)),
                ),
            ));

        $filters[] = Filter::make('invoice_number')
            ->label('Invoice Number')
            ->form([
                TextInput::make('invoice_number')
                    ->label('Invoice Number')
                    ->placeholder('Search by invoice number'),
            ])
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['invoice_number'] ?? null,
                fn (Builder $q, $invoiceNumber) => $q->when(
                    $this->viewMode === 'invoice',
                    fn (Builder $q) => $q->where('invoice_number', 'like', "%{$invoiceNumber}%"),
                    fn (Builder $q) => $q->whereHas('invoice', fn (Builder $s) => $s->where('invoice_number', 'like', "%{$invoiceNumber}%")),
                ),
            ));

        return $filters;
    }

    public function table(Table $table): Table
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        if ($this->viewMode === 'invoice') {
            $columns = [
                TextColumn::make('created_at')->label('Date')->date()->sortable(),
                TextColumn::make('invoice_number')->label('Invoice #')->searchable()->sortable(),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—')->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->placeholder('Walk-in')->searchable(),
                TextColumn::make('subtotal')->label('Subtotal')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('discount')->label('Discount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('vat_total')->label('VAT')
                    ->visible(fn (): bool => app(VatSettings::class)->enabled())
                    ->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('net_total')->label('Total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paid_amount')->label('Paid')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('balance')->label('Balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paymentStatus.code')->label('Payment Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_INVOICE_PAYMENT, $state)),
                TextColumn::make('orderStatus.code')->label('Order Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_INVOICE_ORDER, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_INVOICE_ORDER, $state)),
                TextColumn::make('channel')->label('Channel')->placeholder('—'),
            ];

            if ($isTaUser) {
                $columns[] = TextColumn::make('is_ta_invoice')
                    ->label('Archived')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->toggleable();
            }

            return $this->baseTable($table)
                ->columns($columns)
                ->recordActions([$this->invoiceViewAction()]);
        }

        // Item view table
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('invoice.created_at')->label('Date')->date()->sortable(),
                TextColumn::make('invoice.invoice_number')->label('Invoice #')->searchable()->sortable(),
                TextColumn::make('invoice.branch.name')->label('Branch')->placeholder('—')->sortable(),
                TextColumn::make('invoice.customer.business_name')->label('Customer')->placeholder('Walk-in')->searchable(),
                TextColumn::make('product_name')->label('Product')->searchable()->sortable(),
                TextColumn::make('product_sku')->label('SKU')->searchable()->toggleable(),
                TextColumn::make('product_barcode')->label('Barcode')->searchable()->toggleable(),
                TextColumn::make('quantity')->label('Quantity')->numeric()->sortable(),
                TextColumn::make('unit_price')->label('Unit Price')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('discount_amount')->label('Discount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('vat_amount')->label('VAT')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('line_total')->label('Line Total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('invoice.paymentStatus.code')->label('Status')
                    ->badge()
                    ->color(fn (string $state): ?string => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $state))
                    ->formatStateUsing(fn (string $state): string => StatusLookup::nameOf(Status::CTX_INVOICE_PAYMENT, $state)),
            ])
            ->recordActions([$this->invoiceViewAction()]);
    }

    protected function exportRow(Model $record): array
    {
        $isTaUser = app(CurrentContext::class)->isTaEnabled() && app(CurrentContext::class)->isTaUser();

        if ($this->viewMode === 'invoice') {
            $inv = $record;
            $row = [
                'date' => $inv->created_at->toDateString(),
                'reference' => $inv->invoice_number,
                'branch' => $inv->branch?->name ?? '—',
                'customer' => $inv->customer?->business_name ?? 'Walk-in',
                'subtotal' => (float) $inv->subtotal,
                'discount' => (float) $inv->discount,
                'vat' => (float) $inv->vat_total,
                'total' => (float) $inv->net_total,
                'paid' => (float) $inv->paid_amount,
                'balance' => (float) $inv->balance,
                'payment_status' => $inv->paymentStatus?->code ?? '',
                'order_status' => $inv->orderStatus?->code ?? '',
                'channel' => $inv->channel,
            ];

            if ($isTaUser) {
                $row['ta'] = $inv->is_ta_invoice ? 'Yes' : 'No';
            }

            return $row;
        }

        // Item view export
        $item = $record;
        $invoice = $item->invoice;
        $row = [
            'date' => $invoice->created_at->toDateString(),
            'invoice_number' => $invoice->invoice_number,
            'branch' => $invoice->branch?->name ?? '—',
            'customer' => $invoice->customer?->business_name ?? 'Walk-in',
            'product' => $item->product_name,
            'sku' => $item->product_sku,
            'barcode' => $item->product_barcode,
            'quantity' => (float) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'discount' => (float) $item->discount_amount,
            'vat' => (float) $item->vat_amount,
            'line_total' => (float) $item->line_total,
            'status' => $invoice->paymentStatus?->code ?? 'unknown',
        ];

        if ($isTaUser) {
            $row['ta'] = $invoice->is_ta_invoice ? 'Yes' : 'No';
        }

        return $row;
    }

    public function summary(): array
    {
        $query = $this->filteredQuery();

        if ($this->viewMode === 'invoice') {
            $totalInvoiced = (float) $query->clone()->sum('net_total');
            $totalPaid = (float) $query->clone()->sum('paid_amount');
            $totalOutstanding = (float) $query->clone()->sum('balance');
            $totalDiscount = (float) $query->clone()->sum('discount');
            $invoiceCount = $query->clone()->count();

            return [
                'Total invoiced' => 'Rs. '.number_format($totalInvoiced, 2),
                'Total paid' => 'Rs. '.number_format($totalPaid, 2),
                'Total outstanding' => 'Rs. '.number_format($totalOutstanding, 2),
                'Total discount' => 'Rs. '.number_format($totalDiscount, 2),
                'Invoices' => (string) $invoiceCount,
            ];
        }

        // Item view summary
        return [
            'Total sales' => 'Rs. '.number_format((float) $query->clone()->sum('line_total'), 2),
            'Total discount' => 'Rs. '.number_format((float) $query->clone()->sum('discount_amount'), 2),
            'Total VAT' => 'Rs. '.number_format((float) $query->clone()->sum('vat_amount'), 2),
            'Total items' => (string) $query->clone()->sum('quantity'),
            'Lines' => (string) $query->clone()->count(),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        if ($this->viewMode === 'invoice') {
            $inv = $record;

            return [
                'label' => $inv->created_at->format('d/m/y').' '.$inv->invoice_number.' — '.($inv->customer?->business_name ?? 'Walk-in'),
                'value' => $this->formatAmount($inv->net_total),
            ];
        }

        $item = $record;
        $invoice = $item->invoice;

        return [
            'label' => $item->product_name,
            'value' => $this->formatAmount($item->line_total),
        ];
    }

    protected function receiptTotals(): array
    {
        $query = $this->filteredQuery();

        if ($this->viewMode === 'invoice') {
            return [
                ['label' => 'Total invoiced', 'value' => $this->formatAmount($query->clone()->sum('net_total'))],
                ['label' => 'Total paid', 'value' => $this->formatAmount($query->clone()->sum('paid_amount'))],
                ['label' => 'Total outstanding', 'value' => $this->formatAmount($query->clone()->sum('balance'))],
                ['label' => 'Invoices', 'value' => (string) $query->clone()->count()],
            ];
        }

        return [
            ['label' => 'Total sales', 'value' => $this->formatAmount($query->clone()->sum('line_total'))],
            ['label' => 'Total discount', 'value' => $this->formatAmount($query->clone()->sum('discount_amount'))],
            ['label' => 'Total VAT', 'value' => $this->formatAmount($query->clone()->sum('vat_amount'))],
            ['label' => 'Total items', 'value' => (string) $query->clone()->sum('quantity')],
            ['label' => 'Lines', 'value' => (string) $query->clone()->count()],
        ];
    }

    public function toggleViewMode(): void
    {
        $this->viewMode = $this->viewMode === 'invoice' ? 'item' : 'invoice';
    }
}
