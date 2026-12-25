# What is still to be ported

Built from `ledger.tsv` and the Rust code. An item is ticked when a Rust file says it ports that PHP class and has no TODO left.
Ticked does not yet mean checked side by side with PHP. Views and scripts have no class to match, so they stay open until CI marks them done.

Also required: every dropdown is searchable (done for all screens by `resources/js/searchable-select.ts`).

## Home page and its cards (2 of 20)

- [x] Dashboard — `app/Filament/Pages/Dashboard.php`
- [ ] RoleStatsOverview — `app/Filament/Resources/RoleResource/Widgets/RoleStatsOverview.php`
- [ ] SupplierPaymentOverview — `app/Filament/Resources/SupplierPaymentResource/Widgets/SupplierPaymentOverview.php`
- [ ] SupplierOverview — `app/Filament/Resources/SupplierResource/Widgets/SupplierOverview.php`
- [ ] UserStatsOverview — `app/Filament/Resources/UserResource/Widgets/UserStatsOverview.php`
- [ ] AccountBannerWidget — `app/Filament/Widgets/AccountBannerWidget.php`
- [ ] ClockWidget — `app/Filament/Widgets/ClockWidget.php`
- [ ] ExpiringStockWidget — `app/Filament/Widgets/ExpiringStockWidget.php`
- [ ] InvoiceTotalsOverview — `app/Filament/Widgets/InvoiceTotalsOverview.php`
- [ ] IsmsStatsOverview — `app/Filament/Widgets/IsmsStatsOverview.php`
- [ ] LowStockWidget — `app/Filament/Widgets/LowStockWidget.php`
- [ ] OutstandingDashboardWidget — `app/Filament/Widgets/OutstandingDashboardWidget.php`
- [ ] ProductMovementDashboardWidget — `app/Filament/Widgets/ProductMovementDashboardWidget.php`
- [ ] SalesAnalysisDashboardWidget — `app/Filament/Widgets/SalesAnalysisDashboardWidget.php`
- [ ] SalesOrderTotalsOverview — `app/Filament/Widgets/SalesOrderTotalsOverview.php`
- [ ] ExpiringStockTable — `app/Livewire/ExpiringStockTable.php`
- [ ] LowStockTable — `app/Livewire/LowStockTable.php`
- [ ] NonMovingStockTable — `app/Livewire/NonMovingStockTable.php`
- [x] QuickCustomerCreate — `app/Livewire/QuickCustomerCreate.php`
- [ ] ZeroStockTable — `app/Livewire/ZeroStockTable.php`

## Special pages (1 of 6)

- [ ] AiOrderRecommendations — `app/Filament/Pages/AiOrderRecommendations.php`
- [ ] EditProfile — `app/Filament/Pages/Auth/EditProfile.php`
- [x] Login — `app/Filament/Pages/Auth/Login.php`
- [ ] EmployeeInvoices — `app/Filament/Pages/Hris/EmployeeInvoices.php`
- [ ] SiteSettings — `app/Filament/Pages/SiteSettings.php`
- [ ] WriteCheque — `app/Filament/Pages/WriteCheque.php`

## Till (POS) (0 of 53)

