<?php

namespace App\Filament\Resources;

use App\Filament\Pages\Hris\EmployeeInvoices;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\EmployeeResource\Pages\CreateEmployee;
use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\InvoicesRelationManager;
use App\Filament\Support\TableFilters;
use App\Models\People\Employee;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class EmployeeResource extends Resource
{
    use HasModulePermissions;

    protected static ?string $model = Employee::class;

    protected static string $permissionModuleKey = 'hris_employees';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'HRIS';

    protected static ?string $navigationLabel = 'Employee Master';

    protected static ?string $slug = 'hris/employees';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identity and personal details')->schema([
                TextInput::make('employee_id')->label('Employee ID')->required()->maxLength(30)
                    ->default(fn (): string => Employee::nextEmployeeId())
                    ->helperText(fn (?Employee $record): ?string => $record ? null : 'Suggested: the biggest code in use plus one.')
                    ->disabled(fn (?Employee $record): bool => $record?->invoices()->withoutGlobalScope(BranchScope::class)->exists() ?? false)
                    ->rule(fn (?Employee $record) => Rule::unique('employees', 'employee_id')
                        ->where('tenant_id', app(CurrentContext::class)->tenantId())->ignore($record?->id)),
                TextInput::make('first_name')->required()->maxLength(100),
                TextInput::make('middle_name')->maxLength(100),
                TextInput::make('last_name')->maxLength(100),
                DatePicker::make('date_of_birth')->maxDate(today()),
                Select::make('gender')->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say']),
                Select::make('marital_status')->options(['single' => 'Single', 'married' => 'Married', 'divorced' => 'Divorced', 'widowed' => 'Widowed']),
                TextInput::make('nic')->label('NIC')->maxLength(30),
                TextInput::make('nationality')->maxLength(100),
                TextInput::make('religion')->maxLength(100),
                Select::make('blood_group')->options(array_combine(
                    ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'],
                    ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'],
                )),
                Toggle::make('is_active')->label('Active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('employee_id')->label('Employee ID')->searchable()->sortable(),
            TextColumn::make('full_name')->label('Name')->searchable(['first_name', 'middle_name', 'last_name']),
            TextColumn::make('nic')->label('NIC')->searchable()->placeholder('—'),
            TextColumn::make('kpi_points')->label('Sale points')->state(fn (Employee $record): string => number_format($record->kpi_points, 2)),
            TextColumn::make('commission_balance')->label('Commission')
                ->state(fn (Employee $record): string => EmployeeInvoices::money($record->commission_balance))
                ->alignEnd(),
            IconColumn::make('is_active')->label('Active')->boolean(),
        ])->filters([
            TernaryFilter::make('is_active')->label('Active'),
            SelectFilter::make('gender')->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say']),
            SelectFilter::make('marital_status')->options(['single' => 'Single', 'married' => 'Married', 'divorced' => 'Divorced', 'widowed' => 'Widowed']),
            TableFilters::toggle('commission_owed', 'Commission owed', fn (Builder $query) => $query->where('commission_balance', '>', 0)),
        ])->recordActions([
            ViewAction::make(), EditAction::make(), DeleteAction::make(),
        ])->recordUrl(fn (Employee $record): ?string => static::canView($record) ? static::getUrl('view', ['record' => $record]) : null);
    }

    public static function canDelete(Model $record): bool
    {
        return static::hasModulePermission('delete') && ! $record->invoices()->withoutGlobalScope(BranchScope::class)->exists();
    }

    public static function getRelations(): array
    {
        return [InvoicesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmployees::route('/'),
            'create' => CreateEmployee::route('/create'),
            'view' => ViewEmployee::route('/{record}'),
            'edit' => EditEmployee::route('/{record}/edit'),
        ];
    }
}
