<?php

namespace App\Services;

use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\StockReferenceException;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Purchasing\Supplier;
use App\Models\Scopes\BranchScope;
use App\Support\SerialInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidationValidator;

/** Receives a new product's opening balance through the normal GRN ledger. */
class OpeningStockService
{
    public function __construct(private readonly GrnService $grns) {}

    /**
     * Product identity and unit always come from the saved product, never a
     * submitted line. The caller includes product creation in its transaction
     * so a failed receipt cannot leave a partially created product behind.
     *
     * @param  array{branch_id: int, supplier_id?: int|null, reference?: string|null, note?: string|null, items: array<array-key, array<string, mixed>>}  $data
     */
    public function create(Product $product, array $data, int $confirmedByUserId): Grn
    {
        $data = $this->validate($product, $data);

        try {
            return app(CurrentContext::class)->runForBranch((int) $data['branch_id'], fn (): Grn => DB::transaction(function () use ($product, $data, $confirmedByUserId): Grn {
                $grn = $this->grns->create(
                    header: [
                        'branch_id' => (int) $data['branch_id'],
                        'supplier_id' => isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                        'reference' => $data['reference'] ?? null,
                        'note' => $data['note'] ?? null,
                    ],
                    lines: array_values(array_map(fn (array $item): array => [
                        'product_id' => (int) $product->id,
                        'unit_id' => $product->base_unit_id,
                        'quantity' => (float) $item['quantity'],
                        'unit_cost' => isset($item['unit_cost']) ? (float) $item['unit_cost'] : null,
                        'sale_price' => (float) $item['sale_price'],
                        'batch_cost' => isset($item['batch_cost']) ? (float) $item['batch_cost'] : null,
                        'manufacture_date' => $item['manufacture_date'] ?? null,
                        'expiry_date' => $item['expiry_date'] ?? null,
                        'serial_numbers' => $item['serial_numbers'] ?? null,
                    ], $data['items'])),
                );

                return $this->grns->confirm($grn, $confirmedByUserId);
            }));
        } catch (StockReferenceException $exception) {
            throw ValidationException::withMessages(['data.opening_stock.items' => $exception->getMessage()]);
        } catch (CreditLimitExceededException $exception) {
            throw ValidationException::withMessages(['data.supplier_id' => $exception->getMessage()]);
        }
    }

    private function validate(Product $product, array $data): array
    {
        if (($data['supplier_id'] ?? null) === '') {
            $data['supplier_id'] = null;
        }

        // Tracking can be forced by tenant policy when Product is saved. Use
        // those final flags, clearing stale values from controls now hidden.
        $batchTracked = (bool) $product->is_batch_tracked;
        $serialTracked = $batchTracked && (bool) $product->is_serial_tracked;
        $expiryTracked = $batchTracked && (bool) $product->is_expiry_tracked;

        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            foreach (['unit_cost', 'sale_price', 'batch_cost', 'manufacture_date', 'expiry_date'] as $field) {
                if (($item[$field] ?? null) === '') {
                    $item[$field] = null;
                }
            }
            if (! app(CostTracking::class)->enabled()) {
                $item['unit_cost'] = $item['batch_cost'] = null;
            }

            if (! $batchTracked) {
                $item['batch_cost'] = null;
                $item['manufacture_date'] = null;
            }
            if (! $expiryTracked) {
                $item['expiry_date'] = null;
            }
            if (! $serialTracked) {
                $item['serial_numbers'] = null;
            } else {
                $raw = $item['serial_numbers'] ?? [];
                if (is_string($raw) || (is_array($raw) && collect($raw)->every(fn ($value): bool => is_scalar($value) || $value === null))) {
                    $item['serial_numbers'] = SerialInput::numbers($raw);
                }
            }

            $data['items'][$key] = $item;
        }

