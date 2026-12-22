<?php

namespace App\Services;

use App\Exceptions\CheckoutRejected;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\Quotation;
use App\Models\Scopes\BranchScope;
use App\Services\Concerns\ReadsSaleCatalogue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Bulk quotations: prepared and approved here, then completed at the till.
 *
 * A quotation never becomes an invoice on its own. "Send to POS" parks it at
 * its branch as a held sale; the cashier resumes it, may change it, and checks
 * it out through the normal POS process (PosCheckoutService), which honours the
 * quoted price of each quoted line, lets the sale take stock negative, and
 * marks the quotation invoiced with that sale (forTill() / markInvoiced()).
 */
class QuotationService
{
    use ReadsSaleCatalogue;

    public function authorize(string $action): void
    {
        $context = app(CurrentContext::class);
        $user = Auth::guard('web')->user();
        abort_unless($context->hasTenant() && ! $context->isCentral() && $user?->isActive()
            && (int) $user->tenant_id === $context->tenantId()
            && $user->hasPermissionTo('isms_quotations.'.$action), 403);
    }

    protected function authorizeCatalogue(): void
    {
        $this->authorize('access');
    }

    protected function inactiveProductMessage(Product $product): string
    {
        return $product->name.' is switched off and cannot be quoted.';
    }

    public function unlistedEnabled(): bool
    {
        return app(PosSettings::class)->unlistedItemsEnabled();
    }

    /** The latest recorded selling price at the quotation's branch, even if sold out. */
    public function latestPrice(int $productId, int $branchId): ?float
    {
        $this->authorize('access');
        $this->accessibleBranch($branchId);
        Product::where('is_active', true)->findOrFail($productId);
        $price = StockBatch::withoutGlobalScope(BranchScope::class)
            ->where('product_id', $productId)->where('branch_id', $branchId)
            ->whereNotNull('sale_price')->orderByDesc('created_at')->orderByDesc('id')->value('sale_price');

        return $price === null ? null : (float) $price;
    }