- [ ] Pos — `app/Filament/Pages/Pos.php`
- [ ] pos — `resources/views/filament/pages/pos.blade.php`
- [ ] pos-outbox-badge — `resources/views/filament/partials/pos-outbox-badge.blade.php`
- [ ] pos-outbox-script — `resources/views/filament/partials/pos-outbox-script.blade.php`
- [ ] bill-employees — `resources/views/filament/pos/bill-employees.blade.php`
- [ ] cash-out-approval — `resources/views/filament/pos/cash-out-approval.blade.php`
- [ ] catalog-methods — `resources/views/filament/pos/catalog-methods.blade.php`
- [ ] catalog-store — `resources/views/filament/pos/catalog-store.blade.php`
- [ ] checkout-employees — `resources/views/filament/pos/checkout-employees.blade.php`
- [ ] checkout-notes — `resources/views/filament/pos/checkout-notes.blade.php`
- [ ] deal-methods — `resources/views/filament/pos/deal-methods.blade.php`
- [ ] discount-approval-status — `resources/views/filament/pos/discount-approval-status.blade.php`
- [ ] discount-approval — `resources/views/filament/pos/discount-approval.blade.php`
- [ ] discount-limit-methods — `resources/views/filament/pos/discount-limit-methods.blade.php`
- [ ] discount-popover — `resources/views/filament/pos/discount-popover.blade.php`
- [ ] employee-edit — `resources/views/filament/pos/employee-edit.blade.php`
- [ ] employee-multiselect — `resources/views/filament/pos/employee-multiselect.blade.php`
- [ ] employee-picker — `resources/views/filament/pos/employee-picker.blade.php`
- [ ] exchange-cover-methods — `resources/views/filament/pos/exchange-cover-methods.blade.php`
- [ ] exchange-cover — `resources/views/filament/pos/exchange-cover.blade.php`
- [ ] exchange-strip — `resources/views/filament/pos/exchange-strip.blade.php`
- [ ] grid-header — `resources/views/filament/pos/grid-header.blade.php`
- [ ] held-delete-methods — `resources/views/filament/pos/held-delete-methods.blade.php`
- [ ] held-delete — `resources/views/filament/pos/held-delete.blade.php`
- [ ] overlays — `resources/views/filament/pos/keyboard/overlays.blade.php`
- [ ] payment — `resources/views/filament/pos/keyboard/payment.blade.php`
- [ ] return-complete — `resources/views/filament/pos/keyboard/return-complete.blade.php`
- [ ] script — `resources/views/filament/pos/keyboard/script.blade.php`
- [ ] terminal — `resources/views/filament/pos/keyboard/terminal.blade.php`
- [ ] modal-keys — `resources/views/filament/pos/modal-keys.blade.php`
- [ ] price-change-approval — `resources/views/filament/pos/price-change-approval.blade.php`
- [ ] product-card — `resources/views/filament/pos/product-card.blade.php`
- [ ] quick-product-approval — `resources/views/filament/pos/quick-product-approval.blade.php`
- [ ] reprint-dialog — `resources/views/filament/pos/reprint-dialog.blade.php`
- [ ] return-approval — `resources/views/filament/pos/return-approval.blade.php`
- [ ] return-methods — `resources/views/filament/pos/return-methods.blade.php`
- [ ] return-panel — `resources/views/filament/pos/return-panel.blade.php`
- [ ] return-state — `resources/views/filament/pos/return-state.blade.php`
- [ ] serial-chips — `resources/views/filament/pos/serial-chips.blade.php`
- [ ] stock-withdrawal-approval — `resources/views/filament/pos/stock-withdrawal-approval.blade.php`
- [ ] voucher-encash — `resources/views/filament/pos/voucher-encash.blade.php`
- [ ] voucher-issue — `resources/views/filament/pos/voucher-issue.blade.php`
- [ ] customer-display — `resources/views/pos/customer-display.blade.php`
- [ ] cash-movement-80 — `resources/views/pos/print/cash-movement-80.blade.php`
- [ ] till-a4-letterhead — `resources/views/pos/print/partials/till-a4-letterhead.blade.php`
- [ ] till-a4-session — `resources/views/pos/print/partials/till-a4-session.blade.php`
- [ ] till-a4-styles — `resources/views/pos/print/partials/till-a4-styles.blade.php`
- [ ] session-close-80 — `resources/views/pos/print/session-close-80.blade.php`
- [ ] till-document — `resources/views/pos/print/till-document.blade.php`
- [ ] till-history-a4 — `resources/views/pos/print/till-history-a4.blade.php`
- [ ] till-pdf — `resources/views/pos/print/till-pdf.blade.php`
- [ ] till-session-a4 — `resources/views/pos/print/till-session-a4.blade.php`
- [ ] voucher-encashment-80 — `resources/views/pos/print/voucher-encashment-80.blade.php`

## List and form screens (43 of 60)

