<?php

use App\Filament\Resources\MainCategoryResource\Pages\CreateMainCategory;
use App\Filament\Resources\MainCategoryResource\Pages\ListMainCategories;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\SubCategoryResource\Pages\CreateSubCategory;
use App\Filament\Resources\SubCategoryResource\Pages\ListSubCategories;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Lookups\UnitOfMeasure;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 2 (docs/migration-plan.md) — ported from MainCategoryController /
 * SubCategoryController. Covers permission gating, sort_code generation,
 * the inactive-parent guard, scoped name-uniqueness, and audit logging.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('blocks the main category list without isms_main_categories.access', function (): void {
    $user = userWithPermissions('dashboard.access');

    $this->actingAs($user)
        ->get(tenantUrl('/app/main-categories'))
        ->assertForbidden();
});

it('renders the main category and sub category list pages for a permitted user', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_sub_categories.access');

    $this->actingAs($user)->get(tenantUrl('/app/main-categories'))->assertOk();
    $this->actingAs($user)->get(tenantUrl('/app/sub-categories'))->assertOk();
});

it('generates a sort_code from the name on create and audits it', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_main_categories.create');
    $this->actingAs($user);

    Livewire::test(CreateMainCategory::class)
        ->fillForm(['name' => 'Electronics!!!', 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $category = MainCategory::where('name', 'Electronics!!!')->firstOrFail();
    expect($category->sort_code)->toBe('ELECT');
    expect(AuditLogModel::where('action', 'main_category.created')->where('subject_id', $category->id)->exists())->toBeTrue();
});

it('disambiguates a colliding sort_code with a numeric suffix', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_main_categories.create');
    $this->actingAs($user);

    MainCategory::create(['name' => 'Electronics', 'sort_code' => 'ELECT', 'is_active' => true]);

    Livewire::test(CreateMainCategory::class)
        ->fillForm(['name' => 'Electricals', 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(MainCategory::where('name', 'Electricals')->firstOrFail()->sort_code)->toBe('ELECT1');
});

it('allows the same main category name in different departments', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_main_categories.create');
    $this->actingAs($user);

    $slippers = Department::create(['name' => 'Slippers', 'is_active' => true]);
    $shoes = Department::create(['name' => 'Shoes', 'is_active' => true]);

    foreach ([$slippers, $shoes] as $department) {
        Livewire::test(CreateMainCategory::class)
            ->fillForm([
                'department_id' => $department->id,
                'name' => 'Gents',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();
    }

    expect(MainCategory::where('name', 'Gents')->count())->toBe(2);
});

it('rejects the same main category name twice in one department', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_main_categories.create');
    $this->actingAs($user);

    $department = Department::create(['name' => 'Slippers', 'is_active' => true]);
    MainCategory::create([
        'department_id' => $department->id,
        'name' => 'Gents',
        'sort_code' => 'GENTS',
        'is_active' => true,
    ]);

    Livewire::test(CreateMainCategory::class)
        ->fillForm([
            'department_id' => $department->id,
            'name' => 'Gents',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['name']);
});

it('refuses a sub category under an inactive main category even if crafted around the form', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create');
    $this->actingAs($user);

    $inactiveParent = MainCategory::create(['name' => 'Discontinued', 'sort_code' => 'DISC', 'is_active' => false]);

    Livewire::test(CreateSubCategory::class)
        ->fillForm(['main_category_id' => $inactiveParent->id, 'name' => 'Old Stuff', 'is_active' => true])
        ->call('create')
        ->assertHasFormErrors(['main_category_id']);

    expect(SubCategory::where('name', 'Old Stuff')->exists())->toBeFalse();
});

it('filters sub-category main-category options by the selected department', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create');
    $this->actingAs($user);

    $shoes = Department::create(['name' => 'Shoes', 'is_active' => true]);
    $clothing = Department::create(['name' => 'Clothing', 'is_active' => true]);
    $shoeCategory = MainCategory::create([
        'department_id' => $shoes->id,
        'name' => 'Footwear',
        'sort_code' => 'FOOT',
        'is_active' => true,
    ]);
    $clothingCategory = MainCategory::create([
        'department_id' => $clothing->id,
        'name' => 'Apparel',
        'sort_code' => 'APPAR',
        'is_active' => true,
    ]);

    $component = Livewire::test(CreateSubCategory::class);
    expect($component->instance()->form->getComponent('main_category_id')->getOptions())->toBe([]);

    $initialSelectKey = $component->instance()->form->getComponent('main_category_id')->getLivewireKey();
    $component->set('data.department_id', $shoes->id);
    $mainCategorySelect = $component->instance()->form->getComponent('main_category_id');
    $options = $mainCategorySelect->getOptions();

    expect($options)->toHaveKey($shoeCategory->id)
        ->and($options)->not->toHaveKey($clothingCategory->id)
        ->and($mainCategorySelect->getLivewireKey())->not->toBe($initialSelectKey);

    $component->set('data.main_category_id', $shoeCategory->id);
    expect($component->instance()->form->getComponent('main_category_id')->getOptions())
        ->toHaveKey($shoeCategory->id);

    $component->set('data.department_id', $clothing->id);
    $options = $component->instance()->form->getComponent('main_category_id')->getOptions();

    expect($options)->toHaveKey($clothingCategory->id)
        ->and($options)->not->toHaveKey($shoeCategory->id);
});

it('filters the sub-category list main-category filter by the selected department', function (): void {
    $this->actingAs(userWithPermissions('isms_sub_categories.access'));

    $shoes = Department::create(['name' => 'Shoes', 'is_active' => true]);
    $clothing = Department::create(['name' => 'Clothing', 'is_active' => true]);
    $shoeCategory = MainCategory::create([
        'department_id' => $shoes->id,
        'name' => 'Footwear',
        'sort_code' => 'FOOT',
        'is_active' => true,
    ]);
    $clothingCategory = MainCategory::create([
        'department_id' => $clothing->id,
        'name' => 'Apparel',
        'sort_code' => 'APPAR',
        'is_active' => true,
    ]);

    $component = Livewire::test(ListSubCategories::class);
    $getMainCategoryOptions = fn () => $component->instance()
        ->getTableFiltersForm()
        ->getComponent('main_category_id')
        ->getChildSchema()
        ->getComponent('value')
        ->getOptions();

    expect($getMainCategoryOptions())->toHaveKey($shoeCategory->id)
        ->and($getMainCategoryOptions())->toHaveKey($clothingCategory->id);

    $component->set('tableFilters.department_id.value', $shoes->id);
    expect($getMainCategoryOptions())->toHaveKey($shoeCategory->id)
        ->and($getMainCategoryOptions())->not->toHaveKey($clothingCategory->id);

    $component->set('tableFilters.department_id.value', $clothing->id);
    expect($getMainCategoryOptions())->toHaveKey($clothingCategory->id)
        ->and($getMainCategoryOptions())->not->toHaveKey($shoeCategory->id);
});

it('allows the same sub-category name under two different main categories', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create');
    $this->actingAs($user);

    $parentA = MainCategory::create(['name' => 'Category A', 'sort_code' => 'CATA', 'is_active' => true]);
    $parentB = MainCategory::create(['name' => 'Category B', 'sort_code' => 'CATB', 'is_active' => true]);
    SubCategory::create(['main_category_id' => $parentA->id, 'name' => 'Shared Name', 'sort_code' => 'SHARE', 'is_active' => true]);

    Livewire::test(CreateSubCategory::class)
        ->fillForm(['main_category_id' => $parentB->id, 'name' => 'Shared Name', 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SubCategory::where('name', 'Shared Name')->count())->toBe(2);
});

it('rejects a duplicate sub-category name within the same main category', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create');
    $this->actingAs($user);

    $parent = MainCategory::create(['name' => 'Category A', 'sort_code' => 'CATA', 'is_active' => true]);
    SubCategory::create(['main_category_id' => $parent->id, 'name' => 'Duplicate', 'sort_code' => 'DUP', 'is_active' => true]);

    Livewire::test(CreateSubCategory::class)
        ->fillForm(['main_category_id' => $parent->id, 'name' => 'Duplicate', 'is_active' => true])
        ->call('create')
        ->assertHasFormErrors(['name']);
});