        $prefix = 'data.opening_stock';
        $rules = [
            $prefix.'.branch_id' => ['required', 'integer'],
            // The supplier is the product's own (Details), so its errors show there.
            'data.supplier_id' => ['nullable', 'integer'],
            $prefix.'.reference' => ['nullable', 'string', 'max:100'],
            $prefix.'.note' => ['nullable', 'string', 'max:500'],
            $prefix.'.items' => ['required', 'array', 'min:1', ...($batchTracked ? [] : ['max:1'])],
            $prefix.'.items.*' => ['required', 'array'],
            $prefix.'.items.*.quantity' => ['required', 'numeric', 'min:0.0001', 'max:99999999.9999', 'decimal:0,4'],
            $prefix.'.items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            $prefix.'.items.*.sale_price' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            $prefix.'.items.*.batch_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            $prefix.'.items.*.manufacture_date' => ['nullable', 'date'],
            $prefix.'.items.*.expiry_date' => [$expiryTracked ? 'required' : 'nullable', 'date'],
            $prefix.'.items.*.serial_numbers' => [$serialTracked ? 'required' : 'nullable', 'array'],
            $prefix.'.items.*.serial_numbers.*' => ['required', 'string', 'max:150'],
        ];

        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $key => $item) {
            if (is_array($item) && app(CostTracking::class)->mode() === 'required' && ($item['batch_cost'] ?? null) === null) {
                $rules[$prefix.'.items.'.$key.'.unit_cost'] = ['required', 'numeric', 'min:0', 'max:9999999999.99'];
            }
            if (is_array($item) && filled($item['manufacture_date'] ?? null) && filled($item['expiry_date'] ?? null)) {
                $rules[$prefix.'.items.'.$key.'.expiry_date'] = ['required', 'date', 'after_or_equal:'.$prefix.'.items.'.$key.'.manufacture_date'];
            }
        }

        $validator = Validator::make(['data' => ['opening_stock' => $data, 'supplier_id' => $data['supplier_id'] ?? null]], $rules);
        $validator->after(function (ValidationValidator $validator) use ($data, $product, $serialTracked, $prefix): void {
            if (! $validator->errors()->has($prefix.'.branch_id')) {
                $branchId = (int) $data['branch_id'];
                abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403, 'You do not have access to this branch.');

                if (! Branch::query()->whereKey($branchId)->where('is_active', true)->exists()) {
                    $validator->errors()->add($prefix.'.branch_id', 'Choose an active branch for the opening stock.');
                }
            }

            if (! $validator->errors()->has('data.supplier_id') && filled($data['supplier_id'] ?? null)
                && ! Supplier::query()->whereKey($data['supplier_id'])->exists()) {
                $validator->errors()->add('data.supplier_id', 'Choose a supplier from this workspace.');
            }

            $seenSerials = [];
            foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $key => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $itemPath = $prefix.'.items.'.$key;
                if (! $validator->errors()->has($itemPath.'.quantity')) {
                    $quantity = (float) $item['quantity'];
                    if (($serialTracked || $product->baseUnit?->is_fractional === false) && abs($quantity - round($quantity)) > 0.00001) {
                        $validator->errors()->add($itemPath.'.quantity', 'Enter a whole number of units for this product.');
                    }

                    if ($serialTracked && is_array($item['serial_numbers'] ?? null) && abs(count($item['serial_numbers']) - $quantity) > 0.00001) {
                        $validator->errors()->add($itemPath.'.serial_numbers', 'Enter exactly one serial number for each unit of opening stock.');
                    }
                }

                foreach (is_array($item['serial_numbers'] ?? null) ? $item['serial_numbers'] : [] as $serial) {
                    if (! is_string($serial)) {
                        continue;
                    }
                    $normalized = mb_strtolower($serial);
                    if (isset($seenSerials[$normalized])) {
                        $validator->errors()->add($itemPath.'.serial_numbers', 'Each serial number must be unique across the opening stock.');
                    }
                    $seenSerials[$normalized] = true;
                }
            }

            if ($serialTracked && $seenSerials !== [] && ProductSerial::query()->withTrashed()->withoutGlobalScope(BranchScope::class)
                ->where('product_id', $product->id)->whereIn(DB::raw('LOWER(serial_number)'), array_keys($seenSerials))->exists()) {
                $validator->errors()->add($prefix.'.items', 'One or more serial numbers already exist for this product.');
            }
        });

        $validator->validate();

        return $data;
    }
}
