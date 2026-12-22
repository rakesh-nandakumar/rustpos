<?php

namespace App\Filament\Resources\UnitOfMeasureResource\Pages;

use App\Filament\Resources\UnitOfMeasureResource;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\AuditLog;
use Filament\Resources\Pages\EditRecord;

class EditUnitOfMeasure extends EditRecord
{
    protected static string $resource = UnitOfMeasureResource::class;

    /** @var array<string, mixed> */
    protected array $originalValues = [];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->originalValues = $this->record->only([
            'name', 'is_fractional', 'is_active', 'sort_order',
            'default_is_batch_tracked', 'default_is_serial_tracked', 'default_is_expiry_tracked',
        ]);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var UnitOfMeasure $unit */
        $unit = $this->record;

        $changes = [];
        foreach ($this->originalValues as $field => $old) {
            if ($old !== $unit->{$field}) {
                $changes[$field] = ['from' => $old, 'to' => $unit->{$field}];
            }
        }

        // Worth spelling out in the log: changing a default re-points new
        // products only. Existing ones keep the flags they were saved with.
        $touchedDefaults = array_intersect_key($changes, array_flip([
            'default_is_batch_tracked', 'default_is_serial_tracked', 'default_is_expiry_tracked',
        ]));

        AuditLog::record('unit_of_measure.updated', $unit, [
            'code' => $unit->code,
            'name' => $unit->name,
            'changed' => array_keys($changes),
            'changes' => $changes,
            'description' => 'Updated unit of measure "'.$unit->name.'" ('.$unit->code.')'
                .($changes !== [] ? ' — changed: '.implode(', ', array_keys($changes)) : '').'.'
                .($touchedDefaults !== [] ? ' Tracking defaults apply to products created from now on; existing products are unchanged.' : ''),
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return UnitOfMeasureResource::getUrl('index');
    }
}
