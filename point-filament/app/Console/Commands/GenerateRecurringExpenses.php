<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Models\Finance\Expense;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\RecurringExpenseService;
use Illuminate\Console\Command;

class GenerateRecurringExpenses extends Command
{
    protected $signature = 'expenses:generate-recurring';

    protected $description = 'Generate due dated expense entries from active recurring templates';

    public function handle(CurrentContext $context, RecurringExpenseService $recurring): int
    {
        $count = 0;
        foreach (Tenant::query()->active()->lazy() as $tenant) {
            $count += $context->runForTenant($tenant, function () use ($recurring): int {
                $generated = 0;
                foreach (Expense::withoutGlobalScope(BranchScope::class)->where('is_template', true)->where('is_active', true)
                    ->where('next_occurrence_date', '<=', now(app(CurrentContext::class)->timezone())->toDateString())->lazyById() as $template) {
                    $generated += $recurring->generate($template);
                }

                return $generated;
            });
        }
        $this->info("Generated {$count} expense entries.");

        return self::SUCCESS;
    }
}
