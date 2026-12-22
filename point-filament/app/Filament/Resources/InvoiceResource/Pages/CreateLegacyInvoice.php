<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\Concerns\InteractsWithLegacyInvoiceProducts;
use App\Filament\Support\Perm;
use App\Filament\Support\RelationSelect;
use App\Models\Catalog\Product;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\LegacyInvoiceCatalogue;
use App\Support\Invoice\LegacyInvoiceTotals;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Recording a pre-system invoice from the old paper books, through
 * InvoiceService::createLegacy().
 *
 * Laid out like the GRN: the invoice's details across the page, and under them
 * the products, keyed in the way the POS keyboard bill is (see
 * resources/views/filament/forms/legacy-invoice-desk.blade.php), with the
 * discounts, the total and what was already settled beside them.
 *
 * Rules:
 *  - the paper's own number is optional, and unique when given; without one the
 *    invoice takes the next number of the system's sequence.
 *  - the invoice date is required (today or earlier; the invoice is backdated
 *    to it). The time is optional, and not in the future when the date is today.
 *  - `total` is required only when no line items are supplied.
 *  - lines may carry a discount (a percentage, or an amount off each unit), and
 *    the bill any number of discounts: both need `isms_invoices.discount`.
 *  - legacy line items must reference a real product (no free-text names), so
 *    returns and stock history still link to a real product.
 *  - settled_amount may not exceed the invoice value.
 *  - no stock movements are written — the goods left long before the system.
 */
class CreateLegacyInvoice extends CreateRecord
{
    use InteractsWithLegacyInvoiceProducts;

    protected static string $resource = InvoiceResource::class;

    protected static ?string $title = 'Add legacy invoice';

