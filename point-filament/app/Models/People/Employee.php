<?php

namespace App\Models\People;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Sales\Invoice;
use App\Support\EmployeeCommission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use BelongsToTenant, SoftDeletes;

    public static function tenantHasEmployees(): bool
    {
        return static::query()->exists();
    }

    /**
     * The code to suggest for a new employee: the biggest code in use plus
     * one, counting deleted employees too (their codes stay taken). A code
     * with a prefix or leading zeros keeps them ("EMP009" → "EMP010"); with
     * no numbered code yet, it is "1".
     */
    public static function nextEmployeeId(): string
    {
        $best = null;

        foreach (static::withTrashed()->pluck('employee_id') as $code) {
            if (preg_match('/^(.*?)(\d+)$/', trim((string) $code), $m) !== 1) {
                continue;
            }

            $number = (int) $m[2];
            if ($best === null || $number > $best['number']) {
                $best = ['prefix' => $m[1], 'number' => $number, 'width' => strlen($m[2])];
            }
        }

        if ($best === null) {
            return '1';
        }

        return $best['prefix'].str_pad((string) ($best['number'] + 1), $best['width'], '0', STR_PAD_LEFT);
    }

    /**
     * Employees for a filter's options, id => full name.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return static::query()->orderBy('first_name')->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->full_name])
            ->all();
    }

    protected $fillable = [
        'employee_id', 'first_name', 'middle_name', 'last_name', 'date_of_birth',
        'gender', 'marital_status', 'nic', 'nationality', 'religion', 'blood_group', 'is_active',
    ];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'is_active' => 'boolean'];
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_employees')
            ->withPivot('contributor_count', 'commission_rate')
            ->withTimestamps();
    }

    public function getFullNameAttribute(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
    }

    public function getKpiPointsAttribute(): float
    {
        return (float) ($this->invoices()
            ->whereNull('invoices.deleted_at')
            ->selectRaw('COALESCE(SUM(1.0 / invoice_employees.contributor_count), 0) AS points')
            ->value('points') ?? 0);
    }

    /**
     * The sales commission this employee has earned: each sale's share times
     * the rate kept on it, voided invoices left out. See EmployeeCommission.
     */
    public function getCommissionBalanceAttribute(): float
    {
        return round((float) ($this->invoices()
            ->whereNull('invoices.deleted_at')
            ->selectRaw('COALESCE(SUM('.EmployeeCommission::COMMISSION_SQL.'), 0) AS commission')
            ->value('commission') ?? 0), 4);
    }
}
