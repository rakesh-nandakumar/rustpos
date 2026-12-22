<?php

namespace App\Filament\Resources\QuotationResource\Pages\Concerns;

use App\Services\QuotationService;
use Livewire\Attributes\Renderless;

/**
 * What the quotation line editor (resources/js/quotation-editor.js) asks the
 * server: the products to search and scan in the browser, the branch price
 * and stock of the ones picked, and a code the browser could not match.
 * QuotationService checks the quotation permissions and branch access.
 */
trait InteractsWithQuotationProducts
{
    /** @return list<array<string, mixed>> */
    #[Renderless]
    public function quotationCatalogue(): array
    {
        return app(QuotationService::class)->catalogue();
    }

    /**
     * @param  array<int, int>  $ids
     * @return list<array<string, mixed>>
     */
    #[Renderless]
    public function quotationProducts(array $ids, ?int $branchId = null): array
    {
        return app(QuotationService::class)->productDetails($ids, $branchId);
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function quotationScan(string $code): array
    {
        return app(QuotationService::class)->scan($code);
    }
}
