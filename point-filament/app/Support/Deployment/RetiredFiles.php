<?php

namespace App\Support\Deployment;

use RuntimeException;

/** Remove retired source files left behind by overlay ZIP deployments. */
final class RetiredFiles
{
    // Explicit files only: never remove tenant data or a whole source directory.
    // Gross Profit was reintroduced and must remain deployed.
    public const FILES = [
        // Test Instance module (removed). Left on the host, Filament would still
        // discover the resource and query the dropped tenants.environment column.
        'app/Filament/Central/Resources/TestInstanceResource.php',
        'app/Filament/Central/Resources/TestInstanceResource/Pages/EditTestInstance.php',
        'app/Filament/Central/Resources/TestInstanceResource/Pages/ListTestInstances.php',
        'app/Http/Controllers/TestInstanceSyncController.php',
        'app/Services/Tenancy/TestInstanceService.php',
        'config/tenancy-clone.php',
        'resources/views/filament/partials/sync-from-live-button.blade.php',
        'resources/views/filament/partials/test-environment-banner.blade.php',
        'app/Filament/Pages/Reports/IncomeStatementPage.php',
        'app/Filament/Pages/Reports/ProfitLossReport.php',
        'app/Filament/Resources/FinancialDocumentResource.php',
        'app/Filament/Resources/FinancialDocumentResource/Pages/CreateFinancialDocument.php',
        'app/Filament/Resources/FinancialDocumentResource/Pages/EditFinancialDocument.php',
        'app/Filament/Resources/FinancialDocumentResource/Pages/ListFinancialDocuments.php',
        'app/Filament/Resources/FinancialPeriodResource.php',
        'app/Filament/Resources/FinancialPeriodResource/Pages/ListFinancialPeriods.php',
        'app/Http/Controllers/FinancialDocumentAttachmentController.php',
        'app/Models/Finance/Account.php',
        'app/Models/Finance/FinancialDocument.php',
        'app/Models/Finance/JournalEntry.php',
        'app/Models/Finance/JournalLine.php',
        'app/Models/Finance/PeriodSnapshot.php',
        'app/Models/Production/BillOfMaterials.php',
        'app/Models/Production/BomItem.php',
        'app/Models/Production/ProductionMaterialAllocation.php',
        'app/Models/Production/ProductionOrder.php',
        'app/Models/Production/ProductionRun.php',
        'app/Services/CostTrackingSettings.php',
        'app/Services/Finance/ChartOfAccounts.php',
        'app/Services/Finance/FinancialAccess.php',
        'app/Services/Finance/FinancialDocumentService.php',
        'app/Services/Finance/FinancialPeriodGuard.php',
        'app/Services/Finance/FinancialPeriodService.php',
        'app/Services/Finance/JournalPostingService.php',
        'app/Services/Finance/Money.php',
        'app/Services/Finance/OperationalJournalSync.php',
        'app/Services/IncomeStatement/Decimal.php',
        'app/Services/IncomeStatement/InvoiceRevenueAllocator.php',
        'app/Services/IncomeStatement/ReturnEvidenceAllocator.php',
        'app/Services/IncomeStatementPeriod.php',
        'app/Services/IncomeStatementService.php',
        'app/Services/ProductionService.php',
        // This migration was removed from source but persisted on the live
        // host after an overlay deployment. It aborts before completing, so
        // removing it before Laravel scans migrations is safe and prevents it
        // from blocking every subsequent deployment.
        'database/migrations/2026_11_24_130000_consolidate_tenant_branches.php',
        'resources/views/filament/exports/income-statement.blade.php',
        'resources/views/filament/pages/reports/income-statement.blade.php',
        // First version of Administration → Approval Passwords (one page, one
        // password per place), replaced by ApprovalPasswordResource. Left on
        // the host, Filament discovers both under administration/approval-passwords
        // and the menu links to a route that is never registered.
        'app/Filament/Pages/ApprovalPasswordsPage.php',
        'resources/views/filament/pages/approval-passwords.blade.php',
        // The first VISVAM import read two stock reports that were replaced by
        // the supplier master + product file (CatalogueSource).
        'app/Support/Visvams/InventoryPlan.php',
        'app/Support/Visvams/InventorySources.php',
        'app/Services/VisvamsOpeningBalances.php',
        // "What this supplier handles" (category picks on the supplier), replaced
        // by one supplier per product (products.supplier_id).
        'app/Services/SupplierHandling.php',
        'app/Support/Suppliers/HandledScope.php',
        'app/Models/Purchasing/SupplierProduct.php',
        'app/Filament/Resources/SupplierResource/RelationManagers/ProductsHandledRelationManager.php',
        // The product form's Supplier prices section: they are kept on the
        // supplier's Products tab and by its GRNs.
        'app/Filament/Forms/Components/SupplierPriceList.php',
        'resources/views/filament/forms/supplier-price-list.blade.php',
    ];

    // Called before Laravel boots so Filament cannot discover retired resources.
    public static function remove(string $baseDir): void
    {
        $files = array_map(fn (string $path): string => $baseDir.'/'.$path, self::FILES);
        $files = [...$files, ...(glob($baseDir.'/bootstrap/cache/filament/panels/*.php') ?: [])];

        foreach ($files as $file) {
            if (! file_exists($file) && ! is_link($file)) {
                continue;
            }

            if (is_dir($file) || ! unlink($file)) {
                throw new RuntimeException('Could not remove retired file: '.$file);
            }

            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($file, true);
            }
        }
    }
}
