<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExpenseResource\Pages\ManageExpenses;
use App\Models\Finance\Expense;

class ExpenseResource extends ProfitEntryResource
{
    protected static ?string $model = Expense::class;

    protected static string $permissionModuleKey = Expense::MODULE;

    public static function getPages(): array
    {
        return ['index' => ManageExpenses::route('/')];
    }
}
