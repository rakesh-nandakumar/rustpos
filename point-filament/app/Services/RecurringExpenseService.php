<?php

namespace App\Services;

use App\Models\Finance\Expense;
use App\Models\Scopes\BranchScope;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class RecurringExpenseService
{
    public function firstPendingDate(Expense $template): Carbon
    {
        $date = Carbon::parse($template->expense_date)->startOfDay();
        $last = $template->exists ? Expense::withoutGlobalScope(BranchScope::class)->withTrashed()
            ->where('template_id', $template->id)->max('occurrence_date') : null;
        while ($last !== null && $date->toDateString() <= $last) {
            $date = $this->nextDate($template, $date);
        }

        return $date;
    }

    public function generate(Expense $template, ?CarbonInterface $through = null): int
    {
        return DB::transaction(function () use ($template, $through): int {
            $template = Expense::withoutGlobalScope(BranchScope::class)->lockForUpdate()->findOrFail($template->id);
            if (! $template->is_template || ! $template->is_active) {
                return 0;
            }
            $through ??= Carbon::today(app(CurrentContext::class)->timezone());
            $date = Carbon::parse($template->next_occurrence_date ?? $this->firstPendingDate($template));
            $count = 0;
            while ($date->toDateString() <= $through->toDateString()) {
                $occurrence = Expense::withoutGlobalScope(BranchScope::class)->withTrashed()->firstOrCreate([
                    'template_id' => $template->id, 'occurrence_date' => $date->toDateString(),
                ], [
                    'branch_id' => $template->branch_id, 'category_id' => $template->category_id,
                    'expense_date' => $date->toDateString(), 'amount' => $template->amount,
                    'description' => $template->description, 'reference' => $template->reference,
                    'payment_status' => $template->payment_status, 'payment_method_id' => $template->payment_method_id,
                    'attachment_path' => $template->attachment_path, 'is_template' => false,
                ]);
                $count += (int) $occurrence->wasRecentlyCreated;
                $date = $this->nextDate($template, $date);
            }
            $template->update(['next_occurrence_date' => $date->toDateString()]);

            return $count;
        }, 3);
    }

    private function nextDate(Expense $template, Carbon $date): Carbon
    {
        $anchor = Carbon::parse($template->expense_date)->startOfDay();

        return match ($template->recurrence) {
            'weekly' => $date->copy()->addWeek(),
            'yearly' => $anchor->addYearsNoOverflow($date->year - $anchor->year + 1),
            'monthly' => $anchor->addMonthsNoOverflow(($date->year - $anchor->year) * 12 + $date->month - $anchor->month + 1),
        };
    }
}
