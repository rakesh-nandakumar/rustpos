<?php

namespace App\Filament\Resources\EmployeeResource\Pages;

use App\Filament\Pages\Hris\EmployeeInvoices;
use App\Filament\Resources\EmployeeResource;
use App\Models\People\Employee;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViewEmployee extends ViewRecord
{
    protected static string $resource = EmployeeResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identity and personal details')->schema([
                TextEntry::make('employee_id')->label('Employee ID'),
                TextEntry::make('full_name')->label('Name'),
                TextEntry::make('date_of_birth')->date()->placeholder('—'),
                TextEntry::make('gender')->placeholder('—'),
                TextEntry::make('marital_status')->placeholder('—'),
                TextEntry::make('nic')->label('NIC')->placeholder('—'),
                TextEntry::make('nationality')->placeholder('—'),
                TextEntry::make('religion')->placeholder('—'),
                TextEntry::make('blood_group')->placeholder('—'),
                TextEntry::make('is_active')->label('Status')->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive'),
            ])->columns(3),
            Section::make('Sales performance')->schema([
                TextEntry::make('kpi_points')->label('Sale points')->state(fn (Employee $record): string => number_format($record->kpi_points, 2)),
                TextEntry::make('sale_count')->label('Sales contributed')->state(fn (Employee $record): string => (string) $record->invoices()->count()),
                TextEntry::make('commission_balance')->label('Sales commission balance')
                    ->state(fn (Employee $record): string => app(CurrentContext::class)->currencySymbol().EmployeeInvoices::money($record->commission_balance))
                    ->helperText(fn (): string => ($rate = app(PosSettings::class)->employeeCommissionRate()) > 0
                        ? 'Earned at '.EmployeeInvoices::percent($rate).' of each sale now, shared with the other employees on it. Each sale keeps the rate it was made at.'
                        : 'No commission rate is set now (Master Control → POS). Sales made while one was set keep what they earned.'),
            ])->columns(3),
        ]);
    }
}
