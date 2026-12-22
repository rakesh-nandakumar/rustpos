<?php

namespace App\Filament\Resources\TAInvoiceResource\Pages;

use App\Filament\Resources\Concerns\HasKpiHeader;
use App\Filament\Resources\TAInvoiceResource;
use App\Filament\Support\TaQuarantineActions;
use App\Filament\Widgets\TAInvoiceTotalsOverview;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListTAInvoices extends ListRecords
{
    use HasKpiHeader;

    protected static string $resource = TAInvoiceResource::class;

    protected static string $kpiWidget = TAInvoiceTotalsOverview::class;

    #[Url]
    public ?string $invoiceType = 'archived';

    public function mount(): void
    {
        if (! $this->invoiceType) {
            $this->invoiceType = session()->get('ta_invoice_view', 'archived');
        }
    }

    public function saveInvoiceType(string $type): void
    {
        session()->put('ta_invoice_view', $type);
        $this->invoiceType = $type;
    }

    public function getTitle(): string
    {
        return $this->invoiceType === 'normal' ? 'Normal Invoices' : 'Archived Invoices';
    }

    public function content(Schema $schema): Schema
    {
        $schema = parent::content($schema);

        return $schema->components([
            ...$schema->getComponents(),
            View::make('filament.pages.invoice-list-poller'),
        ]);
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        if ($this->invoiceType === 'normal') {
            $query->where('is_ta_invoice', false);
        } else {
            $query->where('is_ta_invoice', true);
        }

        return $query;
    }

    public function updatedTableFilters(): void
    {
        Notification::make()
            ->title('Filters applied successfully')
            ->success()
            ->duration(2000)
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('switch_to_open')
                ->label('Open View')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('gray')
                ->visible(fn (): bool => TillDetails::canViewTillDetails())
                ->url(fn (): string => TAInvoiceResource::getUrl('index')),
            Action::make('show_archived')
                ->label('Archived View')
                ->color($this->invoiceType === 'archived' ? 'primary' : 'gray')
                ->url(fn (): string => TAInvoiceResource::getUrl('hidden', ['invoiceType' => 'archived'])),
            Action::make('show_normal')
                ->label('Normal View')
                ->color($this->invoiceType === 'normal' ? 'primary' : 'gray')
                ->url(fn (): string => TAInvoiceResource::getUrl('hidden', ['invoiceType' => 'normal'])),
            TaQuarantineActions::forTenant(),
        ];
    }
}
