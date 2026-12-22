<?php

namespace App\Services;

use App\Models\Sales\Invoice;
use App\Models\Central\Tenant;
use Carbon\Carbon;
use App\Services\CurrentContext;

class TAAutoMarkingService
{
    public function processTenant(Tenant $tenant, ?Carbon $date = null): array
    {
        if (! $tenant->is_ta_enabled) {
            return [
                'processed' => 0,
                'marked_as_ta' => 0,
                'threshold' => 0,
                'total_sales' => 0,
            ];
        }

        $date = $date ?? Carbon::now();
        $dayOfWeek = strtolower($date->format('l')); // e.g., 'monday', 'tuesday'
        
        $thresholds = $tenant->ta_daily_thresholds ?? [];
        $threshold = (float) ($thresholds[$dayOfWeek] ?? 0);

        if ($threshold <= 0) {
            return [
                'processed' => 0,
                'marked_as_ta' => 0,
                'threshold' => 0,
                'total_sales' => 0,
            ];
        }

        $invoices = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('created_at', $date)
            ->where('is_ta_invoice', false)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', ['cancelled', 'void']))
            ->get();

        $totalSales = $invoices->sum('net_total');
        $excessAmount = $totalSales - $threshold;

        if ($excessAmount <= 0) {
            return [
                'processed' => $invoices->count(),
                'marked_as_ta' => 0,
                'threshold' => $threshold,
                'total_sales' => $totalSales,
            ];
        }

        $sortedInvoices = $invoices->sortBy('net_total');

        $markedCount = 0;
        $remainingExcess = $excessAmount;

        foreach ($sortedInvoices as $invoice) {
            if ($remainingExcess <= 0) {
                break;
            }

            $invoice->update(['is_ta_invoice' => true]);
            $markedCount++;
            $remainingExcess -= $invoice->net_total;
        }

        return [
            'processed' => $invoices->count(),
            'marked_as_ta' => $markedCount,
            'threshold' => $threshold,
            'total_sales' => $totalSales,
        ];
    }

    public function processAllTenants(?Carbon $date = null): array
    {
        $date = $date ?? Carbon::now();
        
        $tenants = Tenant::where('is_ta_enabled', true)
            ->whereNotNull('ta_daily_thresholds')
            ->where('ta_daily_thresholds', '!=', '[]')
            ->get();

        $totalMarked = 0;

        foreach ($tenants as $tenant) {
            $result = $this->processTenant($tenant, $date);
            $totalMarked += $result['marked_as_ta'];
        }

        return [
            'tenants_processed' => $tenants->count(),
            'total_marked' => $totalMarked,
        ];
    }

    public function markRandomInvoicesForAmount(Carbon $date, float $salesAmount): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        
        if (! $tenantId) {
            return [
                'marked_as_ta' => 0,
                'total_marked' => 0,
            ];
        }

        $invoices = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->whereDate('created_at', $date)
            ->where('is_ta_invoice', false)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', ['cancelled', 'void']))
            ->get();

        if ($invoices->isEmpty()) {
            return [
                'marked_as_ta' => 0,
                'total_marked' => 0,
            ];
        }

        $sortedInvoices = $invoices->sortBy('net_total');

        $markedCount = 0;
        $totalMarked = 0.0;
        $remainingAmount = $salesAmount;

        foreach ($sortedInvoices as $invoice) {
            if ($remainingAmount <= 0) {
                break;
            }

            $invoice->update(['is_ta_invoice' => true]);
            $markedCount++;
            $totalMarked += $invoice->net_total;
            $remainingAmount -= $invoice->net_total;
        }

