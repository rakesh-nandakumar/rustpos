<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\Pages\ManageProfitEntries;
use App\Models\Finance\Expense;
use App\Services\RecurringExpenseService;
use Filament\Actions\Action;

class ManageExpenses extends ManageProfitEntries
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [...parent::getHeaderActions(), Action::make('generateDue')->label('Generate due entries')
            ->authorize(fn (): bool => ExpenseResource::canViewAny() && ExpenseResource::canCreate())
            ->action(function (): void {
                abort_unless(ExpenseResource::canViewAny() && ExpenseResource::canCreate(), 403);
                foreach (Expense::where('is_template', true)->where('is_active', true)->where('next_occurrence_date', '<=', today())->get() as $template) {
                    app(RecurringExpenseService::class)->generate($template);
                }
            })];
    }
}
