<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Support\TableFilters;
use App\Models\Finance\Expense;
use App\Models\Finance\ProfitEntry;
use App\Models\Lookups\PaymentMethod;
use App\Services\CurrentContext;
use App\Services\ProfitEntryService;
use App\Services\Storage\TenantStorage;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

abstract class ProfitEntryResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static function hasModulePermission(string $action): bool
    {
        return (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.access') ?? false)
            && (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.'.$action) ?? false);
    }

    public static function form(Schema $schema): Schema
    {
        $model = static::getModel();
        $fields = [
            Select::make('category_id')->label('Category')->required()->searchable()
                ->options(fn (?ProfitEntry $record): array => $model::CATEGORY::query()->where(fn ($q) => $q->where('is_active', true)
                    ->when($record, fn ($q) => $q->orWhere('id', $record->category_id)))->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('branch_id')->label('Branch')->required()
                ->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all())
                ->default(fn (): ?int => app(CurrentContext::class)->branchId()),
            TextInput::make('amount')->numeric()->required()->minValue(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')
                ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                ->helperText($model === Expense::class
                    ? 'Amount excluding VAT. Stock purchases, owner withdrawals, loan principal and internal transfers use their existing workflows.'
                    : 'Other earned income excluding VAT. POS sales are already included through invoices.'),
            DatePicker::make($model::DATE_COLUMN)->label($model === Expense::class ? 'Expense date' : 'Income date')->required()->default(today()),
            TextInput::make('reference')->maxLength(100),
            Select::make('payment_status')->options($model::PAYMENT_STATUSES)->required()->default(array_key_first($model::PAYMENT_STATUSES)),
            Select::make('payment_method_id')->label('Payment method')->searchable()
                ->options(fn (?ProfitEntry $record): array => PaymentMethod::query()->where(fn ($q) => $q->where('is_active', true)->whereNotIn('code', PaymentMethod::SYSTEM)
                    ->when($record, fn ($q) => $q->orWhere('id', $record->payment_method_id)))->pluck('name', 'id')->all()),
            Textarea::make('description')->maxLength(2000)->columnSpanFull(),
            FileUpload::make('attachment_upload')->label('Attachment')->storeFiles(false)->maxSize(10240)
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']),
            Placeholder::make('current_attachment')->label('Current attachment')
                ->visible(fn (?ProfitEntry $record): bool => filled($record?->attachment_path))
                ->content(function (?ProfitEntry $record): HtmlString {
                    $url = app(TenantStorage::class)->resolveUrl($record?->attachment_path);

                    return new HtmlString($url ? '<a href="'.e($url).'" target="_blank" rel="noopener">Open attachment</a>' : 'Attachment unavailable');
                }),
            Toggle::make('remove_attachment')->label('Remove attachment')->visible(fn (?ProfitEntry $record): bool => filled($record?->attachment_path)),
        ];
        if ($model === Expense::class) {
            $fields[] = Select::make('is_template')->label('Expense type')->options([0 => 'One-time entry', 1 => 'Recurring template'])
                ->default('0')->formatStateUsing(fn ($state): string => $state ? '1' : '0')
                ->required(fn (?ProfitEntry $record): bool => ! $record?->exists)->live()->disabled(fn (?ProfitEntry $record): bool => (bool) $record?->exists)
                ->helperText('A recurring template generates individual dated entries through today. Future entries are generated daily. The template itself is excluded from profit.');
            $fields[] = Select::make('recurrence')->options(Expense::RECURRENCES)->visible(fn (Get $get): bool => (bool) $get('is_template'))
                ->required(fn (Get $get): bool => (bool) $get('is_template'));
            $fields[] = Toggle::make('is_active')->label('Generate future occurrences')->default(true)->visible(fn (Get $get): bool => (bool) $get('is_template'));
        }

        return $schema->components($fields)->columns(2);
    }

    public static function table(Table $table): Table
    {
        $model = static::getModel();

        return static::standardTableDefaults($table)->columns([
            TextColumn::make($model::DATE_COLUMN)->label('Date')->date()->sortable(),
            TextColumn::make('category.name')->label('Category')->searchable(),
            TextColumn::make('branch.name')->label('Branch'),
            TextColumn::make('amount')->money(fn (): string => app(CurrentContext::class)->currencyCode())->sortable(),
            TextColumn::make('payment_status')->badge()->formatStateUsing(fn (string $state): string => $model::PAYMENT_STATUSES[$state]),
            TextColumn::make('reference')->searchable(),
            TextColumn::make('description')->searchable()->limit(60),
            ...($model === Expense::class ? [TextColumn::make('is_template')->label('Type')->badge()->formatStateUsing(fn ($state): string => $state ? 'Recurring template' : 'Entry'),
                TextColumn::make('next_occurrence_date')->label('Next occurrence')->date()] : []),
        ])->filters([
            SelectFilter::make('category_id')->label('Category')->options(fn (): array => $model::CATEGORY::pluck('name', 'id')->all()),
            SelectFilter::make('branch_id')->label('Branch')->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all()),
            SelectFilter::make('payment_status')->options($model::PAYMENT_STATUSES),
            Filter::make('date')->schema([DatePicker::make('from'), DatePicker::make('to')])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, fn ($q, $date) => $q->where($model::DATE_COLUMN, '>=', $date))
                    ->when($data['to'] ?? null, fn ($q, $date) => $q->where($model::DATE_COLUMN, '<=', $date))),
            ...($model === Expense::class ? [SelectFilter::make('is_template')->label('Type')->options([0 => 'Entries', 1 => 'Recurring templates'])] : []),
            TableFilters::amount('amount', 'Amount'),
        ])->headerActions(static::standardExportActions())
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions([
            ViewAction::make(),
            EditAction::make()->using(fn (ProfitEntry $record, array $data): ProfitEntry => static::saveEntry($record, $data)),
            DeleteAction::make()->using(function (ProfitEntry $record): bool {
                app(ProfitEntryService::class)->delete($record);

                return true;
            }),
        ])->defaultSort($model::DATE_COLUMN, 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['category', 'branch']);
    }

    public static function saveEntry(ProfitEntry $record, array $data): ProfitEntry
    {
        try {
            return app(ProfitEntryService::class)->save($record, $data);
        } catch (ValidationException $error) {
            Notification::make()->title('Entry could not be saved')
                ->body(collect($error->errors())->flatten()->implode(' '))->danger()->send();

            throw $error;
        }
    }
}
