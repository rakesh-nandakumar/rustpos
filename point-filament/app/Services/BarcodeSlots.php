<?php

namespace App\Services;

use App\Models\Catalog\SubCategory;
use App\Models\Purchasing\Supplier;
use Illuminate\Support\Facades\DB;

/**
 * Where a series of the shop's own codes has room: its slots, and the free
 * codes in and after each - what the product form's "Free codes" window lists.
 *
 * Staff give one supplier's goods a run of numbers, and the next supplier
 * usually starts on the next round ten. At VISVAM TRADERS: VGW911-917 LANSAN,
 * VGW920-923 AL ARABIC, VGW930-946 JAYASIRI FLOWERS, VGW950 SUGUNA. So each
 * slot keeps the rest of its ten for that supplier's next goods - VGW922 and
 * VGW924-929 for AL ARABIC. Of VISVAM's supplier runs that start after a gap,
 * 75% start on a round ten.
 *
 * Nothing is stored: slots are read from the codes in use, the ones
 * InHouseBarcodes counts (barcodes, SKUs and pack barcodes, deleted products'
 * included). A slot is one supplier's codes in number order, until another
 * supplier's code comes between them or the next is more than SLOT_GAP further
 * on. Its free codes are the unused numbers inside it and after it, up to the
 * next code in use - for the slot at the top of the series, to the end of its
 * ten. A new slot starts on the next round ten above the series.
 */
class BarcodeSlots
{
    /** One supplier's codes further apart than this are two slots. */
    public const SLOT_GAP = 10;

    /** Slots go by tens: a new one starts on a round ten. */
    public const SLOT_SIZE = 10;

    /** Slots listed per series; the window asks to narrow the search past it. */
    public const MAX_SLOTS = 50;

    /** Free codes offered per slot to click; the rest are summed up. */
    public const MAX_CODES = 10;

    /** Series offered to pick from. */
    public const MAX_SERIES = 24;

    /** A series, or one and the start of a number: VGW, VGW93, CT 12. */
    private const SERIES_SEARCH = '/^([A-Za-z]+)[ -]?(\d*)$/';

    /** A series, then part of a supplier's name: VGW jaya. */
    private const SERIES_AND_NAME_SEARCH = '/^([A-Za-z]+)[ -]?(\d*) (.+)$/';

    /**
     * What the window shows for a search: a series (VGW), a code or the start
     * of one (VGW93), a supplier's name, or a series and part of a name (VGW
     * jaya) - narrowed to one supplier's slots when $supplierId is given, and
     * to slots with free codes when $roomOnly. Letters that only begin some
     * series list those to pick from; so does an empty search, biggest first.
     * $byName false (no access to suppliers) leaves names out of it.
     *
     * @return array{series: list<array{prefix: string, codes: int}>, results: list<array<string, mixed>>, message: ?string}
     */
    public function lookup(string $search, ?int $supplierId = null, bool $roomOnly = true, bool $byName = true): array
    {
        $search = trim((string) preg_replace('/\s+/', ' ', $search));
        $found = ['series' => [], 'results' => [], 'message' => null];

        if ($search === '') {
            return [...$found, 'series' => $this->series()];
        }

        if (preg_match(self::SERIES_SEARCH, $search, $match)) {
            if (($slots = $this->slots($match[1])) !== null) {
                return [...$found, 'results' => [$this->narrow($slots, $supplierId === null ? null : [$supplierId], $roomOnly, $match[2])]];
            }

            if ($match[2] !== '') {
                return [...$found, 'message' => "No code in use starts with {$search}."];
            }

            if (($series = $this->series($match[1])) !== []) {
                return [...$found, 'series' => $series];
            }
        }

        if (! $byName) {
            return [...$found, 'message' => "No series matches \"{$search}\"."];
        }

        if (preg_match(self::SERIES_AND_NAME_SEARCH, $search, $match) && ($slots = $this->slots($match[1])) !== null) {
            return [...$found, 'results' => [$this->narrow($slots, $this->suppliersNamed($match[3]), $roomOnly, $match[2])]];
        }

        // A name searched for shows that supplier's slots, whoever the product's is.
        $suppliers = $this->suppliersNamed($search);

        foreach ($this->seriesOf($suppliers) as $prefix) {
            if (($slots = $this->slots($prefix)) !== null) {
                $found['results'][] = $this->narrow($slots, $suppliers, $roomOnly, '');
            }
        }

        if ($found['results'] === []) {
            $found['message'] = $suppliers === []
                ? "No series or supplier matches \"{$search}\"."
                : "No product from \"{$search}\" has a code of the shop's own yet.";
        }

        return $found;
    }

