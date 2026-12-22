<?php

use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Repair the cash-sale movements left behind when these Crystal invoices
     * were reversed before invoice reversal began removing them automatically.
     */
    public function up(): void
    {
        $tenant = Tenant::query()->where('slug', 'crystal')->first();
        if ($tenant === null) {
            return;
        }

        app(CurrentContext::class)->runForTenant($tenant, function () use ($tenant): void {
            DB::transaction(function () use ($tenant): void {
                $invoices = DB::table('invoices')
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('invoice_number', ['I2612000082', 'I2612000081'])
                    ->whereNotNull('deleted_at')
                    ->get(['id', 'invoice_number', 'pos_session_id']);

                if ($invoices->isEmpty()) {
                    return;
                }

                $invoiceIds = $invoices->pluck('id')->all();
                $legacySaleNotes = $invoices->map(fn (object $invoice): string => 'Sale '.$invoice->invoice_number)->all();
                $legacySessionIds = $invoices->pluck('pos_session_id')->filter()->unique()->all();

                DB::table('cash_movements')
                    ->where('tenant_id', $tenant->id)
                    ->where('source', 'sale')
                    ->where('type', 'in')
                    ->where(function ($query) use ($invoiceIds, $legacySaleNotes, $legacySessionIds): void {
                        $query->whereIn('invoice_id', $invoiceIds)
                            ->orWhere(function ($legacy) use ($legacySaleNotes, $legacySessionIds): void {
                                $legacy->whereNull('invoice_id')
                                    ->whereIn('note', $legacySaleNotes)
                                    ->whereIn('pos_session_id', $legacySessionIds);
                            });
                    })
                    ->delete();
            });
        });
    }

    /** This targeted data repair is intentionally irreversible. */
    public function down(): void {}
};
