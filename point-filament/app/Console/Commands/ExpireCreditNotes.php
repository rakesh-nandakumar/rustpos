<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Models\Returns\CreditNote;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\CreditNoteService;
use Illuminate\Console\Command;

class ExpireCreditNotes extends Command
{
    protected $signature = 'credit-notes:expire';

    protected $description = 'Expire credit notes past their expiry date, for every tenant';

    public function handle(CreditNoteService $creditNotes, CurrentContext $context): int
    {
        $total = 0;

        foreach (Tenant::all() as $tenant) {
            $count = $context->runForTenant($tenant, function () use ($creditNotes): int {
                $voidedId = Status::idOf(Status::CTX_CREDIT_NOTE, Status::VOID);
                $count = 0;

                CreditNote::query()
                    ->where('status_id', '!=', $voidedId)
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<', now()->toDateString())
                    ->lazy()
                    ->each(function (CreditNote $cn) use ($creditNotes, &$count): void {
                        try {
                            $creditNotes->voidAndReclaim($cn, 'Expired');
                            $count++;
                        } catch (\Exception $e) {
                            // Log but continue with next note
                            $this->error("Failed to expire credit note {$cn->cn_number}: {$e->getMessage()}");
                        }
                    });

                return $count;
            });

            $total += $count;
        }

        $this->info("Expired {$total} credit note(s) across all tenants.");

        return self::SUCCESS;
    }
}
