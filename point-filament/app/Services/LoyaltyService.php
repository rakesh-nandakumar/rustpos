<?php

namespace App\Services;

use App\Models\Customers\Customer;
use App\Models\Lookups\LoyaltyTransactionType;
use App\Models\Lookups\Status;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyEarnRule;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Loyalty\LoyaltyProgram;
use App\Models\Loyalty\LoyaltyTier;
use App\Models\Returns\ReturnDoc;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Scopes\BranchScope;
use App\Services\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Core loyalty engine: earn, redeem, tier evaluation. All balance mutations
 * go through here — never write to customer_loyalty_balances directly.
 *
 * Deliberately does not include a campaign/rules engine or rewards catalog —
 * those are a future module. Every rate/threshold here is admin-configurable
 * on the LoyaltyProgram/LoyaltyTier records, not hardcoded.
 */
class LoyaltyService
{
    /**
     * The program currently in effect: switched on AND inside its
     * started_at/ended_at window (an open-ended bound means "no limit").
     * Every earn/redeem decision funnels through here, so a program that is
     * deactivated or outside its schedule stops applying immediately.
     */
    public function activeProgram(): ?LoyaltyProgram
    {
        return LoyaltyProgram::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', now()))
            ->orderByDesc('started_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Earn points on a completed sale. Skipped silently if loyalty is switched
     * off for the workspace, there's no active program, or the sale is below
     * the program's minimum purchase to earn.
     */
    public function earn(Customer $customer, Invoice $invoice): ?LoyaltyPointTransaction
    {
        if (! app(PosSettings::class)->loyaltyEnabled()) {
            return null;
        }

        $program = $this->activeProgram();
        if (! $program || (float) $invoice->net_total < (float) $program->minimum_purchase_to_earn) {
            return null;
        }

        // Skip legacy invoices
        if ($invoice->is_legacy) {
            return null;
        }

        // Guard: trigger=paid means we only earn when the invoice is fully paid
        if ($program->earnsWhenPaid() && ! $this->isFullyPaid($invoice)) {
            return null;
        }

        return DB::transaction(function () use ($customer, $invoice, $program) {
            $balance = $this->balanceFor($customer, $program);

            // Lock for idempotency check
            $balance = CustomerLoyaltyBalance::where('customer_id', $customer->id)
                ->where('program_id', $program->id)
                ->lockForUpdate()
                ->first();

            if (! $balance) {
                $balance = $this->balanceFor($customer, $program);
            }

            // Idempotency: check if already earned for this invoice
            $existing = LoyaltyPointTransaction::where('invoice_id', $invoice->id)
                ->where('loyalty_transaction_type_id', $this->ensureLookupType(LoyaltyTransactionType::EARN))
                ->where('is_reversed', false)
                ->first();

            if ($existing) {
                return null;
            }

            $computed = $this->computeEarn($invoice, $program, $balance->tier);
            $points = $computed['points'];
            $perLine = $computed['per_line'];

            if ($points <= 0) {
                return null;
            }

            // Store per-line points
            foreach ($perLine as $itemId => $linePoints) {
                InvoiceItem::where('id', $itemId)->update(['loyalty_points' => $linePoints]);
            }

            $newPointsBalance = (float) $balance->points_balance + $points;
            $newLifetime = (float) $balance->lifetime_points + $points;
            $balance->update(['points_balance' => $newPointsBalance, 'lifetime_points' => $newLifetime]);

            $transaction = LoyaltyPointTransaction::create([
                'customer_id' => $customer->id,
                'program_id' => $program->id,
                'invoice_id' => $invoice->id,
                'loyalty_transaction_type_id' => $this->ensureLookupType(LoyaltyTransactionType::EARN),
                'points' => $points,
                'balance_after' => $newPointsBalance,
                'expires_at' => $program->points_validity_days ? now()->addDays($program->points_validity_days)->toDateString() : null,
                'description' => "Earned on invoice {$invoice->invoice_number}",
                'created_by' => Auth::id(),
            ]);

            $this->evaluateTier($balance->fresh());

            AuditLog::record('loyalty.earned', $transaction, ['points' => (string) $points, 'invoice' => $invoice->invoice_number]);

            return $transaction;
        });
    }

    /**
     * Compute points earned for an invoice with per-line breakdown.
     * Phase 2: Supports product/category earn rules with multipliers and exclusions.
     */
    private function computeEarn(Invoice $invoice, LoyaltyProgram $program, ?LoyaltyTier $tier): array
    {
        $tierMultiplier = (float) ($tier?->earn_multiplier ?? 1);
        $baseRate = (float) $program->base_earn_rate;

        // Load active earn rules once
        $rules = $program->earnRules()->active()->get()->keyBy(function ($rule) {
            return $rule->scope_type.'-'.$rule->scope_id;
        });

        // Load products with category info
        $items = $invoice->items()->with(['product:id,main_category_id,sub_category_id'])->get();

        // Calculate total line value (line_total + vat) for all items
        $totalLineValue = $items->sum(function ($item) {
            return (float) $item->line_total + (float) $item->vat_amount;
        });

        // Calculate payable ratio to spread header discounts proportionally
        $payableRatio = $totalLineValue > 0 ? (float) $invoice->net_total / $totalLineValue : 0;

        $perLine = [];
        $totalPoints = 0;

        foreach ($items as $item) {
            // Skip bundle components and unlisted lines
            if ($item->product_bundle_id || ! $item->product_id) {
                $perLine[$item->id] = 0;
                continue;
            }

            $product = $item->product;
            if (! $product) {
                $perLine[$item->id] = 0;
                continue;
            }

            // Determine rule multiplier with specificity: product > sub_category > main_category
            $ruleMultiplier = 1;

            // Product-level rule
            $productRule = $rules->get('product-'.$product->id);
            if ($productRule && $productRule->isCurrentlyActive()) {
                if ($productRule->mode === LoyaltyEarnRule::MODE_EXCLUDE) {
                    $ruleMultiplier = 0;
                } else {
                    $ruleMultiplier = (float) $productRule->multiplier;
                }
            } else {
                // Sub-category rule
                if ($product->sub_category_id) {
                    $subCategoryRule = $rules->get('sub_category-'.$product->sub_category_id);
                    if ($subCategoryRule && $subCategoryRule->isCurrentlyActive()) {
                        if ($subCategoryRule->mode === LoyaltyEarnRule::MODE_EXCLUDE) {
                            $ruleMultiplier = 0;
                        } else {
                            $ruleMultiplier = (float) $subCategoryRule->multiplier;
                        }
                    } else {
                        // Main-category rule
                        if ($product->main_category_id) {
                            $mainCategoryRule = $rules->get('main_category-'.$product->main_category_id);
                            if ($mainCategoryRule && $mainCategoryRule->isCurrentlyActive()) {
                                if ($mainCategoryRule->mode === LoyaltyEarnRule::MODE_EXCLUDE) {
                                    $ruleMultiplier = 0;
                                } else {
                                    $ruleMultiplier = (float) $mainCategoryRule->multiplier;
                                }
                            }
                        }
                    }
                } elseif ($product->main_category_id) {
                    // Main-category rule (no sub-category)
                    $mainCategoryRule = $rules->get('main_category-'.$product->main_category_id);
                    if ($mainCategoryRule && $mainCategoryRule->isCurrentlyActive()) {
                        if ($mainCategoryRule->mode === LoyaltyEarnRule::MODE_EXCLUDE) {
                            $ruleMultiplier = 0;
                        } else {
                            $ruleMultiplier = (float) $mainCategoryRule->multiplier;
                        }
                    }
                }
            }

            // Apply payable ratio to spread header discounts
            $lineValue = ((float) $item->line_total + (float) $item->vat_amount) * $payableRatio;
            $linePoints = round($lineValue * $baseRate * $ruleMultiplier * $tierMultiplier, 4);
            $perLine[$item->id] = $linePoints;
            $totalPoints += $linePoints;
        }

        return [
            'points' => round($totalPoints, 2),
            'per_line' => $perLine,
        ];
    }

    /**
     * Check if an invoice is fully paid (balance <= 0.001).
     */
    private function isFullyPaid(Invoice $invoice): bool
    {
        return (float) $invoice->balance <= 0.001;
    }

    /**
     * Reverse EARN transactions for an invoice (used when invoice is deleted or payment status changes).
     */
    public function reverseEarn(Invoice $invoice): void
    {
        $earnTransactions = LoyaltyPointTransaction::where('invoice_id', $invoice->id)
            ->where('loyalty_transaction_type_id', $this->ensureLookupType(LoyaltyTransactionType::EARN))
            ->where('is_reversed', false)
            ->get();

        foreach ($earnTransactions as $transaction) {
            DB::transaction(function () use ($transaction) {
                $balance = CustomerLoyaltyBalance::where('customer_id', $transaction->customer_id)
                    ->where('program_id', $transaction->program_id)
                    ->lockForUpdate()
                    ->first();

                if (! $balance) {
                    return;
                }

                $newPointsBalance = (float) $balance->points_balance - (float) $transaction->points;
                $newLifetime = (float) $balance->lifetime_points - max(0, (float) $transaction->points);
                $balance->update([
                    'points_balance' => $newPointsBalance,
                    'lifetime_points' => max(0, $newLifetime),
                ]);

                $transaction->update(['is_reversed' => true, 'reversed_at' => now()]);

                $this->evaluateTier($balance->fresh());
            });
        }
    }

    /**
     * Re-earn points when invoice net_total changes (e.g., after edit or resync from sales order).
     */
    public function resync(Invoice $invoice): void
    {
        if (! $invoice->customer || $invoice->is_legacy) {
            return;
        }

        // Reverse existing earn
        $this->reverseEarn($invoice);

        // Re-earn
        $this->earn($invoice->customer, $invoice);
    }

    /**
     * Handle payment status changes for trigger=paid programs.
     */
    public function onPaymentStatusChanged(Invoice $invoice, ?string $from, string $to): void
    {
        // A walk-in sale has nobody to earn points.
        if (! $invoice->customer) {
            return;
        }

        $program = $this->activeProgram();
        if (! $program || ! $program->earnsWhenPaid()) {
            return;
        }

        if ($to === Status::PAID && $from !== Status::PAID) {
            // Became paid: earn
            $this->earn($invoice->customer, $invoice);
        } elseif ($from === Status::PAID && $to !== Status::PAID) {
            // No longer paid: reverse earn
            $this->reverseEarn($invoice);
        }
    }

    /**
     * Claw back points for a return.
     */
    public function clawbackForReturn(ReturnDoc $return): void
    {
        if (! $return->customer) {
            return;
        }

        $program = $this->activeProgram();
        if (! $program) {
            return;
        }

        DB::transaction(function () use ($return, $program) {
            $balance = $this->balanceFor($return->customer, $program);
            $balance = CustomerLoyaltyBalance::where('customer_id', $return->customer_id)
                ->where('program_id', $program->id)
                ->lockForUpdate()
                ->first();

            if (! $balance) {
                return;
            }

            // Group clawback by invoice
            $clawbackByInvoice = [];
            foreach ($return->items as $item) {
                if (! $item->invoice_id) {
                    continue;
                }

                $invoiceId = $item->invoice_id;
                if (! isset($clawbackByInvoice[$invoiceId])) {
                    $clawbackByInvoice[$invoiceId] = 0;
                }

                if ($item->invoice_item_id) {
                    // Per-line clawback
                    $sourceItem = InvoiceItem::find($item->invoice_item_id);
                    if ($sourceItem && $sourceItem->loyalty_points) {
                        $soldQty = (float) $sourceItem->quantity;
                        $returnedQty = (float) $item->quantity;
                        if ($soldQty > 0) {
                            $clawbackByInvoice[$invoiceId] += (float) $sourceItem->loyalty_points * ($returnedQty / $soldQty);
                        }
                    }
                } else {
                    // Fallback: value share
                    $invoice = Invoice::find($invoiceId);
                    if ($invoice) {
                        $invoiceTotal = (float) $invoice->net_total;
                        $returnTotal = (float) $item->grand_total;
                        if ($invoiceTotal > 0) {
                            $clawbackByInvoice[$invoiceId] += $returnTotal * (float) $program->base_earn_rate * ($returnTotal / $invoiceTotal);
                        }
                    }
                }
            }

            // Create clawback transactions
            foreach ($clawbackByInvoice as $invoiceId => $pointsToClawback) {
                if ($pointsToClawback <= 0.001) {
                    continue;
                }

                $pointsToClawback = round($pointsToClawback, 2);
                $newBalance = (float) $balance->points_balance - $pointsToClawback;
                $newLifetime = (float) $balance->lifetime_points - $pointsToClawback;

                $balance->update([
                    'points_balance' => $newBalance,
                    'lifetime_points' => max(0, $newLifetime),
                ]);

                LoyaltyPointTransaction::create([
                    'customer_id' => $return->customer_id,
                    'program_id' => $program->id,
                    'invoice_id' => $invoiceId,
                    'loyalty_transaction_type_id' => $this->ensureLookupType(LoyaltyTransactionType::CLAWBACK),
                    'points' => -$pointsToClawback,
                    'balance_after' => $newBalance,
                    'reference_type' => ReturnDoc::class,
                    'reference_id' => $return->id,
                    'description' => "Clawback for return {$return->return_number}",
                    'created_by' => Auth::id(),
                ]);

                $this->evaluateTier($balance->fresh());
            }

            AuditLog::record('loyalty.clawback', $return, ['invoice_ids' => array_keys($clawbackByInvoice)]);
        });
    }

    /**
     * Restore clawback when a return is deleted.
     */
    public function restoreClawback(ReturnDoc $return): void
    {
        $clawbackTransactions = LoyaltyPointTransaction::where('reference_type', ReturnDoc::class)
            ->where('reference_id', $return->id)
            ->where('loyalty_transaction_type_id', $this->ensureLookupType(LoyaltyTransactionType::CLAWBACK))
            ->where('is_reversed', false)
            ->get();

        foreach ($clawbackTransactions as $transaction) {
            DB::transaction(function () use ($transaction) {
                $balance = CustomerLoyaltyBalance::where('customer_id', $transaction->customer_id)
                    ->where('program_id', $transaction->program_id)
                    ->lockForUpdate()
                    ->first();

                if (! $balance) {
                    return;
                }

                $newPointsBalance = (float) $balance->points_balance - (float) $transaction->points; // points is negative
                $newLifetime = (float) $balance->lifetime_points - (float) $transaction->points;
                $balance->update([
                    'points_balance' => $newPointsBalance,
                    'lifetime_points' => $newLifetime,
                ]);

                $transaction->update(['is_reversed' => true, 'reversed_at' => now()]);

                $this->evaluateTier($balance->fresh());
            });
        }
    }

    /**
     * Get points expiring within the next N days for a customer.
     */
    public function expiringWithin(Customer $customer, int $days): float
    {
        $program = $this->activeProgram();
        if (! $program) {
            return 0;
        }

        return (float) LoyaltyPointTransaction::where('customer_id', $customer->id)
            ->where('program_id', $program->id)
            ->where('is_reversed', false)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($days)->toDateString())
            ->where('expires_at', '>=', now()->toDateString())
            ->sum('points');
    }

    /**
     * Redeem points for a monetary discount at checkout. Returns the
     * monetary value redeemed.
     */
    public function redeem(Customer $customer, float $points, ?Invoice $invoice = null): float
    {
        if (! app(PosSettings::class)->loyaltyEnabled()) {
            throw new RuntimeException('Loyalty programs are disabled for this workspace.');
        }

        $program = $this->activeProgram();
        if (! $program) {
            throw new RuntimeException('No active loyalty program.');
        }
        if ($points < (float) $program->minimum_points_to_redeem) {
            throw new RuntimeException("A minimum of {$program->minimum_points_to_redeem} points is required to redeem.");
        }

        return DB::transaction(function () use ($customer, $points, $invoice, $program) {
            $balance = $this->balanceFor($customer, $program);

            if ((float) $balance->points_balance < $points) {
                throw new RuntimeException('Insufficient loyalty points balance.');
            }

            $value = round($points / (float) $program->redemption_rate, 2);
            $newBalance = (float) $balance->points_balance - $points;
            $balance->update(['points_balance' => $newBalance]);

            LoyaltyPointTransaction::create([
                'customer_id' => $customer->id,
                'program_id' => $program->id,
                'invoice_id' => $invoice?->id,
                'loyalty_transaction_type_id' => $this->ensureLookupType(LoyaltyTransactionType::REDEEM),
                'points' => -$points,
                'balance_after' => $newBalance,
                'description' => $invoice ? "Redeemed at checkout on invoice {$invoice->invoice_number}" : 'Manual redemption',
                'created_by' => Auth::id(),
            ]);

            AuditLog::record('loyalty.redeemed', $customer, ['points' => (string) $points, 'value' => (string) $value]);

            return $value;
        });
    }

    /** Reverses all earn/redeem transactions tied to a deleted invoice. */
    public function reverse(Invoice $invoice): void
    {
        $transactions = LoyaltyPointTransaction::where('invoice_id', $invoice->id)->where('is_reversed', false)->get();

        foreach ($transactions as $transaction) {
            DB::transaction(function () use ($transaction) {
                $balance = CustomerLoyaltyBalance::where('customer_id', $transaction->customer_id)
                    ->where('program_id', $transaction->program_id)
                    ->lockForUpdate()
                    ->first();

                if (! $balance) {
                    return;
                }

                $newPointsBalance = (float) $balance->points_balance - (float) $transaction->points;
                $newLifetime = (float) $balance->lifetime_points - max(0, (float) $transaction->points);
                $balance->update([
                    'points_balance' => $newPointsBalance,
                    'lifetime_points' => max(0, $newLifetime),
                ]);

                $transaction->update(['is_reversed' => true, 'reversed_at' => now()]);

                $this->evaluateTier($balance->fresh());
            });
        }
    }

    /**
     * Get earn configuration for POS estimate.
     * Returns {base_rate, min_purchase, trigger, rules[]} or null if no active program.
     */
    public function earnConfig(): ?array
    {
        $program = $this->activeProgram();
        if (! $program) {
            return null;
        }

        $rules = $program->earnRules()->active()->get()->map(function ($rule) {
            return [
                'scope_type' => $rule->scope_type,
                'scope_id' => $rule->scope_id,
                'mode' => $rule->mode,
                'multiplier' => (float) $rule->multiplier,
            ];
        })->values()->all();

        return [
            'base_rate' => (float) $program->base_earn_rate,
            'min_purchase' => (float) $program->minimum_purchase_to_earn,
            'trigger' => $program->earn_trigger,
            'rules' => $rules,
        ];
    }

    /**
     * Ensure lookup type exists; throw if not (per spec: "LoyaltyService throws RuntimeException('Run LookupSeeder')").
     */
    private function ensureLookupType(string $code): int
    {
        $id = LoyaltyTransactionType::idOf($code);
        if ($id === null) {
            throw new RuntimeException("Loyalty transaction type '{$code}' not found. Run: php artisan db:seed --class=LookupSeeder");
        }

        return $id;
    }

    /** Pick the highest tier the balance's lifetime points qualify for; update if changed. */
    public function evaluateTier(CustomerLoyaltyBalance $balance): void
    {
        $tier = LoyaltyTier::where('program_id', $balance->program_id)
            ->where('min_lifetime_points', '<=', (float) $balance->lifetime_points)
            ->orderByDesc('min_lifetime_points')
            ->first();

        if ($tier && $tier->id !== $balance->tier_id) {
            $balance->update(['tier_id' => $tier->id, 'tier_evaluated_at' => now()]);
            AuditLog::record('loyalty.tier_changed', $balance, ['tier' => $tier->name]);
        }
    }

    /** Manual admin adjustment (audit-logged, positive or negative). */
    public function adjust(Customer $customer, float $points, string $description): void
    {
        if (! app(PosSettings::class)->loyaltyEnabled()) {
            throw new RuntimeException('Loyalty programs are disabled for this workspace.');
        }

        $program = $this->activeProgram();
        if (! $program) {
            throw new RuntimeException('No active loyalty program.');
        }

        DB::transaction(function () use ($customer, $points, $description, $program) {
            $balance = $this->balanceFor($customer, $program);
            $newBalance = max(0, (float) $balance->points_balance + $points);
            $newLifetime = $points > 0 ? (float) $balance->lifetime_points + $points : (float) $balance->lifetime_points;
            $balance->update(['points_balance' => $newBalance, 'lifetime_points' => $newLifetime]);

            LoyaltyPointTransaction::create([
                'customer_id' => $customer->id,
                'program_id' => $program->id,
                'loyalty_transaction_type_id' => $this->ensureLookupType(LoyaltyTransactionType::ADJUST),
                'points' => $points,
                'balance_after' => $newBalance,
                'description' => $description,
                'created_by' => Auth::id(),
            ]);

            $this->evaluateTier($balance->fresh());

            AuditLog::record('loyalty.adjusted', $customer, ['points' => (string) $points, 'reason' => $description]);
        });
    }

    /** Expire ledger rows past their expires_at date for programs with points_validity_days set. */
    public function expireDue(): int
    {
        $expireTypeId = $this->ensureLookupType(LoyaltyTransactionType::EXPIRE);
        $earnTypeId = $this->ensureLookupType(LoyaltyTransactionType::EARN);

        $due = LoyaltyPointTransaction::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now()->toDateString())
            ->where('is_reversed', false)
            ->whereIn('loyalty_transaction_type_id', [$earnTypeId])
            ->get();

        $count = 0;
        foreach ($due as $earnTransaction) {
            DB::transaction(function () use ($earnTransaction, $expireTypeId) {
                $balance = CustomerLoyaltyBalance::where('customer_id', $earnTransaction->customer_id)
                    ->where('program_id', $earnTransaction->program_id)
                    ->lockForUpdate()
                    ->first();

                if (! $balance) {
                    return;
                }

                $expiring = min((float) $earnTransaction->points, (float) $balance->points_balance);
                $newBalance = (float) $balance->points_balance - $expiring;
                $balance->update(['points_balance' => $newBalance]);

                LoyaltyPointTransaction::create([
                    'customer_id' => $earnTransaction->customer_id,
                    'program_id' => $earnTransaction->program_id,
                    'loyalty_transaction_type_id' => $expireTypeId,
                    'points' => -$expiring,
                    'balance_after' => $newBalance,
                    'description' => 'Points expired',
                ]);

                $earnTransaction->update(['is_reversed' => true, 'reversed_at' => now()]);
            });
            $count++;
        }

        return $count;
    }

    private function balanceFor(Customer $customer, LoyaltyProgram $program): CustomerLoyaltyBalance
    {
        return CustomerLoyaltyBalance::firstOrCreate(
            ['customer_id' => $customer->id, 'program_id' => $program->id],
            ['points_balance' => 0, 'lifetime_points' => 0],
        );
    }
}
