<?php

namespace App\Filament\Resources\CardMachineResource\Pages;

use App\Filament\Resources\CardMachineResource;
use App\Models\Sales\CardMachine;
use App\Services\AuditLog;
use Filament\Resources\Pages\EditRecord;

class EditCardMachine extends EditRecord
{
    protected static string $resource = CardMachineResource::class;

    /** @var array<string, mixed> */
    protected array $originalAttributes = [];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['branch_id'] ?? null)) {
            CardMachineResource::assertBranchAccessible((int) $data['branch_id']);
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        /** @var CardMachine $machine */
        $machine = $this->record;

        $this->originalAttributes = $machine->only([
            'name', 'branch_id', 'provider', 'terminal_id', 'merchant_id', 'is_active', 'is_ta_machine',
        ]);
    }

    protected function afterSave(): void
    {
        /** @var CardMachine $machine */
        $machine = $this->record;

        $changes = [];
        foreach ($this->originalAttributes as $field => $old) {
            if ($old !== $machine->{$field}) {
                $changes[$field] = ['from' => $old, 'to' => $machine->{$field}];
            }
        }

        AuditLog::record('card_machine.updated', $machine, [
            'name' => $machine->name,
            'changed' => array_keys($changes),
            'changes' => $changes,
            'description' => 'Updated card machine "'.$machine->name.'"'
                .($changes !== [] ? ' — changed: '.implode(', ', array_keys($changes)) : '').'.',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return CardMachineResource::getUrl('view', ['record' => $this->record]);
    }
}
