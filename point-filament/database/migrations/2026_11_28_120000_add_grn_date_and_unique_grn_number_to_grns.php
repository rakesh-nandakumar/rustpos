<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Two things a GRN was missing:
 *
 *  - grn_date: the day the goods were received — today or earlier, never
 *    later (GrnService checks it). Existing GRNs get the day they were made.
 *  - the GRN Number (grns.reference, typed or the next GRN-00001 when left
 *    blank) unique within a workspace. The system's own DOC-00001
 *    (grns.grn_number) is untouched.
 *
 * Numbers already used twice in a workspace keep the first; the later ones
 * get "-2", "-3"… so the unique index can be added. Each change is logged.
 */
return new class extends Migration
{
    private const INDEX = 'grns_tenant_id_reference_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('grns', 'grn_date')) {
            Schema::table('grns', fn (Blueprint $table) => $table->date('grn_date')->nullable()->after('reference'));
        }

        DB::table('grns')->whereNull('grn_date')->whereNotNull('created_at')->update(['grn_date' => DB::raw('DATE(created_at)')]);

        // A blank number is no number.
        DB::table('grns')->where('reference', '')->update(['reference' => null]);
        $this->renumberDuplicates();

        if (! $this->hasIndex()) {
            Schema::table('grns', fn (Blueprint $table) => $table->unique(['tenant_id', 'reference'], self::INDEX));
        }
    }

    public function down(): void
    {
        if ($this->hasIndex()) {
            Schema::table('grns', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }

        if (Schema::hasColumn('grns', 'grn_date')) {
            Schema::table('grns', fn (Blueprint $table) => $table->dropColumn('grn_date'));
        }
    }

    private function renumberDuplicates(): void
    {
        $duplicates = DB::table('grns')
            ->select('tenant_id', 'reference')
            ->whereNotNull('reference')
            ->groupBy('tenant_id', 'reference')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $ids = DB::table('grns')->where('tenant_id', $duplicate->tenant_id)->where('reference', $duplicate->reference)
                ->orderBy('id')->pluck('id')->slice(1);
            $suffix = 2;

            foreach ($ids as $id) {
                do {
                    $number = mb_substr((string) $duplicate->reference, 0, 95).'-'.$suffix++;
                } while (DB::table('grns')->where('tenant_id', $duplicate->tenant_id)->where('reference', $number)->exists());

                DB::table('grns')->where('id', $id)->update(['reference' => $number]);
                Log::warning("GRN {$id} (tenant {$duplicate->tenant_id}) had GRN number {$duplicate->reference}, already used by an earlier GRN; it is now {$number}.");
            }
        }
    }

    private function hasIndex(): bool
    {
        return collect(Schema::getIndexes('grns'))->contains('name', self::INDEX);
    }
};
