<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\Pos\QueuedSaleProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The safety net under the sale-sync endpoint.
 *
 * A request can die after a sale was stored and before it was posted (a
 * crashed worker, a host restart mid-request). The sale is safe — it is in
 * `queued_sales` — but nothing would ever post it. This picks such sales up,
 * for every tenant, and tidies away the ones long since dealt with.
 */
class ProcessQueuedSales extends Command
{
    protected $signature = 'pos:process-queued-sales';

    protected $description = 'Post till sales that were stored but never processed, for every tenant';

    /** Already-posted rows only duplicate the invoice; resolved/voided ones are the audit trail. */
    private const KEEP_POSTED_DAYS = 90;

    private const KEEP_CLOSED_DAYS = 365;

    public function handle(QueuedSaleProcessor $processor, CurrentContext $context): int
    {
        $posted = 0;
        $flagged = 0;

        foreach (Tenant::all() as $tenant) {
            if (Cache::has("tenant-database-maintenance:{$tenant->id}")) {
                continue;
            }
            [$p, $f] = $context->runForTenant($tenant, function () use ($processor): array {
                $processor->releaseStale();

                $posted = 0;
                $flagged = 0;

                // A sale is only picked up once it has been waiting a while, so
                // this never races the request that stored it and is about to
                // post it.
                QueuedSale::withoutGlobalScope(BranchScope::class)
                    ->where('status', QueuedSale::RECEIVED)
                    ->where('updated_at', '<', now()->subSeconds(60))
                    ->orderBy('id')
                    ->lazy()
                    ->each(function (QueuedSale $sale) use ($processor, &$posted, &$flagged): void {
                        $result = $processor->process($sale);

                        $result->status === QueuedSale::POSTED ? $posted++ : $flagged++;
                    });

                QueuedSale::withoutGlobalScope(BranchScope::class)
                    ->where('status', QueuedSale::POSTED)
                    ->where('updated_at', '<', now()->subDays(self::KEEP_POSTED_DAYS))
                    ->delete();

                QueuedSale::withoutGlobalScope(BranchScope::class)
                    ->whereIn('status', [QueuedSale::RESOLVED, QueuedSale::VOIDED])
                    ->where('updated_at', '<', now()->subDays(self::KEEP_CLOSED_DAYS))
                    ->delete();

                return [$posted, $flagged];
            });

            $posted += $p;
            $flagged += $f;
        }

        $this->info("Posted {$posted} queued sale(s); {$flagged} need review.");

        return self::SUCCESS;
    }
}
