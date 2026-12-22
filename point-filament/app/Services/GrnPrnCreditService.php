<?php

namespace App\Services;

use App\Models\Inventory\Grn;
use App\Models\Inventory\ReturnGrn;
use App\Models\Inventory\ReturnGrnItem;
use App\Models\Lookups\ReturnGrnStatus;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class GrnPrnCreditService
{
    public function available(int $supplierId, int $branchId): Collection
    {
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403);

        return ReturnGrn::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('supplier_id', $supplierId)
            ->where('return_grn_status_id', ReturnGrnStatus::CONFIRMED)
            ->where('credit_eligible', true)
            ->withSum(['creditAllocations as used_credit' => fn ($query) => $query->whereNull('released_at')], 'amount')
            ->withCount(['creditAllocations as legacy_credit_count' => fn ($query) => $query->whereNull('released_at')->whereDoesntHave('items')])
            ->with(['items.product', 'items.unit', 'items.creditItems' => fn ($query) => $query->whereHas('credit', fn ($query) => $query->whereNull('released_at'))])
            ->orderBy('confirmed_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (ReturnGrn $prn): bool => (int) $prn->legacy_credit_count === 0
                && $this->availableCents($prn) > 0
                && collect($this->selectionItems($prn))->contains(fn (array $item): bool => $item['available'] > 0 && $item['unit_cost'] > 0));
    }

    public function availableCents(ReturnGrn $prn): int
    {
        return (int) round((float) $prn->total_cost * 100) - (int) round((float) ($prn->used_credit ?? 0) * 100);
    }

    public function hasLegacyCredit(int $supplierId, int $branchId): bool
    {
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403);

        return ReturnGrn::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)->where('supplier_id', $supplierId)
            ->where('return_grn_status_id', ReturnGrnStatus::CONFIRMED)->where('credit_eligible', true)
            ->whereHas('creditAllocations', fn ($query) => $query->whereNull('released_at')->whereDoesntHave('items'))
            ->withSum(['creditAllocations as used_credit' => fn ($query) => $query->whereNull('released_at')], 'amount')
            ->get()
            ->contains(fn (ReturnGrn $prn): bool => $this->availableCents($prn) > 0);
    }

    public function selectionItems(ReturnGrn $prn): array
    {
        $prn->loadMissing(['items.product', 'items.unit', 'items.creditItems' => fn ($query) => $query->whereHas('credit', fn ($query) => $query->whereNull('released_at'))]);

        $lineValues = $prn->items->mapWithKeys(function (ReturnGrnItem $item): array {
            $exact = (float) $item->quantity * (float) $item->unit_cost * 100;
            $floor = (int) floor($exact + 0.0000001);

            return [$item->id => ['cents' => $floor, 'remainder' => $exact - $floor]];
        });
        if ($lineValues->isNotEmpty()) {
            $remaining = (int) round((float) $prn->total_cost * 100) - $lineValues->sum('cents');
            if ($remaining < 0 || $remaining > $lineValues->count()) {
                throw ValidationException::withMessages(['prn_credit_details' => "PRN {$prn->return_grn_number} has inconsistent product values and needs review."]);
            }
            $ordered = $lineValues->keys()->sort(fn ($a, $b): int => ($lineValues[$b]['remainder'] <=> $lineValues[$a]['remainder']) ?: ($a <=> $b))->take($remaining);
            foreach ($ordered as $id) {
                $value = $lineValues[$id];
                $value['cents']++;
                $lineValues[$id] = $value;
            }
        }

        return $prn->items->map(fn (ReturnGrnItem $item): array => [
            'return_grn_item_id' => $item->id,
            'product' => $item->product?->name ?? 'Product unavailable',
            'unit' => $item->unit?->name ?? 'unit',
            'unit_cost' => (float) $item->unit_cost,
            'returned_quantity' => (float) $item->quantity,
            'line_cents' => $lineValues[$item->id]['cents'],
            'used' => (int) $item->creditItems->sum('quantity'),
            'used_cents' => (int) round((float) $item->creditItems->sum('amount') * 100),
            'available' => max(0, (int) floor((float) $item->quantity) - (int) $item->creditItems->sum('quantity')),
            'quantity' => 0,
        ])->all();
    }

    public function previewAmount(array $items): float
    {
        $cents = 0;
        foreach ($items as $item) {
            if (! is_array($item) || ! is_numeric($item['quantity'] ?? null) || (int) $item['quantity'] != $item['quantity']) {
                continue;
            }
            $quantity = max(0, (int) $item['quantity']);
            $used = (int) ($item['used'] ?? 0);
            $returnedQuantity = (float) ($item['returned_quantity'] ?? 0);
            if ($returnedQuantity <= 0) {
                continue;
            }
            $lineCents = (int) ($item['line_cents'] ?? 0);
            if ($quantity > 0) {
                $cents += (int) round(($used + $quantity) * $lineCents / $returnedQuantity)
                    - (int) ($item['used_cents'] ?? 0);
            }
        }

        return $cents / 100;
    }

    public function displayDetails(Grn $grn): array
    {
        if ($grn->confirmed_at !== null) {
            return $grn->prnCredits()->with(['returnGrn', 'items.returnGrnItem.product'])->orderBy('id')->get()->map(fn ($allocation): array => [
                'reference' => $allocation->returnGrn?->return_grn_number ?? 'PRN unavailable',
                'amount' => (float) $allocation->amount,
                'status' => $allocation->released_at ? 'Released' : 'Applied',
                'items' => $allocation->items->map(fn ($item): array => [
                    'product' => $item->returnGrnItem?->product?->name ?? 'Product unavailable',
                    'quantity' => $item->quantity,
                    'amount' => (float) $item->amount,
                ])->all(),
            ])->all();
        }

        return collect($grn->prn_credit_details ?? [])->map(function (array $row): array {
            $prn = ReturnGrn::query()->with('items.product')->find($row['return_grn_id'] ?? null);
            $products = $prn?->items->keyBy('id') ?? collect();

            return [
                'reference' => $prn?->return_grn_number ?? 'PRN unavailable',
                'amount' => (float) ($row['amount'] ?? 0),
                'status' => 'Not applied',
                'items' => collect($row['items'] ?? [])->filter(fn ($item): bool => is_array($item) && (int) ($item['quantity'] ?? 0) > 0)
                    ->map(fn (array $item): array => [
                        'product' => $products->get($item['return_grn_item_id'] ?? null)?->product?->name ?? 'Product unavailable',
                        'quantity' => (int) $item['quantity'],
                        'amount' => $this->previewAmount([$item]),
                    ])->values()->all(),
            ];
        })->all();
    }

    /** Reserve selected credits when the GRN is confirmed, within its transaction. */
    public function apply(Grn $grn): int
    {
        $details = $grn->prn_credit_details ?? [];
        if ($details === []) {
            return 0;
        }
        if (! $grn->supplier_id || ! app(CurrentContext::class)->canAccessBranch((int) $grn->branch_id)) {
            throw ValidationException::withMessages(['prn_credit_details' => 'A supplier and accessible branch are required for PRN credits.']);
        }

        $selected = [];
        foreach ($details as $row) {
            if (! is_array($row) || ! is_numeric($row['return_grn_id'] ?? null) || ! is_array($row['items'] ?? null)) {
                throw ValidationException::withMessages(['prn_credit_details' => 'Select the PRN again and choose whole product quantities.']);
            }
            $id = (int) $row['return_grn_id'];
            if ($id < 1 || isset($selected[$id])) {
                throw ValidationException::withMessages(['prn_credit_details' => 'Each PRN can only be selected once.']);
            }
            $selected[$id] = $row['items'];
        }

        $totalCents = 0;
        $normalized = [];
        ksort($selected);
        foreach ($selected as $id => $rows) {
            $prn = ReturnGrn::withoutGlobalScope(BranchScope::class)
                ->whereKey($id)
                ->where('branch_id', $grn->branch_id)
                ->where('supplier_id', $grn->supplier_id)
                ->lockForUpdate()
                ->first();
            if (! $prn || ! $prn->isConfirmed() || ! $prn->credit_eligible) {
                throw ValidationException::withMessages(['prn_credit_details' => 'A selected PRN is no longer available for this supplier and branch.']);
            }
            $allocations = $prn->creditAllocations()->whereNull('released_at')->withCount('items')->lockForUpdate()->get();
            if ($allocations->contains(fn ($allocation): bool => (int) $allocation->items_count === 0)) {
                throw ValidationException::withMessages(['prn_credit_details' => "PRN {$prn->return_grn_number} has an earlier amount-based allocation and cannot be allocated by product."]);
            }
            $prn->used_credit = $allocations->sum('amount');
            $items = collect($this->selectionItems($prn))->keyBy('return_grn_item_id');
            $chosen = [];
            $cents = 0;
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_numeric($row['return_grn_item_id'] ?? null) || ! is_numeric($row['quantity'] ?? null)
                    || (float) $row['quantity'] != (int) $row['quantity'] || (int) $row['quantity'] < 0) {
                    throw ValidationException::withMessages(['prn_credit_details' => 'Enter whole, non-negative product quantities.']);
                }
                $itemId = (int) $row['return_grn_item_id'];
                $item = $items->get($itemId);
                $quantity = (int) $row['quantity'];
                if (! $item || isset($chosen[$itemId]) || $quantity > $item['available']) {
                    throw ValidationException::withMessages(['prn_credit_details' => "A product on PRN {$prn->return_grn_number} no longer has the selected quantity available."]);
                }
                $chosen[$itemId] = true;
                if ($quantity === 0) {
                    continue;
                }
                $item['quantity'] = $quantity;
                $itemCents = (int) round($this->previewAmount([$item]) * 100);
                if ($itemCents <= 0) {
                    throw ValidationException::withMessages(['prn_credit_details' => 'Selected PRN products must have a positive credit value.']);
                }
                $cents += $itemCents;
                $item['amount'] = $itemCents / 100;
                $chosen[$itemId] = $item;
            }
            $chosen = array_filter($chosen, 'is_array');
            if ($chosen === []) {
                throw ValidationException::withMessages(['prn_credit_details' => 'Choose at least one product on each selected PRN.']);
            }
            if ($cents > $this->availableCents($prn)) {
                throw ValidationException::withMessages(['prn_credit_details' => "PRN {$prn->return_grn_number} no longer has enough credit available."]);
            }
            $totalCents += $cents;
            if ($totalCents > $grn->supplierPayableCents()) {
                throw ValidationException::withMessages(['prn_credit_details' => 'PRN credits cannot exceed the GRN amount after supplier adjustment.']);
            }
            $allocation = $grn->prnCredits()->create(['return_grn_id' => $id, 'amount' => number_format($cents / 100, 2, '.', '')]);
            foreach ($chosen as $item) {
                $allocation->items()->create([
                    'return_grn_item_id' => $item['return_grn_item_id'],
                    'quantity' => $item['quantity'],
                    'amount' => number_format($item['amount'], 2, '.', ''),
                ]);
            }
            $normalized[] = ['return_grn_id' => $id, 'amount' => $cents / 100, 'items' => array_values($chosen)];
        }

        $grn->prn_credit_details = $normalized;

        return $totalCents;
    }

    public function release(Grn $grn): void
    {
        $allocations = $grn->prnCredits()->whereNull('released_at')->orderBy('return_grn_id')->get();
        foreach ($allocations as $allocation) {
            ReturnGrn::withoutGlobalScope(BranchScope::class)->whereKey($allocation->return_grn_id)->lockForUpdate()->firstOrFail();
            $allocation->update(['released_at' => now()]);
        }
    }
}
