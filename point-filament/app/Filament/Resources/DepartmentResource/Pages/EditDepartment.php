<?php

namespace App\Filament\Resources\DepartmentResource\Pages;

use App\Filament\Resources\DepartmentResource;
use App\Models\Department;
use App\Services\AuditLog;
use Filament\Resources\Pages\EditRecord;

class EditDepartment extends EditRecord
{
    protected static string $resource = DepartmentResource::class;

    /**
     * @var array<string, mixed>
     */
    protected array $originalValues = [];

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->originalValues = $this->record->only(['name', 'description', 'is_active']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Department $department */
        $department = $this->record;

        $changes = [];
        foreach ($this->originalValues as $field => $old) {
            if ($old !== $department->{$field}) {
                $changes[$field] = ['from' => $old, 'to' => $department->{$field}];
            }
        }

        AuditLog::record('department.updated', $department, [
            'name' => $department->name,
            'changed' => array_keys($changes),
            'changes' => $changes,
            'description' => 'Updated department "'.$department->name.'"'
                .($changes !== [] ? ' — changed: '.implode(', ', array_keys($changes)) : '').'.',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return DepartmentResource::getUrl('index');
    }
}
