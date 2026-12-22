<?php

use App\Filament\Resources\ExpenseCategoryResource\Pages\ManageExpenseCategories;
use App\Filament\Resources\ExpenseResource\Pages\ManageExpenses;
use App\Filament\Resources\OtherIncomeCategoryResource\Pages\ManageOtherIncomeCategories;
use App\Filament\Resources\OtherIncomeResource\Pages\ManageOtherIncomes;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\OtherIncome;
use App\Models\Finance\OtherIncomeCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\NetProfitService;
use App\Services\PermissionCatalog;
use App\Services\ProfitCategoryService;
use App\Services\ProfitEntryService;
use App\Services\Storage\TenantStorage;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->admin = fullAdmin();
    $this->actingAs($this->admin);
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
});

dataset('profit master modules', [
    'expenses' => [ExpenseCategory::class, ManageExpenseCategories::class, Expense::class, ManageExpenses::class],
    'other income' => [OtherIncomeCategory::class, ManageOtherIncomeCategories::class, OtherIncome::class, ManageOtherIncomes::class],
]);

function masterEntryData(string $entryClass, $category, $branch): array
{
    return ['category_id' => $category->id, 'branch_id' => $branch->id, 'amount' => '25.00',
        $entryClass::DATE_COLUMN => today()->toDateString(), 'payment_status' => array_key_first($entryClass::PAYMENT_STATUSES)];
}

function masterCrudActor($branch, string $module, array $actions): User
{
    $user = userWithPermissions(...array_map(fn ($action) => $module.'.'.$action, $actions));
    $user->warehouses()->attach($branch->id);

    return $user;
}

it('supports category create view edit deactivate and delete for an explicitly authorized non-admin', function ($categoryClass, $masterPage, $entryClass, $entryPage): void {
    $this->actingAs(masterCrudActor($this->branch, $categoryClass::MODULE, ['access', 'view', 'create', 'edit', 'delete']));
    $page = Livewire::test($masterPage)->assertOk()->callAction('create', data: [
        'name' => 'Office costs', 'code' => 'OFFICE', 'classification' => 'operating', 'is_active' => true,
    ])->assertHasNoActionErrors();
    $category = $categoryClass::where('code', 'OFFICE')->firstOrFail();
    $page->callTableAction('view', $category)->assertHasNoActionErrors()
        ->callTableAction('edit', $category, data: ['name' => 'Updated office', 'classification' => 'non_operating', 'is_active' => false])->assertHasNoActionErrors();
    expect($category->fresh()->name)->toBe('Updated office')->and($category->fresh()->is_active)->toBeFalse();
    $page->callTableAction('delete', $category)->assertHasNoActionErrors();
    expect($categoryClass::whereKey($category->id)->exists())->toBeFalse();
    $entryResource = $entryPage::getResource();
    expect($entryResource::canViewAny())->toBeFalse();
})->with('profit master modules');

it('blocks category writes for read-only grants and keeps master permissions separate from entry grants', function ($categoryClass, $masterPage, $entryClass): void {
    $category = $categoryClass::create(['name' => 'Read only', 'classification' => 'operating']);
    $this->actingAs(masterCrudActor($this->branch, $categoryClass::MODULE, ['access', 'view']));
    Livewire::test($masterPage)->assertOk()->assertActionHidden('create')->assertTableActionHidden('edit', $category)
        ->assertTableActionHidden('delete', $category)->callTableAction('view', $category)->assertHasNoActionErrors();
    expect(fn () => app(ProfitCategoryService::class)->save($category, ['name' => 'Forged']))->toThrow(HttpException::class);
    expect(fn () => app(ProfitCategoryService::class)->save(new $categoryClass, ['name' => 'Forged']))->toThrow(HttpException::class);
    expect(fn () => app(ProfitCategoryService::class)->delete($category))->toThrow(HttpException::class);
    $this->actingAs(masterCrudActor($this->branch, $entryClass::MODULE, ['access', 'view', 'create', 'edit', 'delete']));
    $resource = $masterPage::getResource();
    expect($resource::canViewAny())->toBeFalse();
})->with('profit master modules');

