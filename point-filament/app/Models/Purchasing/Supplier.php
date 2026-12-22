<?php

namespace App\Models\Purchasing;

use App\Models\Catalog\Product;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ReturnGrn;
use App\Models\Inventory\SupplierDocument;
use App\Models\Lookups\PaymentTerm;
use App\Models\Lookups\Status;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Supplier extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'uuid', 'code', 'name', 'business_name', 'category', 'city', 'registration_number', 'tax_number',
        'phone', 'fax', 'email', 'website', 'payment_terms_id', 'lead_time_days',
        'cheque_maturity_period', 'cheque_maturity_custom_value', 'cheque_maturity_custom_unit',
        'credit_limit', 'outstanding_balance', 'opening_balance', 'opening_balance_type', 'status_id',
        'is_blacklisted', 'blacklisted_reason', 'blacklisted_at', 'blacklisted_by',
        'notes',
        'created_by', 'updated_by', 'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'outstanding_balance' => 'decimal:2',
            'opening_balance' => 'decimal:2',
            'lead_time_days' => 'integer',
            'cheque_maturity_custom_value' => 'integer',
            'is_blacklisted' => 'boolean',
            'blacklisted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $supplier): void {
            if (! $supplier->uuid) {
                $supplier->uuid = (string) Str::ulid();
            }

            // Whatever way a supplier is added (the form, the quick-create on a
            // GRN or PO, an import), it gets the workspace's next Supplier Code
            // unless one was given. BelongsToTenant has set tenant_id by now.
            $supplier->assignCode();
        });

        // A code cleared on the form is replaced by the next free one, never left blank.
        static::updating(function (self $supplier): void {
            if ($supplier->isDirty('code')) {
                $supplier->assignCode();
            }
        });
    }

    private function assignCode(): void
    {
        $this->code = self::normalizeCode($this->code);

        if ($this->code === null && $this->tenant_id) {
            $this->code = app(CurrentContext::class)->runForTenant(
                (int) $this->tenant_id,
                fn (): string => app(DocumentNumberService::class)->next('supplier'),
            );
        }
    }

    /** A code is stored trimmed; blank means none. */
    public static function normalizeCode(mixed $code): ?string
    {
        if (! is_scalar($code)) {
            return null;
        }

        $code = trim((string) $code);

        return $code === '' ? null : $code;
    }

    public function paymentTerms(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class, 'payment_terms_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function blacklistedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blacklisted_by');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(SupplierContact::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(SupplierAddress::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(SupplierBankAccount::class);
    }

    public function ledgers(): HasMany
    {
        return $this->hasMany(SupplierLedger::class)->latest('created_at');
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class)->latest('payment_date');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class)->latest('invoice_date');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SupplierDocument::class);
    }

    public function grns(): HasMany
    {
        return $this->hasMany(Grn::class);
    }

    public function returnGrns(): HasMany
    {
        return $this->hasMany(ReturnGrn::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * The products bought from this supplier: each product has at most one.
     * The same goods from another supplier are another product.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function isActive(): bool
    {
        return $this->status?->code === Status::SUPPLIER_ACTIVE;
    }

    public function chequeMaturityDateFor(DateTimeInterface|string|null $paymentDate): ?string
    {
        if ($paymentDate === null) {
            return null;
        }

        $date = CarbonImmutable::parse($paymentDate);
        $maturityDate = match ($this->cheque_maturity_period) {
            'one_week' => $date->addWeek(),
            'one_month' => $date->addMonthNoOverflow(),
            'two_months' => $date->addMonthsNoOverflow(2),
            'six_months' => $date->addMonthsNoOverflow(6),
            'one_year' => $date->addYearNoOverflow(),
            'custom' => $this->addCustomMaturityPeriod($date),
            default => null,
        };

        return $maturityDate?->toDateString();
    }

    private function addCustomMaturityPeriod(CarbonImmutable $date): ?CarbonImmutable
    {
        $value = (int) $this->cheque_maturity_custom_value;
        if ($value < 1) {
            return null;
        }

        return match ($this->cheque_maturity_custom_unit) {
            'days' => $date->addDays($value),
            'weeks' => $date->addWeeks($value),
            'months' => $date->addMonthsNoOverflow($value),
            'years' => $date->addYearsNoOverflow($value),
            default => null,
        };
    }
}
