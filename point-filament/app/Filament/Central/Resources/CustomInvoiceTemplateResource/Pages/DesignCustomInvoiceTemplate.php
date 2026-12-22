<?php

namespace App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages;

use App\Filament\Central\Resources\CustomInvoiceTemplateResource;
use App\Models\Central\CustomInvoiceTemplate;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;

class DesignCustomInvoiceTemplate extends Page
{
    protected static string $resource = CustomInvoiceTemplateResource::class;

    protected static ?string $title = 'Invoice Template Designer';

    public CustomInvoiceTemplate $record;

    public function getView(): string
    {
        return 'filament.custom-invoice-templates.design';
    }

    public function mount(string $record): void
    {
        $this->record = CustomInvoiceTemplate::findOrFail($record);

        // Ensure a layout exists so the designer always has something to show
        if (! $this->record->layout) {
            $this->record->layout = CustomInvoiceTemplate::defaultLayout($this->record->paper_size ?? 'thermal80');
            $this->record->save();
        }
    }

    public function getViewData(): array
    {
        return [
            'record' => $this->record,
            'variables' => CustomInvoiceTemplate::availableVariables(),
            'paperSizes' => CustomInvoiceTemplate::paperSizeOptions(),
            'layoutJson' => json_encode($this->record->layout ?? []),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('Preview')
                ->icon('heroicon-o-eye')
                ->url(fn (): string => route('custom-invoice-templates.preview', $this->record->getKey()))
                ->openUrlInNewTab(),
        ];
    }
}