it('allows tenants to create the same category tree and catalog product', function (): void {
    $foreignMain = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEVER', 'is_active' => true]);
    $foreignSub = SubCategory::create(['main_category_id' => $foreignMain->id, 'name' => 'Cola', 'sort_code' => 'COLA', 'is_active' => true]);
    Product::create([
        'name' => 'Classic Cola', 'sku' => 'BEVER-COLA-001', 'barcode' => '123456789',
        'main_category_id' => $foreignMain->id, 'sub_category_id' => $foreignSub->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    testTenant();
    $this->actingAs(userWithPermissions(
        'isms_main_categories.access', 'isms_main_categories.create',
        'isms_sub_categories.access', 'isms_sub_categories.create',
        'isms_products.access', 'isms_products.create',
    ));
    $unit = UnitOfMeasure::create(['name' => 'Each', 'code' => 'EACH', 'is_active' => true, 'sort_order' => 1]);

    Livewire::test(CreateMainCategory::class)
        ->fillForm(['name' => 'Beverages', 'is_active' => true])
        ->call('create')->assertHasNoFormErrors();
    $main = MainCategory::where('name', 'Beverages')->firstOrFail();
    expect($main->sort_code)->toBe('BEVER');

    Livewire::test(CreateSubCategory::class)
        ->fillForm(['main_category_id' => $main->id, 'name' => 'Cola', 'is_active' => true])
        ->call('create')->assertHasNoFormErrors();
    $sub = SubCategory::where('name', 'Cola')->firstOrFail();
    expect($sub->sort_code)->toBe('COLA');

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->fillForm(['name' => 'Classic Cola', 'barcode' => '123456789', 'main_category_id' => $main->id, 'sub_category_id' => $sub->id, 'base_unit_id' => $unit->id])
        ->call('create')->assertOk()->assertHasNoFormErrors();
    expect(Product::where('name', 'Classic Cola')->firstOrFail()->sku)->toBe('BEVER-COLA-001');
});

it('scopes the product form inline main category name check to its tenant', function (): void {
    MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEVER', 'is_active' => true]);
    testTenant();
    $department = Department::create(['name' => 'Drinks', 'is_active' => true]);
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_main_categories.create'));

    $action = TestAction::make('createOption')->schemaComponent('main_category_id');
    Livewire::test(CreateProduct::class)
        ->fillForm(['department_id' => $department->id])
        ->callAction($action, ['name' => 'Beverages'])
        ->assertHasNoActionErrors();
    $created = MainCategory::where('name', 'Beverages')->sole();
    expect(MainCategory::where('name', 'Beverages')->count())->toBe(1)
        ->and($created->sort_code)->toBe('BEVER');

    Livewire::test(CreateProduct::class)
        ->fillForm(['department_id' => $department->id])
        ->callAction($action, ['name' => 'Beverages'])
        ->assertHasActionErrors(['name' => 'unique']);
});

it('creates a department inline from the product form and selects it', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_departments.create'));

    $page = Livewire::test(CreateProduct::class)
        ->callAction(TestAction::make('createOption')->schemaComponent('department_id'), [
            'name' => 'Footwear',
            'description' => 'Shoes and sandals',
        ])
        ->assertHasNoActionErrors();

    $department = Department::where('name', 'Footwear')->sole();

    expect($department->is_active)->toBeTrue();
    $page->assertFormSet(['department_id' => $department->id]);
});

it('creates a sub category inline under the selected main category and selects it', function (): void {
    $department = Department::create(['name' => 'Beverages', 'is_active' => true]);
    $mainCategory = MainCategory::create([
        'department_id' => $department->id,
        'name' => 'Soft Drinks',
        'sort_code' => 'SOFTD',
        'is_active' => true,
    ]);

    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_sub_categories.create'));

    $page = Livewire::test(CreateProduct::class)
        ->fillForm(['department_id' => $department->id, 'main_category_id' => $mainCategory->id])
        ->callAction(TestAction::make('createOption')->schemaComponent('sub_category_id'), [
            'name' => 'Cola',
            'description' => 'Cola drinks',
        ])
        ->assertHasNoActionErrors();

    $subCategory = SubCategory::where('name', 'Cola')->sole();

    expect($subCategory->main_category_id)->toBe($mainCategory->id)
        ->and($subCategory->department_id)->toBe($department->id)
        ->and($subCategory->sort_code)->toBe('COLA')
        ->and($subCategory->is_active)->toBeTrue();
    $page->assertFormSet(['sub_category_id' => $subCategory->id]);
});

it('gates inline department and sub category creation by their respective permissions', function (): void {
    $department = Department::create(['name' => 'Beverages', 'is_active' => true]);
    $mainCategory = MainCategory::create([
        'department_id' => $department->id,
        'name' => 'Soft Drinks',
        'sort_code' => 'SOFTD',
        'is_active' => true,
    ]);

    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create'));

    $form = Livewire::test(CreateProduct::class)
        ->fillForm(['department_id' => $department->id, 'main_category_id' => $mainCategory->id])
        ->instance()->form;

    expect($form->getComponent('department_id')->getCreateOptionAction()?->isVisible())->toBeFalse()
        ->and($form->getComponent('sub_category_id')->getCreateOptionAction()?->isVisible())->toBeFalse();
});

it('scopes the subcategory form inline main category name check to its tenant', function (): void {
    MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEVER', 'is_active' => true]);
    testTenant();
    $this->actingAs(userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create', 'isms_main_categories.create'));

    $action = TestAction::make('createOption')->schemaComponent('main_category_id');
    Livewire::test(CreateSubCategory::class)
        ->callAction($action, ['name' => 'Beverages', 'is_active' => true])
        ->assertHasNoActionErrors();
    expect(MainCategory::where('name', 'Beverages')->count())->toBe(1);

    Livewire::test(CreateSubCategory::class)
        ->callAction($action, ['name' => 'Beverages', 'is_active' => true])
        ->assertHasActionErrors(['name' => 'unique']);
});

it('hides the inline create-main-category action from a user without isms_main_categories.create', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create');
    $this->actingAs($user);

    $component = Livewire::test(CreateSubCategory::class);
    $field = $component->instance()->form->getComponent('main_category_id');

    expect($field->getCreateOptionAction()?->isVisible())->toBeFalse();
});

it('shows the inline create-main-category action to a user who holds isms_main_categories.create', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.create', 'isms_main_categories.create');
    $this->actingAs($user);

    $component = Livewire::test(CreateSubCategory::class);
    $field = $component->instance()->form->getComponent('main_category_id');

    expect($field->getCreateOptionAction()?->isVisible())->toBeTrue();
});

