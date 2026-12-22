<?php

namespace App\Filament\Central\Widgets;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Widgets\Concerns\HasTenantInsights;
use App\Models\AuditLog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class TenantActivityLogWidget extends TableWidget
{
    use HasTenantInsights;

    protected int|string|array $columnSpan = 'full';

    protected function activityQuery(): Builder
    {
        $scope = $this->insightScope();

        return AuditLog::query()->whereIn('tenant_id', $scope['ids'])
            ->where('created_at', '>=', $scope['from'])->where('created_at', '<=', now());
    }

    public function table(Table $table): Table
    {
        return $table->heading('Who did what?')->description('Latest recorded actions for the filtered tenants, including today. The period controls how far back to look.')
            ->query(fn () => $this->activityQuery()->with(['tenant', 'actor']))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('tenant.name')->label('Tenant')->searchable()->wrap()
                    ->url(fn (AuditLog $record) => TenantResource::getUrl('edit', ['record' => $record->tenant_id])),
                TextColumn::make('actor.name')->label('Person')->placeholder('System / former user')->searchable()->wrap(),
                TextColumn::make('action')->label('Activity')->formatStateUsing(fn ($state) => Str::headline(str_replace('.', ' ', $state)))->badge()->searchable(),
                TextColumn::make('description')->label('What happened')->wrap()->limit(140)->toggleable(),
            ])->defaultSort('created_at', 'desc')->paginationPageOptions([10, 25, 50])->defaultPaginationPageOption(10)
            ->filters([
                SelectFilter::make('action')->label('Activity type')->options(fn () => $this->activityQuery()->select('action')->distinct()->orderBy('action')->pluck('action', 'action')
                    ->map(fn ($action) => Str::headline(str_replace('.', ' ', $action)))->all())->searchable(),
            ])->emptyStateHeading('No recorded activity for these tenants')->poll('60s');
    }
}
