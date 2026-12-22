<?php

namespace App\Filament\Resources\DepartmentResource\Pages;

use App\Filament\Resources\DepartmentResource;
use App\Models\Department;
use App\Services\AuditLog;
use Filament\Resources\Pages\CreateRecord;

class CreateDepartment extends CreateRecord
{
    protected static string $resource = DepartmentResource::class;

    protected function afterCreate(): void
    {
        /** @var Department $department */
        $department = $this->record;

        AuditLog::record('department.created', $department, [
            'name' => $department->name,
            'description' => 'Created department "'.$department->name.'"'.($department->is_active ? '' : ' (inactive)').'.',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return DepartmentResource::getUrl('index');
    }
}