it('protects categories referenced by another branch or by deleted entries while allowing deactivation', function ($categoryClass, $masterPage, $entryClass): void {
    $category = $categoryClass::create(['name' => 'Historical category', 'classification' => 'operating']);
    $otherBranch = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    $entry = app(CurrentContext::class)->runForBranch($otherBranch->id, fn () => app(ProfitEntryService::class)->save(new $entryClass, masterEntryData($entryClass, $category, $otherBranch)));
    $actor = masterCrudActor($this->branch, $categoryClass::MODULE, ['access', 'view', 'edit', 'delete']);
    $this->actingAs($actor);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test($masterPage)->assertTableActionDisabled('delete', $category);
    expect(fn () => app(ProfitCategoryService::class)->delete($category))->toThrow(ValidationException::class);
    $this->actingAs($this->admin);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->runForBranch($otherBranch->id, fn () => app(ProfitEntryService::class)->delete($entry));
    $this->actingAs($actor);
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => app(ProfitCategoryService::class)->delete($category))->toThrow(ValidationException::class);
    $page->callTableAction('edit', $category, data: ['is_active' => false])->assertHasNoActionErrors();
    expect($category->fresh()->is_active)->toBeFalse()->and($entry->fresh()->trashed())->toBeTrue();
})->with('profit master modules');

it('validates category names codes and classifications and isolates category writes by tenant', function ($categoryClass, $masterPage): void {
    $category = app(ProfitCategoryService::class)->save(new $categoryClass, ['name' => ' Rent ', 'code' => ' RENT ', 'classification' => 'operating']);
    expect($category->name)->toBe('Rent')->and($category->code)->toBe('RENT');
    expect(fn () => app(ProfitCategoryService::class)->save(new $categoryClass, ['name' => 'Rent', 'classification' => 'operating']))->toThrow(ValidationException::class);
    expect(fn () => app(ProfitCategoryService::class)->save(new $categoryClass, ['name' => 'Another', 'code' => 'RENT', 'classification' => 'operating']))->toThrow(ValidationException::class);
    expect(fn () => app(ProfitCategoryService::class)->save($category, ['classification' => 'invalid']))->toThrow(ValidationException::class);
    $tenant = currentTestTenant();
    testTenant();
    $foreign = $categoryClass::create(['name' => 'Rent', 'classification' => 'operating']);
    app(CurrentContext::class)->setTenant($tenant);
    $forged = (new $categoryClass)->forceFill(['tenant_id' => $foreign->tenant_id]);
    expect(fn () => app(ProfitCategoryService::class)->save($forged, ['name' => 'Forged', 'classification' => 'operating']))->toThrow(HttpException::class);
    expect(fn () => app(ProfitCategoryService::class)->save($foreign, ['name' => 'Forged']))->toThrow(HttpException::class);
    expect(fn () => app(ProfitCategoryService::class)->delete($foreign))->toThrow(HttpException::class);
    Livewire::test($masterPage)->assertCanSeeTableRecords([$category])->assertCanNotSeeTableRecords([$foreign]);
})->with('profit master modules');

it('creates views edits and deletes income and expense entries with restricted grants and updates net profit', function ($categoryClass, $masterPage, $entryClass, $entryPage): void {
    $category = $categoryClass::create(['name' => 'Entry category', 'classification' => 'operating']);
    $actor = masterCrudActor($this->branch, $entryClass::MODULE, ['access', 'view', 'create', 'edit', 'delete']);
    $this->actingAs($actor);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test($entryPage)->callAction('create', data: masterEntryData($entryClass, $category, $this->branch) + ['is_template' => 0])->assertHasNoActionErrors();
    $entry = $entryClass::firstOrFail();
    $page->callTableAction('view', $entry)->assertHasNoActionErrors()
        ->callTableAction('edit', $entry, data: ['amount' => '37.50'])->assertHasNoActionErrors();
    expect((float) $entry->fresh()->amount)->toBe(37.5);
    $this->actingAs($this->admin);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe($entry instanceof Expense ? -37.5 : 37.5);
    $this->actingAs($actor);
    $page->callTableAction('delete', $entry)->assertHasNoActionErrors();
    expect($entry->fresh()->trashed())->toBeTrue();
    $this->actingAs($this->admin);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(0.0);
})->with('profit master modules');