        return [
            'marked_as_ta' => $markedCount,
            'total_marked' => $totalMarked,
        ];
    }

    public function markRandomInvoicesBasedOnCap(Carbon $date): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        
        if (! $tenantId) {
            return [
                'sales_exceed_cap' => false,
                'marked_as_ta' => 0,
                'total_marked' => 0,
                'total_sales' => 0,
                'cap' => 0,
            ];
        }

        $tenant = Tenant::find($tenantId);
        
        if (! $tenant || ! $tenant->is_ta_enabled) {
            return [
                'sales_exceed_cap' => false,
                'marked_as_ta' => 0,
                'total_marked' => 0,
                'total_sales' => 0,
                'cap' => 0,
            ];
        }

        $dayOfWeek = strtolower($date->format('l')); // e.g., 'monday', 'tuesday'
        $thresholds = $tenant->ta_daily_thresholds ?? [];
        $cap = (float) ($thresholds[$dayOfWeek] ?? 0);

        if ($cap <= 0) {
            return [
                'sales_exceed_cap' => false,
                'marked_as_ta' => 0,
                'total_marked' => 0,
                'total_sales' => 0,
                'cap' => 0,
            ];
        }

        $invoices = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->whereDate('created_at', $date)
            ->where('is_ta_invoice', false)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', ['cancelled', 'void']))
            ->get();

        if ($invoices->isEmpty()) {
            return [
                'sales_exceed_cap' => false,
                'marked_as_ta' => 0,
                'total_marked' => 0,
                'total_sales' => 0,
                'cap' => $cap,
            ];
        }

        $totalSales = $invoices->sum('net_total');
        $excessAmount = $totalSales - $cap;

        if ($excessAmount <= 0) {
            return [
                'sales_exceed_cap' => false,
                'marked_as_ta' => 0,
                'total_marked' => 0,
                'total_sales' => $totalSales,
                'cap' => $cap,
            ];
        }

        // Use weighted random selection with bias toward lower-value invoices
        $markedCount = 0;
        $totalMarked = 0.0;
        $remainingExcess = $excessAmount;
        $markedInvoiceIds = [];

        while ($remainingExcess > 0) {
            $candidateInvoices = $invoices->reject(fn ($inv) => in_array($inv->id, $markedInvoiceIds));
            
            if ($candidateInvoices->isEmpty()) {
                break;
            }

            $validCandidates = $candidateInvoices->reject(function ($invoice) use ($markedInvoiceIds, $invoices) {
                // Get the invoice numbers of already marked invoices
                $markedNumbers = $invoices->whereIn('id', $markedInvoiceIds)->pluck('invoice_number')->map(fn ($n) => (int)$n)->toArray();
                $currentNumber = (int)$invoice->invoice_number;
                
                // Check if this invoice is consecutive to any marked invoice
                foreach ($markedNumbers as $markedNumber) {
                    if (abs($currentNumber - $markedNumber) <= 1) {
                        // This invoice is consecutive to a marked invoice
                        // Check if marking it would create 3+ consecutive
                        $consecutiveCount = 1;
                        
                        // Count consecutive marked invoices before this one
                        $tempNumber = $currentNumber - 1;
                        while (in_array($tempNumber, $markedNumbers)) {
                            $consecutiveCount++;
                            $tempNumber--;
                        }
                        
                        // Count consecutive marked invoices after this one
                        $tempNumber = $currentNumber + 1;
                        while (in_array($tempNumber, $markedNumbers)) {
                            $consecutiveCount++;
                            $tempNumber++;
                        }
                        
                        // If this would create 3+ consecutive, exclude it
                        if ($consecutiveCount >= 3) {
                            return true;
                        }
                    }
                }
                
                return false;
            });

            if ($validCandidates->isEmpty()) {
                break;
            }

            // Calculate weights - inverse of amount squared (much stronger bias toward small bills)
            $weights = [];
            $totalWeight = 0;
            
            foreach ($validCandidates as $invoice) {
                // Weight = 1 / (amount^2) - this makes small bills MUCH more likely to be picked
                $weight = 1 / max(pow($invoice->net_total, 2), 1);
                $weights[$invoice->id] = $weight;
                $totalWeight += $weight;
            }

            if ($totalWeight <= 0) {
                break;
            }

            // Weighted random selection
            $random = mt_rand() / mt_getrandmax() * $totalWeight;
            $selectedInvoiceId = null;
            $currentWeight = 0;

            foreach ($weights as $invoiceId => $weight) {
                $currentWeight += $weight;
                if ($random <= $currentWeight) {
                    $selectedInvoiceId = $invoiceId;
                    break;
                }
            }

            if (! $selectedInvoiceId) {
                break;
            }

            $selectedInvoice = $validCandidates->firstWhere('id', $selectedInvoiceId);
            
            if (! $selectedInvoice) {
                break;
            }

            $selectedInvoice->update(['is_ta_invoice' => true]);
            $markedCount++;
            $totalMarked += $selectedInvoice->net_total;
            $remainingExcess -= $selectedInvoice->net_total;
            $markedInvoiceIds[] = $selectedInvoice->id;
        }

        return [
            'sales_exceed_cap' => true,
            'marked_as_ta' => $markedCount,
            'total_marked' => $totalMarked,
            'total_sales' => $totalSales,
            'cap' => $cap,
        ];
    }

    public function checkAndMarkInvoice(Invoice $invoice): bool
    {
        $tenant = Tenant::find($invoice->tenant_id);
        
        if (! $tenant || ! $tenant->is_ta_enabled) {
            return false;
        }

        $dayOfWeek = strtolower($invoice->created_at->format('l'));
        $thresholds = $tenant->ta_daily_thresholds ?? [];
        $threshold = (float) ($thresholds[$dayOfWeek] ?? 0);

        if ($threshold <= 0) {
            return false;
        }

        $totalSales = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('created_at', $invoice->created_at)
            ->where('id', '!=', $invoice->id)
            ->where('is_ta_invoice', false)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', ['cancelled', 'void']))
            ->sum('net_total');

        $salesWithThisInvoice = $totalSales + $invoice->net_total;

        if ($salesWithThisInvoice <= $threshold) {
            return false;
        }

        $invoice->update(['is_ta_invoice' => true]);
        return true;
    }
}
