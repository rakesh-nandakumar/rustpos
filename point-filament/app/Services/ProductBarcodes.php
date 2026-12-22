<?php

namespace App\Services;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;

/**
 * Who owns a product barcode, and how one changes hands.
 *
 * `products` has a unique index on (tenant_id, barcode) that counts deleted
 * rows too, yet the Products list hides deleted products by default and
 * Packaging & Add-ons has a screen of its own. So "this barcode is already
 * used by another product" used to point at a product nobody could see - the
 * operator searched, scanned, found nothing, and could not use the code.
 *
 * The rules, in one place:
 *  - a deleted product never keeps a barcode a live product wants: the live
 *    product takes it and the deleted one is left without (it can still be
 *    restored, and gets its SKU back as its barcode when it is);
 *  - a barcode that really is taken is refused naming the product that holds
 *    it, including when that product is switched off or is a packaging item,
 *    so the operator always knows where to look;
 *  - what a scanner types is trimmed, and a blank is "no barcode", never an
 *    empty string that the unique index would then treat as a real value.
 */
class ProductBarcodes
{
    /** Trimmed, or null when nothing is left - what a scan or a blank field means. */
    public static function normalize(mixed $code): ?string
    {
        if (! is_scalar($code)) {
            return null;
        }

        $code = trim((string) $code);

        return $code === '' ? null : $code;
    }

    /**
     * The live (not deleted) product that carries this barcode in the current
     * tenant, if any. Deleted products are deliberately not holders - see
     * {@see releaseFromDeleted()}.
     */
    public function holder(string $code, ?int $exceptProductId = null, ?int $tenantId = null): ?Product
    {
        $tenantId ??= app(CurrentContext::class)->tenantId();

        // Explicit, not just the global scope: the landlord context passes
        // through TenantScope, and a barcode is only unique WITHIN a tenant.
        if ($tenantId === null) {
            return null;
        }

        return Product::query()
            ->where('tenant_id', $tenantId)
            ->where('barcode', $code)
            ->when($exceptProductId !== null, fn ($query) => $query->whereKeyNot($exceptProductId))
            ->first();
    }

    /**
     * Take the barcode away from every deleted product that still holds it,
     * so a live product can be saved with it. Returns how many let go.
     *
     * Each release is on the audit trail: the deleted product silently losing
     * a barcode is exactly the kind of thing someone asks about later.
     */
    public function releaseFromDeleted(string $code, ?int $exceptProductId = null, ?int $tenantId = null): int
    {
        $tenantId ??= app(CurrentContext::class)->tenantId();

        // Never sweep across tenants: with no tenant to bound it to, nothing is released.
        if ($tenantId === null) {
            return 0;
        }

        $deleted = Product::onlyTrashed()
            ->where('tenant_id', $tenantId)
            ->where('barcode', $code)
            ->when($exceptProductId !== null, fn ($query) => $query->whereKeyNot($exceptProductId))
            ->get(['id', 'name', 'sku', 'barcode']);

        foreach ($deleted as $product) {
            // A query-builder update: the product is deleted, so this must not
            // fire model events (no updated_by stamp, no saving hooks).
            Product::onlyTrashed()->whereKey($product->getKey())->update(['barcode' => null]);

            AuditLog::record(
                'product.barcode_released',
                $product,
                ['name' => $product->name, 'code' => $product->sku, 'barcode' => $code],
                description: "Barcode {$code} was released from deleted product \"{$product->name}\" ({$product->sku}) so a live product could use it.",
            );
        }

        return $deleted->count();
    }

    /**
     * The barcode a product gets when none was given: its own SKU - unless
     * a live product already carries that exact code (a custom barcode can
     * happen to equal the SKU a later product is issued), in which case the
     * product simply has no barcode of its own and is found by SKU, exactly
     * as every product without one already is.
     */
    public function autoFor(?string $sku, ?int $tenantId = null): ?string
    {
        $sku = self::normalize($sku);

        if ($sku === null || $this->holder($sku, null, $tenantId) !== null) {
            return null;
        }

        return $sku;
    }

    /**
     * The sentence shown on the form when a barcode really is taken. It names
     * the holder and, where the Products list would not show it, why.
     */
    public function conflictMessage(Product $holder, string $code): string
    {
        $packaging = MainCategory::packaging();
        $isPackaging = $packaging !== null && (int) $holder->main_category_id === (int) $packaging->id;

        $message = "Barcode {$code} is already on \"{$holder->name}\" (SKU {$holder->sku})";

        if ($isPackaging) {
            return $message.', a Packaging & Add-ons item - those have their own screen, so it does not show under Products. Use a different barcode.';
        }

        if (! $holder->is_active) {
            return $message.', which is switched off (inactive) but still in the catalog. Use a different barcode, or change that product\'s barcode first.';
        }

        return $message.'. Use a different barcode, or change that product\'s barcode first.';
    }
}
