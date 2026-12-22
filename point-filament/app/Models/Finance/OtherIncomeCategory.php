<?php

namespace App\Models\Finance;

class OtherIncomeCategory extends ProfitCategory
{
    public const MODULE = 'isms_other_income_categories';

    public const ENTRY = OtherIncome::class;

    public const CLASSIFICATIONS = ['operating' => 'Operating', 'non_operating' => 'Non-operating'];
}