    public function save(array $data, ?int $id = null): Quotation
    {
        $this->authorize($id ? 'edit' : 'create');
        $this->authorize('access');
        $data['items'] = array_values(array_map(function ($row) {
            $row = (array) $row;
            $row['is_unlisted'] = filter_var($row['is_unlisted'] ?? false, FILTER_VALIDATE_BOOLEAN);

            return $row;
        }, (array) ($data['items'] ?? [])));
        $data = Validator::make($data, [
            'branch_id' => ['required', 'integer'], 'customer_id' => ['nullable', 'integer'],
            'expires_at' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:2000'],
            'revision' => [$id ? 'required' : 'nullable', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.is_unlisted' => ['boolean'],
            'items.*.product_id' => ['exclude_if:items.*.is_unlisted,true', 'required', 'integer'],
            'items.*.product_name' => ['exclude_unless:items.*.is_unlisted,true', 'required', 'string', 'max:255'],
            'items.*.unit_id' => ['exclude_unless:items.*.is_unlisted,true', 'nullable', 'integer', 'exists:unit_of_measures,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001', 'max:1000000', 'decimal:0,4'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ], [
            'items.*.product_id.required' => 'Choose a product for every line, or remove the empty line.',
            'items.*.product_name.required' => 'Give every unlisted item a name.',
        ])->validate();

        $productIds = array_filter(array_map(fn ($row) => $row['product_id'] ?? null, $data['items']));
        $this->require(count($productIds) === count(array_unique($productIds)), 'Each product can only be on the quotation once. Change its quantity instead.');
        $hasUnlisted = collect($data['items'])->contains(fn ($row) => $row['is_unlisted']);
        $this->require(! $hasUnlisted || $this->unlistedEnabled(), 'Unlisted items are disabled for this workspace.');

        return DB::transaction(function () use ($data, $id): Quotation {
            $quotation = $id ? Quotation::lockForUpdate()->findOrFail($id) : new Quotation;
            if ($id) {
                $this->assertRevision($quotation, (int) $data['revision']);
                $this->require($quotation->status !== 'invoiced', 'An invoiced quotation cannot be edited.');
                // The till must not sell a quotation that has since changed.
                $this->releaseHeldSale($quotation);
            }
            $this->accessibleBranch((int) $data['branch_id']);
            if (! empty($data['customer_id'])) {
                Customer::where('is_active', true)->findOrFail($data['customer_id']);
            }
            $previous = $quotation->exists ? $quotation->items()->get()->keyBy('id') : collect();
            $sameBranch = (int) $quotation->branch_id === (int) $data['branch_id'];
            $vatEnabled = app(VatSettings::class)->enabled();
            $lines = [];
            foreach ($data['items'] as $row) {
                $quantity = (float) $row['quantity'];
                $price = (float) $row['unit_price'];
                $lineTotal = round($quantity * $price, 2);
                if ($row['is_unlisted']) {
                    // As at the till: no catalogue product, no stock, no VAT of its own.
                    $lines[] = [
                        'product_id' => null, 'is_unlisted' => true, 'unit_id' => $row['unit_id'] ?? null,
                        'product_name' => trim((string) $row['product_name']), 'product_sku' => null, 'product_barcode' => null,
                        'quantity' => $quantity, 'reference_price' => $price, 'unit_price' => $price,
                        'vat_rate' => 0, 'line_total' => $lineTotal, 'vat_amount' => 0,
                    ];

                    continue;
                }
                $product = Product::where('is_active', true)->findOrFail($row['product_id']);
                $old = $previous->get($row['id'] ?? null);
                $reference = $old && (int) $old->product_id === (int) $product->id && $sameBranch
                    ? (float) $old->reference_price
                    : $this->latestPrice($product->id, (int) $data['branch_id']);
                // No catalog price yet: the operator's explicit price becomes the reference.
                $reference ??= $price;
                $this->require(! $product->is_serial_tracked || abs($quantity - round($quantity)) < 0.00001,
                    $product->name.': serial-tracked products require a whole-number quantity.');
                $vatRate = $vatEnabled ? (float) $product->vat_rate : 0;
                $lines[] = [
                    'product_id' => $product->id, 'product_name' => $product->name,
                    'product_sku' => $product->sku, 'product_barcode' => $product->barcode,
                    'quantity' => $quantity, 'reference_price' => max($reference, $price), 'unit_price' => $price,
                    'vat_rate' => $vatRate, 'line_total' => $lineTotal, 'vat_amount' => round($lineTotal * $vatRate / 100, 2),
                ];
            }
            $quotation->fill([
                'quotation_number' => $quotation->quotation_number ?? app(DocumentNumberService::class)->next('quotation'),
                'branch_id' => $data['branch_id'], 'customer_id' => $data['customer_id'] ?? null,
                'expires_at' => $data['expires_at'] ?? null, 'note' => $data['note'] ?? null,
                'status' => 'draft', 'confirmed_by' => null, 'confirmed_at' => null,
                'revision' => $id ? $quotation->revision + 1 : 1,
                'subtotal' => array_sum(array_column($lines, 'line_total')),
                'vat_total' => array_sum(array_column($lines, 'vat_amount')),
                'net_total' => array_sum(array_column($lines, 'line_total')) + array_sum(array_column($lines, 'vat_amount')),
            ])->save();
            $quotation->items()->delete();
            // An all-catalogue quotation names none of the unlisted-line columns.
            $quotation->items()->createMany(array_map(
                fn (array $line): array => empty($line['is_unlisted']) ? array_diff_key($line, ['is_unlisted' => 1, 'unit_id' => 1]) : $line,
                $lines,
            ));
            AuditLog::record($id ? 'quotation.updated' : 'quotation.created', $quotation, ['number' => $quotation->quotation_number]);

            return $quotation->load('items');
        });
    }

    public function confirm(int $id, bool $confirmed, int $revision): Quotation
    {
        $this->authorize('confirm');

        return DB::transaction(function () use ($id, $confirmed, $revision): Quotation {
            $quote = Quotation::lockForUpdate()->findOrFail($id);
            $this->accessibleBranch($quote->branch_id);
            $this->assertRevision($quote, $revision);
            $this->require($confirmed, 'Please confirm that you want to approve this quotation.');
            $this->require($quote->status === 'draft', 'Only draft quotations can be confirmed.');
            $this->assertNotExpired($quote);
            $quote->update(['status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now(), 'revision' => $quote->revision + 1]);
            AuditLog::record('quotation.confirmed', $quote);

            return $quote;
        });
    }

    /**
     * Parks a confirmed quotation at its branch's till as a held sale, at the
     * quoted prices. Nothing is invoiced, sold or paid here: the cashier
     * resumes it from Held sales, may change it, and completes it as a normal
     * POS sale. Sending it again replaces the one still waiting.
     */
    public function sendToPos(int $id, int $revision, bool $costConfirmed = false): Quotation
    {
        $this->authorize('invoice');

        return DB::transaction(function () use ($id, $revision, $costConfirmed): Quotation {
            $quote = Quotation::lockForUpdate()->findOrFail($id);
            $this->accessibleBranch($quote->branch_id);
            $this->assertRevision($quote, $revision);
            $this->require(in_array($quote->status, ['confirmed', Quotation::STATUS_SENT_TO_POS], true) && $quote->invoiced_at === null,
                'Only confirmed quotations that have not been invoiced can be sent to the POS.');
            $this->assertNotExpired($quote);
            $quote->load('items.product');
            if ($quote->customer_id) {
                $this->require(Customer::where('is_active', true)->whereKey($quote->customer_id)->exists(),
                    'The quotation\'s customer is no longer active. Edit the quotation first.');
            }
            $this->require(! $quote->items->contains('is_unlisted', true) || $this->unlistedEnabled(),
                'This quotation has unlisted items, and unlisted items are disabled for this workspace. Edit the quotation first.');
            $warnings = $this->costWarnings($quote);
            $this->require($warnings === [] || $costConfirmed, implode(' ', $warnings).' Explicit approval of these warnings is required.');

            $this->releaseHeldSale($quote);
            $vatEnabled = app(VatSettings::class)->enabled();
            $lines = $quote->items->map(fn ($item): array => [
                'product_id' => $item->is_unlisted ? null : $item->product_id,
                'is_unlisted' => (bool) $item->is_unlisted,
                'unit_id' => $item->is_unlisted ? $item->unit_id : null,
                'product_name' => $item->product_name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'vat_rate' => $vatEnabled ? (float) $item->vat_rate : 0.0,
            ])->all();
            $held = app(HeldSaleService::class)->hold([
                'branch_id' => $quote->branch_id,
                'customer_id' => $quote->customer_id,
                'note' => 'Quotation '.$quote->quotation_number,
            ], $lines);
            $quote->update([
                'status' => Quotation::STATUS_SENT_TO_POS, 'held_sale_id' => $held->id, 'sent_to_pos_at' => now(),
                'revision' => $quote->revision + 1,
            ]);
            AuditLog::record('quotation.sent_to_pos', $quote, [
                'held_sale' => $held->reference, 'cost_warnings_approved' => $costConfirmed, 'cost_warnings' => $warnings,
            ]);

            return $quote->setRelation('heldSale', $held);
        });
    }

    /**
     * The quotation a till sale completes, locked for the sale's transaction.
     * Called by PosCheckoutService as the cashier, so it checks the sale, not
     * quotation permissions: the quotation was approved when it was sent.
     */
    public function forTill(int $id, int $branchId, bool $lock = false): Quotation
    {
        $quote = Quotation::withoutGlobalScope(BranchScope::class)->with('items')
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
        $refuse = fn (string $message) => throw CheckoutRejected::because(CheckoutRejected::VALIDATION, $message);
        if (! $quote || (int) $quote->branch_id !== $branchId) {
            $refuse('This quotation belongs to another branch, so it cannot be sold at this till.');
        }
        if ($quote->status === 'invoiced' || $quote->invoiced_at !== null) {
            $refuse('Quotation '.$quote->quotation_number.' has already been invoiced.');
        }
        if ($quote->status !== Quotation::STATUS_SENT_TO_POS) {
            $refuse('Quotation '.$quote->quotation_number.' was changed after it was sent to the POS. Send it to the POS again, or clear the cart.');
        }

        return $quote;
    }

    /** The till sale has completed the quotation (inside the sale's transaction). */
    public function markInvoiced(Quotation $quote, Invoice $invoice): void
    {
        $quote->update([
            'status' => 'invoiced', 'converted_invoice_id' => $invoice->id, 'invoiced_at' => now(),
            'revision' => $quote->revision + 1,
        ]);
        AuditLog::record('quotation.invoiced', $quote, ['invoice_id' => $invoice->id, 'invoice' => $invoice->invoice_number, 'channel' => 'pos']);
    }

    /** The quotation that a held sale carries to the till, if any. */
    public function forHeldSale(HeldSale $heldSale): ?Quotation
    {
        return Quotation::withoutGlobalScope(BranchScope::class)->with('items')
            ->where('held_sale_id', $heldSale->id)->where('branch_id', $heldSale->branch_id)
            ->where('status', Quotation::STATUS_SENT_TO_POS)->first();
    }

    /** Takes the quotation's held sale off the till, if it is still waiting there. */
    private function releaseHeldSale(Quotation $quote): void
    {
        if (! $quote->held_sale_id) {
            return;
        }
        $held = HeldSale::withoutGlobalScope(BranchScope::class)->whereKey($quote->held_sale_id)->where('status', 'held')->first();
        if ($held) {
            app(HeldSaleService::class)->discard($held);
        }
        $quote->held_sale_id = null;
    }

    public function assertNotExpired(Quotation $quote): void
    {
        $this->require(! $quote->isExpired(), 'This quotation has expired. Edit its expiry and have it confirmed again before sending it to the POS.');
    }

    public function assertRevision(Quotation $quote, int $revision): void
    {
        $this->require((int) $quote->revision === $revision, 'This quotation changed. Reload it and review the latest version.');
    }

    /**
     * Conservative warnings across current sellable lots, including missing
     * costs. Shortages do not block: the till sale may take stock negative.
     */
    public function costWarnings(Quotation $quote): array
    {
        $this->authorize('invoice');
        $this->accessibleBranch($quote->branch_id);
        $warnings = [];
        foreach ($quote->loadMissing('items.product')->items as $item) {
            if ($item->is_unlisted) {
                continue;
            }
            $product = $item->product;
            if (! $product || $product->trashed() || ! $product->is_active) {
                $warnings[] = $item->product_name.': product is no longer available; edit the quotation.';

                continue;
            }
            $lots = StockBatch::withoutGlobalScope(BranchScope::class)->where('branch_id', $quote->branch_id)
                ->where('product_id', $item->product_id)->active()->where('available_quantity', '>', 0)->get();
            if ($lots->isEmpty()) {
                $warnings[] = $item->product_name.': out of stock at this branch; the sale will take its stock negative and its profit cannot be verified.';

                continue;
            }
            if ($lots->sum('available_quantity') + 0.00001 < (float) $item->quantity) {
                $warnings[] = $item->product_name.': only '.rtrim(rtrim(number_format((float) $lots->sum('available_quantity'), 4, '.', ''), '0'), '.')
                    .' in stock; the sale will take its stock negative.';
            }
            if ($lots->contains(fn ($lot) => $lot->batch_cost === null || (float) $lot->batch_cost < 0)) {
                $warnings[] = $item->product_name.': cost is unknown for some stock; profit cannot be verified.';
            }
            $cost = $product->is_batch_tracked
                ? (float) $lots->max('batch_cost')
                : (float) (app(InvoiceCostService::class)->unitCost($lots->first()) ?? 0);
            if ($cost > (float) $item->unit_price + 0.00001) {
                $warnings[] = $item->product_name.': quoted price '.number_format((float) $item->unit_price, 2)
                    .' is below current '.($product->is_batch_tracked ? 'lot cost (up to ' : 'average cost (')
                    .number_format($cost, 2).'). Selling may make a loss.';
            }
        }

        return $warnings;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['quotation' => $message]);
        }
    }
}
