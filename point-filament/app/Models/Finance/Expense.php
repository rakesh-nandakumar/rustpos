<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends ProfitEntry
{
    public const MODULE = 'reports_expenses';

    public const DATE_COLUMN = 'expense_date';

    public const CATEGORY = ExpenseCategory::class;

    public const PAYMENT_STATUSES = ['unpaid' => 'Unpaid', 'paid' => 'Paid'];

    public const RECURRENCES = ['monthly' => 'Monthly', 'weekly' => 'Weekly', 'yearly' => 'Yearly'];

    protected function casts(): array
    {
        return parent::casts() + ['is_template' => 'boolean', 'is_active' => 'boolean', 'next_occurrence_date' => 'date:Y-m-d', 'occurrence_date' => 'date:Y-m-d'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }
}