- [x] ApprovalPasswordResource — `app/Filament/Resources/ApprovalPasswordResource.php`
- [x] AuditLogResource — `app/Filament/Resources/AuditLogResource.php`
- [x] BarcodeLabelResource — `app/Filament/Resources/BarcodeLabelResource.php`
- [x] BinCardResource — `app/Filament/Resources/BinCardResource.php`
- [x] BranchResource — `app/Filament/Resources/BranchResource.php`
- [x] CardMachineResource — `app/Filament/Resources/CardMachineResource.php`
- [x] MovementsRelationManager — `app/Filament/Resources/CardMachineResource/RelationManagers/MovementsRelationManager.php`
- [x] SettlementsRelationManager — `app/Filament/Resources/CardMachineResource/RelationManagers/SettlementsRelationManager.php`
- [x] CartDiscountResource — `app/Filament/Resources/CartDiscountResource.php`
- [x] ChequeAccountResource — `app/Filament/Resources/ChequeAccountResource.php`
- [x] ChequeResource — `app/Filament/Resources/ChequeResource.php`
- [x] CreditNoteResource — `app/Filament/Resources/CreditNoteResource.php`
- [ ] CustomerResource — `app/Filament/Resources/CustomerResource.php`
- [x] CustomOrderResource — `app/Filament/Resources/CustomOrderResource.php`
- [x] DamageResource — `app/Filament/Resources/DamageResource.php`
- [ ] DealResource — `app/Filament/Resources/DealResource.php`
- [x] DepartmentResource — `app/Filament/Resources/DepartmentResource.php`
- [x] DiscountAuthorizationResource — `app/Filament/Resources/DiscountAuthorizationResource.php`
- [x] EmployeeResource — `app/Filament/Resources/EmployeeResource.php`
- [x] InvoicesRelationManager — `app/Filament/Resources/EmployeeResource/RelationManagers/InvoicesRelationManager.php`
- [ ] ExpenseCategoryResource — `app/Filament/Resources/ExpenseCategoryResource.php`
- [ ] ExpenseResource — `app/Filament/Resources/ExpenseResource.php`
- [ ] GrnResource — `app/Filament/Resources/GrnResource.php`
- [ ] InvoiceResource — `app/Filament/Resources/InvoiceResource.php`
- [x] LoyaltyBalanceResource — `app/Filament/Resources/LoyaltyBalanceResource.php`
- [x] LoyaltyProgramResource — `app/Filament/Resources/LoyaltyProgramResource.php`
- [x] LoyaltyTransactionResource — `app/Filament/Resources/LoyaltyTransactionResource.php`
- [x] MainCategoryResource — `app/Filament/Resources/MainCategoryResource.php`
- [ ] OtherIncomeCategoryResource — `app/Filament/Resources/OtherIncomeCategoryResource.php`
- [ ] OtherIncomeResource — `app/Filament/Resources/OtherIncomeResource.php`
- [x] PackagingProductResource — `app/Filament/Resources/PackagingProductResource.php`
- [x] ProductBundleResource — `app/Filament/Resources/ProductBundleResource.php`
- [x] ProductResource — `app/Filament/Resources/ProductResource.php`
- [x] ProductSerialResource — `app/Filament/Resources/ProductSerialResource.php`
- [x] ProfitCategoryResource — `app/Filament/Resources/ProfitCategoryResource.php`
- [x] ProfitEntryResource — `app/Filament/Resources/ProfitEntryResource.php`
- [ ] PurchaseOrderResource — `app/Filament/Resources/PurchaseOrderResource.php`
- [ ] QueuedSaleResource — `app/Filament/Resources/QueuedSaleResource.php`
- [x] QuotationResource — `app/Filament/Resources/QuotationResource.php`
- [x] RepairResource — `app/Filament/Resources/RepairResource.php`
- [ ] ReturnGrnResource — `app/Filament/Resources/ReturnGrnResource.php`
- [x] ReturnResource — `app/Filament/Resources/ReturnResource.php`
- [ ] RoleResource — `app/Filament/Resources/RoleResource.php`
- [ ] SalesOrderResource — `app/Filament/Resources/SalesOrderResource.php`
- [x] StockAdjustmentResource — `app/Filament/Resources/StockAdjustmentResource.php`
- [x] StockBatchResource — `app/Filament/Resources/StockBatchResource.php`
- [x] StockTransferResource — `app/Filament/Resources/StockTransferResource.php`
- [x] StockWithdrawalResource — `app/Filament/Resources/StockWithdrawalResource.php`
- [x] SubCategoryResource — `app/Filament/Resources/SubCategoryResource.php`
- [x] SupplierPaymentResource — `app/Filament/Resources/SupplierPaymentResource.php`
- [x] SupplierResource — `app/Filament/Resources/SupplierResource.php`
- [x] ProductsRelationManager — `app/Filament/Resources/SupplierResource/RelationManagers/ProductsRelationManager.php`
- [x] TillResource — `app/Filament/Resources/TillResource.php`
- [ ] TillSessionResource — `app/Filament/Resources/TillSessionResource.php`
- [ ] TransactionResource — `app/Filament/Resources/TransactionResource.php`
- [x] UnitOfMeasureResource — `app/Filament/Resources/UnitOfMeasureResource.php`
- [x] UnlistedItemCodeResource — `app/Filament/Resources/UnlistedItemCodeResource.php`
- [ ] UserResource — `app/Filament/Resources/UserResource.php`
- [ ] VoucherResource — `app/Filament/Resources/VoucherResource.php`
- [x] VoucherTypeResource — `app/Filament/Resources/VoucherTypeResource.php`

