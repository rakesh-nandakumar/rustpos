<?php

use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use App\Services\ProductTrackingSettings;
use App\Services\VisvamsInventoryImport;
use App\Support\Visvams\ItemsSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Batch-tracks every product of VISVAM TRADERS' item sheet,
 * database/data/visvam-traders/visvam_traders_items_with_suppliers.json, in
 * tenants 14 (test) and 13 (main). The refresh loads them untracked.
 *
 * Master Control → Inventory → Product tracking decides, exactly as it does
 * whenever a product is saved (see Product::saving and ProductTrackingSettings):
 *
 *  - A locked mode (No tracking, Batch, Batch + Expiry, …, or Custom with one
 *    shape ticked) overrides whatever the product holds. Every sheet product is
 *    given that one shape, so a workspace locked to "No tracking" ends up with
 *    every product untracked, and one locked to Batch + Expiry with all of them
 *    batch + expiry.
 *  - Custom (several shapes ticked) leaves the choice to the product. A product
 *    that is not batch-tracked is made so (Batch, or the closest shape ticked if
 *    plain Batch is not offered); one that is already batch-tracked keeps the
 *    shape it has.
 *
 * Only stock tracking flags change: lots, stock and prices are as they were
 * (every opening lot already has its own batch number). Products are found by
 * the SKU the sheet gives them, so a product the sheet does not have, or one
 * added since, is left alone, as is a tenant that is missing or not VISVAM's by
 * name. Safe to run again: only products that differ are touched.
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        $this->raiseLimits();
        $skus = null;

        // The test workspace first, so a problem shows there before the main one.
        foreach ([14, 13] as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);

            if (! $tenant || ! VisvamsInventoryImport::isVisvams($tenant)) {
                $result = $tenant ? 'not_visvams' : 'tenant_missing';
            } else {
                // The sheet is pinned by hash: a changed file is a new data set.
                $skus ??= array_column(ItemsSource::load()->products, 'sku');

                $result = app(CurrentContext::class)->runForTenant($tenant, fn (): string => $this->track($tenantId, $skus));
            }

            Log::info('VISVAM batch tracking', ['tenant_id' => $tenantId, 'result' => $result]);
            if (app()->runningInConsole()) {
                fwrite(STDOUT, "VISVAM batch tracking, tenant {$tenantId}: {$result}\n");
            }
        }
    }

    /**
     * @param  list<string>  $skus
     * @return string what was done, for the log
     */
    private function track(int $tenantId, array $skus): string
    {
        $tracking = app(ProductTrackingSettings::class);

        // Master Control's lock, else the shape closest to plain batch tracking
        // among those the workspace offers.
        $forced = $tracking->forcedFlags();
        $flags = $forced ?? ProductTrackingSettings::FIXED_FLAGS[$tracking->nearestAllowed(true, false, false)];
        $shape = ProductTrackingSettings::profileOf($flags['is_batch_tracked'], $flags['is_serial_tracked'], $flags['is_expiry_tracked']);
        $mode = $forced !== null ? 'locked' : 'custom';

        $found = $changed = 0;

        DB::transaction(function () use ($tenantId, $skus, $flags, $forced, &$found, &$changed): void {
            foreach (array_chunk($skus, self::CHUNK) as $chunk) {
                $products = fn () => DB::table('products')->where('tenant_id', $tenantId)->whereIn('sku', $chunk);

                $found += $products()->count();

                $changed += $products()
                    // Custom: the product decides, so one that is already batch-tracked stays as it is.
                    ->when($forced === null, fn ($q) => $q->where('is_batch_tracked', 0))
                    ->where(fn ($q) => $q
                        ->where('is_batch_tracked', '<>', (int) $flags['is_batch_tracked'])
                        ->orWhere('is_serial_tracked', '<>', (int) $flags['is_serial_tracked'])
                        ->orWhere('is_expiry_tracked', '<>', (int) $flags['is_expiry_tracked']))
                    ->update(array_map('intval', $flags) + ['updated_at' => now()]);
            }
        });

        return "{$changed} of {$found} sheet products set to {$shape} ({$mode} tracking); ".(count($skus) - $found).' of '.count($skus).' sheet items are not in the workspace';
    }

    /**
     * It cannot know which products were batch-tracked before it ran (an
     * operator may have changed some by hand), so it does not guess.
     */
    public function down(): void
    {
        throw new RuntimeException('The VISVAM batch tracking cannot be rolled back automatically: it does not record how each product was tracked before. Change the tracking of the products you need from the product list or form.');
    }

    /** Decoding the sheet takes a few hundred MB; a deployment must not die on it. */
    private function raiseLimits(): void
    {
        set_time_limit(0);

        $limit = trim((string) ini_get('memory_limit'));
        $bytes = (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        if ($limit !== '-1' && $bytes < 1024 ** 3) {
            ini_set('memory_limit', '1024M');
        }
    }
};
