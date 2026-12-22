<?php

namespace App\Http\Controllers;

use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\Pos\PosSaleResponse;
use App\Services\Pos\QueuedSaleProcessor;
use App\Support\SaleId;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Where an instant till sale arrives after the terminal has already told the
 * cashier "done".
 *
 * The answer it gives decides whether the terminal may forget the sale, so the
 * contract is exact:
 *
 *   `stored: true`   the server holds this sale for good. The terminal can
 *                    drop its own copy. `status` says what became of it:
 *                      posted        → an invoice exists (invoice_number, receipt…)
 *                      resolved      → the same, after a manager fixed it
 *                      needs_review  → kept safe, a manager has been told
 *                      voided        → a manager cancelled it
 *                      processing    → still being posted; ask again shortly
 *   anything else    (401, 403, 419, 422, 5xx, no answer) the terminal KEEPS
 *                    the sale and tries again.
 *
 * The sale is stored and committed before any attempt to post it, and posting
 * is idempotent on the sale id, so calling this any number of times for one
 * sale — a choppy connection, two tabs — can never create two invoices.
 */
class PosSaleSyncController extends Controller
{
    public function __construct(
        private readonly CurrentContext $context,
        private readonly QueuedSaleProcessor $processor,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user?->hasPermissionTo('pos.access') && $user->hasPermissionTo('pos.checkout'), 403);

        $data = $request->validate([
            'sale_id' => ['required', 'string', 'max:26'],
            'reference' => ['nullable', 'string', 'max:40'],
            'branch_id' => ['required', 'integer'],
            'till_id' => ['nullable', 'integer'],
            'pos_session_id' => ['nullable', 'integer'],
            'sold_at' => ['required', 'date'],
            'expected_total' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'payload' => ['required', 'array'],
            'payload.items' => ['required', 'array', 'min:1', 'max:500'],
            // Present, but may be empty: a sale paid wholly by credit notes,
            // a voucher or points has no cash/card tender at all.
            'payload.payments' => ['present', 'array', 'max:20'],
            'snapshot' => ['nullable', 'array'],
        ]);

        $uuid = SaleId::normalise($data['sale_id']);

        if ($uuid === null) {
            return response()->json(['stored' => false, 'message' => 'The sale id is not valid.'], 422);
        }

        // The terminal can only ring up at a branch the cashier may sell from.
        // Refused outright (and so kept on the device) rather than stored: a
        // sale for a branch nobody here can see is not something to hold.
        abort_unless($this->context->canAccessBranch((int) $data['branch_id']), 403);

        // The device clock is the cashier's, not ours: never accept a sale
        // dated in the future.
        // It sends UTC; times are kept in the workspace's own (deals go by it).
        $soldAt = Carbon::parse($data['sold_at'])->setTimezone(config('app.timezone'));
        if ($soldAt->isFuture()) {
            $soldAt = now();
        }

        // The payload and snapshot are stored exactly as sent, read from the
        // raw request rather than from $data: validated() keeps only the keys
        // that have a rule of their own under a parent that has nested rules,
        // which would quietly drop everything else (the payments, the discount,
        // the customer) and post a fully paid sale as an unpaid one. What the
        // payload MEANS is checked by PosCheckoutService when it is posted.
        try {
            $sale = $this->processor->receive([
                'uuid' => $uuid,
                'reference' => $data['reference'] ?? null,
                'branch_id' => (int) $data['branch_id'],
                'till_id' => $data['till_id'] ?? null,
                'pos_session_id' => $data['pos_session_id'] ?? null,
                'sold_at' => $soldAt,
                'payload' => $request->input('payload'),
                'snapshot' => $request->input('snapshot'),
                'expected_total' => $data['expected_total'] ?? null,
            ], $user);

            if ($sale->status === QueuedSale::RECEIVED) {
                $sale = $this->processor->process($sale);
            }

            return response()->json($this->respond($sale));
        } catch (Throwable $e) {
            report($e);

            // The till shows this beside the waiting sale. A database error
            // is cut to the driver's message, leaving out the SQL and values.
            $reason = $e instanceof QueryException ? $e->getPrevious()?->getMessage() : $e->getMessage();

            return response()->json(['stored' => false, 'message' => Str::limit($reason ?: class_basename($e), 300)], 500);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function respond(QueuedSale $sale): array
    {
        $base = [
            'stored' => true,
            'sale_id' => $sale->uuid,
            'reference' => $sale->reference,
            'status' => $sale->status,
        ];

        if ($sale->isPosted() && $sale->invoice_id) {
            $invoice = Invoice::withoutGlobalScope(BranchScope::class)->find($sale->invoice_id);

            if ($invoice) {
                $session = $invoice->pos_session_id
                    ? PosSession::withoutGlobalScope(BranchScope::class)->find($invoice->pos_session_id)
                    : null;

                return array_merge($base, PosSaleResponse::for($invoice, $session), ['status' => QueuedSale::POSTED]);
            }
        }

        return match ($sale->status) {
            QueuedSale::NEEDS_REVIEW => $base + [
                'reason' => $sale->reason_code,
                'message' => $sale->error,
            ],
            QueuedSale::VOIDED => $base + ['message' => $sale->void_reason ?: 'A manager cancelled this sale.'],
            default => $base,
        };
    }
}
