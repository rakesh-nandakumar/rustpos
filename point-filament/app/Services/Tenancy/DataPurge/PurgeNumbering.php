<?php

namespace App\Services\Tenancy\DataPurge;

use App\Services\DocumentNumberService;
use Illuminate\Support\Facades\DB;

/**
 * Keeps document numbering collision-free across a purge.
 *
 * {@see DocumentNumberService} numbers from a per-tenant counter row that never
 * goes backwards and never falls behind the highest number on file. So after a
 * purge numbering simply continues past the deleted documents — unless the
 * operator asked to restart it: then the counters of every kind that lost
 * documents are deleted, and each re-seeds from the highest number left
 * (INV-…-000001 again after a full wipe).
 */
final class PurgeNumbering
{
    /**
     * The numbering kinds whose documents the plan deletes.
     *
     * @return list<string>
     */
    public function kinds(PurgePlan $plan): array
    {
        $kinds = [];

        foreach (config('tenancy-purge.document_numbers', []) as $series) {
            if (! empty($plan->ids[$series['table']])) {
                $kinds[$series['kind']] = true;
            }
        }

        return array_keys($kinds);
    }

    /**
     * @param  list<string>  $kinds  from {@see kinds()}
     */
    public function apply(int $tenantId, array $kinds, bool $continue): void
    {
        if ($continue || $kinds === []) {
            return;
        }

        DB::table('document_sequences')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($kinds): void {
                foreach ($kinds as $kind) {
                    // Year-scoped counters are keyed "{kind}:{year}".
                    $q->orWhere('sequence_key', $kind)->orWhere('sequence_key', 'like', "{$kind}:%");
                }
            })
            ->delete();
    }
}
