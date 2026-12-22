<?php

namespace App\Models\People;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Sales\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee on one sale: how many employees shared it, and the commission
 * rate (a percent) in force when it was made. Written at POS checkout; read by
 * HRIS → Employee Invoices. See App\Support\EmployeeCommission.
 */
class InvoiceEmployee extends Model
{
    use BelongsToTenant;

    protected $table = 'invoice_employees';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'contributor_count' => 'integer',
            'commission_rate' => 'float',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
