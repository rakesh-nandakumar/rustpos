<?php

namespace App\Models\Promotions;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Purchasing\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One group of products a deal covers: a supplier's, a main category's, a sub
 * category's, or only those that match all of the ones given. A group that
 * names none of them covers nothing.
 */
class DealGroup extends Model
{
    use BelongsToTenant;

    /** The product columns a group is made of. */
    public const COLUMNS = ['supplier_id', 'main_category_id', 'sub_category_id'];

    protected $fillable = ['deal_id', ...self::COLUMNS];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function mainCategory(): BelongsTo
    {
        return $this->belongsTo(MainCategory::class)->withTrashed();
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class)->withTrashed();
    }

    /** "Acme Ltd · Biscuits · Cream" */
    public function label(): string
    {
        return collect([$this->supplier?->name, $this->mainCategory?->name, $this->subCategory?->name])->filter()->implode(' · ');
    }
}
