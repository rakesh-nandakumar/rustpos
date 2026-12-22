<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier fields a legacy supplier master carries that the supplier form
 * did not have:
 *
 *  - code      the Supplier Code (SUP0001…), unique within a workspace. New
 *              suppliers get the next one automatically (DocumentNumberService
 *              kind "supplier"); it can be typed over.
 *  - category  the supplier's own classification (e.g. "STATIONER", "cash"),
 *              free text — not the product department/category links.
 *  - city      where the supplier is, as written on the supplier master.
 *  - fax       a second number, kept as printed.
 *
 * Contact person and credit days need no new column: they go to the existing
 * Contacts and Payment Terms.
 *
 * Every existing supplier gets a code in creation order, so the column is
 * never blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            if (! Schema::hasColumn('suppliers', 'code')) {
                $table->string('code', 30)->nullable()->after('name');
            }
            if (! Schema::hasColumn('suppliers', 'category')) {
                $table->string('category', 100)->nullable()->after('business_name');
            }
            if (! Schema::hasColumn('suppliers', 'city')) {
                $table->string('city', 100)->nullable()->after('category');
            }
            if (! Schema::hasColumn('suppliers', 'fax')) {
                $table->string('fax', 30)->nullable()->after('phone');
            }
        });

        if (! $this->hasCodeIndex()) {
            Schema::table('suppliers', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'code'], 'suppliers_tenant_id_code_unique');
            });
        }

        // Soft-deleted suppliers too: the unique key covers them.
        $tenantIds = DB::table('suppliers')->whereNull('code')->distinct()->orderBy('tenant_id')->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            // Continue after any SUP code the workspace already has.
            $next = 1 + (int) DB::table('suppliers')->where('tenant_id', $tenantId)->whereNotNull('code')->pluck('code')
                ->map(fn (mixed $code): int => preg_match('/^SUP(\d+)$/', (string) $code, $m) ? (int) $m[1] : 0)
                ->max();

            DB::table('suppliers')
                ->where('tenant_id', $tenantId)
                ->whereNull('code')
                ->orderBy('id')
                ->pluck('id')
                ->each(function (mixed $id) use (&$next): void {
                    DB::table('suppliers')->where('id', $id)->update(['code' => sprintf('SUP%04d', $next++)]);
                });
        }
    }

    public function down(): void
    {
        if ($this->hasCodeIndex()) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->dropUnique('suppliers_tenant_id_code_unique'));
        }

        foreach (['code', 'category', 'city', 'fax'] as $column) {
            if (Schema::hasColumn('suppliers', $column)) {
                Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    private function hasCodeIndex(): bool
    {
        return collect(Schema::getIndexes('suppliers'))->contains('name', 'suppliers_tenant_id_code_unique');
    }
};
