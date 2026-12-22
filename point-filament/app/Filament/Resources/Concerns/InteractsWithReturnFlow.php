<?php

namespace App\Filament\Resources\Concerns;

use App\Filament\Pages\Pos;
use App\Filament\Resources\ReturnResource;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\ReturnReason;
use App\Models\Returns\CreditNote;
use App\Models\Returns\RefundMethod;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Services\ApprovalPasswords;
use App\Services\AuditLog;
use App\Services\PosSessionService;
use App\Services\Returns\PosExchange;
use App\Services\Returns\ReturnableSale;
use App\Services\ReturnService;
use App\Support\Returns\InvoiceSearchRange;
use App\Support\Returns\RefundOptions;
use App\Support\TillCash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Renderless;
use RuntimeException;

trait InteractsWithReturnFlow
{
    #[Renderless]
    public function verifyReturnApproval(string $password): array
    {
        // Check if user has any approval password permission
        $user = Auth::user();
        if ($user && ($user->hasPermissionTo('approval_passwords.access')
            || $user->hasPermissionTo('approval_passwords.create')
            || $user->hasPermissionTo('approval_passwords.edit')
            || $user->hasPermissionTo('approval_passwords.delete'))) {
            // Bypass - record self-approval
            AuditLog::record('pos.return.approved', null, [
                'approver' => $user->name,
                'approver_id' => $user->id,
                'category' => 'Approval password permission holder (bypass)',
            ]);

            return ['ok' => true];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $passwordRecord = $approvals->approverFor(ApprovalPasswords::POS_RETURN, $password);

            if (! $passwordRecord) {
                return ['ok' => false, 'errors' => ['Enter a valid 4-digit Return approval or Administrator password.']];
            }

            // Mark the password as used
            $approvals->markUsed($passwordRecord);

            // Record the approval in the audit log
            AuditLog::record('pos.return.approved', null, [
                'approver' => $passwordRecord->user?->name,
                'approver_id' => $passwordRecord->user_id,
                'category' => $passwordRecord->categoryLabel(),
            ]);

            return ['ok' => true];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    #[Renderless]
    public function verifyQuickProductApproval(string $password): array
    {
        // Check if user has any approval password permission
        $user = Auth::user();
        if ($user && ($user->hasPermissionTo('approval_passwords.access')
            || $user->hasPermissionTo('approval_passwords.create')
            || $user->hasPermissionTo('approval_passwords.edit')
            || $user->hasPermissionTo('approval_passwords.delete'))) {
            // Bypass - record self-approval
            AuditLog::record('pos.quick_product.approved', null, [
                'approver' => $user->name,
                'approver_id' => $user->id,
                'category' => 'Approval password permission holder (bypass)',
            ]);

            return ['ok' => true];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $passwordRecord = $approvals->approverFor(ApprovalPasswords::POS_QUICK_PRODUCT, $password);

            if (! $passwordRecord) {
                return ['ok' => false, 'errors' => ['Invalid Administrator password.']];
            }

            // Mark the password as used
            $approvals->markUsed($passwordRecord);

            // Record the approval in the audit log
            AuditLog::record('pos.quick_product.approved', null, [
                'approver' => $passwordRecord->user?->name,
                'approver_id' => $passwordRecord->user_id,
                'category' => $passwordRecord->categoryLabel(),
            ]);

            return ['ok' => true];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    #[Renderless]
    public function verifyCashOutApproval(string $password): array
    {
        $tillId = session('pos_till_id');

        if (! $tillId) {
            return ['ok' => false, 'errors' => ['Select an active till first.']];
        }

        // Check if user has any approval password permission
        $user = Auth::user();
        if ($user && ($user->hasPermissionTo('approval_passwords.access')
            || $user->hasPermissionTo('approval_passwords.create')
            || $user->hasPermissionTo('approval_passwords.edit')
            || $user->hasPermissionTo('approval_passwords.delete'))) {
            // Bypass - record self-approval
            AuditLog::record('pos.cash_out.approved', null, [
                'approver' => $user->name,
                'approver_id' => $user->id,
                'category' => 'Approval password permission holder (bypass)',
            ]);

            return ['ok' => true];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $passwordRecord = $approvals->approverFor(ApprovalPasswords::POS_CASH_OUT, $password, (int) $tillId);

            if (! $passwordRecord) {
                return ['ok' => false, 'errors' => ['Invalid approval password for this till.']];
            }

            // Mark the password as used
            $approvals->markUsed($passwordRecord);

            // Record the approval in the audit log
            AuditLog::record('pos.cash_out.approved', null, [
                'approver' => $passwordRecord->user?->name,
                'approver_id' => $passwordRecord->user_id,
                'category' => $passwordRecord->categoryLabel(),
            ]);

            return ['ok' => true];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    #[Renderless]
    public function verifyStockWithdrawalApproval(string $password): array
    {
        $tillId = session('pos_till_id');

        if (! $tillId) {
            return ['ok' => false, 'errors' => ['Select an active till first.']];
        }

        // Check if user has any approval password permission
        $user = Auth::user();
        if ($user && ($user->hasPermissionTo('approval_passwords.access')
            || $user->hasPermissionTo('approval_passwords.create')
            || $user->hasPermissionTo('approval_passwords.edit')
            || $user->hasPermissionTo('approval_passwords.delete'))) {
            // Bypass - record self-approval
            AuditLog::record('pos.stock_withdrawal.approved', null, [
                'approver' => $user->name,
                'approver_id' => $user->id,
                'category' => 'Approval password permission holder (bypass)',
            ]);

            return ['ok' => true];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $passwordRecord = $approvals->approverFor(ApprovalPasswords::POS_STOCK_WITHDRAWAL, $password, (int) $tillId);

            if (! $passwordRecord) {
                return ['ok' => false, 'errors' => ['Invalid approval password for this till.']];
            }

            // Mark the password as used
            $approvals->markUsed($passwordRecord);

            // Record the approval in the audit log
            AuditLog::record('pos.stock_withdrawal.approved', null, [
                'approver' => $passwordRecord->user?->name,
                'approver_id' => $passwordRecord->user_id,
                'category' => $passwordRecord->categoryLabel(),
            ]);

            return ['ok' => true];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    #[Renderless]
    public function returnLookup(string $code): array
    {
        $this->authorizeReturnAccess();

        $branchId = $this->resolveBranchId($this->resolveActiveSession());

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch first.']];
        }

        $this->bindContextToBranch($branchId);

        $invoice = ReturnableSale::byCode($code);

        if (! $invoice || ! ReturnResource::invoiceQuery()->whereKey($invoice->id)->exists()) {
            return ['ok' => false, 'errors' => ['No sale of this branch carries the number “'.trim($code).'”.']];
        }

        return ['ok' => true, 'sale' => ReturnableSale::payload($invoice), 'reasons' => $this->returnReasons()];
    }

    #[Renderless]
    public function returnSearch(array $filters): array
    {
        $this->authorizeReturnAccess();

        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch first.']];
        }
        $this->bindContextToBranch($branchId);

        $validator = Validator::make($filters, [
            'basis' => 'required|in:customer,product',
            'customer_id' => 'required_if:basis,customer|nullable|integer|min:1',
            'product_id' => 'required_if:basis,product|nullable|integer|min:1',
            'from' => ['nullable', InvoiceSearchRange::FORMAT_RULE],
            'until' => ['nullable', InvoiceSearchRange::FORMAT_RULE, Rule::when(filled($filters['from'] ?? null), 'after_or_equal:from')],
        ]);
        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $byProduct = $filters['basis'] === 'product';
        $options = ReturnResource::invoiceOptionsFor(
            $byProduct ? (int) $filters['product_id'] : null,
            $byProduct ? null : (int) $filters['customer_id'],
            from: $byProduct ? ($filters['from'] ?? null) : null,
            until: $byProduct ? ($filters['until'] ?? null) : null,
        );

        $codes = Invoice::query()->whereKey(array_keys($options))->pluck('invoice_number', 'id');

        return ['ok' => true, 'invoices' => collect($options)->map(fn (string $label, int $id): array => [
            'id' => $id, 'label' => $label,
            'code' => $codes[$id],
        ])->values()->all()];
    }

    #[Renderless]
    public function returnProducts(string $search): array
    {
        $this->authorizeReturnAccess();
        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return [];
        }
        $this->bindContextToBranch($branchId);
        $search = mb_substr(trim($search), 0, 255);
        if ($search === '') {
            return [];
        }

        if ($product = ReturnableSale::productByCode($search)) {
            return [[
                'id' => $product->id, 'name' => $product->name,
                'sku' => $product->sku, 'barcode' => $product->barcode, 'scan_code' => $search,
            ]];
        }

        return Product::withTrashed()
            ->whereIn('id', InvoiceItem::query()->select('product_id')->whereHas('invoice'))
            ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')
                ->orWhere('sku', $search)->orWhere('barcode', $search))
            ->orderByRaw('CASE WHEN barcode = ? OR sku = ? THEN 0 ELSE 1 END', [$search, $search])
            ->orderBy('name')->limit(12)->get(['id', 'name', 'sku', 'barcode'])->toArray();
    }

    #[Renderless]
    public function returnCustomers(string $search): array
    {
        $this->authorizeReturnAccess();
        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return [];
        }
        $this->bindContextToBranch($branchId);
        $search = mb_substr(trim($search), 0, 255);
        if ($search === '') {
            return [];
        }

        return Customer::withTrashed()
            ->whereIn('id', ReturnResource::invoiceQuery()->select('customer_id'))
            ->where(fn ($query) => $query->where('business_name', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%')->orWhere('id', ctype_digit($search) ? (int) $search : 0))
            ->orderBy('business_name')->limit(12)->get(['id', 'business_name', 'phone'])->toArray();
    }

    /**
     * Name the customer on a sale that was rung up as a walk-in — at the
     * counter, when they turn out to be somebody after all.
     *
     * This is what makes a credit note possible on a walk-in return (a note
     * has to belong to an account), and the user asked for it to stick to the
     * sale, not just to the return: the invoice is the record of who bought
     * the goods, and from here on it says so. A sale that already names a
     * customer is never rewritten.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function nameSaleCustomer(int $invoiceId, int $customerId): array
    {
        $this->authorizeReturnAccess();

        $branchId = $this->resolveBranchId($this->resolveActiveSession());

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch first.']];
        }

        $this->bindContextToBranch($branchId);

        $invoice = Invoice::query()->find($invoiceId);

        if (! $invoice) {
            return ['ok' => false, 'errors' => ['That sale is not one of this branch\'s.']];
        }

        $customer = Customer::query()->where('is_active', true)->find($customerId);

        if (! $customer) {
            return ['ok' => false, 'errors' => ['That customer is not on file.']];
        }

        if ($invoice->customer_id && (int) $invoice->customer_id !== $customerId) {
            return ['ok' => false, 'errors' => ['This sale already belongs to '.($invoice->customer?->business_name ?? 'a customer').'.']];
        }

        if (! $invoice->customer_id) {
            $invoice->update(['customer_id' => $customer->id]);

            AuditLog::record('invoice.customer_named', $invoice, [
                'reference' => $invoice->invoice_number,
                'customer' => $customer->business_name,
            ]);
        }

        return ['ok' => true, 'sale' => ReturnableSale::payload($invoice->refresh()), 'reasons' => $this->returnReasons()];
    }

    /**
     * Take the goods back and give the money back.
     *
     * Nothing about returning is reimplemented here: the lines are handed to
     * ReturnService::create(), which puts the stock back (or writes it off as
     * damaged where the reason says so), caps the refund at what the sale
     * actually collected, issues the credit note or takes the cash out of this
     * shift's drawer, and files the audit entry.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function createReturn(array $payload): array
    {
        $this->authorizeReturnAccess();

        $session = $this->resolveActiveSession();
        $branchId = $this->resolveBranchId($session);

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch first.']];
        }

        $this->bindContextToBranch($branchId);

        $validator = Validator::make($payload, [
            'invoice_id' => 'required|integer',
            'lines' => 'required|array|min:1',
            'lines.*.invoice_item_id' => 'required|integer',
            'request_key' => 'nullable|string|max:64',
            'lines.*.quantity' => 'required|numeric|min:0.0001|max:1000000',
            'refund_method' => 'required|string|max:30',
            // A card refund: the card machine it is given back through.
            'card_machine_id' => 'nullable|integer|min:1',
            'reason_code' => 'nullable|string|max:40',
            'note' => 'nullable|string|max:500',
            'add_back_to_stock' => 'nullable|boolean',
            'in_return_box' => 'nullable|boolean',
            'stock_reason' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $invoice = Invoice::query()->find((int) $payload['invoice_id']);

        if (! $invoice) {
            return ['ok' => false, 'errors' => ['That sale is not one of this branch\'s.']];
        }

        $refundMethod = (string) $payload['refund_method'];
        $hasCustomer = $invoice->customer_id !== null;

        // An exchange gives nothing back on its own: its value pays for the
        // replacement, so it is only ever booked with that sale (PosExchange).
        if ($refundMethod === RefundMethod::EXCHANGE) {
            return ['ok' => false, 'errors' => ['An exchange is completed with the replacement sale: add it to the bill at the till and take payment.']];
        }

        if ($refusal = RefundOptions::refusal($refundMethod, $hasCustomer)) {
            return ['ok' => false, 'errors' => [$refusal]];
        }

        // Only the lines of this sale, only as much as each still has to give
        // back, priced at what the customer actually paid for it — never at
        // what the terminal says it paid.
        $returnable = collect(ReturnableSale::payload($invoice)['lines'])->keyBy('invoice_item_id');
        $lines = [];

        foreach ($payload['lines'] as $line) {
            $source = $returnable->get((int) $line['invoice_item_id']);

            if (! $source) {
                return ['ok' => false, 'errors' => ['One of the lines is not on this sale.']];
            }

            $quantity = round((float) $line['quantity'], 4);

            $lines[] = [
                'invoice_id' => $invoice->id,
                'invoice_item_id' => (int) $source['invoice_item_id'],
                'product_id' => $source['product_id'],
                'unit_id' => $source['unit_id'],
                'quantity' => $quantity,
                'unit_price' => (float) $source['unit_price'],
                // What these units were actually paid, every discount taken
                // off and VAT included — what the panel shows the cashier.
                'paid_total' => ReturnableSale::lineAmount($source, $quantity),
                'return_reason_code' => $payload['reason_code'] ?? null,
                'is_add_back_to_stock' => (bool) ($payload['add_back_to_stock'] ?? true),
                'is_in_return_box' => (bool) ($payload['in_return_box'] ?? false),
                'reason_note' => $payload['stock_reason'] ?? null,
            ];
        }

        try {
            $return = app(ReturnService::class)->create(
                header: [
                    'request_key' => $payload['request_key'] ?? null,
                    'customer_id' => $invoice->customer_id,
                    'branch_id' => (int) $branchId,
                    'pos_session_id' => $session?->id,
                    'refund_method' => $refundMethod,
                    'card_machine_id' => $payload['card_machine_id'] ?? null,
                    'note' => $payload['note'] ?? null,
                ],
                lines: $lines,
            );
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        $return->loadMissing('refundMethod');

        return [
            'ok' => true,
            'return_number' => $return->return_number,
            'print_url' => [
                'thermal80' => route('returns.print', ['return' => $return->id, 'paper' => 'thermal80']),
                'a4' => route('returns.print', ['return' => $return->id, 'paper' => 'a4']),
            ],
            'total' => round((float) $return->total, 2),
            'refund_amount' => round((float) $return->refund_amount, 2),
            'refund_method' => $return->refundMethod?->name ?? $refundMethod,
            'credit_note' => $refundMethod === RefundMethod::CREDIT_NOTE
                ? CreditNote::query()->where('return_id', $return->id)->value('cn_number')
                : null,
            // A cash refund just left this drawer: the badge and the close
            // dialog have to know before the next sale.
            'reconciliation' => $session && TillCash::visibleTo()
                ? app(PosSessionService::class)->reconciliation($session->fresh())
                : null,
            // What the sale has left to give back now, so the panel can stay
            // open on a part-return without a second round trip.
            'sale' => ReturnableSale::payload($invoice->refresh()),
            'stock_quantities' => BranchStock::query()->where('branch_id', $branchId)
                ->whereIn('product_id', $return->items()->select('product_id'))
                ->get(['product_id', 'quantity'])->map(fn (BranchStock $stock): array => [
                    'product_id' => $stock->product_id, 'quantity' => (float) $stock->quantity,
                ])->all(),
        ];
    }

    /**
     * Refund With Exchange, from the till's return panel: the return is
     * checked and valued but NOT booked (PosExchange::quote()). The terminal
     * stages it on the bill; checkout books it together with the replacement
     * sale, or not at all.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function quoteExchange(array $payload): array
    {
        $this->authorizeReturnAccess();
        abort_unless($this instanceof Pos, 404);

        $branchId = $this->resolveBranchId($this->resolveActiveSession());

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch first.']];
        }

        $this->bindContextToBranch($branchId);

        try {
            $exchange = app(PosExchange::class)->quote($payload);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return ['ok' => true, 'exchange' => $exchange];
    }

    /**
     * Whether `$password` may approve cash back on an exchange, so the cashier
     * hears about a wrong one straight away. Nothing is given here: checkout
     * checks it again, and records the approval with the amount paid out.
     *
     * @return array{ok: bool, errors?: array<int, string>, approver?: ?string}
     */
    #[Renderless]
    public function verifyExchangeCashBack(string $password): array
    {
        $this->authorizeReturnAccess();

        $approvals = app(ApprovalPasswords::class);

        if (! $approvals->asks(ApprovalPasswords::POS_EXCHANGE_CASH_BACK)) {
            return ['ok' => true, 'approver' => Auth::user()?->name];
        }

        try {
            $approval = $approvals->approverFor(ApprovalPasswords::POS_EXCHANGE_CASH_BACK, $password);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return $approval
            ? ['ok' => true, 'approver' => $approval->user?->name]
            : ['ok' => false, 'errors' => ['Enter a valid 4-digit Return approval or Administrator password.']];
    }

    /**
     * The reasons a return can be given, for the till's one-tap list. The
     * damage-flagged ones keep the goods out of sellable stock by themselves
     * (ReturnService), so the till does not have to ask twice.
     *
     * @return array<int, array<string, mixed>>
     */
    private function returnReasons(): array
    {
        return ReturnReason::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['code', 'name', 'triggers_damage', 'requires_note'])
            ->map(fn (ReturnReason $reason): array => [
                'code' => $reason->code,
                'name' => $reason->name,
                'triggers_damage' => (bool) $reason->triggers_damage,
                'requires_note' => (bool) $reason->requires_note,
            ])
            ->values()
            ->all();
    }

    private function authorizeReturnAccess(): void
    {
        abort_unless(Auth::user()?->hasPermissionTo('isms_returns.create'), 403);
        abort_unless($this instanceof Pos ? Auth::user()?->hasPermissionTo('pos.access') : ReturnResource::canCreate(), 403);
    }
}
