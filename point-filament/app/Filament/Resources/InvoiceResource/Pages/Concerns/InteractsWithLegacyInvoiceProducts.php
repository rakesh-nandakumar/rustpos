<?php

namespace App\Filament\Resources\InvoiceResource\Pages\Concerns;

use App\Services\LegacyInvoiceCatalogue;
use Livewire\Attributes\Renderless;

/**
 * What the legacy invoice's keyboard editor (resources/js/legacy-invoice-editor.js)
 * asks the server: the products to search and scan in the browser, the branch
 * price of the ones picked, and a code the browser could not match.
 * LegacyInvoiceCatalogue checks the invoice permission and branch access.
 */
trait InteractsWithLegacyInvoiceProducts
{
    /** @return list<array<string, mixed>> */
    #[Renderless]
    public function legacyCatalogue(): array
    {
        return app(LegacyInvoiceCatalogue::class)->catalogue();
    }

    /**
     * @param  array<int, int>  $ids
     * @return list<array<string, mixed>>
     */
    #[Renderless]
    public function legacyProducts(array $ids, ?int $branchId = null): array
    {
        return app(LegacyInvoiceCatalogue::class)->productDetails($ids, $branchId);
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function legacyScan(string $code): array
    {
        return app(LegacyInvoiceCatalogue::class)->scan($code);
    }
}
