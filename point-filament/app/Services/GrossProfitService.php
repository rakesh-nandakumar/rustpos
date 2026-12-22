<?php

namespace App\Services;

use App\Filament\Support\ReportDateRange;
use App\Models\Central\Tenant;
use App\Models\Finance\Expense;
use App\Models\Lookups\Status;
use App\Models\Purchasing\SupplierPayment;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Scopes\BranchScope;
use Illuminate\Support\Facades\Auth;

/** Read-only report over saved sales and returns. No inventory cost backfill. */
class GrossProfitService
{
    public function report(array $dates = [], ?int $branchId = null, ?int $productId = null, ?int $departmentId = null, ?int $categoryId = null, ?int $subCategoryId = null, bool $forNetProfit = false): array
    {
        $permission = $forNetProfit ? 'reports_net_profit.access' : 'reports_gross_profit.access';
        abort_unless(Auth::user()?->hasPermissionTo($permission) && app(CostTracking::class)->enabled(), 403);

        return $this->calculate($dates, $branchId, $productId, $departmentId, $categoryId, $subCategoryId);
    }

    public function salesAccumulation(array $dates = [], ?int $branchId = null): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('reports_sales_accumulation.access') && app(CostTracking::class)->enabled(), 403);

        $data = $this->calculate($dates, $branchId, accumulation: true);
        $data['accumulation_days'] = $this->addAccumulationExpenses($data['accumulation_days'], $dates, $branchId);

        return $data;
    }

    /** Read-only landlord aggregation, using the same cost and return rules as tenant reports. */
    public function centralReport(array $dates, array $tenantIds): array
    {
        $context = app(CurrentContext::class);
        abort_unless(Auth::guard('central')->user()?->is_active && $context->isCentral() && $context->tenantId() === null, 403);
        // Callers cannot accidentally include test copies or deleted businesses.
        $tenantIds = Tenant::query()->live()->whereIn('id', $tenantIds)->pluck('id')->all();

        return $this->calculate($dates, tenantIds: $tenantIds);
    }

    private function calculate(array $dates, ?int $branchId = null, ?int $productId = null, ?int $departmentId = null, ?int $categoryId = null, ?int $subCategoryId = null, ?array $tenantIds = null, bool $accumulation = false): array
    {
        $context = app(CurrentContext::class);
        abort_if($branchId !== null && ! $context->canAccessBranch($branchId), 403);
        $accessible = $tenantIds === null ? $context->accessibleBranchIds() : null;
        $isTaUser = $context->isTaEnabled() && $context->isTaUser();
        $unitConversion = app(UnitConversionService::class);

        $scope = function ($query, string $column) use ($branchId, $accessible, $tenantIds, $isTaUser): void {
            if ($tenantIds !== null) {
                $query->whereIn(explode('.', $column)[0].'.tenant_id', $tenantIds);
            }
            if ($accessible !== null) {
                $query->whereIn($column, $accessible);
            }
            if ($branchId !== null) {
                $query->where($column, $branchId);
            }
            if ($isTaUser) {
                $query->where('invoices.is_ta_invoice', false);
            }
        };
        $activeInvoice = fn ($q) => $q->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', [Status::CANCELLED, Status::VOID]));
        $invoices = Invoice::withoutGlobalScope(BranchScope::class)->with('items.product.mainCategory.department', 'items.product.subCategory');
        if ($accumulation) {
            $invoices->with([
                'items.product.attributes',
                'items.unit',
                'claims' => fn ($query) => $query->whereHas('transaction', fn ($query) => $query
                    ->withoutGlobalScope(BranchScope::class)
                    ->withoutTrashed()
                    ->whereIn('status_id', [
                        Status::idOf(Status::CTX_TRANSACTION, Status::APPROVED),
                        Status::idOf(Status::CTX_TRANSACTION, Status::UTILIZED),
                    ])),
                'claims.transaction' => fn ($query) => $query->withoutGlobalScope(BranchScope::class)->withoutTrashed(),
                'claims.transaction.method',
            ]);
        }
        $scope($invoices, 'invoices.branch_id');
        $activeInvoice($invoices);
        ReportDateRange::apply($invoices, $dates, 'invoices.created_at');

        $products = [];
        $daily = [];
        $dailyMetrics = [];
        $tenantMetrics = [];
        $accumulationDays = [];
        $breakdown = ['gross_sales' => 0.0, 'discounts' => 0.0, 'sales_returns' => 0.0, 'sold_cogs' => 0.0, 'returned_cogs' => 0.0];
        $include = fn ($item): bool => ($productId === null || (int) $item->product_id === $productId)
            && ($departmentId === null || (int) ($item->product?->mainCategory?->department_id ?? $item->main_category_id) === $departmentId)
            && ($categoryId === null || (int) ($item->main_category_id ?? $item->product?->main_category_id) === $categoryId)
            && ($subCategoryId === null || (int) ($item->sub_category_id ?? $item->product?->sub_category_id) === $subCategoryId);
        $add = function (string $key, string $name, string $day, float $sales, float $verified, float $assumed, bool $missing, int $tenantId, ?string $department = null, ?string $subcategory = null) use (&$products, &$daily, &$dailyMetrics, &$tenantMetrics): void {
            $products[$key] ??= ['product' => $name, 'department' => $department, 'subcategory' => $subcategory, 'net_sales' => 0.0, 'verified_cogs' => 0.0, 'assumed_cogs' => 0.0, 'missing_cost' => false];
            $products[$key]['net_sales'] += $sales;
            $products[$key]['verified_cogs'] += $verified;
            $products[$key]['assumed_cogs'] += $assumed;
            $products[$key]['missing_cost'] = $products[$key]['missing_cost'] || $missing;
            $daily[$day] = ($daily[$day] ?? 0) + $sales - $verified - $assumed;
            $dailyMetrics[$day] ??= ['net_sales' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0];
            $dailyMetrics[$day]['net_sales'] += $sales;
            $dailyMetrics[$day]['cogs'] += $verified + $assumed;
            $dailyMetrics[$day]['gross_profit'] += $sales - $verified - $assumed;
            $dailyMetrics[$day]['estimated'] = ($dailyMetrics[$day]['estimated'] ?? false) || $missing;
            $tenantMetrics[$tenantId] ??= ['net_sales' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0, 'sales_returns' => 0.0, 'estimated' => false];
            $tenantMetrics[$tenantId]['net_sales'] += $sales;
            $tenantMetrics[$tenantId]['cogs'] += $verified + $assumed;
            $tenantMetrics[$tenantId]['gross_profit'] += $sales - $verified - $assumed;
            $tenantMetrics[$tenantId]['estimated'] = $tenantMetrics[$tenantId]['estimated'] || $missing;
        };

        foreach ($invoices->lazy(200) as $invoice) {
            if ($accumulation) {
                $day = $invoice->created_at->toDateString();
                $accumulationDays[$day] ??= ['invoice_count' => 0, 'products' => [], 'pieces_sold' => 0.0];
                $accumulationDays[$day]['invoice_count']++;
                $accumulationDays[$day]['outstanding'] = ($accumulationDays[$day]['outstanding'] ?? 0) + (float) $invoice->balance;
                $invoiceMethods = [];
                foreach ($invoice->claims as $claim) {
                    $transaction = $claim->transaction;
                    $methodId = $transaction->payment_method_id;
                    $invoiceMethods[$methodId] ??= ['name' => $transaction->method?->name ?? 'Unknown', 'amount' => 0.0];
                    $invoiceMethods[$methodId]['amount'] += (float) $claim->amount;
                }
                foreach ($invoiceMethods as $methodId => $method) {
                    $accumulationDays[$day]['payment_methods'][$methodId] ??= ['name' => $method['name'], 'sales' => 0, 'amount' => 0.0];
                    $accumulationDays[$day]['payment_methods'][$methodId]['sales']++;
                    $accumulationDays[$day]['payment_methods'][$methodId]['amount'] += $method['amount'];
                }
            }
            $revenue = app(InvoiceCostService::class)->netSales($invoice);
            foreach ($invoice->items as $item) {
                if (! $include($item)) {
                    continue;
                }
                $net = (float) ($revenue[$item->id] ?? 0);
                $missing = $item->cogs_total === null;
                $originalCost = $missing ? (float) ($item->original_net_sales ?? $net) : (float) $item->cogs_total;
                $grossSales = max($net, (float) $item->gross_total, (float) $item->line_total + (float) $item->discount_amount + (float) $item->deal_discount_amount);
                $breakdown['gross_sales'] += $grossSales;
                $breakdown['discounts'] += $grossSales - $net;
                $breakdown['sold_cogs'] += $originalCost;
                $add($item->product_id ? 'product-'.$item->product_id : 'custom-'.$item->product_name,
                    $item->product_name, $invoice->created_at->toDateString(), $net,
                    $missing ? 0 : (float) $item->cogs_total,
                    $missing ? (float) ($item->original_net_sales ?? $net) : 0, $missing, (int) $invoice->tenant_id,
                    $item->product?->mainCategory?->department?->name,
                    $item->product?->subCategory?->name);
                if ($accumulation) {
                    $this->accumulateProduct($accumulationDays, $day, $item, (float) $item->quantity, false, $unitConversion);
                }
            }
            if ($invoice->items->isEmpty() && $productId === null && $categoryId === null) {
                $net = max(0, (float) $invoice->net_total - (float) $invoice->vat_total);
                $breakdown['gross_sales'] += $net;
                $breakdown['sold_cogs'] += $net;
                $add('unitemized', 'Historical sales without items', $invoice->created_at->toDateString(), $net, 0, $net, true, (int) $invoice->tenant_id);
            }
        }

        $returns = ReturnItem::query()->with(['invoiceItem.product', 'product', 'reason', 'returnDoc' => fn ($q) => $q->withoutGlobalScope(BranchScope::class)])
            ->whereHas('invoice', function ($q) use ($scope, $activeInvoice, $isTaUser): void {
                $q->withoutGlobalScope(BranchScope::class);
                $activeInvoice($q);
                $scope($q, 'invoices.branch_id');
                if ($isTaUser) {
                    $q->where('invoices.is_ta_invoice', false);
                }
            })
            ->whereHas('returnDoc', function ($q) use ($scope, $dates): void {
                $q->withoutGlobalScope(BranchScope::class)
                    ->whereDoesntHave('status', fn ($q) => $q->where('code', Status::RETURN_CANCELLED));
                $scope($q, 'returns.branch_id');
                ReportDateRange::apply($q, $dates, 'returns.created_at');
            });
        if ($accumulation) {
            $returns->with('invoiceItem.product.attributes', 'product.attributes', 'unit');
        }
        foreach ($returns->lazy(200) as $item) {
            $source = $item->invoiceItem;
            if (! $include($source ?? $item)) {
                continue;
            }
            if ($item->net_sales_reversal !== null) {
                $sales = (float) $item->net_sales_reversal;
                $verified = (float) $item->verified_cogs_reversal;
                $assumed = (float) $item->assumed_cogs_reversal;
                $missing = $item->verified_cogs_reversal === null;
            } else {
                // Historical returns may lack an exact line reference. Never
                // invent a purchase cost from today's lot or a refund price.
                $invoice = Invoice::withoutGlobalScope(BranchScope::class)->with('items')->find($item->invoice_id);
                $sources = $source ? collect([$source]) : $invoice->items->where('product_id', $item->product_id);
                $revenue = app(InvoiceCostService::class)->netSales($invoice);
                $soldQty = (float) $sources->sum('quantity');
                $ratio = min(1, (float) $item->quantity / max(0.000001, $soldQty));
                $sales = $sources->sum(fn ($line) => (float) ($line->original_net_sales ?? $revenue[$line->id] ?? 0)) * $ratio;
                $missing = $sources->isEmpty() || $sources->contains(fn ($line) => $line->cogs_total === null);
                $verified = (float) $sources->sum('cogs_total') * $ratio;
                $assumed = $sources->filter(fn ($line) => $line->cogs_total === null)
                    ->sum(fn ($line) => (float) ($line->original_net_sales ?? $revenue[$line->id] ?? 0)) * $ratio;
                if ($sources->isEmpty()) {
                    $sales = $assumed = min(max(0, (float) $item->grand_total), max(0, (float) $invoice->net_total - (float) $invoice->vat_total));
                }
                if (! $item->is_add_back_to_stock || $item->reason?->triggers_damage) {
                    $verified = $assumed = 0;
                }
            }
            $key = $item->product_id ? 'product-'.$item->product_id : 'custom-'.($source?->product_name ?? 'Unknown product');
            $breakdown['sales_returns'] += $sales;
            $breakdown['returned_cogs'] += $verified + $assumed;
            $add($key, $source?->product_name ?? $item->product?->name ?? 'Unknown product',
                $item->returnDoc->created_at->toDateString(), -$sales, -$verified, -$assumed, $missing, (int) $item->tenant_id,
                $source?->product?->mainCategory?->department?->name,
                $source?->product?->subCategory?->name);
            $tenantMetrics[(int) $item->tenant_id]['sales_returns'] += $sales;
            $returnDay = $item->returnDoc->created_at->toDateString();
            $dailyMetrics[$returnDay]['sales_returns'] = ($dailyMetrics[$returnDay]['sales_returns'] ?? 0) + $sales;
            if ($accumulation) {
                $this->accumulateProduct($accumulationDays, $returnDay, $item, (float) $item->quantity, true, $unitConversion);
            }
        }

        foreach ($products as &$row) {
            $row['cogs'] = $row['verified_cogs'] + $row['assumed_cogs'];
            $row['gross_profit'] = $row['net_sales'] - $row['cogs'];
            $row['gross_margin'] = abs($row['net_sales']) > 0.000001 ? $row['gross_profit'] / $row['net_sales'] * 100 : null;
            $row['status'] = $row['missing_cost'] ? 'Estimated / Provisional' : 'Verified';
        }
        unset($row);
        $totals = ['net_sales' => 0.0, 'verified_cogs' => 0.0, 'assumed_cogs' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0];
        foreach ($totals as $key => &$total) {
            $total = (float) array_sum(array_column($products, $key));
        }
        unset($total);
        $totals['gross_margin'] = abs($totals['net_sales']) > 0.000001 ? $totals['gross_profit'] / $totals['net_sales'] * 100 : null;
        $totals['estimated'] = collect($products)->contains('missing_cost', true);
        ksort($daily);

        ksort($dailyMetrics);

        if ($accumulation) {
            foreach ($accumulationDays as $day => &$details) {
                $details += $dailyMetrics[$day] ?? ['net_sales' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0, 'estimated' => false];
                $details['products'] = array_values($details['products']);
                $details['pieces_sold'] ??= 0.0;
                $details['payment_methods'] ??= [];
                $details['outstanding'] = round($details['outstanding'] ?? 0, 2);
            }
            unset($details);
            krsort($accumulationDays);
        }

        return ['products' => $products, 'daily' => $daily, 'daily_metrics' => $dailyMetrics, 'breakdown' => $breakdown, 'totals' => $totals, 'tenants' => $tenantMetrics, ...($accumulation ? ['accumulation_days' => $accumulationDays] : [])];
    }

    private function accumulateProduct(array &$days, string $day, InvoiceItem|ReturnItem $item, float $quantity, bool $returned, UnitConversionService $unitConversion): void
    {
        $source = $item instanceof ReturnItem ? $item->invoiceItem : $item;
        $product = $source?->product ?? $item->product;
        $name = $source?->product_name ?? $product?->name ?? 'Unknown product';
        $barcode = $source?->product_barcode ?? $product?->barcode ?? '';
        $unit = $item->unit?->code ?? '';
        $key = json_encode([$item->product_id, $name, $barcode, $item->unit_id]);
        $days[$day] ??= ['invoice_count' => 0, 'products' => [], 'pieces_sold' => 0.0];
        $days[$day]['products'][$key] ??= [
            'product' => $name,
            'barcode' => $barcode,
            'attributes' => $product?->attributes->map(fn ($attribute) => $attribute->key.': '.$attribute->value)->implode(', ') ?? '',
            'unit' => $unit,
            'sold' => 0.0,
            'returned' => 0.0,
        ];
        $days[$day]['products'][$key][$returned ? 'returned' : 'sold'] += $quantity;
        if (! $returned) {
            $days[$day]['pieces_sold'] += $product && $item->unit_id
                ? $unitConversion->toBaseUnit($product, (int) $item->unit_id, $quantity)
                : $quantity;
        }
    }

    private function addAccumulationExpenses(array $days, array $dates, ?int $branchId): array
    {
        $context = app(CurrentContext::class);
        $accessible = $context->accessibleBranchIds();
        $dateBounds = ReportDateRange::bounds($dates);
        $scopeBranch = function ($query, string $column) use ($accessible, $branchId): void {
            if ($accessible !== null) {
                $query->whereIn($column, $accessible->all());
            }
            if ($branchId !== null) {
                $query->where($column, $branchId);
            }
        };
        $scopeCalendarDate = function ($query, string $column) use ($dateBounds): void {
            if ($dateBounds === null) {
                return;
            }

            [$from, $to] = $dateBounds;
            if ($from->year > 1) {
                $query->where($column, '>=', $from->toDateString());
            }
            if ($to->year < 9999) {
                $query->where($column, '<=', $to->toDateString());
            }
        };
        $expensesByDay = [];
        $add = function (string $date, array $expense) use (&$expensesByDay): void {
            $expense['date'] = $date;
            $expensesByDay[$date][] = $expense;
        };

        $expenses = Expense::withoutGlobalScope(BranchScope::class)
            ->with(['category:id,name', 'paymentMethod:id,name', 'branch:id,name'])
            ->where('is_template', false);
        $scopeBranch($expenses, 'branch_id');
        $scopeCalendarDate($expenses, 'expenses.expense_date');
        foreach ($expenses->orderBy('expense_date')->orderBy('id')->lazy(200) as $expense) {
            $add($expense->expense_date->toDateString(), [
                'source' => 'Expense',
                'details' => implode(' — ', array_filter([$expense->category?->name, $expense->description])),
                'reference' => $expense->reference ?: '—',
                'status' => Expense::PAYMENT_STATUSES[$expense->payment_status] ?? ucfirst($expense->payment_status),
                'method' => $expense->paymentMethod?->name ?? '—',
                'branch' => $expense->branch?->name ?? '—',
                'amount' => (float) $expense->amount,
            ]);
        }

        $payments = SupplierPayment::withoutGlobalScope(BranchScope::class)
            ->with(['supplier:id,name,business_name', 'paymentMethod:id,name', 'branch:id,name'])
            ->where('status', 'paid')
            ->whereNotNull('settled_date');
        $scopeBranch($payments, 'branch_id');
        $scopeCalendarDate($payments, 'supplier_payments.settled_date');
        foreach ($payments->orderBy('settled_date')->orderBy('id')->lazy(200) as $payment) {
            $supplierName = $payment->supplier?->business_name ?: ($payment->supplier?->name ?? 'Unknown supplier');
            $details = array_filter([
                $supplierName,
                $payment->invoice_reference ? 'Invoice '.$payment->invoice_reference : null,
            ]);
            $add($payment->settled_date->toDateString(), [
                'source' => 'Supplier payment',
                'details' => implode(' — ', $details),
                'reference' => $payment->payment_number ?: '—',
                'status' => SupplierPayment::STATUSES[$payment->status],
                'method' => $payment->paymentMethod?->name ?? '—',
                'branch' => $payment->branch?->name ?? '—',
                'amount' => (float) $payment->amount,
            ]);
        }

        $cashMovements = CashMovement::query()
            ->with([
                'reason:id,name',
                'session' => fn ($query) => $query->withoutGlobalScope(BranchScope::class)->with(['branch', 'till']),
            ])
            ->where('source', CashMovement::SOURCE_MANUAL)
            ->where('type', CashMovement::OUT)
            ->whereHas('session', function ($query) use ($scopeBranch): void {
                $query->withoutGlobalScope(BranchScope::class);
                $scopeBranch($query, 'branch_id');
            });
        ReportDateRange::apply($cashMovements, $dates, 'cash_movements.created_at');
        $cashOutsByDay = [];
        foreach ($cashMovements->orderBy('created_at')->orderBy('id')->lazy(200) as $movement) {
            $reason = $movement->reason?->name ?? 'Manual cash-out';
            $details = $movement->note ? $reason.' — '.$movement->note : $reason;
            $add($movement->created_at->toDateString(), [
                'source' => 'Till cash-out',
                'details' => $details,
                'reference' => 'Session #'.$movement->pos_session_id,
                'status' => 'Cash out',
                'method' => $movement->session?->till?->name
                    ? 'Till: '.$movement->session->till->name
                    : 'Cash',
                'branch' => $movement->session?->branch?->name ?? '—',
                'amount' => (float) $movement->amount,
            ]);
            // Accumulate cash-outs by details for daily/monthly grouping
            $day = $movement->created_at->toDateString();
            $cashOutsByDay[$day][$details] = ($cashOutsByDay[$day][$details] ?? 0) + (float) $movement->amount;
        }

        foreach ($days as &$day) {
            $day['expenses'] = [];
            $day['expense_total'] = 0.0;
            $day['supplier_payment_total'] = 0.0;
        }
        unset($day);

        foreach ($expensesByDay as $date => $expenses) {
            $days[$date] ??= [
                'invoice_count' => 0,
                'products' => [],
                'pieces_sold' => 0.0,
                'net_sales' => 0.0,
                'cogs' => 0.0,
                'gross_profit' => 0.0,
                'estimated' => false,
                'payment_methods' => [],
                'outstanding' => 0.0,
            ];
            $days[$date]['expenses'] = $expenses;
            $days[$date]['supplier_payment_total'] = round(array_sum(array_map(
                fn (array $expense): float => $expense['source'] === 'Supplier payment' ? (float) $expense['amount'] : 0.0,
                $expenses,
            )), 2);
            $days[$date]['expense_total'] = round(array_sum(array_map(
                fn (array $expense): float => $expense['source'] === 'Supplier payment' ? 0.0 : (float) $expense['amount'],
                $expenses,
            )), 2);
            // Add accumulated cash-outs by note
            $days[$date]['cash_outs_accumulated'] = $cashOutsByDay[$date] ?? [];
        }
        krsort($days);

        return $days;
    }
}
