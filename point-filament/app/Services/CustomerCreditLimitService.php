<?php

namespace App\Services;

use App\Exceptions\CreditLimitExceededException;
use App\Models\Customers\Customer;
use App\Models\Sales\Invoice;
use App\Models\Sales\SalesOrder;

/**
 * The customer-side counterpart to {@see SupplierService::isOverLimit()} —
 * except this one is actually wired into every checkout surface, not dead
 * code. Only ever meaningful for a registered customer with something left
 * unpaid; a fully-settled document never reaches the outstanding-balance
 * query at all.
 *
 * At the till there is one more gate in front of the customer's own rules:
 * the business must sell on credit at all (Master Control → POS → "Allow
 * credit sales", off by default — {@see PosSettings::creditSalesEnabled()}),
 * and a walk-in has no account to leave anything on.
 */
class CustomerCreditLimitService
{
    /**
     * @param  Customer|null  $customer  null for a walk-in sale — allowed off the till, no query.
     * @param  float  $resultingBalance  what THIS document (invoice/order) would leave unpaid.
     * @param  bool  $atTill  a point-of-sale sale, held to the tenant's credit-sales switch too.
     */
    public function assertWithinLimit(?Customer $customer, float $resultingBalance, bool $atTill = false): void
    {
        // This document is fully paid — no new credit exposure is being
        // created, so there is nothing to check and no reason to query.
        if ($resultingBalance <= 0.001) {
            return;
        }

        if ($atTill) {
            $this->assertTillMayLeaveBalance($customer, $resultingBalance);
        }

        // Walk-in off the till: nothing to hold the balance against.
        if (! $customer) {
            return;
        }

        if (! $customer->allow_credit) {
            throw new CreditLimitExceededException(
                "{$customer->business_name} is not approved for credit purchases — this sale must be paid in full."
            );
        }

        // Same convention as Supplier::credit_limit: 0 (or below) means no
        // cap, so an unlimited customer never pays for the outstanding-sum
        // query either.
        if ((float) $customer->credit_limit <= 0) {
            return;
        }

        $outstanding = $this->outstandingBalance($customer);

        if ($outstanding > (float) $customer->credit_limit + 0.001) {
            throw new CreditLimitExceededException(sprintf(
                '%s would owe Rs. %s, over their credit limit of Rs. %s.',
                $customer->business_name,
                number_format($outstanding, 2),
                number_format((float) $customer->credit_limit, 2),
            ));
        }
    }

    /**
     * What the POS terminal needs to tell the cashier, before they press
     * Complete, whether this customer's sale may leave a balance — and how
     * much. The server still decides at checkout (assertWithinLimit()); this
     * only spares the cashier a refusal. `limit` and `available` are null
     * when the customer has no credit limit (unlimited credit).
     *
     * @return array{enabled: bool, allowed: bool, limit: float|null, outstanding: float|null, available: float|null}
     */
    public function tillCreditFor(?Customer $customer): array
    {
        $enabled = app(PosSettings::class)->creditSalesEnabled();
        $allowed = $enabled && $customer !== null && (bool) $customer->allow_credit;
        $limit = $allowed && (float) $customer->credit_limit > 0 ? (float) $customer->credit_limit : null;
        $outstanding = $limit !== null ? round($this->outstandingBalance($customer), 2) : null;

        return [
            'enabled' => $enabled,
            'allowed' => $allowed,
            'limit' => $limit,
            'outstanding' => $outstanding,
            'available' => $limit !== null ? round(max(0, $limit - $outstanding), 2) : null,
        ];
    }

    private function assertTillMayLeaveBalance(?Customer $customer, float $resultingBalance): void
    {
        $owing = number_format($resultingBalance, 2);

        if (! app(PosSettings::class)->creditSalesEnabled()) {
            throw new CreditLimitExceededException(
                "Credit sales are not allowed at this point of sale — take the full amount (Rs. {$owing} is still owed)."
            );
        }

        if (! $customer) {
            throw new CreditLimitExceededException(
                "A walk-in sale has to be paid in full — select a customer to leave Rs. {$owing} on their account."
            );
        }
    }

    /**
     * Everything this customer currently owes: unpaid/partly-paid invoices,
     * plus sales orders not yet converted to an invoice (a converted order's
     * balance has already moved into the invoice sum below, so it is
     * excluded here to avoid double-counting the same exposure twice).
     */
    private function outstandingBalance(Customer $customer): float
    {
        return (float) Invoice::where('customer_id', $customer->id)->sum('balance')
            + (float) SalesOrder::where('customer_id', $customer->id)->whereNull('converted_invoice_id')->sum('balance');
    }
}
