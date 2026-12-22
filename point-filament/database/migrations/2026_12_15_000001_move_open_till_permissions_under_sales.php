<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Move the Open View permission into Sales and remove its standalone
        // sidebar destination. MenuSync preserves permission identifiers and
        // user grants while reconciling the live menu rows with MenuDefinition.
        MenuSync::run();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $pointOfSaleId = DB::table('menu_items')
                ->whereNull('parent_id')
                ->where('name', 'Point of Sale')
                ->value('id');

            if ($pointOfSaleId !== null) {
                DB::table('menu_items')
                    ->where('module_key', 'pos_till_details')
                    ->update([
                        'name' => 'Till Details',
                        'parent_id' => $pointOfSaleId,
                        'route_name' => 'filament.app.pages.till-details',
                        'updated_at' => now(),
                    ]);
            }

            DB::table('menu_items')
                ->where('module_key', 'isms_ta_invoices')
                ->update([
                    'name' => 'TA Invoices',
                    'route_name' => 'filament.app.resources.ta-invoices.index',
                    'updated_at' => now(),
                ]);

            $archivedSectionId = DB::table('menu_items')
                ->whereNull('parent_id')
                ->where('name', 'Archived')
                ->value('id');

            if ($archivedSectionId !== null) {
                DB::table('menu_items')
                    ->where('module_key', 'isms_ta')
                    ->update([
                        'name' => 'Mark as TA',
                        'parent_id' => $archivedSectionId,
                        'updated_at' => now(),
                    ]);

                DB::table('menu_items')
                    ->where('id', $archivedSectionId)
                    ->update(['name' => 'TA', 'updated_at' => now()]);
            }
        });
    }
};
