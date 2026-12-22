<?php

namespace App\Filament\Resources\UnlistedItemCodeResource\Pages;

use App\Filament\Resources\UnlistedItemCodeResource;
use App\Models\Catalog\UnlistedItemCode;
use App\Services\AuditLog;
use Filament\Resources\Pages\EditRecord;

class EditUnlistedItemCode extends EditRecord
{
    protected static string $resource = UnlistedItemCodeResource::class;

    protected function afterSave(): void
    {
        /** @var UnlistedItemCode $code */
        $code = $this->record;
        $changed = array_keys($code->getChanges());

        AuditLog::record('unlisted_item_code.updated', $code, [
            'code' => $code->code,
            'name' => $code->name,
            'changed' => $changed,
            'description' => 'Updated unlisted item code '.$code->code.' ("'.$code->name.'")'
                .($changed !== [] ? ' — changed: '.implode(', ', $changed) : '').'.',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return UnlistedItemCodeResource::getUrl('index');
    }
}
