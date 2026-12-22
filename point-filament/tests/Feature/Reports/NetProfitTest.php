<?php

use App\Filament\Pages\Reports\NetProfitReport;
use App\Filament\Resources\ExpenseCategoryResource\Pages\ManageExpenseCategories;
use App\Filament\Resources\ExpenseResource\Pages\ManageExpenses;
use App\Filament\Resources\OtherIncomeCategoryResource\Pages\ManageOtherIncomeCategories;
use App\Filament\Resources\OtherIncomeResource\Pages\ManageOtherIncomes;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\OtherIncome;
use App\Models\Finance\OtherIncomeCategory;
use App\Models\Finance\ProfitEntry;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\NetProfitService;
use App\Services\ProfitEntryService;
use App\Services\RecurringExpenseService;
use App\Services\ReturnService;
use App\Services\Storage\TenantStorage;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00'));
});

afterEach(fn () => Carbon::setTestNow());

function npEntry(string $model, string $classification, string $amount, string $date = '2026-11-10', array $extra = []): ProfitEntry
{
    $category = $model::CATEGORY::create(['name' => uniqid('Category '), 'classification' => $classification, 'is_active' => true]);

    return app(ProfitEntryService::class)->save(new $model, array_merge([
        'category_id' => $category->id, 'branch_id' => app(CurrentContext::class)->branchId(),
        'amount' => $amount, $model::DATE_COLUMN => $date, 'payment_status' => array_key_first($model::PAYMENT_STATUSES),
    ], $extra));
}

