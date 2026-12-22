<?php

namespace App\Filament\Resources\OtherIncomeCategoryResource\Pages;

use App\Filament\Resources\OtherIncomeCategoryResource;
use App\Models\Finance\OtherIncomeCategory;
use App\Services\ProfitCategoryService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOtherIncomeCategories extends ManageRecords
{
    protected static string $resource = OtherIncomeCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data): OtherIncomeCategory => app(ProfitCategoryService::class)->save(new OtherIncomeCategory, $data))];
    }
}
