<?php

namespace App\Support\Invoice;

use App\Models\Branch;
use App\Services\CurrentContext;

/**
 * What the browser needs to print a receipt WITHOUT the server: the shop's
 * letterhead and the 80mm stylesheet.
 *
 * When a till cannot reach the server, the sale it has just rung up is kept on
 * the device and the customer is handed a provisional receipt built in the
 * browser (PosOutbox). It must still look like this shop's receipt, so the
 * letterhead is resolved here, once, with the same rules the real thermal
 * receipt uses, and the same stylesheet partial is shared with it.
 */
final class ProvisionalReceipt
{
    /**
     * The letterhead for a sale made at `$branchId`.
     *
     * @return array{
     *   name: string, description: string|null, address: string|null, branch_address: string|null,
     *   contacts: list<array{label: string, value: string}>,
     *   registration: list<array{label: string, value: string}>,
     *   logo: string|null, currency: string, vat_enabled: bool
     * }
     */
    public static function letterhead(?int $branchId): array
    {
        $context = app(CurrentContext::class);
        $business = InvoiceBusiness::forTenant($context->tenant());
        $branch = $branchId ? Branch::query()->find($branchId) : null;

        return [
            'name' => $business->displayName(),
            'description' => $business->description,
            'address' => $business->address,
            'branch_address' => self::branchAddress($business, $branch),
            'contacts' => $business->contactLines(),
            'registration' => $business->registrationLines(),
            'logo' => $business->logo,
            'currency' => $context->currencySymbol(),
            'vat_enabled' => $business->vatEnabled,
        ];
    }

    /** The 80mm receipt stylesheet, the very one the real receipt includes. */
    public static function css(): string
    {
        return view('invoices.print.partials.thermal80-style')->render();
    }

    /**
     * The branch line under the shop address — same rule as
     * {@see InvoiceDocument::printedBranches()}: the landlord's per-branch row
     * wins when its label matches the branch, otherwise the branch record.
     */
    private static function branchAddress(InvoiceBusiness $business, ?Branch $branch): ?string
    {
        if ($branch === null || blank($branch->name)) {
            return null;
        }

        $needle = strtolower(trim($branch->name));

        foreach ($business->branches as $row) {
            if (strtolower(trim((string) ($row['label'] ?? ''))) === $needle) {
                return filled($row['address'] ?? null) ? (string) $row['address'] : null;
            }
        }

        return filled($branch->address) ? (string) $branch->address : null;
    }
}
