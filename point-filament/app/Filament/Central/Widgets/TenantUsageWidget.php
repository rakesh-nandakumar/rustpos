<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TenantUsageWidget extends TableWidget
{
    use HasTenantInsights;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $this->insightTable($table, 'tenants')->heading('Who is using the system?')->defaultSort('events', 'desc')
            ->emptyStateHeading('No tenant usage for these filters')
            ->columns([
                TextColumn::make('name')->label('Tenant')->searchable()->sortable()->wrap()
                    ->url(fn (array $record) => TenantResource::getUrl('edit', ['record' => $record['id']])),
                TextColumn::make('users')->label('User accounts')->numeric()->sortable(),
                TextColumn::make('active_users')->label('Users with activity')->numeric()->sortable()->tooltip('Users with a saved audit event, invoice or return during the selected period. This does not mean currently online.'),
                TextColumn::make('logins')->label('Sign-ins')->numeric()->sortable(),
                TextColumn::make('events')->label('Recorded actions')->numeric()->sortable(),
                TextColumn::make('invoices')->label('Invoices')->numeric()->sortable(),
                TextColumn::make('last_activity')->label('Last recorded action')->dateTime('d M Y H:i')->placeholder('None in period')->sortable(),
                TextColumn::make('storage_bytes')->label('File storage')->formatStateUsing(fn ($state) => TenantResource::formatBytes((int) $state))->placeholder('Not checked')->sortable()->toggleable(),
                TextColumn::make('storage_calculated_at')->label('Storage last checked')->dateTime('d M Y H:i')->placeholder('Not checked')->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