## Reports and analysis (0 of 30)

- [ ] AnalysisPage — `app/Filament/Pages/Analysis/AnalysisPage.php`
- [ ] OutstandingAnalysis — `app/Filament/Pages/Analysis/OutstandingAnalysis.php`
- [ ] ProductMovementAnalysis — `app/Filament/Pages/Analysis/ProductMovementAnalysis.php`
- [ ] SalesAnalysis — `app/Filament/Pages/Analysis/SalesAnalysis.php`
- [ ] CashMovementsReport — `app/Filament/Pages/Reports/CashMovementsReport.php`
- [ ] ProvidesInvoiceViewModal — `app/Filament/Pages/Reports/Concerns/ProvidesInvoiceViewModal.php`
- [ ] CustomersReport — `app/Filament/Pages/Reports/CustomersReport.php`
- [ ] EmployeeKpiReport — `app/Filament/Pages/Reports/EmployeeKpiReport.php`
- [ ] ExpensesReport — `app/Filament/Pages/Reports/ExpensesReport.php`
- [ ] ExpiryReport — `app/Filament/Pages/Reports/ExpiryReport.php`
- [ ] GrossProfitReport — `app/Filament/Pages/Reports/GrossProfitReport.php`
- [ ] InventoryReport — `app/Filament/Pages/Reports/InventoryReport.php`
- [ ] InvoiceOperationsAuditReport — `app/Filament/Pages/Reports/InvoiceOperationsAuditReport.php`
- [ ] InvoicesReport — `app/Filament/Pages/Reports/InvoicesReport.php`
- [ ] ItemDiscountWiseSalesReport — `app/Filament/Pages/Reports/ItemDiscountWiseSalesReport.php`
- [ ] MissingCostReport — `app/Filament/Pages/Reports/MissingCostReport.php`
- [ ] NetProfitReport — `app/Filament/Pages/Reports/NetProfitReport.php`
- [ ] PaymentMethodReport — `app/Filament/Pages/Reports/PaymentMethodReport.php`
- [ ] PaymentsReport — `app/Filament/Pages/Reports/PaymentsReport.php`
- [ ] ReportPage — `app/Filament/Pages/Reports/ReportPage.php`
- [ ] ReturnBox — `app/Filament/Pages/Reports/ReturnBox.php`
- [ ] ReturnsReport — `app/Filament/Pages/Reports/ReturnsReport.php`
- [ ] SalesAccumulationReport — `app/Filament/Pages/Reports/SalesAccumulationReport.php`
- [ ] SalesAnalyticsReport — `app/Filament/Pages/Reports/SalesAnalyticsReport.php`
- [ ] StockMovementsReport — `app/Filament/Pages/Reports/StockMovementsReport.php`
- [ ] StockReorderReport — `app/Filament/Pages/Reports/StockReorderReport.php`
- [ ] SupplierReport — `app/Filament/Pages/Reports/SupplierReport.php`
- [ ] UnlistedItemSalesReport — `app/Filament/Pages/Reports/UnlistedItemSalesReport.php`
- [ ] VoucherCashoutReport — `app/Filament/Pages/Reports/VoucherCashoutReport.php`
- [ ] VoucherSalesReport — `app/Filament/Pages/Reports/VoucherSalesReport.php`

## Master Control (admin panel) (9 of 24)

