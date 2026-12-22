<?php

use App\Filament\Resources\DepartmentResource\Pages\CreateDepartment;
use App\Models\Department;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('creates an audited department and records its soft-delete actor', function (): void {
    $user = userWithPermissions('isms_departments.access', 'isms_departments.create');
    $this->actingAs($user);

    Livewire::test(CreateDepartment::class)
        ->fillForm(['name' => 'Footwear', 'is_active' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    $department = Department::where('name', 'Footwear')->firstOrFail();

    expect($department->created_by)->toBe($user->id)
        ->and($department->updated_by)->toBe($user->id);

    $department->delete();

    expect(Department::withTrashed()->findOrFail($department->id)->deleted_by)->toBe($user->id);
});
