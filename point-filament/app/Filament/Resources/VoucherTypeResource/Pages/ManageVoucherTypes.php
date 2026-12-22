<?php

namespace App\Filament\Resources\VoucherTypeResource\Pages;

use App\Filament\Resources\VoucherTypeResource;
use App\Models\Lookups\VoucherType;
use App\Services\AuditLog;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageVoucherTypes extends ManageRecords
{
    protected static string $resource = VoucherTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->after(fn (VoucherType $record) => AuditLog::record('voucher_type.created', $record, ['name' => $record->name])),
        ];
    }
}
