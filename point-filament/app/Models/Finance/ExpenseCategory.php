<?php

namespace App\Models\Finance;

class ExpenseCategory extends ProfitCategory
{
    public const MODULE = 'isms_expense_categories';

    public const ENTRY = Expense::class;

    public const CLASSIFICATIONS = ['operating' => 'Operating', 'non_operating' => 'Non-operating', 'finance' => 'Finance Cost', 'income_tax' => 'Income Tax'];
}
