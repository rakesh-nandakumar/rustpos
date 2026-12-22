<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Resources\GrnResource;
use App\Filament\Resources\ReturnGrnResource;
use App\Filament\Resources\SupplierPaymentResource;
use App\Filament\Resources\SupplierResource;
use App\Services\CurrentContext;
use App\Services\SupplierInvoiceService;
use App\Services\SupplierService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;

class ViewSupplier extends ViewRecord
{
    protected static string $resource = SupplierResource::class;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::SevenExtraLarge;
    }

    public function mount($record): void
    {
        parent::mount($record);
        $this->record->load(['grns.grnStatus', 'returnGrns.returnGrnStatus']);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('create_grn')
                ->label('Create GRN')
                ->icon('heroicon-o-inbox-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => GrnResource::canCreate())
                ->url(fn () => GrnResource::getUrl('create', ['supplier' => $this->getRecord()->id])),
            Action::make('create_prn')
                ->label('Create PRN')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->visible(fn (): bool => ReturnGrnResource::canCreate())
                ->url(fn () => ReturnGrnResource::getUrl('create', ['supplier' => $this->getRecord()->id])),
            Action::make('add_supplier_invoice')
                ->label('Add Supplier Invoice')
                ->icon('heroicon-o-document-plus')
                ->color('primary')
                ->visible(fn (): bool => SupplierPaymentResource::canCreate())
                ->modalHeading('Add Supplier Invoice')
                ->modalSubmitActionLabel('Add invoice')
                ->form([
                    Placeholder::make('supplier_name')
                        ->label('Supplier name')
                        ->content(fn (): string => $this->getRecord()->name),
                    DatePicker::make('invoice_date')
                        ->label('Date')
                        ->required()
                        ->default(today())
                        ->maxDate(today()),
                    TextInput::make('invoice_number')
                        ->label('Supplier invoice no.')
                        ->required()
                        ->maxLength(200),
                    TextInput::make('total_value')
                        ->label('Total value')
                        ->required()
                        ->numeric()
                        ->minValue(0.01)
                        ->maxValue(999999999999.99)
                        ->rule('decimal:0,2')
                        ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol()),
                ])
                ->action(function (array $data): void {
                    app(SupplierInvoiceService::class)->record($this->getRecord(), $data);
                    Notification::make()->success()->title('Supplier invoice added')->send();
                }),
            Action::make('reduce_amount_owed')
                ->label('Reduce Amount Owed')
                ->icon('heroicon-o-minus-circle')
                ->color('warning')
                ->visible(fn (): bool => SupplierPaymentResource::canCreate()
                    && (float) $this->getRecord()->outstanding_balance > 0)
                ->modalHeading('Reduce Amount Owed')
                ->modalDescription(fn (): string => 'Currently owed: '.app(CurrentContext::class)->currencySymbol().' '.number_format((float) $this->getRecord()->outstanding_balance, 2))
                ->modalSubmitActionLabel('Apply reduction')
                ->form([
                    Placeholder::make('supplier_name')
                        ->label('Supplier')
                        ->content(fn (): string => $this->getRecord()->name),
                    Select::make('reason')
                        ->label('Reason')
                        ->options([
                            'shortage' => 'Shortage',
                            'return' => 'Return',
                            'damage' => 'Damage',
                            'other' => 'Other',
                        ])
                        ->required()
                        ->live(),
                    TextInput::make('other_reason')
                        ->label('Specify reason')
                        ->maxLength(200)
                        ->visible(fn (Get $get): bool => $get('reason') === 'other')
                        ->required(fn (Get $get): bool => $get('reason') === 'other'),
                    TextInput::make('amount')
                        ->label('Reduction amount')
                        ->required()
                        ->numeric()
                        ->minValue(0.01)
                        ->maxValue(fn (): float => max(0, (float) $this->getRecord()->fresh()->outstanding_balance))
                        ->rule('decimal:0,2')
                        ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol()),
                ])
                ->action(function (array $data): void {
                    $supplier = $this->getRecord();
                    app(SupplierService::class)->reduceOwing(
                        $supplier,
                        (float) $data['amount'],
                        (string) $data['reason'],
                        $data['other_reason'] ?? null,
                    );
                    $supplier->refresh();

                    Notification::make()->success()->title('Amount owed reduced')->send();
                }),
            Action::make('pay_supplier')
                ->label('Pay Supplier')
                ->icon('heroicon-o-banknotes')
                ->url(fn () => SupplierPaymentResource::getUrl('create', [
                    'supplier' => $this->getRecord()->id,
                    'amount' => $this->getRecord()->outstanding_balance,
                ]))
                ->color('success')
                ->visible(fn (): bool => SupplierPaymentResource::canCreate()),
        ];
    }
}