it('blocks entry writes without their grants and rejects unauthorized branch writes', function ($categoryClass, $masterPage, $entryClass, $entryPage): void {
    $category = $categoryClass::create(['name' => 'Read entry', 'classification' => 'operating']);
    $data = masterEntryData($entryClass, $category, $this->branch);
    $entry = app(ProfitEntryService::class)->save(new $entryClass, $data);
    $actor = masterCrudActor($this->branch, $entryClass::MODULE, ['access', 'view']);
    $this->actingAs($actor);
    app(CurrentContext::class)->clearBranchCache();
    Livewire::test($entryPage)->assertActionHidden('create')->assertTableActionHidden('edit', $entry)->assertTableActionHidden('delete', $entry);
    expect(fn () => app(ProfitEntryService::class)->save($entry, $data))->toThrow(HttpException::class);
    expect(fn () => app(ProfitEntryService::class)->delete($entry))->toThrow(HttpException::class);
    $this->actingAs($this->admin);
    $otherBranch = testBranch();
    $this->actingAs(masterCrudActor($this->branch, $entryClass::MODULE, ['access', 'create']));
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => app(ProfitEntryService::class)->save(new $entryClass, array_merge($data, ['branch_id' => $otherBranch->id])))->toThrow(HttpException::class);
})->with('profit master modules');

it('rejects invalid entry categories before storing attachments', function ($categoryClass, $masterPage, $entryClass): void {
    $category = $categoryClass::create(['name' => 'Inactive category', 'classification' => 'operating', 'is_active' => false]);
    $this->mock(TenantStorage::class)->shouldNotReceive('putFile');
    $data = masterEntryData($entryClass, $category, $this->branch) + ['attachment_upload' => UploadedFile::fake()->create('receipt.pdf', 2, 'application/pdf')];
    expect(fn () => app(ProfitEntryService::class)->save(new $entryClass, $data))->toThrow(ValidationException::class);
})->with('profit master modules');

it('shows separate CRUD controls for both category masters in the role and user permission editors', function (): void {
    $role = Role::create(['name' => 'Category manager', 'is_active' => true]);
    $user = User::factory()->create();
    $page = Livewire::test(EditRole::class, ['record' => $role->id])->assertSee('Expense Categories')->assertSee('Other Income Categories');
    $page->fillForm(['permissions' => ['isms_expense_categories.access', 'isms_expense_categories.create', 'isms_expense_categories.delete']])->call('save')->assertHasNoFormErrors();
    expect($role->permissions()->pluck('name')->all())->toContain('isms_expense_categories.delete')->not->toContain('reports_expenses.delete');
    Livewire::test(EditUser::class, ['record' => $user->id])->assertSee('Expense Categories')->assertSee('Other Income Categories')
        ->fillForm(['permission_overrides' => ['grant' => ['isms_other_income_categories.access', 'isms_other_income_categories.edit'], 'revoke' => []]])
        ->call('save')->assertHasNoFormErrors();
    expect($user->fresh()->hasPermissionTo('isms_other_income_categories.edit'))->toBeTrue();
    $masters = collect(PermissionCatalog::matrix())->firstWhere('section', 'Master Data')['modules'];
    foreach (['isms_expense_categories', 'isms_other_income_categories'] as $key) {
        expect(collect($masters)->firstWhere('key', $key)['actions'])->toBe(['access', 'view', 'create', 'edit', 'delete']);
    }
});

it('upgrades equivalent master grants ceilings and exceptions without automatically granting new deletion powers', function ($categoryClass, $masterPage, $entryClass): void {
    $source = $entryClass::MODULE;
    $target = $categoryClass::MODULE;
    $user = masterCrudActor($this->branch, $source, ['access', 'view', 'create', 'edit', 'delete']);
    $user->permissionOverrides()->attach(Permission::where('name', $source.'.edit')->value('id'), ['type' => 'deny']);
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::where('name', 'like', $source.'.%')->pluck('id'));
    $tenant->flushEntitlementCache();
    $this->actingAs($user);
    expect($user->hasPermissionTo($target.'.access'))->toBeFalse();
    $migration = require database_path('migrations/2026_11_13_000006_register_profit_category_permissions.php');
    $migration->up();
    $migration->up();
    expect($user->hasPermissionTo($target.'.access'))->toBeTrue()
        ->and($user->hasPermissionTo($target.'.create'))->toBeTrue()
        ->and($user->hasPermissionTo($target.'.edit'))->toBeFalse()
        ->and($user->hasPermissionTo($target.'.delete'))->toBeFalse()
        ->and($tenant->entitledPermissionNames())->toContain($target.'.delete');
    expect(DB::table('role_permissions')->where('permission_id', Permission::where('name', $target.'.access')->value('id'))
        ->where('role_id', $user->roles()->first()->id)->count())->toBe(1);
    $this->artisan('menu:sync')->assertSuccessful();
    expect($user->hasPermissionTo($target.'.create'))->toBeTrue();
})->with('profit master modules');
