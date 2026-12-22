<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TenantPeopleWidget extends TableWidget
{
    use HasTenantInsights;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $this->insightTable($table, 'people')->heading('People & their usage')->defaultSort('events', 'desc')
            ->emptyStateHeading('No users for these tenants')
            ->columns([
                TextColumn::make('tenant')->label('Tenant')->searchable()->sortable()->wrap()
                    ->url(fn (array $record) => TenantResource::getUrl('edit', ['record' => $record['tenant_id']])),
                TextColumn::make('name')->label('Person')->searchable()->sortable()->wrap(),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('logins')->label('Sign-ins')->numeric()->sortable(),
                TextColumn::make('events')->label('Recorded actions')->numeric()->sortable(),
                TextColumn::make('invoices')->label('Invoices handled')->numeric()->sortable(),
                TextColumn::make('returns')->label('Returns handled')->numeric()->sortable(),
                TextColumn::make('refunded')->label('Cash refunded')->money(fn () => $this->insightReport()['currency'])->sortable()->toggleable(),
                TextColumn::make('last_activity')->label('Last action in period')->dateTime('d M Y H:i')->placeholder('No audit events')->sortable()->toggleable(),
                TextColumn::make('last_login')->label('Last sign-in (any date)')->dateTime('d M Y H:i')->placeholder('Never recorded')->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
