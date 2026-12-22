<?php

namespace App\Filament\Resources\CardMachineResource\Pages;

use App\Filament\Resources\CardMachineResource;
use App\Models\Sales\CardMachine;
use App\Services\AuditLog;
use Filament\Resources\Pages\CreateRecord;

class CreateCardMachine extends CreateRecord
{
    protected static string $resource = CardMachineResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (filled($data['branch_id'] ?? null)) {
            CardMachineResource::assertBranchAccessible((int) $data['branch_id']);
        }

        // The identifier is issued by the model (CardMachine::booted()).
        unset($data['identifier']);

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var CardMachine $machine */
        $machine = $this->record;

        AuditLog::record('card_machine.created', $machine, [
            'name' => $machine->name,
            'identifier' => $machine->identifier,
            'branch' => $machine->branch?->name,
            'description' => 'Created card machine "'.$machine->name.'".',
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return CardMachineResource::getUrl('view', ['record' => $this->record]);
    }
}
