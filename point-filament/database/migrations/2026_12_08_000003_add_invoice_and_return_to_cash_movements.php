<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cash_movements', 'invoice_id')) {
            Schema::table('cash_movements', function (Blueprint $table): void {
                $table->unsignedBigInteger('invoice_id')->nullable()->after('source');
                $table->unsignedBigInteger('return_id')->nullable()->after('invoice_id');
                $table->index('invoice_id');
                $table->index('return_id');
            });
        }

        // Existing rows only carry the document number in their note.
        DB::table('cash_movements')
            ->whereNull('invoice_id')->where('source', 'sale')->where('note', 'like', 'Sale %')
            ->select('id', 'pos_session_id', 'note')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $numbers = $rows->map(fn ($row): string => substr($row->note, 5))->unique()->all();
                $invoices = DB::table('invoices')->whereIn('invoice_number', $numbers)->pluck('id', 'invoice_number');
                foreach ($rows as $row) {
                    $invoiceId = $invoices[substr($row->note, 5)] ?? null;
                    if ($invoiceId) {
                        DB::table('cash_movements')->where('id', $row->id)->update(['invoice_id' => $invoiceId]);
                    }
                }
            });

        DB::table('cash_movements')
            ->whereNull('return_id')->where('source', 'refund')->where('note', 'like', 'Return %')
            ->select('id', 'note')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $numbers = $rows->map(fn ($row): string => substr($row->note, 7))->unique()->all();
                $returns = DB::table('returns')->whereIn('return_number', $numbers)->pluck('id', 'return_number');
                foreach ($rows as $row) {
                    $returnId = $returns[substr($row->note, 7)] ?? null;
                    if ($returnId) {
                        DB::table('cash_movements')->where('id', $row->id)->update(['return_id' => $returnId]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->dropIndex(['invoice_id']);
            $table->dropIndex(['return_id']);
            $table->dropColumn(['invoice_id', 'return_id']);
        });
    }
};
