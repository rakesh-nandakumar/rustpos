<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Department;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\InvoiceItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A shortcut code for an unlisted item ("*1", "*2", "2"): typed in the till's
 * search box, it opens the unlisted item builder already filled in with this
 * row's name, unit, categories and default price. The line it makes is an
 * ordinary unlisted line - no product, no stock - that also remembers its code
 * (invoice_items.unlisted_item_code_id) for the Unlisted Item Sales report.
 *
 * See the 2026_12_14_000004 migration.
 */
class UnlistedItemCode extends Model
{
    use Auditable, BelongsToTenant;

    /** What a code is called when the master is not told otherwise. */
    public const DEFAULT_NAME = 'Others';

    /** The prefix codes start with by convention; the next free one is suggested. */
    public const PREFIX = '*';

    protected $fillable = [
        'code', 'name', 'department_id', 'main_category_id', 'sub_category_id',
        'unit_id', 'default_price', 'default_discount_type', 'default_discount_value',
        'product_id', 'is_active',
    ];

    /** The kinds of default discount: a line discount's own two. */
    public const DISCOUNT_PERCENTAGE = 'percentage';

    public const DISCOUNT_FIXED = 'fixed';

    protected function casts(): array
    {
        return [
            'default_price' => 'decimal:2',
            'default_discount_value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Codes are matched case-insensitively at the till; storing them one
        // way keeps the unique index honest about that ("st" and "ST" are the
        // same code).
        static::saving(function (self $code): void {
            $code->code = self::normalize((string) $code->code);
            $code->name = trim((string) $code->name) ?: self::DEFAULT_NAME;

            // A discount is a kind and a value together, or nothing at all.
            $value = (float) ($code->default_discount_value ?? 0);
            if (! in_array($code->default_discount_type, [self::DISCOUNT_PERCENTAGE, self::DISCOUNT_FIXED], true) || $value <= 0) {
                $code->default_discount_type = null;
                $code->default_discount_value = null;
            } elseif ($code->default_discount_type === self::DISCOUNT_PERCENTAGE && $value > 100) {
                $code->default_discount_value = '100.00';
            }
        });
    }

    public static function normalize(string $code): string
    {
        return Str::upper(trim($code));
    }

    /** "*1", "*2", … - the first one not taken yet. */
    public static function nextSuggestedCode(): string
    {
        $taken = self::query()->pluck('code')->map(fn ($c): string => (string) $c)->flip();

        for ($n = 1; ; $n++) {
            if (! $taken->has(self::PREFIX.$n)) {
                return self::PREFIX.$n;
            }
        }
    }

    /**
     * The codes the till offers, in the shape the terminal reads.
     *
     * @return array<int, array{id:int, code:string, name:string, unit_id:int|null, department_id:int|null, main_category_id:int|null, sub_category_id:int|null, default_price:float|null, default_discount_type:string|null, default_discount_value:float|null}>
     */
    public static function terminalOptions(): array
    {
        return self::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(fn (self $c): array => [
                'id' => (int) $c->id,
                'code' => (string) $c->code,
                'name' => (string) $c->name,
                'unit_id' => $c->unit_id === null ? null : (int) $c->unit_id,
                'department_id' => $c->department_id === null ? null : (int) $c->department_id,
                'main_category_id' => $c->main_category_id === null ? null : (int) $c->main_category_id,
                'sub_category_id' => $c->sub_category_id === null ? null : (int) $c->sub_category_id,
                'default_price' => $c->default_price === null ? null : (float) $c->default_price,
                'default_discount_type' => $c->default_discount_type,
                'default_discount_value' => $c->default_discount_type === null ? null : (float) $c->default_discount_value,
            ])
            ->values()
            ->all();
    }

    /**
     * A code's settings taken from a catalogue product: its SKU (or barcode)
     * as the code, its name and categories, its base unit, and its selling
     * price as the default - unless that price is a placeholder (Rs 1 or
     * less), which is what an "enter the price at the till" item carries.
     *
     * @return array<string, mixed>
     */
    public static function attributesFromProduct(Product $product): array
    {
        $price = (float) $product->default_selling_price;

        return [
            'code' => self::normalize((string) ($product->sku ?: $product->barcode)),
            'name' => Str::of((string) $product->name)->squish()->title()->limit(100, '')->toString() ?: self::DEFAULT_NAME,
            'department_id' => $product->department_id,
            'main_category_id' => $product->main_category_id,
            'sub_category_id' => $product->sub_category_id,
            'unit_id' => $product->base_unit_id,
            'default_price' => $price > 1 ? round($price, 2) : null,
            'product_id' => $product->id,
        ];
    }

    /**
     * Catalogue products that look like "type the price at the till" items
     * and are not a code yet: a short code (up to three characters, like the
     * Visvam "*1", "2", "3"), or a "*" one of any length.
     */
    public static function candidateProducts(): Builder
    {
        $taken = self::query()->pluck('code')->all();

        return Product::query()
            ->where(function (Builder $q): void {
                $q->whereRaw('LENGTH(TRIM(sku)) <= 3')
                    ->orWhere('sku', 'like', self::PREFIX.'%');
            })
            ->whereNotIn('sku', $taken)
            ->whereNotIn('id', self::query()->whereNotNull('product_id')->select('product_id'))
            ->orderBy('sku');
    }

    /**
     * The code column an INSERT of a line should carry: only for an unlisted
     * line, only when the id still names one of this business's codes, and
     * - like LineCategory::columns() - not named at all otherwise, so an
     * ordinary line writes exactly the row it always did. An unknown id is
     * dropped rather than refused: the code is a reporting tag, and nothing
     * about it is worth turning a sale away at the till.
     *
     * @return array<string, int>
     */
    public static function lineColumns(bool $isUnlisted, mixed $id): array
    {
        if (! $isUnlisted || ! is_numeric($id) || (int) $id <= 0) {
            return [];
        }

        return self::query()->whereKey((int) $id)->exists()
            ? ['unlisted_item_code_id' => (int) $id]
            : [];
    }

    /** Whether any sale has been rung up with this code (then it cannot be deleted). */
    public function hasSales(): bool
    {
        return $this->invoiceItems()->exists();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    public function mainCategory(): BelongsTo
    {
        return $this->belongsTo(MainCategory::class)->withTrashed();
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class)->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /** "10%", "5.00 / unit", or '' when the code has no default discount. */
    public function discountLabel(): string
    {
        if ($this->default_discount_type === null) {
            return '';
        }

        $value = (float) $this->default_discount_value;

        return $this->default_discount_type === self::DISCOUNT_PERCENTAGE
            ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%'
            : number_format($value, 2).' / unit';
    }

    /** "Stationers › Pens", or the main category alone, or ''. */
    public function categoryLabel(): string
    {
        return collect([$this->mainCategory?->name, $this->subCategory?->name])->filter()->implode(' › ');
    }
}
