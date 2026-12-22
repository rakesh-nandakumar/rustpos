<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OtherIncomeResource\Pages\ManageOtherIncomes;
use App\Models\Finance\OtherIncome;

class OtherIncomeResource extends ProfitEntryResource
{
    protected static ?string $model = OtherIncome::class;

    protected static ?string $navigationLabel = 'Other Income';

    protected static string $permissionModuleKey = OtherIncome::MODULE;

    protected static ?int $navigationSort = 21;

    public static function getPages(): array
    {
        return ['index' => ManageOtherIncomes::route('/')];
    }
}
