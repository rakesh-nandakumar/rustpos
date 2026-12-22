<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Services\Concerns\ReadsSaleCatalogue;
use Illuminate\Support\Facades\Auth;

/**
 * The products the legacy invoice's keyboard editor searches and scans (the
 * same lookups as the quotation editor, under the invoice module's own
 * permission): whoever may record an invoice may look products up for one.
 */
class LegacyInvoiceCatalogue
{
    use ReadsSaleCatalogue;

    protected function authorizeCatalogue(): void
    {
        $context = app(CurrentContext::class);
        $user = Auth::guard('web')->user();
        abort_unless($context->hasTenant() && ! $context->isCentral() && $user?->isActive()
            && (int) $user->tenant_id === $context->tenantId()
            && $user->hasPermissionTo('isms_invoices.create'), 403);
    }

    protected function inactiveProductMessage(Product $product): string
    {
        return $product->name.' is switched off and cannot be put on an invoice.';
    }
}
