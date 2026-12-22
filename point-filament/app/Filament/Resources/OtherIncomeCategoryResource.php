<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OtherIncomeCategoryResource\Pages\ManageOtherIncomeCategories;
use App\Models\Finance\OtherIncomeCategory;

class OtherIncomeCategoryResource extends ProfitCategoryResource
{
    protected static ?string $model = OtherIncomeCategory::class;

    protected static string $permissionModuleKey = OtherIncomeCategory::MODULE;

    public static function getPages(): array
    {
        return ['index' => ManageOtherIncomeCategories::route('/')];
    }
}
