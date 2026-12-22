<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TENANT_ID = 16;

    private const REFERENCE = 'MUBARAK-INVOICES-20261205-OPENING';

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
        if (strtolower(trim($tenant->slug)) !== 'diamond' && strtolower(trim($tenant->name)) !== 'diamond') {
            throw new RuntimeException('Tenant 16 is not the confirmed diamond workspace; the invoice import was not run.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            DB::transaction(function () use ($items): void {
                DB::table('tenants')->where('id', self::TENANT_ID)->lockForUpdate()->first();
                $branches = Branch::query()->withoutGlobalScope(AccessibleBranchScope::class)
                    ->whereRaw('LOWER(TRIM(name)) = ?', ['guruthalawa branch'])->get();
                if ($branches->count() !== 1 || ! $branches->first()->is_active) {
                    throw new RuntimeException('Tenant 16 must have exactly one active Guruthalawa Branch.');
                }
                $branch = $branches->first();
                if ($this->alreadyImported($items, (int) $branch->id)) {
                    return;
                }
                if (app(CostTracking::class)->mode() === 'required') {
                    throw new RuntimeException('Tenant 16 requires receipt costs; these GRNs cannot be confirmed with blank costs.');
                }
                $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
                if (! $unit || ! $unit->is_active || $unit->is_fractional
                    || Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null
                    || MovementType::idOf(MovementType::PURCHASE) === null) {
                    throw new RuntimeException('Tenant 16 requires an active EACH unit, batch status, and purchase movement type.');
                }
                $admin = User::query()->where('status', User::STATUS_ACTIVE)
                    ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                    ->orderBy('id')->first();
                if ($admin === null) {
                    throw new RuntimeException('Tenant 16 requires an active full administrator to confirm the imported GRNs.');
                }

                $codes = array_column($items, 'sku');
                if (Product::withTrashed()->where(fn ($query) => $query->whereIn('sku', $codes)->orWhereIn('barcode', $codes))->exists()
                    || DB::table('product_units')->where('tenant_id', self::TENANT_ID)->whereIn('barcode', $codes)->exists()) {
                    throw new RuntimeException('Tenant 16 already contains an invoice item code; review the conflict before importing.');
                }

                $department = Department::withTrashed()->whereRaw('LOWER(name) = ?', ['general'])->first();
                if ($department === null) {
                    $department = Department::create([
                        'name' => 'General', 'sort_code' => SortCodeGenerator::generate(Department::class, 'General', 'DEP'),
                        'is_active' => true,
                    ]);
                }
                if ($department->trashed() || ! $department->is_active) {
                    throw new RuntimeException('The General department is unavailable.');
                }
                $category = MainCategory::withTrashed()->where('department_id', $department->id)
                    ->whereRaw('LOWER(name) = ?', ['imported auto parts'])->first();
                if ($category === null) {
                    $category = MainCategory::create([
                        'department_id' => $department->id, 'name' => 'Imported Auto Parts',
                        'sort_code' => SortCodeGenerator::generate(MainCategory::class, 'Imported Auto Parts', 'CAT'),
                        'is_active' => true, 'is_system' => false,
                    ]);
                }
                if ($category->trashed() || ! $category->is_active || $category->is_system) {
                    throw new RuntimeException('The Imported Auto Parts category is unavailable.');
                }
                $subcategory = SubCategory::withTrashed()->where('main_category_id', $category->id)
                    ->whereRaw('LOWER(name) = ?', ['general'])->first();
                if ($subcategory === null) {
                    $subcategory = SubCategory::create([
                        'department_id' => $department->id, 'main_category_id' => $category->id,
                        'name' => 'General', 'sort_code' => SortCodeGenerator::generate(SubCategory::class, 'General', 'SUB'),
                        'is_active' => true,
                    ]);
                }
                if ($subcategory->trashed() || ! $subcategory->is_active || (int) $subcategory->department_id !== (int) $department->id) {
                    throw new RuntimeException('The Imported Auto Parts subcategory is unavailable.');
                }

                $linesByInvoice = [];
                foreach ($items as $item) {
                    $product = Product::create([
                        'name' => $item['name'], 'sku' => $item['sku'], 'barcode' => null,
                        'department_id' => $department->id, 'main_category_id' => $category->id,
                        'sub_category_id' => $subcategory->id, 'base_unit_id' => $unit->id,
                        'is_active' => true, 'vat_rate' => 0,
                    ] + $unit->trackingDefaults());
                    if ($product->is_serial_tracked || $product->is_expiry_tracked) {
                        throw new RuntimeException('The invoices do not include the serial numbers or expiry dates required by tenant 16.');
                    }

                    $linesByInvoice[$item['invoice']][] = [
                        'product_id' => $product->id,
                        'unit_id' => $unit->id,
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

    private function items(): array
    {
        $path = database_path('data/diamond/mubarak_invoices_20261205.json');
        if (! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('Mubarak invoice source is missing or differs from the reviewed data.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Mubarak invoice source could not be read.');
        }
        $items = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($items) || ! array_is_list($items) || count($items) !== 76) {
            throw new RuntimeException('Mubarak invoice source has an unexpected number of lines.');
        }
        $codes = [];
        $units = $cents = 0;
        $lineCounts = ['INV-2026-000131' => 0, 'INV-2026-000132' => 0];
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($lineCounts[$item['invoice'] ?? ''])
                || ! is_int($item['line'] ?? null) || $item['line'] !== ++$lineCounts[$item['invoice']]
                || ! is_string($item['name'] ?? null) || trim($item['name']) === '' || strlen($item['name']) > 200
                || ! is_string($item['sku'] ?? null) || ! preg_match('/^PRIMA-[A-Z]+-[0-9]+$/', $item['sku'])
                || isset($codes[$item['sku']])
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0
                || ! is_string($item['unit_cost'] ?? null) || ! preg_match('/^[0-9]+\\.[0-9]{2}$/', $item['unit_cost'])) {
                throw new RuntimeException('Mubarak invoice source contains an invalid or duplicate line.');
            }
            $codes[$item['sku']] = true;
            $units += $item['quantity'];
            $cents += $item['quantity'] * (int) str_replace('.', '', $item['unit_cost']);
        }
        if ($lineCounts !== ['INV-2026-000131' => 73, 'INV-2026-000132' => 3] || $units !== 1509 || $cents !== 793915000) {
            throw new RuntimeException('Mubarak invoice source totals do not match the reviewed invoices.');
        }

        return $items;
    }

    private function alreadyImported(array $items, int $branchId): bool
    {
        if (DB::table('stock_movements')->where('tenant_id', self::TENANT_ID)->where('reference_number', self::REFERENCE)->exists()) {
            throw new RuntimeException('An earlier Mubarak opening-balance import exists; review it before importing GRNs.');
        }
        $grns = Grn::query()->withoutGlobalScope(BranchScope::class)->whereIn('reference', array_values(self::REFERENCES))->get();
        if ($grns->isEmpty()) {
            return false;
        }
        if ($grns->count() !== count(self::REFERENCES)
            || $grns->contains(fn (Grn $grn): bool => $grn->grn_status_id !== GrnStatus::CONFIRMED || (int) $grn->branch_id !== $branchId)
            || $grns->pluck('reference')->unique()->count() !== count(self::REFERENCES)) {
            throw new RuntimeException('Mubarak GRNs are incomplete or belong to another branch; review before retrying.');
        }
        $actual = DB::table('grn_items as i')
            ->join('grns as g', 'g.id', '=', 'i.grn_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.tenant_id', self::TENANT_ID)
            ->where('g.tenant_id', self::TENANT_ID)
            ->where('p.tenant_id', self::TENANT_ID)
            ->whereIn('g.id', $grns->pluck('id'))
            ->orderBy('p.sku')
            ->get(['p.sku', 'g.reference', 'i.quantity', 'i.unit_cost', 'i.batch_cost', 'i.sale_price', 'i.stock_batch_id']);
        $expected = collect($items)->sortBy('sku')->values();
        if ($actual->count() !== $expected->count()) {
            throw new RuntimeException('Mubarak GRNs have a partial import; review before retrying.');
        }
        foreach ($actual as $index => $line) {
            $item = $expected[$index];
            if ($line->sku !== $item['sku'] || $line->reference !== self::REFERENCES[$item['invoice']]
                || (float) $line->quantity !== (float) $item['quantity'] || $line->unit_cost !== null || $line->batch_cost !== null
                || (float) $line->sale_price !== (float) $item['unit_cost'] || $line->stock_batch_id === null) {
                throw new RuntimeException('Mubarak GRNs do not match the reviewed source.');
            }
        }

        return true;
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->whereIn('reference', array_values(self::REFERENCES))->exists()
            || DB::table('stock_movements')->where('tenant_id', self::TENANT_ID)->where('reference_number', self::REFERENCE)->exists()) {
            throw new RuntimeException('Mubarak imported stock cannot be rolled back automatically after posting.');
        }
    }
};
