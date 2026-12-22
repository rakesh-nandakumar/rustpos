<?php

namespace App\Filament\Resources\UnitOfMeasureResource\Pages;

use App\Filament\Resources\UnitOfMeasureResource;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\AuditLog;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateUnitOfMeasure extends CreateRecord
{
    protected static string $resource = UnitOfMeasureResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Codes are compared verbatim throughout (UnitOfMeasure::findByCode,
        // the constants, the Ribundu importer's unit map), so normalise once
        // here rather than trusting whatever case was typed.
        $data['code'] = Str::upper(trim((string) $data['code']));

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var UnitOfMeasure $unit */
        $unit = $this->record;

        AuditLog::record('unit_of_measure.created', $unit, [
            'code' => $unit->code,
            'name' => $unit->name,
            'defaults' => $unit->trackingDefaults(),
            'description' => 'Created unit of measure "'.$unit->name.'" ('.$unit->code.').',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return UnitOfMeasureResource::getUrl('index');
    }
}
