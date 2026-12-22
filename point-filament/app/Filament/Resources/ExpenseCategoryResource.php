<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExpenseCategoryResource\Pages\ManageExpenseCategories;
use App\Models\Finance\ExpenseCategory;

class ExpenseCategoryResource extends ProfitCategoryResource
{
    protected static ?string $model = ExpenseCategory::class;

    protected static string $permissionModuleKey = ExpenseCategory::MODULE;

    public static function getPages(): array
    {
        return ['index' => ManageExpenseCategories::route('/')];
    }
}