    protected Width|string|null $maxContentWidth = Width::Full;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Invoice details')
                ->description('Who the invoice was for, and when it was made. Enter moves to the next box.')
                ->columnSpanFull()
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    RelationSelect::make(
                        name: 'customer_id',
                        relationship: 'customer',
                        titleAttribute: 'business_name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                        createPermission: 'isms_customers.create',
                    )->label('Customer')->placeholder('Walk-in customer')->autofocus()
                        ->columnSpan(['xl' => 2])
                        ->extraAttributes(['data-legacy-field' => 'customer']),
                    RelationSelect::make(
                        name: 'branch_id',
                        relationship: 'branch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Branch')->required()
                        // The branch being worked in, unless the user has only one.
                        ->default(fn (): ?int => app(CurrentContext::class)->soleBranchId() ?? app(CurrentContext::class)->branchId()),
                    TextInput::make('invoice_number')
                        ->label('Original invoice no.')
                        ->placeholder('Optional')
                        ->maxLength(30)
                        ->unique('invoices', 'invoice_number')
                        ->validationMessages(['unique' => 'An invoice already has this number. Leave it blank and the system numbers this one.'])
                        ->helperText('The number on the old paper invoice, if it has one. Blank: the system gives it the next number.'),
                    DatePicker::make('invoice_date')
                        ->label('Invoice date')
                        ->required()
                        ->maxDate(fn (): string => now()->toDateString())
                        ->rule('before_or_equal:today')
                        ->validationMessages([
                            'required' => 'The invoice date is required: it is the date on the paper invoice.',
                            'before_or_equal' => 'The invoice date cannot be in the future: use today or an earlier day.',
                        ])
                        ->helperText('The date on the paper invoice. Required.'),
                    TimePicker::make('invoice_time')
                        ->label('Time')
                        ->seconds(false)
                        ->nullable()
                        ->helperText('Optional. Leave it blank if the paper has no time.'),
                    Textarea::make('note')
                        ->rows(1)->autosize()
                        ->maxLength(500)
                        ->placeholder('Optional')
                        ->columnSpan(['xl' => 2]),
                ]),

            Section::make('Products')
                ->description('Scan a barcode, or type a name, SKU or code and press Enter. Enter moves along the row; the discounts and what was already paid are beside it. Prices start from the branch\'s current ones — type the price that was on the paper.')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->view('filament.forms.legacy-invoice-desk')
                        ->viewData(fn (): array => [
                            'currency' => app(CurrentContext::class)->currencySymbol(),
                            'canDiscount' => static::canDiscount(),
                        ])
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('product_id'),
                            Hidden::make('quantity')->default(1),
                            Hidden::make('unit_price'),
                            Hidden::make('discount_type'),
                            Hidden::make('discount_value'),
                        ])
                        ->defaultItems(0)->maxItems(300)->reorderable(false)
                        ->columnSpanFull(),
                    // Kept by the desk (the bill's discounts, the lump-sum total
                    // for a paper that has no item list, and what was already
                    // settled); validated in handleRecordCreation().
                    Hidden::make('bill_discounts')->default([]),
                    Hidden::make('total'),
                    Hidden::make('settled_amount')->default(0),
                ]),
        ]);
    }

    private static function canDiscount(): bool
    {
        return Perm::can('isms_invoices', 'discount');
    }

    protected function handleRecordCreation(array $data): Invoice
    {
        InvoiceResource::assertBranchAccessible((int) $data['branch_id']);
        app(LegacyInvoiceCatalogue::class)->accessibleBranch((int) $data['branch_id']);

        $this->assertNotInTheFuture($data['invoice_date'] ?? null, $data['invoice_time'] ?? null);

        $lines = $this->resolveLines($data['items'] ?? []);
        $billDiscounts = $this->resolveBillDiscounts($data['bill_discounts'] ?? []);

        $lump = $this->money($data['total'] ?? null, 'data.total', 'The total');
        if ($lines === [] && $lump <= 0) {
            throw ValidationException::withMessages([
                'data.total' => 'Add the products on the invoice, or enter its total when the paper has no item list.',
            ]);
        }

        $totals = LegacyInvoiceTotals::calculate($lines, $billDiscounts, $lump);

        // The discount controls are hidden without the permission, but a
        // crafted payload could still send one — rejected outright, since there
        // is no prior record value to fall back on the way EditInvoice
        // preserves one.
        if ($totals['discount'] > 0 && ! Auth::user()?->hasPermissionTo('isms_invoices.discount')) {
            throw ValidationException::withMessages([
                'data.bill_discounts' => 'You do not have permission to apply a discount to an invoice.',
            ]);
        }

        $this->assertDiscountsFit($totals);

        if ($totals['net_total'] <= 0) {
            throw ValidationException::withMessages([
                'data.total' => 'The invoice comes to nothing once the discounts are taken off. Check the prices and discounts.',
            ]);
        }

        $settled = round($this->money($data['settled_amount'] ?? null, 'data.settled_amount', 'The settled amount'), 2);
        if ($settled > $totals['net_total'] + 0.001) {
            throw ValidationException::withMessages([
                'data.settled_amount' => 'Already-settled amount cannot exceed the invoice value ('.number_format($totals['net_total'], 2).').',
            ]);
        }

        try {
            return app(InvoiceService::class)->createLegacy(
                header: [
                    'invoice_number' => trim((string) ($data['invoice_number'] ?? '')),
                    'customer_id' => filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null,
                    'branch_id' => (int) $data['branch_id'],
                    'invoice_date' => $data['invoice_date'],
                    'invoice_time' => $data['invoice_time'] ?? null,
                    'total' => $lump,
                    'bill_discounts' => $billDiscounts,
                    'note' => $data['note'] ?? null,
                ],
                lines: $lines,
                settledAmount: $settled,
            );
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['data.total' => $e->getMessage()]);
        }
    }

    /** The date is today or earlier (the field's own rule too); on today, so is the time. */
    private function assertNotInTheFuture(?string $date, ?string $time): void
    {
        if (blank($date) || blank($time)) {
            return;
        }

        $at = Carbon::parse($date)->startOfDay()->setTimeFromTimeString($time);
        if ($at->greaterThan(now()->addMinute())) {
            throw ValidationException::withMessages([
                'data.invoice_time' => 'That time has not happened yet today. Use an earlier time, or leave it blank.',
            ]);
        }
    }

    /**
     * The desk's rows as the service takes them. Names come from the product
     * itself, never from the client; each row is checked here so a message can
     * name the row it is about.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array{product_id: int, product_name: string, quantity: float, unit_price: float, discount_type: ?string, discount_value: float}>
     */
    private function resolveLines(array $items): array
    {
        $items = array_values(array_filter($items, fn ($item): bool => is_array($item) && filled($item['product_id'] ?? null)));
        $products = Product::whereIn('id', collect($items)->pluck('product_id')->map(fn ($id): int => (int) $id))
            ->get(['id', 'name', 'is_active'])->keyBy('id');

        $lines = [];
        foreach ($items as $index => $item) {
            $row = 'Row '.($index + 1);
            $product = $products->get((int) $item['product_id']);
            if ($product === null || ! $product->is_active) {
                $this->fail('data.items', "{$row}: that product is not available.");
            }
            $row .= " ({$product->name})";

            $quantity = $this->number($item['quantity'] ?? null);
            $price = $this->number($item['unit_price'] ?? null);
            if ($quantity === null || $quantity <= 0 || $quantity > 1000000) {
                $this->fail('data.items', "{$row}: the quantity must be more than zero.");
            }
            if ($price === null || $price < 0 || $price > 99999999.99) {
                $this->fail('data.items', "{$row}: enter the price from the paper invoice.");
            }

            $type = filled($item['discount_type'] ?? null) ? (string) $item['discount_type'] : null;
            $value = $this->number($item['discount_value'] ?? null) ?? 0.0;
            if ($value <= 0) {
                $type = null;
                $value = 0.0;
            } else {
                // An amount typed with no kind is an amount off each unit.
                $type ??= LegacyInvoiceTotals::FIXED;
                if (! in_array($type, [LegacyInvoiceTotals::FIXED, LegacyInvoiceTotals::PERCENTAGE], true)) {
                    $this->fail('data.items', "{$row}: the discount must be a percentage or an amount.");
                }
                if ($type === LegacyInvoiceTotals::PERCENTAGE && $value > 100) {
                    $this->fail('data.items', "{$row}: a discount cannot be more than 100%.");
                }
                if ($type === LegacyInvoiceTotals::FIXED && $value > $price + 0.0001) {
                    $this->fail('data.items', "{$row}: the discount per unit ({$this->format($value)}) is more than the price ({$this->format($price)}).");
                }
            }

            $lines[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $price,
                'discount_type' => $type,
                'discount_value' => $value,
            ];
        }

        return $lines;
    }

    /**
     * The bill's discounts, in the order given. A row with no amount is left in
     * place (the calculator skips it) so a message can name the row as the
     * screen numbers it.
     *
     * @param  array<int|string, mixed>  $rows
     * @return list<array{label: string, type: string, value: float}>
     */
    private function resolveBillDiscounts(array $rows): array
    {
        $discounts = [];
        foreach (array_values($rows) as $index => $row) {
            $row = is_array($row) ? $row : [];
            $value = $this->number($row['value'] ?? null) ?? 0.0;
            $type = (string) ($row['type'] ?? LegacyInvoiceTotals::FIXED);
            $label = trim((string) ($row['label'] ?? ''));
            if ($value > 0) {
                $name = 'Discount '.($index + 1).($label !== '' ? " ({$label})" : '');
                if (! in_array($type, [LegacyInvoiceTotals::FIXED, LegacyInvoiceTotals::PERCENTAGE], true)) {
                    $this->fail('data.bill_discounts', "{$name}: choose a percentage or an amount.");
                }
                if ($type === LegacyInvoiceTotals::PERCENTAGE && $value > 100) {
                    $this->fail('data.bill_discounts', "{$name}: a discount cannot be more than 100%.");
                }
                if (mb_strlen($label) > 100) {
                    $this->fail('data.bill_discounts', "{$name}: keep the description to 100 characters.");
                }
            }

            $discounts[] = ['label' => $label, 'type' => $type, 'value' => $value];
        }

        return $discounts;
    }

    /** A discount may not be more than what it comes off: said, rather than quietly cut down. */
    private function assertDiscountsFit(array $totals): void
    {
        $remaining = round($totals['subtotal'] - $totals['line_discount_total'], 2);
        foreach ($totals['bill_discounts'] as $applied) {
            if ($applied['type'] === LegacyInvoiceTotals::FIXED && $applied['value'] > $remaining + 0.001) {
                $name = 'Discount '.($applied['index'] + 1).($applied['label'] !== '' ? " ({$applied['label']})" : '');
                $this->fail('data.bill_discounts', "{$name} ({$this->format($applied['value'])}) is more than what is left of the invoice ({$this->format($remaining)}).");
            }
            $remaining = round($remaining - $applied['amount'], 2);
        }
    }

    private function number(mixed $value): ?float
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /** An optional money amount: blank is zero, a negative or non-numeric one is refused. */
    private function money(mixed $value, string $key, string $label): float
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 0.0;
        }
        $number = $this->number($value);
        if ($number === null || $number < 0 || $number > 99999999.99) {
            $this->fail($key, "{$label} must be an amount of zero or more.");
        }

        return $number;
    }

    private function format(float $amount): string
    {
        return number_format($amount, 2);
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    protected function getRedirectUrl(): string
    {
        return InvoiceResource::getUrl('view', ['record' => $this->record]);
    }
}
