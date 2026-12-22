<?php

namespace App\Filament\Resources\PackagingProductResource\Pages;

use App\Filament\Resources\PackagingProductResource;
use App\Filament\Resources\ProductResource\Pages\EditProduct;

/**
 * Extends the ordinary product Edit page — attribute pre-fill/sync and the
 * "product.updated" audit entry are identical for a packaging item. See
 * {@see CreatePackagingProduct} for why overriding $resource is sufficient.
 */
class EditPackagingProduct extends EditProduct
{
    protected static string $resource = PackagingProductResource::class;
}
