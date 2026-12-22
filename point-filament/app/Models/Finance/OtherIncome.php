<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OtherIncome extends ProfitEntry
{
    public const MODULE = 'reports_profit_loss';

    public const DATE_COLUMN = 'income_date';

    public const CATEGORY = OtherIncomeCategory::class;

    public const PAYMENT_STATUSES = ['pending' => 'Pending', 'received' => 'Received'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(OtherIncomeCategory::class);
    }
}
