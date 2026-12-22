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
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Adds stock and selling prices from the Mubarak invoices to products that
 * already exist on tenant 16, matched by exact name. Products are never created.
 */
return new class extends Migration
{
    private const TENANT_ID = 16;

    private const REFERENCE = 'MUBARAK-STOCK-20261205';

    private const REFERENCES = [
        'INV-2026-000131' => self::REFERENCE.'-131',
        'INV-2026-000132' => self::REFERENCE.'-132',
    ];

    private const SOURCE_SHA256 = '301470821c68e9dd44687a3f435bd28c5b75e2e384bcb4b816717173cc5c67cc';

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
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
                    throw new RuntimeException('Mubarak stock GRNs are partially imported; review before retrying.');
                }

                $branches = Branch::query()->withoutGlobalScope(AccessibleBranchScope::class)
                    ->whereRaw('LOWER(TRIM(name)) = ?', ['guruthalawa branch'])->get();
                if ($branches->count() !== 1 || ! $branches->first()->is_active) {
                    throw new RuntimeException('Tenant 16 must have exactly one active Guruthalawa Branch.');
                }
                $branch = $branches->first();

                if (app(CostTracking::class)->mode() === 'required') {
                    throw new RuntimeException('Tenant 16 requires receipt costs; these GRNs cannot be confirmed with blank costs.');
                }
                if (Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null
                    || MovementType::idOf(MovementType::PURCHASE) === null) {
                    throw new RuntimeException('Tenant 16 requires an active batch status and purchase movement type.');
                }
                $admin = User::query()->where('status', User::STATUS_ACTIVE)
                    ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                    ->orderBy('id')->first();
                if ($admin === null) {
                    throw new RuntimeException('Tenant 16 requires an active full administrator to confirm the GRNs.');
                }

                $byName = Product::query()->get()->groupBy(fn (Product $p): string => $this->normalize($p->name));
                $products = [];
                $problems = [];
                foreach ($items as $item) {
                    $matches = $byName->get($this->normalize($item['name']), collect());
                    if ($matches->count() !== 1) {
                        $problems[] = "{$item['name']} ({$matches->count()} matches)";

                        continue;
                    }
                    $products[$item['sku']] = $matches->first();
                }
                if ($problems !== []) {
                    throw new RuntimeException('Products not matched by exact name on tenant 16: '.implode('; ', $problems));
                }
                $ids = array_map(fn (Product $p): int => (int) $p->id, $products);
                if (count(array_unique($ids)) !== count($items)) {
                    throw new RuntimeException('Two invoice lines match the same product; review before importing.');
                }
                if (DB::table('stock_batches')->where('tenant_id', self::TENANT_ID)->whereIn('product_id', $ids)->exists()) {
                    throw new RuntimeException('Some invoice products already have stock batches; review before importing.');
                }

                $linesByInvoice = [];
                foreach ($items as $item) {
                    $product = $products[$item['sku']];
                    if ($product->is_serial_tracked || $product->is_expiry_tracked) {
                        throw new RuntimeException("Product {$item['name']} requires serial numbers or expiry dates.");
                    }
                    $linesByInvoice[$item['invoice']][] = [
                        'product_id' => $product->id,
                        'unit_id' => $product->base_unit_id,
                        'quantity' => $item['quantity'],
                        'unit_cost' => null,
                        'batch_cost' => null,
                        'sale_price' => $item['unit_cost'],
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
                                'note' => "Opening stock from {$invoice}; invoice rates before discount used as selling prices. Costs unknown.",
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

    private function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    }

    private function items(): array
    {
        $path = database_path('data/diamond/mubarak_invoices_20261205.json');
        if (! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('Mubarak invoice source is missing or differs from the reviewed data.');
        }
        $items = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($items) || count($items) !== 76) {
            throw new RuntimeException('Mubarak invoice source has an unexpected number of lines.');
        }

        return $items;
    }

    public function down(): void
    {
        throw new RuntimeException('Posted Mubarak stock cannot be rolled back automatically.');
    }
};