    /**
     * One series: its slots in number order, each with its free codes, and
     * where a new slot would start. Null when no code in use has the letters.
     *
     * @return array{prefix: string, used: int, top: string, strays: list<string>, slots: list<array<string, mixed>>, new: array{range: string, first: string}|null}|null
     */
    public function slots(string $prefix): ?array
    {
        $prefix = strtoupper($prefix);
        $taken = $this->taken($prefix);

        if ($taken === []) {
            return null;
        }

        $numbers = array_keys($taken);
        $top = InHouseBarcodes::reached($numbers);
        $runs = [];

        foreach ($numbers as $number) {
            // A stray far above the rest is in use, but in no slot.
            if ($number > $top) {
                break;
            }

            $code = $taken[$number];
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last]['supplier_id'] === $code['supplier_id'] && $number - $runs[$last]['to'] <= self::SLOT_GAP) {
                $runs[$last]['to'] = $number;
                $runs[$last]['numbers'][] = $number;
                $runs[$last]['style'] = $code['style'];
            } else {
                $runs[] = ['from' => $number, 'to' => $number, 'numbers' => [$number], 'supplier_id' => $code['supplier_id'], 'style' => $code['style'], 'subs' => []];
                $last = array_key_last($runs);
            }

            if ($code['sub_category_id'] !== null) {
                $runs[$last]['subs'][$code['sub_category_id']] = true;
            }
        }

        $suppliers = $this->names(Supplier::class, array_column($runs, 'supplier_id'));
        $subCategories = $this->names(SubCategory::class, array_merge(...array_map(fn (array $run): array => array_keys($run['subs']), $runs)));
        $slots = [];

        foreach ($runs as $i => $run) {
            // The gaps between its codes, then on to the next code in use - or,
            // at the top of the series, to the end of its ten.
            $end = isset($runs[$i + 1])
                ? $runs[$i + 1]['from'] - 1
                : intdiv($run['to'], self::SLOT_SIZE) * self::SLOT_SIZE + self::SLOT_SIZE - 1;
            $free = [];

            foreach (array_slice($run['numbers'], 1) as $k => $number) {
                if ($number > $run['numbers'][$k] + 1) {
                    $free[] = [$run['numbers'][$k] + 1, $number - 1];
                }
            }

            if ($end > $run['to']) {
                $free[] = [$run['to'] + 1, $end];
            }

            $slots[] = [
                'from' => $run['from'],
                'end' => $end,
                'range' => self::range($prefix, $run['style'], $run['from'], $run['to']),
                'supplier_id' => $run['supplier_id'],
                'supplier' => $run['supplier_id'] === null ? 'No supplier' : ($suppliers[$run['supplier_id']] ?? "Supplier #{$run['supplier_id']}"),
                'sub_categories' => self::shortList(array_map(fn (int $id): string => $subCategories[$id] ?? "#{$id}", array_keys($run['subs']))),
                'used' => count($run['numbers']),
                'free_count' => array_sum(array_map(fn (array $range): int => $range[1] - $range[0] + 1, $free)),
                'free' => implode(', ', array_map(fn (array $range): string => self::range($prefix, $run['style'], $range[0], $range[1]), $free)),
                'codes' => self::firstCodes($prefix, $run['style'], $free),
                'free_ranges' => $free,
                'style' => $run['style'],
            ];
        }

        return [
            'prefix' => $prefix,
            'used' => count($taken),
            'top' => self::code($prefix, $taken[$top]['style'], $top),
            'strays' => array_values(array_map(
                fn (int $number): string => self::code($prefix, $taken[$number]['style'], $number),
                array_filter($numbers, fn (int $number): bool => $number > $top),
            )),
            'slots' => $slots,
            'new' => self::newSlot($prefix, $taken, $top),
        ];
    }

    /**
     * The series in use whose letters start with this, most codes first.
     *
     * @return list<array{prefix: string, codes: int}>
     */
    public function series(string $startsWith = ''): array
    {
        $startsWith = strtoupper($startsWith);
        $counts = [];

        foreach (DB::table('products')
            ->where('tenant_id', app(CurrentContext::class)->tenantId())
            ->where('barcode', 'like', $startsWith.'%')
            ->pluck('barcode') as $barcode) {
            $code = InHouseBarcodes::parse($barcode);

            if ($code !== null && str_starts_with($code['prefix'], $startsWith)) {
                $counts[$code['prefix']] = ($counts[$code['prefix']] ?? 0) + 1;
            }
        }

        arsort($counts);
        $counts = array_slice($counts, 0, self::MAX_SERIES, true);

        return array_map(
            fn (int|string $prefix, int $codes): array => ['prefix' => (string) $prefix, 'codes' => $codes],
            array_keys($counts),
            array_values($counts),
        );
    }

    /**
     * Whether a code of the shop's own is free: nothing - no barcode, SKU or
     * pack barcode, deleted products' included - has its number in its series.
     */
    public function isFree(string $code): bool
    {
        $code = InHouseBarcodes::parse($code);

        return $code !== null && ! array_key_exists((int) $code['number'], $this->taken($code['prefix']));
    }

    /**
     * A series' slots narrowed to some suppliers' (all when null), to those
     * with free codes, and to those reaching a number begun with $digits.
     *
     * @param  array<string, mixed>  $series  from slots()
     * @param  list<int>|null  $supplierIds
     * @return array<string, mixed>
     */
    private function narrow(array $series, ?array $supplierIds, bool $roomOnly, string $digits): array
    {
        $ofSuppliers = $supplierIds === null
            ? $series['slots']
            : array_values(array_filter($series['slots'], fn (array $slot): bool => in_array($slot['supplier_id'], $supplierIds, true)));

        $slots = array_values(array_filter($ofSuppliers, fn (array $slot): bool => (! $roomOnly || $slot['free_count'] > 0)
            && ($digits === '' || self::startingWith($slot['from'], $slot['end'], $digits) !== [])));

        // The codes offered start with what was typed, where the slot has any:
        // VGW93 offers VGW9300… from a slot that runs on past it.
        if ($digits !== '') {
            $slots = array_map(fn (array $slot): array => [
                ...$slot,
                'codes' => self::firstCodes($series['prefix'], $slot['style'], $slot['free_ranges'], $digits) ?: $slot['codes'],
            ], $slots);
        }

        return [
            ...$series,
            'slots' => array_slice($slots, 0, self::MAX_SLOTS),
            'matching' => count($slots),
            'empty' => match (true) {
                $slots !== [] => null,
                $ofSuppliers === [] => $supplierIds === []
                    ? "No supplier by that name has codes in {$series['prefix']}."
                    : "No codes in {$series['prefix']} from this supplier yet.",
                $digits !== '' => "No slot reaches {$series['prefix']}{$digits}.",
                default => 'Every slot here is full.',
            },
        ];
    }

    /**
     * Every number of the series in use, ascending, with the supplier and sub
     * category of the product it is on and how its code is written. A
     * product's barcode is read before a SKU or pack barcode with that number.
     *
     * @return array<int, array{supplier_id: ?int, sub_category_id: ?int, style: array{0: string, 1: int}}>
     */
    private function taken(string $prefix): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $found = [];

        foreach (['barcode', 'sku'] as $column) {
            $found[] = InHouseBarcodes::whereInSeries(DB::table('products')->where('tenant_id', $tenantId), $column, $prefix)
                ->orderBy('id')
                ->get(["{$column} as code", 'supplier_id', 'sub_category_id']);
        }

        $found[] = InHouseBarcodes::whereInSeries(
            DB::table('product_units')
                ->join('products', 'products.id', '=', 'product_units.product_id')
                ->where('product_units.tenant_id', $tenantId),
            'product_units.barcode',
            $prefix,
        )
            ->orderBy('product_units.id')
            ->get(['product_units.barcode as code', 'products.supplier_id', 'products.sub_category_id']);

        $taken = [];

        foreach ($found as $rows) {
            foreach ($rows as $row) {
                $code = InHouseBarcodes::parse($row->code);

                if ($code !== null && $code['prefix'] === $prefix) {
                    $taken[(int) $code['number']] ??= [
                        'supplier_id' => $row->supplier_id === null ? null : (int) $row->supplier_id,
                        'sub_category_id' => $row->sub_category_id === null ? null : (int) $row->sub_category_id,
                        'style' => [$code['separator'], strlen($code['number'])],
                    ];
                }
            }
        }

        ksort($taken);

        return $taken;
    }

    /**
     * The next round ten above the series, as a new slot - clear of every code
     * in use, strays above the series included.
     *
     * @param  array<int, array{style: array{0: string, 1: int}}>  $taken
     * @return array{range: string, first: string}|null
     */
    private static function newSlot(string $prefix, array $taken, int $top): ?array
    {
        $style = $taken[$top]['style'];
        $above = array_filter(array_keys($taken), fn (int $number): bool => $number > $top);

        for ($from = intdiv($top, self::SLOT_SIZE) * self::SLOT_SIZE + self::SLOT_SIZE; $from + self::SLOT_SIZE - 1 <= InHouseBarcodes::MAX_NUMBER; $from += self::SLOT_SIZE) {
            $to = $from + self::SLOT_SIZE - 1;

            foreach ($above as $number) {
                if ($number >= $from && $number <= $to) {
                    continue 2;
                }
            }

            return strlen(self::code($prefix, $style, $to)) <= InHouseBarcodes::MAX_LENGTH
                ? ['range' => self::range($prefix, $style, $from, $to), 'first' => self::code($prefix, $style, $from)]
                : null;
        }

        return null;
    }

    /**
     * The first few free codes, to click - only those written starting with
     * $digits, when given.
     *
     * @param  array{0: string, 1: int}  $style
     * @param  list<array{0: int, 1: int}>  $free
     * @return list<string>
     */
    private static function firstCodes(string $prefix, array $style, array $free, string $digits = ''): array
    {
        $codes = [];

        foreach ($free as [$from, $to]) {
            foreach (self::startingWith($from, $to, $digits) as [$first, $last]) {
                for ($number = $first; $number <= $last && count($codes) < self::MAX_CODES; $number++) {
                    $codes[] = self::code($prefix, $style, $number);
                }
            }
        }

        return $codes;
    }

    /**
     * The parts of $from to $to written starting with these digits, in order:
     * for VGW93, the 93, 930-939, 9300-9399… in it. A zero-padded code's
     * leading zeros do not count (ET054 finds ET05437).
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function startingWith(int $from, int $to, string $digits): array
    {
        $start = (int) $digits;

        if ($start === 0) {
            return [[$from, $to]];
        }

        $parts = [];

        for ($scale = 1; $start * $scale <= $to; $scale *= 10) {
            $first = max($from, $start * $scale);
            $last = min($to, ($start + 1) * $scale - 1);

            if ($first <= $last) {
                $parts[] = [$first, $last];
            }
        }

        return $parts;
    }

    /**
     * Suppliers whose name has this in it, deleted ones too: their codes stay.
     *
     * @return list<int>
     */
    private function suppliersNamed(string $name): array
    {
        return Supplier::withTrashed()
            ->where('name', 'like', '%'.$name.'%')
            ->limit(20)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * The series these suppliers' products have codes in, most codes first.
     *
     * @param  list<int>  $supplierIds
     * @return list<string>
     */
    private function seriesOf(array $supplierIds): array
    {
        if ($supplierIds === []) {
            return [];
        }

        $counts = [];

        foreach (DB::table('products')
            ->where('tenant_id', app(CurrentContext::class)->tenantId())
            ->whereIn('supplier_id', $supplierIds)
            ->whereNotNull('barcode')
            ->pluck('barcode') as $barcode) {
            $code = InHouseBarcodes::parse($barcode);

            if ($code !== null) {
                $counts[$code['prefix']] = ($counts[$code['prefix']] ?? 0) + 1;
            }
        }

        arsort($counts);

        return array_slice(array_map('strval', array_keys($counts)), 0, 6);
    }

    /**
     * @param  class-string<Supplier|SubCategory>  $model
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    private function names(string $model, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : $model::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** @param  list<string>  $names */
    private static function shortList(array $names): string
    {
        sort($names);

        return count($names) > 2
            ? implode(', ', array_slice($names, 0, 2)).' +'.(count($names) - 2)
            : implode(', ', $names);
    }

    /** @param  array{0: string, 1: int}  $style */
    private static function code(string $prefix, array $style, int $number): string
    {
        return $prefix.$style[0].str_pad((string) $number, $style[1], '0', STR_PAD_LEFT);
    }

    /** VGW920–923, CT 1220–1229, ET05430–05439; one code alone as itself. */
    private static function range(string $prefix, array $style, int $from, int $to): string
    {
        return $from === $to
            ? self::code($prefix, $style, $from)
            : self::code($prefix, $style, $from).'–'.str_pad((string) $to, $style[1], '0', STR_PAD_LEFT);
    }
}