it('deletes a main category that still has products, and restores it without disturbing them', function (): void {
    $user = userWithPermissions('isms_main_categories.access', 'isms_main_categories.delete');
    $this->actingAs($user);

    $category = MainCategory::create(['name' => 'Snacks', 'sort_code' => 'SNK', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Chips', 'sku' => 'SNK-GEN-001',
        'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    // In-use is no longer a reason to refuse — it's a soft delete, so the
    // product keeps resolving its category via ->withTrashed(); the category
    // just stops being offered on new products.
    Livewire::test(ListMainCategories::class)
        ->callTableAction('delete', $category)
        ->assertHasNoTableActionErrors();

    expect($category->refresh()->trashed())->toBeTrue();
    expect($product->refresh()->mainCategory)->not->toBeNull();
    expect(AuditLogModel::where('action', 'main_category.deleted')->where('subject_id', $category->id)->exists())->toBeTrue();

    Livewire::test(ListMainCategories::class)
        ->callTableAction('restore', $category)
        ->assertHasNoTableActionErrors();

    expect($category->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'main_category.restored')->where('subject_id', $category->id)->exists())->toBeTrue();
});

it('deletes a sub category that still has products, and restores it without disturbing them', function (): void {
    $user = userWithPermissions('isms_sub_categories.access', 'isms_sub_categories.delete');
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Drinks', 'sort_code' => 'DRK', 'is_active' => true]);
    $sub = SubCategory::create(['main_category_id' => $main->id, 'name' => 'Soda', 'sort_code' => 'SODA', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Cola', 'sku' => 'DRK-SODA-001',
        'main_category_id' => $main->id, 'sub_category_id' => $sub->id, 'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    Livewire::test(ListSubCategories::class)
        ->callTableAction('delete', $sub)
        ->assertHasNoTableActionErrors();

    expect($sub->refresh()->trashed())->toBeTrue();
    expect($product->refresh()->subCategory)->not->toBeNull();
    expect(AuditLogModel::where('action', 'sub_category.deleted')->where('subject_id', $sub->id)->exists())->toBeTrue();

    Livewire::test(ListSubCategories::class)
        ->callTableAction('restore', $sub)
        ->assertHasNoTableActionErrors();

    expect($sub->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'sub_category.restored')->where('subject_id', $sub->id)->exists())->toBeTrue();
});
