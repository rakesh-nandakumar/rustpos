<?php

namespace App\Filament\Resources\UnlistedItemCodeResource\Pages;

use App\Filament\Resources\UnlistedItemCodeResource;
use App\Models\Catalog\UnlistedItemCode;
use App\Services\AuditLog;
use Filament\Resources\Pages\CreateRecord;

class CreateUnlistedItemCode extends CreateRecord
{
    protected static string $resource = UnlistedItemCodeResource::class;

    protected function afterCreate(): void
    {
        /** @var UnlistedItemCode $code */
        $code = $this->record;

        AuditLog::record('unlisted_item_code.created', $code, [
            'code' => $code->code,
            'name' => $code->name,
            'description' => 'Created unlisted item code '.$code->code.' ("'.$code->name.'").',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return UnlistedItemCodeResource::getUrl('index');
    }
}