function npSale($branch, ?float $cost = 40)
{
    return app(CurrentContext::class)->runForBranch($branch->id, function () use ($branch, $cost) {
        $category = MainCategory::firstOrCreate(['sort_code' => 'NP'], ['name' => 'Profit products']);
        $product = Product::create(['name' => 'Profit product', 'sku' => uniqid('NP'),
            'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
        $grn = app(GrnService::class)->create(['branch_id' => $branch->id], [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => $cost, 'sale_price' => 100]]);
        app(GrnService::class)->confirm($grn, auth()->id());

        return app(InvoiceService::class)->create(['branch_id' => $branch->id, 'channel' => 'sales'], [['product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => 10, 'unit_price' => 100]])->fresh('items');
    });
}

function npEdit(ProfitEntry $entry, array $changes): ProfitEntry
{
    return app(ProfitEntryService::class)->save($entry, array_merge([
        'category_id' => $entry->category_id, 'branch_id' => $entry->branch_id, 'amount' => $entry->amount,
        $entry::DATE_COLUMN => $entry->{$entry::DATE_COLUMN}->toDateString(), 'payment_status' => $entry->payment_status,
        'recurrence' => $entry instanceof Expense ? $entry->recurrence : null,
    ], $changes));
}

it('calculates operating profit, profit before tax and net profit from recorded classifications', function (): void {
    npSale($this->branch);
    npEntry(OtherIncome::class, 'operating', '100.00');
    npEntry(OtherIncome::class, 'non_operating', '50.00');
    npEntry(Expense::class, 'operating', '200.00');
    npEntry(Expense::class, 'non_operating', '30.00');
    npEntry(Expense::class, 'finance', '20.00');
    npEntry(Expense::class, 'income_tax', '40.00');
    $report = app(NetProfitService::class)->report();
    expect($report['totals'])->toMatchArray(['net_sales' => 1000.0, 'cogs' => 400.0, 'gross_profit' => 600.0,
        'operating_profit' => 500.0, 'profit_before_tax' => 500.0, 'net_profit' => 460.0, 'net_margin' => 46.0, 'estimated' => false]);
    expect($report['monthly']['2026-11']['net_profit'])->toBe(460.0);
    expect(array_column($report['rows'], 'line'))->toContain('Net Profit', 'Finance Costs', 'Income Tax');
});

it('recognizes paid unpaid received and pending amounts by incurred or earned date', function (): void {
    npEntry(Expense::class, 'operating', '10.10', '2026-11-01', ['payment_status' => 'paid']);
    npEntry(Expense::class, 'operating', '20.20', '2026-11-30', ['payment_status' => 'unpaid']);
    npEntry(OtherIncome::class, 'operating', '30.30', '2026-11-02', ['payment_status' => 'received']);
    npEntry(OtherIncome::class, 'operating', '40.40', '2026-11-29', ['payment_status' => 'pending']);
    npEntry(Expense::class, 'operating', '900.00', '2026-10-31');
    npEntry(OtherIncome::class, 'operating', '800.00', '2026-12-01');
    $total = app(NetProfitService::class)->report()['totals'];
    expect($total['operating_expenses'])->toBe(30.3)->and($total['other_income'])->toBe(70.7)->and($total['net_profit'])->toBe(40.4)->and($total['net_margin'])->toBeNull();
});

it('delegates discounts VAT and returns to Gross Profit and propagates estimated costs', function (): void {
    $invoice = npSale($this->branch, null);
    $invoice->update(['discount' => 100, 'net_total' => 900]);
    $line = $invoice->items->first();
    app(ReturnService::class)->create(['branch_id' => $this->branch->id, 'refund_method' => 'cash'], [[
        'invoice_id' => $invoice->id, 'invoice_item_id' => $line->id, 'product_id' => $line->product_id,
        'quantity' => 1, 'unit_price' => 100, 'is_add_back_to_stock' => false,
        'reason_note' => 'Goods not received back.',
    ]]);
    npEntry(Expense::class, 'operating', '25.00');
    $gross = app(GrossProfitService::class)->report(['range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30'])['totals'];
    $net = app(NetProfitService::class)->report();
    expect($net['totals']['gross_profit'])->toBe(round($gross['gross_profit'], 2))->and($net['totals']['cogs'])->toBe(round($gross['cogs'], 2));
    expect($net['totals']['estimated'])->toBeTrue()->and($net['totals']['net_profit'])->toBe(round($gross['gross_profit'] - 25, 2));
    expect($net['warnings'])->not->toBeEmpty();
});

it('updates totals after edits deletes and category reclassification', function (): void {
    $expense = npEntry(Expense::class, 'operating', '50.00');
    $income = npEntry(OtherIncome::class, 'operating', '100.00');
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(50.0);
    npEdit($expense, ['amount' => '75.00', 'payment_status' => 'paid']);
    $income->category->update(['classification' => 'non_operating']);
    $total = app(NetProfitService::class)->report()['totals'];
    expect($total['net_profit'])->toBe(25.0)->and($total['other_operating_income'])->toBe(0.0)->and($total['non_operating_income'])->toBe(100.0);
    app(ProfitEntryService::class)->delete($expense);
    app(ProfitEntryService::class)->delete($income);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(0.0);
});

it('generates monthly occurrences once and never counts the template', function (): void {
    $template = npEntry(Expense::class, 'operating', '10.00', '2026-01-31', ['is_template' => true, 'recurrence' => 'monthly']);
    expect(Expense::where('template_id', $template->id)->count())->toBe(10);
    expect($template->next_occurrence_date->toDateString())->toBe('2026-11-30');
    expect(app(RecurringExpenseService::class)->generate($template))->toBe(0);
    $feb = Expense::where('template_id', $template->id)->where('occurrence_date', '2026-02-28')->firstOrFail();
    $mar = Expense::where('template_id', $template->id)->where('occurrence_date', '2026-03-31')->firstOrFail();
    npEdit($feb, ['expense_date' => '2026-03-01']);
    app(ProfitEntryService::class)->delete($mar);
    $template->update(['next_occurrence_date' => '2026-02-28']);
    expect(app(RecurringExpenseService::class)->generate($template))->toBe(0);
    $year = app(NetProfitService::class)->report(['range' => 'year', 'year' => 2026]);
    expect($year['totals']['operating_expenses'])->toBe(90.0)->and($year['monthly'])->toHaveCount(12);
    expect(Expense::withTrashed()->where('template_id', $template->id)->count())->toBe(10);
});

it('supports weekly yearly and inactive recurring templates without drifting dates', function (): void {
    $weekly = npEntry(Expense::class, 'operating', '5.00', '2026-11-01', ['is_template' => true, 'recurrence' => 'weekly']);
    expect(Expense::where('template_id', $weekly->id)->pluck('expense_date')->map->toDateString()->all())->toBe(['2026-11-01', '2026-11-08', '2026-11-15']);
    $yearly = npEntry(Expense::class, 'operating', '12.00', '2024-02-29', ['is_template' => true, 'recurrence' => 'yearly']);
    expect(Expense::where('template_id', $yearly->id)->pluck('expense_date')->map->toDateString()->all())->toBe(['2024-02-29', '2025-02-28', '2026-02-28']);
    $weekly->update(['is_active' => false]);
    expect(app(RecurringExpenseService::class)->generate($weekly, Carbon::parse('2027-01-01')))->toBe(0);
    npEdit($yearly, ['amount' => '15.00']);
    expect((float) Expense::where('template_id', $yearly->id)->first()->amount)->toBe(12.0);
});

it('warns about due ungenerated expenses and only counts generated occurrences', function (): void {
    $template = npEntry(Expense::class, 'operating', '50.00', '2026-11-20', ['is_template' => true, 'recurrence' => 'monthly']);
    Carbon::setTestNow(Carbon::parse('2026-11-21 12:00:00'));
    $report = app(NetProfitService::class)->report();
    expect($report['totals']['operating_expenses'])->toBe(0.0)->and(implode(' ', $report['warnings']))->toContain('Recurring expense entries are due');
    $this->artisan('expenses:generate-recurring')->assertSuccessful();
    $this->artisan('expenses:generate-recurring')->assertSuccessful();
    expect(Expense::where('template_id', $template->id)->count())->toBe(1);
    expect(app(NetProfitService::class)->report()['totals']['operating_expenses'])->toBe(50.0);
});

it('consolidates only authorized branches and rejects forged branch writes and filters', function (): void {
    npSale($this->branch);
    npEntry(Expense::class, 'operating', '10.00');
    $other = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    npSale($other);
    app(CurrentContext::class)->runForBranch($other->id, fn () => npEntry(Expense::class, 'operating', '500.00'));
    $foreignExpense = Expense::withoutGlobalScope(BranchScope::class)->where('branch_id', $other->id)->firstOrFail();
    $user = userWithPermissions('reports_net_profit.access', 'reports_expenses.access', 'reports_expenses.create', 'reports_expenses.edit');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(590.0);
    expect(fn () => app(NetProfitService::class)->report([], $other->id))->toThrow(HttpException::class);
    expect(fn () => npEdit($foreignExpense, ['amount' => '1.00']))->toThrow(HttpException::class);
    expect(fn () => npEntry(Expense::class, 'operating', '1.00', extra: ['branch_id' => $other->id]))->toThrow(HttpException::class);
});

it('enforces report and export financial grants and disabled cost tracking', function (): void {
    $user = userWithPermissions('reports_sales.access', 'reports_sales.export');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    $this->get(tenantUrl('/app/reports/net-profit'))->assertForbidden();
    expect(fn () => app(NetProfitService::class)->report())->toThrow(HttpException::class);
    $user = userWithPermissions('reports_net_profit.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test(NetProfitReport::class)->assertOk();
    expect($page->instance()->canExport())->toBeFalse();
    expect(fn () => $page->instance()->exportCsv())->toThrow(HttpException::class);
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    expect(NetProfitReport::canAccess())->toBeFalse();
});

it('renders the report charts filters CSV and PDF and refreshes saved changes', function (): void {
    $expense = npEntry(Expense::class, 'operating', '25.00');
    $page = Livewire::test(NetProfitReport::class)->assertOk()->assertSee('Monthly Net Profit')->assertSee('Income vs Expenses')->assertSee('Recorded Expense Distribution');
    expect($page->instance()->data()['totals']['net_profit'])->toBe(-25.0);
    $page->call('exportCsv')->assertFileDownloaded('net-profit.csv');
    $page->call('exportPdf')->assertFileDownloaded();
    npEdit($expense, ['amount' => '35.00']);
    $page->call('$refresh');
    expect($page->instance()->data()['totals']['net_profit'])->toBe(-35.0);
    $page->filterTable('period', ['range' => 'last_month']);
    expect($page->instance()->data()['totals']['net_profit'])->toBe(0.0);
    $page->filterTable('period', ['range' => 'selected_month', 'month' => '2026-11']);
    expect($page->instance()->data()['totals']['net_profit'])->toBe(-35.0);
    $this->get(tenantUrl('/app/reports/net-profit'))->assertOk();
});

it('supports category add view edit and deactivate through the masters', function (): void {
    Livewire::test(ManageExpenseCategories::class)->callAction('create', data: ['name' => 'Rent', 'code' => 'RENT', 'classification' => 'operating', 'is_active' => true])->assertHasNoActionErrors();
    $category = ExpenseCategory::where('code', 'RENT')->firstOrFail();
    Livewire::test(ManageExpenseCategories::class)->callTableAction('view', $category)->assertHasNoActionErrors()
        ->callTableAction('edit', $category, data: ['name' => 'Rent', 'code' => 'RENT', 'classification' => 'non_operating', 'is_active' => false])->assertHasNoActionErrors();
    expect($category->fresh()->is_active)->toBeFalse();
    Livewire::test(ManageOtherIncomeCategories::class)->callAction('create', data: ['name' => 'Rental Income', 'classification' => 'non_operating', 'is_active' => true])->assertHasNoActionErrors();
    expect(OtherIncomeCategory::where('name', 'Rental Income')->exists())->toBeTrue();
});

it('creates edits views and deletes entries through the normal management actions', function (): void {
    $category = ExpenseCategory::create(['name' => 'Electricity', 'classification' => 'operating', 'is_active' => true]);
    Livewire::test(ManageExpenses::class)->callAction('create', data: ['category_id' => $category->id, 'branch_id' => $this->branch->id,
        'amount' => '75.50', 'expense_date' => '2026-11-14', 'payment_status' => 'unpaid', 'is_template' => 0])->assertHasNoActionErrors();
    $expense = Expense::firstOrFail();
    Livewire::test(ManageExpenses::class)->callTableAction('view', $expense)->assertHasNoActionErrors()
        ->callTableAction('edit', $expense, data: ['amount' => '85.50', 'payment_status' => 'paid'])->assertHasNoActionErrors();
    expect((float) $expense->fresh()->amount)->toBe(85.5);
    Livewire::test(ManageExpenses::class)->callTableAction('delete', $expense)->assertHasNoActionErrors();
    expect($expense->fresh()->trashed())->toBeTrue();
    $category = OtherIncomeCategory::create(['name' => 'Commission', 'classification' => 'operating', 'is_active' => true]);
    Livewire::test(ManageOtherIncomes::class)->callAction('create', data: ['category_id' => $category->id, 'branch_id' => $this->branch->id,
        'amount' => '10.00', 'income_date' => '2026-11-14', 'payment_status' => 'pending'])->assertHasNoActionErrors();
    expect(OtherIncome::count())->toBe(1);
    foreach (['expenses', 'other-incomes', 'expense-categories', 'other-income-categories'] as $path) {
        $this->get(tenantUrl('/app/'.$path))->assertOk();
    }
});

it('validates monetary values categories payment methods and financial write permissions', function (): void {
    expect(fn () => npEntry(Expense::class, 'operating', '-1.00'))->toThrow(ValidationException::class);
    expect(fn () => npEntry(OtherIncome::class, 'operating', '1.001'))->toThrow(ValidationException::class);
    expect(fn () => OtherIncomeCategory::create(['name' => 'Tax', 'classification' => 'income_tax']))->toThrow(ValidationException::class);
    $expense = npEntry(Expense::class, 'operating', '10.00');
    $expense->category->update(['is_active' => false]);
    npEdit($expense, ['amount' => '11.00']);
    expect(fn () => npEntry(Expense::class, 'operating', '1.00', extra: ['category_id' => $expense->category_id]))->toThrow(ValidationException::class);
    expect(fn () => npEdit($expense, ['payment_method_id' => 999999]))->toThrow(ValidationException::class);
    $user = userWithPermissions('reports_expenses.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => npEdit($expense, ['amount' => '12.00']))->toThrow(HttpException::class);
    Livewire::test(ManageExpenses::class)->assertActionHidden('create');
});

it('isolates category and entry references between tenants', function (): void {
    $tenant = currentTestTenant();
    $expense = npEntry(Expense::class, 'operating', '20.00');
    testTenant();
    $this->seed(LookupSeeder::class);
    $otherBranch = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($otherBranch->id);
    $otherExpense = npEntry(Expense::class, 'operating', '500.00');
    $otherMethod = PaymentMethod::firstOrFail();
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($this->branch->id);
    expect(app(NetProfitService::class)->report()['totals']['operating_expenses'])->toBe(20.0);
    expect(fn () => npEdit($otherExpense, ['amount' => '1.00']))->toThrow(HttpException::class);
    expect(fn () => npEdit($expense, ['category_id' => $otherExpense->category_id]))->toThrow(ValidationException::class);
    expect(fn () => npEdit($expense, ['payment_method_id' => $otherMethod->id]))->toThrow(ValidationException::class);
});

it('uses tenant storage for attachments and records expenses independently of stock receipts', function (): void {
    $path = 'tenants/'.currentTestTenant()->id.'/profit-attachments/receipt.pdf';
    $this->mock(TenantStorage::class)->shouldReceive('putFile')->once()->with('profit-attachments', Mockery::type(UploadedFile::class))->andReturn($path);
    $expense = npEntry(Expense::class, 'operating', '12.00', extra: ['attachment_upload' => UploadedFile::fake()->create('receipt.pdf', 2, 'application/pdf')]);
    expect($expense->attachment_path)->toBe($path);
    npSale($this->branch);
    expect(Expense::count())->toBe(1)->and(OtherIncome::count())->toBe(0);
    expect(app(NetProfitService::class)->report()['totals']['operating_expenses'])->toBe(12.0);
    Livewire::test(ManageExpenses::class)
        ->filterTable('date', ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertCanSeeTableRecords([$expense])->assertCountTableRecords(1);
});

it('creates recurring expenses through the management screen and generates due entries idempotently', function (): void {
    $category = ExpenseCategory::create(['name' => 'Weekly transport', 'classification' => 'operating', 'is_active' => true]);
    $page = Livewire::test(ManageExpenses::class)->callAction('create', data: [
        'category_id' => $category->id, 'branch_id' => $this->branch->id, 'amount' => '15.00',
        'expense_date' => '2026-11-01', 'payment_status' => 'unpaid', 'is_template' => '1', 'recurrence' => 'weekly', 'is_active' => true,
    ])->assertHasNoActionErrors();
    expect(Expense::where('is_template', false)->count())->toBe(3);
    $page->callAction('generateDue')->assertHasNoActionErrors();
    expect(Expense::where('is_template', false)->count())->toBe(3);
    $template = Expense::where('is_template', true)->firstOrFail();
    $page->callTableAction('edit', $template, data: ['is_active' => false])->assertHasNoActionErrors();
    expect($template->fresh()->is_active)->toBeFalse();
});

it('rolls back partial recurring generation and safely retries it', function (): void {
    $fail = true;
    Event::listen('eloquent.creating: '.Expense::class, function (Expense $entry) use (&$fail): void {
        if ($fail && $entry->occurrence_date?->toDateString() === '2026-11-08') {
            throw new RuntimeException('Simulated occurrence failure');
        }
    });
    expect(fn () => npEntry(Expense::class, 'operating', '5.00', '2026-11-01', ['is_template' => true, 'recurrence' => 'weekly']))->toThrow(RuntimeException::class);
    expect(Expense::count())->toBe(0);
    $fail = false;
    npEntry(Expense::class, 'operating', '5.00', '2026-11-01', ['is_template' => true, 'recurrence' => 'weekly']);
    expect(Expense::where('is_template', false)->count())->toBe(3);
});

it('warns when recorded entries cannot be classified instead of inventing their treatment', function (): void {
    $entry = npEntry(Expense::class, 'operating', '25.00');
    DB::table('expense_categories')->where('id', $entry->category_id)->update(['classification' => 'unknown']);
    $report = app(NetProfitService::class)->report();
    expect($report['totals']['net_profit'])->toBe(0.0)->and($report['totals']['estimated'])->toBeTrue()
        ->and($report['monthly']['2026-11']['estimated'])->toBeTrue();
    expect(implode(' ', $report['warnings']))->toContain('no valid classification');
});

it('preserves referenced financial attachments during storage cleanup across branches', function (): void {
    $tenantId = currentTestTenant()->id;
    $prefix = 'tenants/'.$tenantId;
    $expensePath = $prefix.'/profit-attachments/expense.pdf';
    $incomePath = $prefix.'/profit-attachments/income.pdf';
    $orphanPath = $prefix.'/profit-attachments/orphan.pdf';
    $disk = Storage::fake('profit-attachments-test');
    foreach ([$expensePath, $incomePath, $orphanPath] as $path) {
        $disk->put($path, 'test receipt');
    }
    $otherBranch = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    $expense = app(CurrentContext::class)->runForBranch($otherBranch->id, fn () => npEntry(Expense::class, 'operating', '5.00'));
    $expense->update(['attachment_path' => $expensePath]);
    app(ProfitEntryService::class)->delete($expense);
    npEntry(OtherIncome::class, 'operating', '5.00')->update(['attachment_path' => $incomePath]);
    $storage = $this->mock(TenantStorage::class);
    $storage->shouldReceive('disk')->once()->andReturn($disk);
    $storage->shouldReceive('prefix')->with($tenantId)->once()->andReturn($prefix);
    $storage->shouldReceive('delete')->with($orphanPath)->once()->andReturnUsing(fn ($path) => $disk->delete($path));
    $this->artisan('storage:cleanup-orphans', ['--tenant' => $tenantId, '--force' => true])->assertSuccessful();
    $disk->assertExists([$expensePath, $incomePath]);
    $disk->assertMissing($orphanPath);
});

it('generates isolated occurrences for active and trial tenants through the scheduler command', function (): void {
    $activeTenant = currentTestTenant();
    $active = npEntry(Expense::class, 'operating', '10.00', '2026-11-20', ['is_template' => true, 'recurrence' => 'monthly']);
    $templates = [[$activeTenant, $active, 1]];
    foreach ([Tenant::STATUS_TRIAL => 1, Tenant::STATUS_SUSPENDED => 0] as $status => $expected) {
        $tenant = testTenant();
        $branch = testBranch();
        app(CurrentContext::class)->clearBranchCache();
        app(CurrentContext::class)->setBranch($branch->id);
        $template = npEntry(Expense::class, 'operating', '20.00', '2026-11-20', ['is_template' => true, 'recurrence' => 'monthly']);
        $tenant->update(['status' => $status]);
        $templates[] = [$tenant, $template, $expected];
    }
    app(CurrentContext::class)->setTenant($activeTenant);
    app(CurrentContext::class)->clearBranchCache();
    Carbon::setTestNow(Carbon::parse('2026-11-21 12:00:00'));
    auth()->logout();
    $this->artisan('expenses:generate-recurring')->assertSuccessful();
    $this->artisan('expenses:generate-recurring')->assertSuccessful();
    foreach ($templates as [$tenant, $template, $expected]) {
        $count = app(CurrentContext::class)->runForTenant($tenant, fn () => Expense::where('template_id', $template->id)->count());
        expect($count)->toBe($expected);
    }
});

it('keeps annual Gross Profit identical to its source with fractional COGS across months', function (): void {
    $january = npSale($this->branch);
    $january->created_at = Carbon::parse('2026-01-15 12:00:00');
    $january->save();
    $january->items->first()->update(['cogs_total' => '0.333333']);
    $november = npSale($this->branch);
    $november->items->first()->update(['cogs_total' => '0.333333']);
    $gross = app(GrossProfitService::class)->report(['range' => 'custom', 'from' => '2026-01-01', 'to' => '2026-12-31'])['totals'];
    $report = app(NetProfitService::class)->report(['range' => 'year', 'year' => 2026]);
    expect($report['totals']['gross_profit'])->toBe(round($gross['gross_profit'], 2))
        ->and($report['totals']['cogs'])->toBe(round($gross['cogs'], 2))
        ->and($report['totals']['net_profit'])->toBe(1999.33);
    expect($report['monthly']['2026-01']['net_profit'])->toBe(999.67)
        ->and($report['monthly']['2026-11']['net_profit'])->toBe(999.67);
});

it('shows a clear notification for server-side entry validation failures', function (): void {
    $category = ExpenseCategory::create(['name' => 'Rent', 'classification' => 'operating', 'is_active' => true]);
    $this->mock(ProfitEntryService::class)->shouldReceive('save')->once()
        ->andThrow(ValidationException::withMessages(['attachment_upload' => 'Attachment storage is unavailable.']));
    Livewire::test(ManageExpenses::class)->callAction('create', data: [
        'category_id' => $category->id, 'branch_id' => $this->branch->id, 'amount' => '10.00',
        'expense_date' => '2026-11-15', 'payment_status' => 'unpaid', 'is_template' => '0',
    ])->assertNotified('Entry could not be saved');
    expect(Expense::count())->toBe(0);
});
