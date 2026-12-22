<?php

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Customers\Customer;
use App\Models\Geo\City;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Support\Invoice\LegacyInvoiceTotals;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Diamond V Auto Lanka (PVT) LTD (tenant 16): the customers and invoices of
 * their old system (the leolanka database, exported 2026-12-17).
 *
 *  - 75 customers. One already here under the same name and phone number is
 *    used as it is. Two old records that look alike stay two customers.
 *  - 158 invoices on the Main Branch, as legacy invoices under their old
 *    numbers and dates: no stock, till or loyalty is touched. What had been
 *    paid becomes each one's opening settlement, so what is left to collect
 *    (Rs. 15,640,318.93) is what the old system showed. 25 cash sales have no
 *    customer; 14 carried-over opening balances have no items.
 *
 * Cheques that had not cleared are not payments: the balance stays due, and
 * the invoice's note names the cheque. Two opening balances a credit note had
 * brought to nothing (OB-000141, OB-000143) keep their value and count as
 * paid, since a legacy invoice cannot be for zero. Deleted customers and
 * invoices were left behind.
 *
 * The dates in the files are Sri Lanka time, corrected from the export, which
 * had them four or five hours late.
 */
return new class extends Migration
{
    private const TENANT_ID = 16;

    private const TENANT_NAME = 'Diamond V Auto Lanka (PVT) LTD';

    private const TENANT_SLUG = 'diamond';

    private const BRANCH = 'main branch';

    private const CUSTOMERS = ['data/diamond/leo_lanka_customers_20261217.json', '06269afa32c76cc113ca07b6387c3843c1e4060a88d8f58738e021ef8b42681e', 75];

    private const INVOICES = ['data/diamond/leo_lanka_invoices_20261217.json', 'e177fee7b68c17a9d516eaf69445ea5ef1b73e64e5508c569c6e1fee5debad27', 158];

    private const EXPECTED_CENTS = ['net_total' => 3070794073, 'paid' => 1506762180, 'balance' => 1564031893];

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }

        if (self::comparable((string) $tenant->name) !== self::comparable(self::TENANT_NAME)
            && strtolower(trim((string) $tenant->slug)) !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 16 is "'.$tenant->name.'", not '.self::TENANT_NAME.'; its invoices were not imported.');
        }

        $customers = $this->source(self::CUSTOMERS);
        $invoices = $this->source(self::INVOICES);
        $this->assertTotals($invoices);

        app(CurrentContext::class)->runForTenant($tenant, fn () => DB::transaction(function () use ($customers, $invoices): void {
            DB::table('tenants')->where('id', self::TENANT_ID)->lockForUpdate()->first();

            $branches = Branch::query()->withoutGlobalScope(AccessibleBranchScope::class)
                ->whereRaw('LOWER(TRIM(name)) = ?', [self::BRANCH])->get();
            if ($branches->count() !== 1 || ! $branches->first()->is_active) {
                throw new RuntimeException('Tenant 16 must have exactly one active Main Branch.');
            }
            $branchId = (int) $branches->first()->id;

            if (PaymentMethod::findByCode(PaymentMethod::OTHER) === null
                || Status::idOf(Status::CTX_INVOICE_ORDER, Status::DELIVERED) === null
                || Status::idOf(Status::CTX_TRANSACTION, Status::UTILIZED) === null) {
                throw new RuntimeException('Tenant 16 is missing the "other" payment method or the invoice statuses.');
            }

            $admin = User::query()->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')->first();
            if ($admin === null) {
                throw new RuntimeException('Tenant 16 requires an active full administrator to record the invoices.');
            }

            $this->actingAs($admin, fn () => app(CurrentContext::class)->runForBranch($branchId, function () use ($customers, $invoices, $branchId): void {
                $this->importInvoices($invoices, $this->importCustomers($customers), $branchId);
            }));
        }));
    }

    public function down(): void
    {
        throw new RuntimeException('The imported Diamond customers and invoices cannot be removed automatically.');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, int> the old system's customer id => ours
     */
    private function importCustomers(array $rows): array
    {
        // Read before any is added, so two alike in the file are not made one.
        $existing = [];
        foreach (Customer::query()->orderBy('id')->get(['id', 'business_name', 'phone']) as $customer) {
            $existing[self::customerKey((string) $customer->business_name, (string) $customer->phone)] ??= (int) $customer->id;
        }

        $cities = [];
        foreach (City::query()->with('district:id,name')->orderBy('id')->get() as $city) {
            $cities[mb_strtolower($city->district?->name.'|'.$city->name)] ??= (int) $city->id;
        }

        $ids = [];
        foreach ($rows as $row) {
            $key = self::customerKey($row['name'], $row['phone']);
            if (isset($existing[$key])) {
                $ids[$row['id']] = $existing[$key];

                continue;
            }

            $cityId = $row['city'] === null ? null : ($cities[mb_strtolower($row['district'].'|'.$row['city'])] ?? null);
            $customer = new Customer([
                'business_name' => $row['name'],
                'phone' => $row['phone'],
                'nic' => $row['nic'],
                'email' => $row['email'],
                'street_line1' => $row['street_line1'],
                'street_line2' => $row['street_line2'],
                'city_id' => $cityId,
                'legacy_city' => $cityId === null ? $row['city'] : null,
                'is_active' => true,
            ]);
            $customer->created_at = $row['created_at'];
            $customer->save();
            $ids[$row['id']] = (int) $customer->id;
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, int>  $customerIds
     */
    private function importInvoices(array $rows, array $customerIds, int $branchId): void
    {
        $skus = array_values(array_unique(array_merge(...array_map(fn (array $row): array => array_column($row['items'], 'sku'), $rows))));
        $products = Product::withTrashed()->whereIn('sku', $skus)->get(['id', 'sku', 'base_unit_id'])->keyBy('sku');
        $missing = array_values(array_diff($skus, $products->keys()->all()));
        if ($missing !== []) {
            throw new RuntimeException('These invoiced products are not on tenant 16: '.implode(', ', $missing));
        }

        $taken = DB::table('invoices')->where('tenant_id', self::TENANT_ID)
            ->whereIn('invoice_number', array_column($rows, 'number'))->pluck('net_total', 'invoice_number');

        foreach ($rows as $row) {
            if (isset($taken[$row['number']])) {
                if (self::cents($taken[$row['number']]) !== self::cents($row['net_total'])) {
                    throw new RuntimeException("Invoice {$row['number']} is already on tenant 16 with a different total; nothing was imported.");
                }

                continue; // already entered by hand
            }

            $invoice = app(InvoiceService::class)->createLegacy(
                header: [
                    'invoice_number' => $row['number'],
                    'customer_id' => $row['customer_id'] === null ? null : $customerIds[$row['customer_id']],
                    'branch_id' => $branchId,
                    'invoice_date' => $row['date'],
                    'invoice_time' => $row['time'],
                    'total' => (float) $row['subtotal'],
                    'bill_discounts' => array_map(fn (array $discount): array => [
                        'label' => $discount['label'], 'type' => LegacyInvoiceTotals::FIXED, 'value' => (float) $discount['amount'],
                    ], $row['discounts']),
                    'note' => $row['note'],
                ],
                lines: array_map(fn (array $item): array => [
                    'product_id' => (int) $products[$item['sku']]->id,
                    'unit_id' => $products[$item['sku']]->base_unit_id,
                    'product_name' => $item['name'],
                    'quantity' => (float) $item['quantity'],
                    'unit_price' => (float) $item['unit_price'],
                ], $row['items']),
                settledAmount: (float) $row['paid'],
            );

            if (self::cents($invoice->net_total) !== self::cents($row['net_total'])
                || self::cents($invoice->paid_amount) !== self::cents($row['paid'])
                || self::cents($invoice->balance) !== self::cents($row['balance'])) {
                throw new RuntimeException("Invoice {$row['number']} did not come to its old total; nothing was imported.");
            }
        }
    }

    /**
     * Post as a user of the workspace. From /migrate/tenant the default guard
     * is the landlord's, whose ids must never be written as a tenant's user.
     */
    private function actingAs(User $user, Closure $callback): void
    {
        $guard = Auth::getDefaultDriver();
        $previous = Auth::guard('web')->user();
        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);

        try {
            $callback();
        } finally {
            $previous === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($previous);
            Auth::shouldUse($guard);
        }
    }

    /**
     * @param  array{0: string, 1: string, 2: int}  $file  path, sha256, rows
     * @return list<array<string, mixed>>
     */
    private function source(array $file): array
    {
        [$name, $hash, $count] = $file;
        $path = database_path($name);
        if (! is_readable($path) || hash_file('sha256', $path) !== $hash) {
            throw new RuntimeException("{$name} is missing or differs from the reviewed data.");
        }

        $rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (count($rows) !== $count) {
            throw new RuntimeException("{$name} has an unexpected number of rows.");
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $invoices */
    private function assertTotals(array $invoices): void
    {
        foreach (self::EXPECTED_CENTS as $column => $expected) {
            if (array_sum(array_map(fn (array $row): int => self::cents($row[$column]), $invoices)) !== $expected) {
                throw new RuntimeException("The old system's invoices do not add up to their reviewed {$column}.");
            }
        }
    }

    private static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function customerKey(string $name, string $phone): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? '')).'|'.preg_replace('/\D+/', '', $phone);
    }

    private static function comparable(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
    }
};
