<?php

use App\Models\Central\Tenant;
use App\Models\Lookups\CashMovementReason;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;

/**
 * Seed the new cash-movement reasons for existing tenants.
 *
 * Cash-movement reasons are per-tenant rows (CashMovementReason uses
 * BelongsToTenant): LookupSeeder carries these rows for fresh installs and
 * newly provisioned tenants (TenantProvisioner runs it), but existing
 * tenants never re-run the seeder — so without this migration the new
 * "Float Top-Up / Owner Deposit / Cash Missing / Cash Overage" options (and
 * the "Owner / Cash Withdrawal" relabel) would never reach production.
 * Same split as the inactive-stock-batch status (2026_08_21_000002) and the
 * return-out reversal type (2026_08_15_000004): seeder for fresh installs,
 * migration for tenants that already exist.
 *
 * Runs from the browser via /migrate (MaintenanceController) on hosts
 * without shell access. Fully idempotent (updateOrCreate per tenant), and
 * it only touches lookup rows — never transactional data — so there is no
 * data-loss risk to sales, stock or till sessions.
 */
return new class extends Migration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: bool, 3: int}>
     */
    private function rows(): array
    {
        return [
            [CashMovementReason::PETTY_CASH, 'Petty Cash', false, 10],
            [CashMovementReason::BANK_DEPOSIT, 'Bank Deposit', false, 20],
            [CashMovementReason::SUPPLIER_PAYMENT, 'Supplier Payment', false, 30],
            [CashMovementReason::OWNER_WITHDRAWAL, 'Owner / Cash Withdrawal', false, 40],
            [CashMovementReason::EXPENSE, 'Expense', false, 50],
            [CashMovementReason::FLOAT_TOP_UP, 'Float Top-Up', false, 55],
            [CashMovementReason::OWNER_DEPOSIT, 'Owner Deposit', false, 57],
            [CashMovementReason::CASH_SHORTAGE, 'Cash Missing / Shortage', false, 60],
            [CashMovementReason::CASH_OVERAGE, 'Cash Overage / Difference', false, 65],
            [CashMovementReason::OTHER, 'Other (specify in note)', true, 90],
        ];
    }

    public function up(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                foreach ($this->rows() as [$code, $name, $requiresNote, $sort]) {
                    CashMovementReason::query()->updateOrCreate(
                        ['code' => $code],
                        [
                            'name' => $name,
                            'requires_note' => $requiresNote,
                            'sort_order' => $sort,
                            'is_active' => true,
                        ],
                    );
                }
            });
        }
    }

    public function down(): void
    {
        $context = app(CurrentContext::class);

        foreach (Tenant::query()->get() as $tenant) {
            $context->runForTenant($tenant, function (): void {
                CashMovementReason::query()->whereIn('code', [
                    CashMovementReason::FLOAT_TOP_UP,
                    CashMovementReason::OWNER_DEPOSIT,
                    CashMovementReason::CASH_SHORTAGE,
                    CashMovementReason::CASH_OVERAGE,
                ])->delete();

                CashMovementReason::query()
                    ->where('code', CashMovementReason::OWNER_WITHDRAWAL)
                    ->update(['name' => 'Owner Withdrawal']);
            });
        }
    }
};
