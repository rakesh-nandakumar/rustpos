<?php

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Adds the stock from Diamond invoices 136-139 to existing products on tenant 16.
 * Invoice rates are used as selling prices; receipt costs are set to zero at
 * the user's direction because no purchase costs were provided.
 */
return new class extends Migration
{
    private const TENANT_ID = 16;

    private const TENANT_NAME = 'Diamond V Auto Lanka (PVT) LTD';

    private const TENANT_SLUG = 'diamond';

    private const PURCHASE_COST = 0.0;

    private const REFERENCES = [
        'INV-2026-000136' => 'DIAMOND-20261208-136',
        'INV-2026-000137' => 'DIAMOND-20261208-137',
        'INV-2026-000138' => 'DIAMOND-20261208-138',
        'INV-2026-000139' => 'DIAMOND-20261208-139',
    ];

    private const EXPECTED_LINES = [
        'INV-2026-000136' => 20,
        'INV-2026-000137' => 31,
        'INV-2026-000138' => 20,
        'INV-2026-000139' => 19,
    ];

    private const EXPECTED_TOTAL_CENTS = [
        'INV-2026-000136' => 21016800,
        'INV-2026-000137' => 46819600,
        'INV-2026-000138' => 18927400,
        'INV-2026-000139' => 26425500,
    ];

    private const SOURCE_SHA256 = '2f0489fa4fa47f6234979a266f80730a8c74d4cee619e253ac539c69add66109';

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }

        if (self::comparable((string) $tenant->name) !== self::comparable(self::TENANT_NAME)
            && strtolower(trim((string) $tenant->slug)) !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 16 is "'.$tenant->name.'", not '.self::TENANT_NAME.'; invoice stock was not imported.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            DB::transaction(function () use ($items): void {
                DB::table('tenants')->where('id', self::TENANT_ID)->lockForUpdate()->first();

                $existing = Grn::query()->withoutGlobalScope(BranchScope::class)
                    ->whereIn('reference', array_values(self::REFERENCES))->count();
                if ($existing === count(self::REFERENCES)) {
                    return;
                }
                if ($existing !== 0) {
                    throw new RuntimeException('Diamond invoice GRNs are partially imported; review before retrying.');
                }

                $branches = Branch::query()->withoutGlobalScope(AccessibleBranchScope::class)
                    ->whereRaw('LOWER(TRIM(name)) = ?', ['guruthalawa branch'])->get();
                if ($branches->count() !== 1 || ! $branches->first()->is_active) {
                    throw new RuntimeException('Tenant 16 must have exactly one active Guruthalawa Branch.');
                }
                $branch = $branches->first();

                if (Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null
                    || MovementType::idOf(MovementType::PURCHASE) === null) {
                    throw new RuntimeException('Tenant 16 requires an active batch status and purchase movement type.');
                }

                $admin = User::query()->where('status', User::STATUS_ACTIVE)
                    ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                    ->orderBy('id')->first();
                if ($admin === null) {
                    throw new RuntimeException('Tenant 16 requires an active full administrator to confirm the invoice GRNs.');
                }

                $products = Product::query()->whereIn('sku', array_values(array_unique(array_column($items, 'sku'))))
                    ->get()->keyBy('sku');
                $missing = array_values(array_diff(array_unique(array_column($items, 'sku')), $products->keys()->all()));
                if ($missing !== []) {
                    throw new RuntimeException('Invoice products are missing from tenant 16; products are never created by this migration: '.implode(', ', $missing));
                }

                $linesByInvoice = [];
                foreach ($items as $item) {
                    /** @var Product $product */
                    $product = $products->get($item['sku']);
                    if ($product->is_serial_tracked || $product->is_expiry_tracked) {
                        throw new RuntimeException("Product {$item['sku']} requires serial numbers or expiry dates.");
                    }

                    $linesByInvoice[$item['invoice']][] = [
                        'product_id' => $product->id,
                        'unit_id' => $product->base_unit_id,
                        'quantity' => $item['quantity'],
                        'unit_cost' => self::PURCHASE_COST,
                        'batch_cost' => null,
                        'sale_price' => (float) $item['sale_price'],
                        'free_quantity' => 0,
                        'discounts' => [],
                    ];
                }

                $previousUser = Auth::guard('web')->user();
                Auth::guard('web')->login($admin);
                try {
                    app(CurrentContext::class)->runForBranch((int) $branch->id, function () use ($branch, $admin, $linesByInvoice): void {
                        foreach (self::REFERENCES as $invoice => $reference) {
                            $grn = app(GrnService::class)->create([
                                'branch_id' => $branch->id,
                                'reference' => $reference,
                                'grn_date' => '2026-12-08',
                                'note' => "Stock and selling prices from {$invoice}; invoice rates used as selling prices. Purchase costs recorded as zero at the user's direction.",
                            ], $linesByInvoice[$invoice]);
                            app(GrnService::class)->confirm($grn, (int) $admin->id);
                        }
                    });
                } finally {
                    $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
                }
            });
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Posted Diamond invoice stock cannot be rolled back automatically.');
    }

    private function items(): array
    {
        $path = database_path('data/diamond/diamond_invoices_20261208_136_139.json');
        if (! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('Diamond invoice source data is missing or differs from the reviewed data.');
        }

        $items = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($items) || ! array_is_list($items) || count($items) !== array_sum(self::EXPECTED_LINES)) {
            throw new RuntimeException('Diamond invoice source has an unexpected number of lines.');
        }

        $counts = array_fill_keys(array_keys(self::REFERENCES), 0);
        $totals = array_fill_keys(array_keys(self::REFERENCES), 0);
        $seenLines = [];
        foreach ($items as $item) {
            $invoice = $item['invoice'] ?? null;
            if (! is_string($invoice) || ! isset(self::EXPECTED_LINES[$invoice])) {
                throw new RuntimeException('Diamond invoice source contains an unknown invoice.');
            }
            if (! is_int($item['line'] ?? null) || $item['line'] !== $counts[$invoice] + 1 || ! is_string($item['sku'] ?? null)
                || ! preg_match('/^[A-Z0-9]+-[A-Z0-9-]+$/', $item['sku'])
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0
                || ! is_string($item['sale_price'] ?? null) || ! preg_match('/^[0-9]+\.[0-9]{2}$/', $item['sale_price'])) {
                throw new RuntimeException("Diamond invoice source contains an invalid line for {$invoice}.");
            }

            $lineKey = $invoice.':'.$item['line'];
            if (isset($seenLines[$lineKey])) {
                throw new RuntimeException("Diamond invoice source repeats {$lineKey}.");
            }
            $seenLines[$lineKey] = true;
            $counts[$invoice]++;
            $totals[$invoice] += $item['quantity'] * (int) str_replace('.', '', $item['sale_price']);
        }

        foreach (self::EXPECTED_LINES as $invoice => $count) {
            if ($counts[$invoice] !== $count || $totals[$invoice] !== self::EXPECTED_TOTAL_CENTS[$invoice]) {
                throw new RuntimeException("{$invoice} has unexpected line counts or invoice-rate totals.");
            }
        }

        return $items;
    }

    private static function comparable(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
    }
};
