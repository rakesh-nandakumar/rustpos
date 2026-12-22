<?php

namespace App\Models\Returns;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Lookups\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RefundMethod extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'refund_methods';

    protected $fillable = ['code', 'name', 'sort_order'];

    public const CASH = 'cash';

    public const CREDIT_NOTE = 'credit_note';

    /**
     * Refund With Exchange at the till: nothing leaves the drawer, the value
     * pays towards the replacement sale instead (App\Services\Returns\PosExchange).
     */
    public const EXCHANGE = 'exchange';

    public static function idOf(string $code): int
    {
        return (int) static::where('code', $code)->value('id');
    }

    /**
     * The id for a refund code, writing the row if this tenant has not
     * refunded through that tender before.
     *
     * This table started life as two fixed rows, cash and credit note, while
     * money can go back any way the tenant takes it (RefundOptions) — a card,
     * a transfer, a tenant's own tender. Rather than a second column on every
     * return, the lookup grows the first time each tender is used: the name is
     * taken from the payment method it mirrors, so the Returns list reads
     * "Bank Transfer", not "bank_transfer".
     */
    public static function resolveId(string $code): int
    {
        if ($id = static::idOf($code)) {
            return $id;
        }

        $name = PaymentMethod::query()->where('code', $code)->value('name')
            ?? Str::headline($code);

        return (int) static::query()->create([
            'code' => $code,
            'name' => $name,
            'sort_order' => (int) (static::query()->max('sort_order') ?? 0) + 1,
        ])->id;
    }
}
