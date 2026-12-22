<?php

namespace App\Models\Lookups;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LoyaltyTransactionType extends Model
{
    use BelongsToTenant;

    public const EARN = 'earn';

    public const REDEEM = 'redeem';

    public const EXPIRE = 'expire';

    public const ADJUST = 'adjust';

    public const REVERSAL = 'reversal';

    public const CLAWBACK = 'clawback';

    protected $fillable = ['code', 'name', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', $code)->first();
    }

    public static function idOf(string $code): ?int
    {
        return static::findByCode($code)?->id;
    }
}