- [x] CentralAdminResource — `app/Filament/Central/Resources/CentralAdminResource.php`
- [ ] CustomInvoiceTemplateResource — `app/Filament/Central/Resources/CustomInvoiceTemplateResource.php`
- [ ] InvoiceTemplateResource — `app/Filament/Central/Resources/InvoiceTemplateResource.php`
- [ ] TenantDatabaseBackupResource — `app/Filament/Central/Resources/TenantDatabaseBackupResource.php`
- [x] TenantResource — `app/Filament/Central/Resources/TenantResource.php`
- [x] AuditLogsRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/AuditLogsRelationManager.php`
- [x] BranchesRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/BranchesRelationManager.php`
- [x] CardMachinesRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/CardMachinesRelationManager.php`
- [x] PaymentMethodsRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/PaymentMethodsRelationManager.php`
- [x] RolesRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/RolesRelationManager.php`
- [x] TillsRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/TillsRelationManager.php`
- [x] UsersRelationManager — `app/Filament/Central/Resources/TenantResource/RelationManagers/UsersRelationManager.php`
- [ ] CentralTenantsOverview — `app/Filament/Central/Widgets/CentralTenantsOverview.php`
- [ ] ClockWidget — `app/Filament/Central/Widgets/ClockWidget.php`
- [ ] HasTenantInsights — `app/Filament/Central/Widgets/Concerns/HasTenantInsights.php`
- [ ] RecentTenantsWidget — `app/Filament/Central/Widgets/RecentTenantsWidget.php`
- [ ] TenantActivityLogWidget — `app/Filament/Central/Widgets/TenantActivityLogWidget.php`
- [ ] TenantFinancialsWidget — `app/Filament/Central/Widgets/TenantFinancialsWidget.php`
- [ ] TenantMetricChart — `app/Filament/Central/Widgets/TenantMetricChart.php`
- [ ] TenantPeopleWidget — `app/Filament/Central/Widgets/TenantPeopleWidget.php`
- [ ] TenantSignalsWidget — `app/Filament/Central/Widgets/TenantSignalsWidget.php`
- [ ] TenantSummaryWidget — `app/Filament/Central/Widgets/TenantSummaryWidget.php`
- [ ] TenantUsagePieChart — `app/Filament/Central/Widgets/TenantUsagePieChart.php`
- [ ] TenantUsageWidget — `app/Filament/Central/Widgets/TenantUsageWidget.php`

## Left out on purpose: TA / archived invoices (0 of 5)

- [ ] AutoMarkTaInvoices — `app/Console/Commands/AutoMarkTaInvoices.php`
- [ ] TAInvoiceResource — `app/Filament/Resources/TAInvoiceResource.php`
- [ ] TaQuarantineActions — `app/Filament/Support/TaQuarantineActions.php`
- [ ] TAInvoiceTotalsOverview — `app/Filament/Widgets/TAInvoiceTotalsOverview.php`
- [ ] TAAutoMarkingService — `app/Services/TAAutoMarkingService.php`

## Everything behind the screens

| Kind | Ticked | Total |
|---|---|---|
| route | 0 | 254 |
| resource-page | 2 | 157 |
| model | 145 | 145 |
| service | 137 | 137 |
| view-page | 0 | 118 |
| support | 45 | 45 |
| filament-other | 3 | 29 |
| asset | 0 | 26 |
| controller | 15 | 26 |
| view-print | 0 | 25 |
| command | 2 | 23 |
| exporter | 0 | 21 |
| config | 0 | 19 |
| seeder | 0 | 18 |
| schedule | 0 | 12 |
| middleware | 0 | 7 |
| exception | 2 | 6 |
| form-component | 1 | 5 |
| provider | 1 | 5 |
| scope | 0 | 5 |
| test-support | 0 | 5 |
| view-livewire | 0 | 5 |
| action | 2 | 3 |
| mail | 1 | 3 |
| notification | 0 | 3 |
| view-email | 0 | 3 |
| auth-page | 0 | 2 |
| bootstrap | 0 | 2 |
| factory | 0 | 2 |
| job | 1 | 2 |
| policy | 0 | 2 |
| helper | 0 | 1 |
| trait | 0 | 1 |

## Bugs in the old system, copied as they are (you decide)

- Loyalty balances, "Adjust points": every confirmed submit crashes in PHP before anything is written ("Using $this when not in object context", AdjustLoyaltyPointsAction). The new system fails at the same point. Fix: call the existing loyalty_service::adjust there, and in PHP.
