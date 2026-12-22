<?php

namespace App\Filament\Pages;

use App\Exceptions\CheckoutRejected;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\StorageQuotaExceededException;
use App\Filament\Pages\Reports\CashMovementsReport;
use App\Filament\Resources\Concerns\InteractsWithReturnFlow;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\TillResource;
use App\Http\Controllers\InvoicePrintController;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Catalog\SubCategory;
use App\Models\Catalog\UnlistedItemCode;
use App\Models\Customers\Customer;
use App\Models\Department;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\CashMovementReason;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\People\Employee;
use App\Models\Promotions\CartDiscount;
use App\Models\Promotions\Deal;
use App\Models\Promotions\DiscountAuthorization;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CashMovement;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Quotation;
use App\Models\Sales\Till;
use App\Models\Sales\TransactionClaim;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Vouchers\Voucher;
use App\Models\Vouchers\VoucherEncashment;
use App\Services\ApprovalPasswords;
use App\Services\AuditLog;
use App\Services\BarcodeLabelService;
use App\Services\BatchService;
use App\Services\CardMachineService;
use App\Services\CartDiscountService;
use App\Services\CashierMaxDiscount;
use App\Services\CashMovementService;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\CustomerCreditLimitService;
use App\Services\CustomerCreditService;
use App\Services\DealService;
use App\Services\DiscountLimits;
use App\Services\HeldSaleService;
use App\Services\InvoiceService;
use App\Services\LoyaltyService;
use App\Services\NegativeStockLots;
use App\Services\PaymentService;
use App\Services\Pos\PosCheckoutContext;
use App\Services\Pos\PosCheckoutService;
use App\Services\Pos\PosSaleResponse;
use App\Services\Pos\QueuedSaleAutoResolver;
use App\Services\Pos\QueuedSaleProcessor;
use App\Services\Pos\TerminalChanges;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\PriceSettings;
use App\Services\ProductBarcodes;
use App\Services\ProductTrackingSettings;
use App\Services\QuotationService;
use App\Services\Returns\PosExchange;
use App\Services\ReturnService;
use App\Services\Storage\TenantStorage;
use App\Services\VatSettings;
use App\Services\VoucherService;
use App\Support\DraftKey;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceCode;
use App\Support\Invoice\ProvisionalReceipt;
use App\Support\ReasonOptions;
use App\Support\Returns\RefundOptions;
use App\Support\SaleId;
use App\Support\TillCash;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Renderless;
use RuntimeException;

/**
 * Ported from App\Http\Controllers\PosController (docs/migration-plan.md
 * Phase 5, §7 of the locked-in architecture).
 *
 * A custom Page, not a Resource: the POS terminal is a single-screen cart +
 * checkout workflow, not CRUD over a model.
 *
 * **Cart state lives entirely in Alpine on the client** (see the Blade view).
 * Adding a line, changing a quantity, or recomputing the running total never
 * round-trips to Livewire — that would be a severe UX regression against the
 * React SPA this replaces. The client posts one payload at genuine boundaries
 * only: checkout, hold, resume, till/session changes, cash movements, amend.
 *
 * Every one of those boundaries calls the same framework-agnostic services the
 * source controller called, with the same arguments, in the same order, inside
 * the same transaction boundaries.
 */
class Pos extends Page
{
    use InteractsWithReturnFlow;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'POS Terminal';

    protected static ?string $slug = 'pos';

    protected static ?int $navigationSort = -1;

    /** The terminal is a full-width two-panel screen, not an article column. */
    protected Width|string|null $maxContentWidth = Width::Full;

    /** Livewire upload target for custom payment method "File" fields. */
    public ?UploadedFile $paymentAttachment = null;

    /**
     * Session key holding the branch this POS device is selling from.
     *
     * Deliberately separate from the app-wide `selected_branch_id` used by the
     * top-bar selector: that one is a viewing preference for reports and may
     * legitimately be "All branches", which is never a valid state to sell in.
     */
    public const BRANCH_SESSION_KEY = 'pos_branch_id';

    protected string $view = 'filament.pages.pos';

    /** Mirrors `can_do:pos.access` on the source's `pos` route. */
    public static function canAccess(): bool
    {
        return Auth::user()?->hasPermissionTo('pos.access') ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * Fullscreen, for the terminal below. The expanded state lives in the
     * terminal's Alpine component (see toggleExpanded() in the view), so this
     * only asks it to expand; once it has, the terminal covers this header
     * and its own toolbar button is the way back. Stock Withdrawal is not
     * here: the terminal carries it in both layouts.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('expandTerminal')
                ->label('Fullscreen')
                ->icon(Heroicon::OutlinedArrowsPointingOut)
                ->alpineClickHandler("\$dispatch('pos-expand')"),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Context resolution (ported verbatim from PosController)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Resolves the till session behind the current POS device, if any is open.
     */
    public function resolveActiveSession(): ?PosSession
    {
        $tillId = session('pos_till_id');

        return $tillId ? $this->openSessionForTill((int) $tillId) : null;
    }

    protected function openSessionForTill(int $tillId): ?PosSession
    {
        // Shared with every other place cash is written against "the current
        // till" (sales-order advances, for one), so the drawer the terminal
        // shows and the drawer the order desk banks into are the same lookup.
        return app(PosSessionService::class)->openSessionForTill($tillId);
    }

    /**
     * The single branch this POS session sells from.
     *
     * The terminal must never sell in "aggregate" or against an implicitly
     * guessed branch: a sale and every stock operation it touches are tied to
     * exactly one branch. Resolution order, most to least explicit:
     *
     *   1. The open till session's branch (locked to the till for the shift);
     *   2. The branch this device is selling from — `pos_branch_id` session
     *      var, or the `branch_id` query param (the branch picker reloads with
     *      it, then persists it to the session);
     *   3. Exactly one accessible branch — single-branch deployments select it
     *      automatically, no prompt;
     *   4. null — the user has several branches and none chosen yet, so the
     *      terminal stays blocked until one is picked.
     *
     * It never consults CurrentContext's "All branches" / default-branch /
     * first-accessible-branch fallbacks.
     */
    public function resolveBranchId(?PosSession $activeSession): ?int
    {
        if ($activeSession) {
            return $activeSession->branch_id;
        }

        $context = app(CurrentContext::class);
        $branches = $context->branches();

        if ($branches->count() === 1) {
            return (int) $branches->first()->id;
        }

        // An explicit `?branch_id=` (the branch switcher) outranks the
        // remembered one — otherwise switching branches would silently no-op
        // once this device has a branch stored.
        $requested = (int) request()->integer('branch_id') ?: null;
        $requested ??= session()->get(self::BRANCH_SESSION_KEY);

        if ($requested !== null && $context->canAccessBranch((int) $requested)) {
            return (int) $requested;
        }

        // No active session, several branches, none chosen → caller decides.
        return null;
    }

    /**
     * Pins the shared branch context to the branch this POS session sells from.
     *
     * BranchScope (applied by BranchScoped models) and the BranchScoped
     * create-default both resolve their own branch from CurrentContext and
     * would otherwise fall back to the first accessible branch for a
     * multi-branch user — silently undoing the branch gate. Binding here makes
     * every scoped read (held sales, batches, sessions) and every scoped write
     * inside a POS action line up with the resolved selling branch.
     *
     * Lives outside the request lifecycle so it is scoped to the POS session
     * only: tenant-level middleware resolving context for the rest of the app
     * is unaffected, and the binding is not persisted between requests. Actions
     * that already carry their own explicit branch_id re-derive it and bypass.
     */
    protected function bindContextToBranch(?int $branchId): void
    {
        if ($branchId !== null) {
            app(CurrentContext::class)->setBranch($branchId);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // View data (the Inertia::render payload, rebuilt for Blade/Alpine)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tillId = session('pos_till_id');
        $activeSession = $tillId ? $this->openSessionForTill((int) $tillId) : null;

        // One resolution path for the whole page — the same method every action
        // uses, so what the cashier sees and what the server sells from can
        // never disagree. A null here means "several branches, none chosen":
        // the view renders the blocking branch picker and nothing else works.
        $context = app(CurrentContext::class);
        $branchId = $this->resolveBranchId($activeSession);
        $this->bindContextToBranch($branchId);

        // Persist an explicit pick (query param on first load) so a reload,
        // a new shift, or an F5 mid-sale doesn't re-prompt on this device.
        if ($branchId !== null && ! $activeSession && session()->get(self::BRANCH_SESSION_KEY) !== $branchId) {
            session([self::BRANCH_SESSION_KEY => $branchId]);
        }

        $tills = $branchId ? $context->tillsForBranch($branchId) : collect();

        // Once a session is open, the till is locked in for the duration of the
        // shift — access is only (re)validated at selection time, not on every
        // subsequent page load, so a mid-shift access change never yanks the
        // till out from under a cashier with unfinished sales.
        // A till belongs to a branch, so there is nothing to select — and no
        // stale `pos_till_id` worth honouring — until a branch is chosen.
        $selectedTillId = $activeSession?->till_id;
        if (! $selectedTillId && $branchId) {
            if ($tillId && $tills->pluck('id')->contains($tillId)) {
                $selectedTillId = $tillId;
            } elseif ($tillId) {
                // Stale session var or access was revoked since — re-prompt.
                session()->forget('pos_till_id');
            }

            // Exactly one accessible till: select it automatically, matching
            // the branch selector's existing single-option behaviour.
            if (! $selectedTillId && $tills->count() === 1) {
                $selectedTillId = $tills->first()->id;
                session(['pos_till_id' => $selectedTillId]);

                // The till just auto-selected above may already have a
                // session open (opened from another login/device, or a
                // shift this fresh session lost track of). Re-check now,
                // in THIS request, rather than leaving $activeSession null
                // and only picking it up on the next page load — that gap
                // is what let the cashier be prompted to open a till that
                // was already open, and then get "already has an open
                // session" back when they tried.
                $activeSession = $this->openSessionForTill((int) $selectedTillId);
            }
        }

        $previousClosingBalance = $selectedTillId
            ? $this->shownPreviousClosingBalance((int) $selectedTillId)
            : null;

        $openingBalance = 0.0;

        $unlistedEnabled = app(PosSettings::class)->unlistedItemsEnabled();
        $allowNegativeStock = app(PosSettings::class)->allowNegativeStock();
        $employeeCommissionEnabled = app(PosSettings::class)->employeeCommissionEnabled();

        return [
            'activeSession' => $activeSession ? $this->sessionPayload($activeSession) : null,
            'branches' => $context->branches()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values()->all(),
            'selectedBranchId' => $branchId,
            'branchRequired' => $branchId === null,
            'tills' => $tills->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->values()->all(),
            'selectedTillId' => $selectedTillId,
            'openingBalance' => $openingBalance,
            'previousClosingBalance' => $previousClosingBalance,
            // That balance is the till's previous opening balance, offered as
            // an editable suggestion (PosSettings::steadyCashFloat()).
            'steadyCashFloat' => app(PosSettings::class)->steadyCashFloat(),
            // There is a carried-forward balance, kept back until the Till
            // management password is entered (TillCash::behindPassword()).
            'previousClosingHidden' => $selectedTillId ? $this->previousClosingHidden((int) $selectedTillId) : false,
            'tillCashBehindPassword' => TillCash::behindPassword(),
            'normalTillCashOnly' => TillCash::normalOnly(),
            // The catalogue is not in the page: on a large one it was most of
            // what made the terminal slow to open, again on every reload. The
            // browser keeps it and asks terminalUpdates() for what changed.
            'catalogKey' => $branchId ? 't'.$context->tenantId().'.b'.$branchId : null,
            'updates' => $branchId ? $this->updatesStart($branchId) : null,
            'bundles' => $branchId ? $this->bundlesPayload($branchId) : [],
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Department $d): array => ['id' => (int) $d->id, 'name' => (string) $d->name])->values()->all(),
            'departmentMapping' => $this->departmentMapping(),
            'customers' => Customer::where('is_active', true)->orderBy('business_name')->get(['id', 'business_name', 'phone'])->all(),
            'employees' => $employeeCommissionEnabled
                ? Employee::where('is_active', true)->get(['employee_id', 'first_name', 'middle_name', 'last_name'])
                    ->sort(fn (Employee $a, Employee $b): int => strnatcasecmp($a->employee_id, $b->employee_id) ?: strcmp($a->employee_id, $b->employee_id))
                    ->values()
                    ->map(fn (Employee $employee): array => ['id' => $employee->employee_id, 'name' => $employee->full_name])->all()
                : [],
            'employeeCommissionEnabled' => $employeeCommissionEnabled,
            // Whether the till may show the drawer's cash at all (TillCash,
            // opt-in): without it the badge, the close dialog's figures and
            // the withdrawal's "available" line are left off — and the server
            // does not send them either.
            'canSeeTillCash' => TillCash::visibleTo(),
            'canCheckout' => Auth::user()->hasPermissionTo('pos.checkout'),
            'canEditUnitPrice' => Auth::user()->hasPermissionTo('pos.edit_price'),
            'isTaUser' => Auth::user()?->is_ta_user ?? false,
            'isTaEnabled' => app(CurrentContext::class)->tenant()?->is_ta_enabled ?? false,
            // Each way a checkout can be discounted has its own permission,
            // enforced server-side at checkout (completeCheckout/holdSale) —
            // these flags only decide which controls the terminal renders.
            'canCartDiscount' => Auth::user()->hasPermissionTo('pos.cart_discount'),
            'canLineDiscount' => Auth::user()->hasPermissionTo('pos.line_discount'),
            // Whether discounts are held to the Cashier Discount Limit of the
            // goods (each lot's `limit_price` below). The Minimum Selling Price
            // remains server-side; keyboard billing separately shows only the
            // selected line's recorded lot or pool cost.
            'discountLimitsEnabled' => app(DiscountLimits::class)->enabled(),
            'canVoucher' => Auth::user()->hasPermissionTo('pos.voucher'),
            // "Issue voucher" at the till: null = not offered, 'password' =
            // after an Administrator approval password, 'direct' = no prompt
            // (see voucherIssueMode()). issueVoucher() re-checks all of it.
            'voucherIssueMode' => $this->voucherIssueMode(),
            'voucherTypes' => $this->voucherIssueMode() !== null ? $this->voucherTypesPayload() : [],
            // "Gift voucher" at the till: sell a printed gift voucher for the
            // amount the customer pays (checkGiftVoucher()).
            'giftVouchersEnabled' => app(PosSettings::class)->vouchersEnabled()
                && Auth::user()->hasPermissionTo('pos.checkout')
                && VoucherType::query()->active()->where('code', VoucherType::GIFT)->exists(),
            // "Voucher Cash" at the till (a school voucher bought back less
            // commission): null = not offered, else as voucherIssueMode.
            // encashVoucher() re-checks all of it.
            'voucherEncashMode' => $this->voucherEncashMode(),
            'encashableVoucherTypes' => $this->voucherEncashMode() !== null ? $this->encashableTypesPayload() : [],
            'canRedeemLoyalty' => Auth::user()->hasPermissionTo('pos.loyalty_redeem'),
            'canWithdrawCash' => Auth::user()->hasPermissionTo('pos_cash_movements.create'),
            // Taking a return at the till is the Returns module's own grant:
            // the terminal is another way into the same document, not a
            // second permission to keep in step with it.
            'canCreateReturns' => Auth::user()->hasPermissionTo('isms_returns.create'),
            // Users with any approval password permission bypass password prompts
            'hasApprovalPasswordAccess' => ApprovalPasswords::managesPasswords(Auth::user()),
            // Which steps at the till ask this cashier for a password: none
            // unless the business uses approval passwords (Master Control → POS),
            // and none for whoever manages them (ApprovalPasswords::asks()).
            // Only a UI affordance, like the prompts themselves.
            'approvalNeeded' => collect([
                ApprovalPasswords::POS_RETURN,
                ApprovalPasswords::POS_EXCHANGE_CASH_BACK,
                ApprovalPasswords::POS_HELD_SALE_DELETE,
                ApprovalPasswords::POS_QUICK_PRODUCT,
                ApprovalPasswords::POS_CASH_OUT,
                ApprovalPasswords::POS_STOCK_WITHDRAWAL,
                ApprovalPasswords::POS_VOUCHER_ISSUE,
                ApprovalPasswords::POS_VOUCHER_ENCASH,
                ApprovalPasswords::POS_PRICE_CHANGE,
                ApprovalPasswords::POS_TILL_MANAGEMENT,
            ])->mapWithKeys(fn (string $purpose): array => [
                $purpose => $purpose === ApprovalPasswords::POS_PRICE_CHANGE
                    ? app(ApprovalPasswords::class)->enabled()
                    : app(ApprovalPasswords::class)->asks($purpose),
            ])->all(),
            // Whether the lot picker may offer EVERY lot as pickable, not just
            // the next one to sell: the tenant's "Cashiers may pick any lot"
            // switch (Master Control -> POS, on by default), or this cashier's
            // own inventory_batches.override grant. Only a UI affordance -
            // checkout applies the same rule authoritatively (PosCheckoutService
            // and InvoiceService), whatever the payload claims.
            'canOverrideBatch' => app(PosSettings::class)->freeLotSelection()
                || Auth::user()->hasPermissionTo('inventory_batches.override'),
            'allowAmend' => app(PosSettings::class)->allowAmend(),
            'allowNegativeStock' => $allowNegativeStock,
            'lineAmountChangesQuantity' => app(PosSettings::class)->lineAmountChangesQuantity(),
            'costTrackingMode' => app(CostTracking::class)->mode(),
            'canMarkAsTa' => app(CurrentContext::class)->isTaEnabled()
                && Auth::user()?->hasPermissionTo('isms_ta.mark_as_ta'),
            'cashMovementsUrl' => CashMovementsReport::getUrl(),
            'tillsUrl' => TillResource::getUrl(),
            'cashMovementReasons' => CashMovementReason::where('is_active', true)->orderBy('sort_order')
                ->get(['id', 'name', 'requires_note'])->values()->all(),
            // Preset variance reasons for the till open/close dialogs —
            // dropdown first, "Other" reveals the detail textbox (see
            // ReasonOptions::tillVariance()).
            'tillVarianceReasons' => ReasonOptions::tillVariance(),
            // Every tender a tenant currently accepts — the toggleable
            // built-ins (cash/card/bank_transfer/cheque) plus any active
            // custom methods. CREDIT/OTHER are internal bookkeeping codes and
            // never appear here (see PaymentMethod::SYSTEM).
            'paymentMethods' => PaymentMethod::where('is_active', true)
                ->whereNotIn('code', PaymentMethod::SYSTEM)
                ->orderBy('sort_order')
                ->get(['code', 'name', 'requires_reference', 'requires_cheque_fields', 'fields'])
                ->map(fn (PaymentMethod $m) => [
                    'code' => $m->code,
                    'name' => $m->name,
                    'requires_reference' => $m->requires_reference,
                    'requires_cheque_fields' => $m->requires_cheque_fields,
                    'is_custom' => $m->isCustom(),
                    'fields' => $m->fields,
                ])
                ->values()->all(),
            // The branch's card machines: once there is one, a card tender
            // names the machine it was taken on (CardMachineService). Empty =
            // cards are taken as before, with nothing extra to ask.
            'cardMachines' => $branchId ? $this->cardMachinesPayload($branchId) : [],
            'heldSales' => $branchId ? $this->heldSalesPayload($branchId) : [],
            'walkinOnly' => app(PosSettings::class)->walkinOnly(),
            // Master Control → POS → "Allow credit sales". Off, every sale is
            // paid in full; on, a selected customer may leave a balance within
            // their own credit rules (see customerContext()'s `till_credit`).
            'creditSalesEnabled' => app(PosSettings::class)->creditSalesEnabled(),
            // Master-control feature switches: when off, the terminal must not
            // render the voucher / loyalty-redemption UI at all (the checkout
            // payload is also rejected server-side in completeCheckout()).
            'loyaltyEnabled' => app(PosSettings::class)->loyaltyEnabled(),
            'vouchersEnabled' => app(PosSettings::class)->vouchersEnabled(),
            // Same rule again: while off there is no "unlisted item" control
            // anywhere on the terminal, and completeCheckout()/holdSale()
            // refuse an unlisted line in the payload.
            'unlistedEnabled' => $unlistedEnabled,
            // The unit list the unlisted-item builder picks from. An unlisted
            // line has no product to inherit a base unit from, so the operator
            // says whether "2" meant two pieces or two kilos — it is the only
            // thing on the line that makes the quantity mean anything.
            'unitOptions' => UnitOfMeasure::terminalOptions(),
            // Unlisted item codes ("*1", "*2", …, Master Data → Unlisted Item
            // Codes): typed in the search box, one opens the unlisted item
            // builder already filled in from its code. None while the feature
            // is off, so a code can never sneak an unlisted line past it.
            'unlistedCodes' => $unlistedEnabled ? $this->unlistedCodesPayload() : [],
            // The category tree the same builder files an unlisted line under:
            // a main category and, optionally, one of its sub categories. Both
            // are optional, so the builder opens with neither picked. Also used
            // by the quick product creation dialog — always loaded so that
            // dialog can open regardless of the unlisted-items switch.
            'departmentOptions' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Department $d): array => ['id' => (int) $d->id, 'name' => (string) $d->name])->values()->all(),
            'categoryOptions' => MainCategory::terminalOptions(),
            // Category tree for unlisted form: departments → main categories → sub categories
            'unlistedCategoryTree' => $this->unlistedCategoryTree(),
            // Live cart-value rules ("Spend & Save"), highest threshold first —
            // the client previews the automatic rule discount from this same
            // server-side lookup, and InvoiceService::create() re-evaluates it
            // authoritatively at checkout, so the terminal can show the gross
            // discount but never smuggle one.
            'cartRules' => $this->cartRulesPayload(),
            // Same rule: while off, no VAT row anywhere in the cart/receipt
            // preview, and completeCheckout()/holdSale() zero it regardless of
            // what the payload claims.
            'vatEnabled' => app(VatSettings::class)->enabled(),
            // The tenant's configured business name (Master Control → Invoice →
            // Business name, falling back to the branding app name and then the
            // platform default) — the terminal brands itself with this instead
            // of the system name.
            'businessName' => app(PosSettings::class)->businessName(),
            // The namespace shop-printed labels live in. The terminal uses it
            // to tell "this is one of our own labels, ask the server" from
            // "this is a product SKU, match it client-side" — without it every
            // unrecognised scan would cost a round-trip.
            'labelPrefix' => BarcodeLabel::CODE_PREFIX,
            // Money on the customer-facing display is formatted from the same
            // symbol every print and money column uses, so the shopper's
            // screen can never disagree with the receipt in their hand.
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            // ── Customer-facing second display (Master Control → POS).
            // `customerDisplayEnabled` decides whether the toolbar launcher
            // exists at all; `customerDisplayNumpad` whether that screen draws
            // the loyalty keypad. The terminal re-reads the keypad flag when a
            // display asks it to look a number up, so a display window left
            // open from before the switch was turned off cannot keep
            // resolving customers.
            'customerDisplayEnabled' => app(PosSettings::class)->customerDisplayEnabled(),
            'customerDisplayNumpad' => app(PosSettings::class)->customerDisplayNumpadEnabled(),
            'customerDisplayUrl' => app(PosSettings::class)->customerDisplayEnabled()
                ? route('pos.customer-display')
                : null,
            // The layout a till opens in (Master Control → POS → "Default
            // terminal layout"): 'touch' or 'keyboard'. A till's own switch
            // overrides it until this default changes — see kbStartingMode()
            // in resources/views/filament/pos/keyboard/script.blade.php.
            'defaultLayout' => app(PosSettings::class)->defaultLayout(),
            'defaultLayoutChangedAt' => app(PosSettings::class)->defaultLayoutChangedAt(),
            // Whether the touch layout's checkout sheet has its amount keypad
            // and the column beside the sale it needs, or is the one narrow
            // column (Master Control → POS → "Checkout keypad"). Read by the
            // view's Blade, not by Alpine: it shapes the sheet's markup.
            'checkoutKeypad' => app(PosSettings::class)->checkoutKeypad(),
            // Keyboard billing either requires cashiers to type cash received
            // or pre-fills the exact balance, as set in Master Control → POS.
            'cashReceivedConfirmationRequired' => app(PosSettings::class)->requireCashReceivedConfirmation(),
            // Where this terminal keeps its unfinished cart in the browser
            // (see the view's restoreDraft()). Per branch — the cart's lots,
            // prices and stock only mean something at the branch they were
            // rung up at — and absent until one is chosen, since nothing can be
            // rung up before then.
            'draftKey' => $branchId ? DraftKey::for('pos.cart', $branchId) : null,
            'amending' => session()->has('pos_amended_from_invoice_id'),
            'pendingAmendmentId' => session('pos_amended_from_invoice_id') ? (int) session('pos_amended_from_invoice_id') : null,
            // ── Instant checkout. A sale paid in cash, card, bank transfer or
            // cheque completes on the spot and is sent to the server in the
            // background (VellixOutbox). These are what the terminal needs to
            // do that, and to hand the customer a provisional receipt when the
            // server cannot be reached.
            'cashierName' => Auth::user()->name,
            // Null until a branch is chosen: nothing can be rung up before then.
            'receiptLetterhead' => $branchId ? ProvisionalReceipt::letterhead($branchId) : null,
            'receiptNumbers' => $this->receiptNumbersFor($activeSession?->till_id),
            // "Send to POS" on a quotation lands here with its held sale, which
            // the terminal opens straight into an empty cart (resumeSale()).
            'resumeHeldSaleId' => request()->integer('resume_held') ?: null,
        ];
    }

    /**
     * Every department with its main categories and theirs, whatever their
     * status. Three queries however many categories there are.
     *
     * @return array<int, array<string, mixed>>
     */
    private function unlistedCategoryTree(): array
    {
        $option = fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name];
        $subs = SubCategory::query()->orderBy('name')->toBase()->get(['id', 'name', 'main_category_id'])->groupBy('main_category_id');
        $mains = MainCategory::query()->orderBy('name')->toBase()->get(['id', 'name', 'department_id'])->groupBy('department_id');

        return Department::query()->where('is_active', true)->orderBy('name')->toBase()->get(['id', 'name'])
            ->map(fn (object $department): array => $option($department) + [
                'main_categories' => ($mains[$department->id] ?? collect())
                    ->map(fn (object $main): array => $option($main) + [
                        'sub_categories' => ($subs[$main->id] ?? collect())->map($option)->values()->all(),
                    ])
                    ->values()->all(),
            ])
            ->values()->all();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Keeping an open terminal current
    // ─────────────────────────────────────────────────────────────────────

    /**
     * What the terminal reads once with the page and is sent again when it
     * changes: its own name for it => its name in getViewData(). Left out is
     * what belongs to this device or shift (the till, its session, balances and
     * receipt numbers) and what shapes the markup itself.
     */
    private const LIVE = [
        'bundles' => 'bundles', 'employees' => 'employees', 'serverPaymentMethods' => 'paymentMethods',
        'serverCardMachines' => 'cardMachines', 'cashMovementReasons' => 'cashMovementReasons',
        'tillVarianceReasons' => 'tillVarianceReasons', 'voucherIssueMode' => 'voucherIssueMode',
        'voucherTypes' => 'voucherTypes', 'voucherEncashMode' => 'voucherEncashMode',
        'encashableVoucherTypes' => 'encashableVoucherTypes', 'unlistedCodes' => 'unlistedCodes',
        'unitOptions' => 'unitOptions', 'departmentOptions' => 'departmentOptions',
        'categoryOptions' => 'categoryOptions', 'departments' => 'departments',
        'departmentMapping' => 'departmentMapping', 'unlistedCategoryTree' => 'unlistedCategoryTree',
        'cartRules' => 'cartRules', 'canCartDiscount' => 'canCartDiscount', 'canLineDiscount' => 'canLineDiscount',
        'discountLimitsEnabled' => 'discountLimitsEnabled', 'canVoucher' => 'canVoucher',
        'canRedeemLoyalty' => 'canRedeemLoyalty', 'canCheckout' => 'canCheckout',
        'canEditUnitPrice' => 'canEditUnitPrice', 'canWithdrawCash' => 'canWithdrawCash',
        'canCreateReturns' => 'canCreateReturns', 'canOverrideBatch' => 'canOverrideBatch',
        'allowAmend' => 'allowAmend', 'tenantAllowNegativeStock' => 'allowNegativeStock',
        'lineAmountChangesQuantity' => 'lineAmountChangesQuantity', 'walkinOnly' => 'walkinOnly',
        'loyaltyEnabled' => 'loyaltyEnabled', 'vouchersEnabled' => 'vouchersEnabled',
        'giftVouchersEnabled' => 'giftVouchersEnabled', 'creditSalesEnabled' => 'creditSalesEnabled',
        'unlistedEnabled' => 'unlistedEnabled', 'vatEnabled' => 'vatEnabled', 'businessName' => 'businessName',
        'cashReceivedConfirmationRequired' => 'cashReceivedConfirmationRequired',
        'hasApprovalPasswordAccess' => 'hasApprovalPasswordAccess', 'approvalNeeded' => 'approvalNeeded',
        'receiptLetterhead' => 'receiptLetterhead',
    ];

    /**
     * Where this page's copy of everything but the catalogue stands, so the
     * terminal's first question is about what changed after it.
     *
     * @return array<string, string>
     */
    private function updatesStart(int $branchId): array
    {
        $changes = app(TerminalChanges::class);

        return [
            'page_cursor' => $changes->cursor(),
            'page_signature' => $changes->pageSignature($branchId),
            'held_signature' => $changes->heldSignature($branchId),
        ];
    }

    /**
     * The catalogue for a terminal that has none (or one that no longer
     * holds), and for one that does, only what changed since it last asked:
     * products with their stock, lots and prices, deals, customers, sales on
     * hold, and whatever else the page was opened with. Asked every few seconds
     * by every open till, through PosUpdatesController.
     *
     * @param  array<string, mixed>  $known  what the terminal has, as the last answer gave it
     * @return array<string, mixed>
     */
    #[Renderless]
    public function terminalUpdates(array $known = []): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.access') ?? false, 403);

        $branchId = (int) ($known['branch_id'] ?? 0);
        $session = $this->resolveActiveSession();
        abort_unless($branchId > 0 && ($session?->branch_id === $branchId || app(CurrentContext::class)->canAccessBranch($branchId)), 403);
        $this->bindContextToBranch($branchId);

        $changes = app(TerminalChanges::class);
        // Before anything is read, so nothing written meanwhile falls between
        // this answer and the next question.
        $answer = ['cursor' => $changes->cursor(), 'catalog_signature' => $changes->catalogSignature($branchId)];

        $cursor = $changes->usableCursor($known['cursor'] ?? null);
        $changed = $cursor !== null && ($known['catalog_signature'] ?? null) === $answer['catalog_signature']
            ? $changes->products($branchId, $cursor, (array) ($known['seen'] ?? []))
            : null;

        if ($changed === null) {
            $catalog = $this->productsPayload($branchId);
            $answer += [
                'full' => true,
                'products' => $catalog['normal'],
                'packaging' => $catalog['packaging'],
                'seen' => (object) ($changes->products($branchId, $answer['cursor'], [])['seen'] ?? []),
            ];
        } else {
            $answer['seen'] = (object) $changed['seen'];
            // And those it asks about by name: sold here, and posted since.
            $ids = array_values(array_unique([...$changed['ids'], ...array_map('intval', array_slice((array) ($known['recheck'] ?? []), 0, 500))]));

            if ($ids !== []) {
                $catalog = $this->productsPayload($branchId, null, $ids);
                $answer += [
                    'products' => $catalog['normal'],
                    'packaging' => $catalog['packaging'],
                    // Switched off or deleted.
                    'removed' => array_values(array_diff($ids, array_column($catalog['normal'], 'id'), array_column($catalog['packaging'], 'id'))),
                ];
            }
        }

        // A deal starts and ends by the clock, without its products changing.
        $deals = app(DealService::class);
        $running = $deals->activeDeals();
        $answer['deals_version'] = $deals->version($running);
        if (($known['deals_version'] ?? null) !== $answer['deals_version']) {
            $covered = $deals->productIdsByDeal($running);
            $answer['deals'] = $running->map(fn (Deal $deal): array => $deals->forTerminal($deal) + ['products' => $covered[(int) $deal->id]])->values()->all();
        }

        $since = $changes->usableCursor($known['page_cursor'] ?? null) ?? $answer['cursor'];
        $customers = $changes->customers($since, $known['customers_seen'] ?? null);
        $answer['customers_seen'] = $known['customers_seen'] ?? null;
        if ($customers !== null) {
            $answer['customers_seen'] = $customers['seen'];
            $answer['customers'] = ['rows' => $customers['rows'], 'removed' => $customers['removed']];
        }

        $answer['held_signature'] = $changes->heldSignature($branchId);
        if (($known['held_signature'] ?? null) !== $answer['held_signature']) {
            $answer['held'] = $this->heldSalesPayload($branchId);
        }

        $answer['page_signature'] = $changes->pageSignature($branchId);
        if (($known['page_signature'] ?? null) !== $answer['page_signature']) {
            $data = $this->getViewData();
            $page = array_map(fn (string $name): mixed => $data[$name], self::LIVE);
            $answer['page_hash'] = md5((string) json_encode($page));
            if (($known['page_hash'] ?? null) !== $answer['page_hash']) {
                $answer['page'] = $page;
            }
        }

        return $answer;
    }

    /**
     * The open shift as the terminal holds it (`activeSession`). One shape for
     * the page load, opening a till and connecting to a till whose shift is
     * already open, so the three can never disagree.
     *
     * @return array<string, mixed>
     */
    protected function sessionPayload(PosSession $session): array
    {
        $session->loadMissing(['till.branch', 'openedBy']);

        return [
            'id' => $session->id,
            'till_id' => $session->till_id,
            'till_name' => $session->till?->name,
            'branch_id' => $session->branch_id,
            'branch_name' => $session->till?->branch?->name,
            'opening_balance' => TillCash::normalOnly()
                ? app(CashMovementService::class)->normalOpeningBalance($session)
                : (float) $session->opening_balance,
            'opened_at' => $session->opened_at?->toIso8601String(),
            'opened_by' => $session->openedBy?->name,
            'cashier_closed' => $session->cashier_closed_at !== null,
            // The drawer balance only for someone allowed to see it (TillCash).
            'expected_cash' => TillCash::expectedFor($session),
        ];
    }

    /**
     * The highest receipt number the server already holds for this till, per
     * month ({ "T32611": 41 }). A till numbers its own receipts; this lets a
     * different PC taking the till over carry on from there instead of
     * starting again at 1.
     *
     * @return array<string, int>
     */
    private function receiptNumbersFor(?int $tillId): array
    {
        if (! $tillId) {
            return [];
        }

        $highest = [];
        $prefix = 'T'.$tillId;

        QueuedSale::withoutGlobalScope(BranchScope::class)
            ->where('till_id', $tillId)
            ->where('received_at', '>=', now()->subDays(2))
            ->where('reference', 'like', $prefix.'%')
            ->pluck('reference')
            ->each(function (?string $reference) use (&$highest, $prefix): void {
                $ref = (string) $reference;
                if (! str_starts_with($ref, $prefix)) {
                    return;
                }
                $rest = substr($ref, strlen($prefix));
                if (preg_match('/^(\d{4})(\d+)$/', $rest, $m)) {
                    $highest[$prefix.$m[1]] = max($highest[$prefix.$m[1]] ?? 0, (int) $m[2]);
                }
            });

        return $highest;
    }

    /**
     * The sellable catalog in the one shape the terminal's cards use, split
     * into the ordinary grid and the packaging/add-ons strip. One query, one
     * mapping — a packaging product is a product, and the only thing that
     * makes it different here is which array it lands in.
     *
     * @param  string|null  $barcode  restricts the build to the single product
     *                                carrying this exact barcode (the
     *                                barcode-only lookup; see lookupBarcode())
     * @param  array<int, int>|null  $ids  restricts it to these products (those
     *                                     that changed; see terminalUpdates())
     * @return array{normal: array<int, array<string, mixed>>, packaging: array<int, array<string, mixed>>}
     */
    protected function productsPayload(?int $branchId, ?string $barcode = null, ?array $ids = null): array
    {
        $packagingCategoryId = MainCategory::packaging()?->id;
        $vatEnabled = app(VatSettings::class)->enabled();

        // Only the columns the payload below reads, and plain rows rather than
        // one hydrated model per product: on an 8,000-line catalogue `products.*`
        // plus Eloquent hydration was ~470ms of object construction for
        // attributes read once. Builder::toBase() applies global scopes before
        // dropping to the query builder, so tenant isolation is unchanged.
        $products = Product::where('is_active', true)
            ->when($barcode !== null, fn ($q) => $q->where('barcode', $barcode))
            ->when($ids !== null, fn ($q) => $q->whereIntegerInRaw('id', $ids))
            ->select([
                'id', 'name', 'sku', 'barcode', 'image_url', 'vat_rate',
                'is_batch_tracked', 'is_expiry_tracked',
                'main_category_id', 'sub_category_id', 'base_unit_id',
            ])
            ->with(['mainCategory:id,name,department:id,name'])
            ->withAvailableSerialCount($branchId)
            ->withStockFor($branchId)
            ->orderBy('name')
            ->toBase()
            ->get();

        // Plain rows skip the model's tracking overlay: lay Master Control's
        // locked shape (if any) over them, the till sells by what it says.
        app(ProductTrackingSettings::class)->overlay($products);

        // A tenant has a dozen categories and a handful of units — fetching
        // them whole and indexing by id costs three trivial queries and avoids
        // eager-loading a relation onto every product.
        [$mainNames, $subNames, $units] = $this->catalogLookups();

        $productIds = $products->pluck('id')->map(fn ($id) => (int) $id)->all();

        // The lot is the price owner. One query gives BOTH the card's
        // sellable-lot price range AND the front lot below: BatchService::priceRangesFor
        // and frontLotsPayload used to run two catalog-wide queries over an
        // identical row set (active, available > 0, priced), one of them a
        // GROUP BY, for numbers a single pass over the rows produces.
        // `price_min === price_max` reads as a single price.
        $lots = $branchId ? $this->sellableLotsByProduct($productIds, $branchId) : [];
        $unsellable = $branchId ? array_values(array_diff($productIds, array_keys($lots))) : [];
        $listPrices = $branchId ? $this->listPrices($unsellable, $branchId) : [];
        $listCosts = $branchId ? $this->lastCosts($unsellable, $branchId) : [];

        // The deal that applies to each product RIGHT NOW, keyed by product id
        // (lowest-id deal wins; same batched lookup DealService provides to
        // InvoiceService::create(), so the badge the cashier sees is exactly
        // the discount that will actually be charged).
        $dealsByProduct = app(DealService::class)->activeDealsForProducts($productIds);

        $mapped = $products
            ->map(function ($p) use ($vatEnabled, $lots, $listPrices, $listCosts, $dealsByProduct, $mainNames, $subNames, $units) {
                $id = (int) $p->id;
                $productLots = $lots[$id] ?? null;
                $deal = $dealsByProduct[$id] ?? null;

                return [
                    'id' => $id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    // The manufacturer's own barcode, when one is on file — a
                    // scan is matched against this first, then falls back to
                    // sku. See scanAdd() in the view. Absent (not empty string)
                    // when unset, so the client's === match never confuses "no
                    // barcode" with an empty scan.
                    'barcode' => $p->barcode,
                    'price_min' => $productLots['price_min'] ?? null,
                    'price_max' => $productLots['price_max'] ?? null,
                    'lot_count' => $productLots['lot_count'] ?? 0,
                    // What to show for a product nothing can be sold from here
                    // (sold out, below zero, never received). To read only:
                    // a sale is priced from a lot, so this never prices a line.
                    'list_price' => $listPrices[$id] ?? null,
                    'list_cost' => $listCosts[$id] ?? null,
                    'is_batch_tracked' => (bool) $p->is_batch_tracked,
                    // While VAT is off, the browser never even sees a rate — a
                    // product that had one set before the switch was flipped off
                    // must not leak into the cart display.
                    'vat_rate' => $vatEnabled ? (float) $p->vat_rate : 0.0,
                    // Resolved, not raw: the column holds a storage path, and on
                    // a cloud source the file is on the bucket host, not this
                    // origin.
                    'image_url' => Product::resolveStoredImage($p->image_url),
                    'department_id' => isset($p->mainCategory->department_id) ? (int) $p->mainCategory->department_id : null,
                    'department' => isset($p->mainCategory->department->name) ? $p->mainCategory->department->name : null,
                    'main_category_id' => $p->main_category_id === null ? null : (int) $p->main_category_id,
                    'main_category' => $mainNames[(int) $p->main_category_id] ?? null,
                    'sub_category' => $subNames[(int) $p->sub_category_id] ?? null,
                    'quantity' => (float) ($p->stock ?? 0),
                    'base_unit' => $units[(int) $p->base_unit_id] ?? null,
                    // The next lot to sell from, for the barcode path (see
                    // sellableLotsByProduct) — null when the product has no
                    // sellable lot (most likely no price on file).
                    'front_lot' => $productLots['front'] ?? null,
                    // Data-driven: whether serials are actually on file (batched
                    // via withCount in the query — never per-product).
                    'has_serials' => ($p->available_serials_count ?? 0) > 0,
                    'deal' => $deal ? app(DealService::class)->forTerminal($deal) : null,
                ];
            });

        $isPackaging = fn (array $p): bool => $packagingCategoryId !== null
            && $p['main_category_id'] === $packagingCategoryId;

        return [
            'normal' => $mapped->reject($isPackaging)
                ->sortByDesc(fn ($p) => $p['quantity'] > 0 ? 1 : 0)
                ->values()
                ->all(),
            // Grouped by subcategory in the strip, so order by that first and
            // keep the in-group ordering alphabetical rather than by stock.
            'packaging' => $mapped->filter($isPackaging)
                ->sortBy(fn ($p) => [$p['sub_category'] ?? '', $p['name']])
                ->values()
                ->all(),
        ];
    }

    /**
     * name-by-id maps for the two category levels, and the base-unit payload
     * by id — the three lookups the product cards need, fetched whole instead
     * of eager-loaded onto every product.
     *
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, array<string, mixed>>}
     */
    protected function catalogLookups(): array
    {
        $units = [];

        foreach (UnitOfMeasure::query()->toBase()->get(['id', 'code', 'name', 'is_fractional']) as $u) {
            $units[(int) $u->id] = [
                'code' => $u->code,
                'name' => $u->name,
                'is_fractional' => (bool) $u->is_fractional,
            ];
        }

        return [
            MainCategory::query()->toBase()->pluck('name', 'id')->all(),
            SubCategory::query()->toBase()->pluck('name', 'id')->all(),
            $units,
        ];
    }

    /**
     * Build a mapping of main category IDs to department names.
     * This allows filtering products by department even when the department
     * field isn't directly populated on the product.
     *
     * @return array<int, string> main_category_id => department_name
     */
    protected function departmentMapping(): array
    {
        return MainCategory::query()
            ->with('department:id,name')
            ->whereHas('department')
            ->get(['id', 'department_id'])
            ->mapWithKeys(fn ($cat) => [(int) $cat->id => $cat->department?->name ?? null])
            ->filter()
            ->all();
    }

    /**
     * Per product at this branch: the sellable-lot price range, the lot count,
     * and the FRONT (next-to-sell) lot — FEFO for expiry-tracked products
     * (soonest expiry first), FIFO for the rest (oldest receipt first).
     *
     * The front lot is what a barcode scan draws from without opening the lot
     * picker; manual clicks still pick their own consignment in the modal. It
     * is resolved here exactly as the server resolves it
     * (BatchService::frontLotId), so a scanned sale never trips the checkout's
     * "not the next lot to sell" override check.
     *
     * One query, one pass. The price range used to come from a second,
     * catalog-wide GROUP BY (BatchService::priceRangesFor) over an identical
     * row set — same branch, same active/available/priced filters — so it is
     * computed here instead. The per-product ordering happens in PHP because
     * each product orders by its own expiry flag, and it is a linear scan for
     * the single minimum rather than a sort: only the front lot is wanted.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{price_min: float, price_max: float, lot_count: int, front: array<string, mixed>}>
     */
    protected function sellableLotsByProduct(array $productIds, int $branchId): array
    {
        if ($productIds === []) {
            return [];
        }

        $allowNegativeStock = app(PosSettings::class)->allowNegativeStock();

        $rows = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->whereIn('product_id', $productIds)
            ->where('branch_id', $branchId)
            ->active()
            ->when(! $allowNegativeStock, fn ($query) => $query->where('available_quantity', '>', 0))
            ->whereNotNull('sale_price')
            // Of lots made in the same second the last one prices a pooled
            // product, here and in InvoiceService.
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'product_id', 'grn_id', 'internal_batch_number', 'sale_price', 'batch_cost', 'discount_limit_price', 'min_sale_price', 'expiry_date', 'available_quantity', 'created_at']);

        // A product never received here has no lot to show. Where the workspace
        // sells into negative stock it is offered at its item master price, on the
        // lot its first sale opens: `id` null and `is_new` until then.
        if ($allowNegativeStock) {
            $rows = $rows->concat($this->unopenedLotRows($productIds, $branchId));
        }
        $identity = fn (object $row): array => $row->id === null
            ? ['id' => null, 'is_new' => true]
            : ['id' => (int) $row->id];

        // Both tracking switches are needed here. Batch-tracked products use
        // FEFO/FIFO to select a physical lot. A non-batch product may still
        // have several physical rows after a transfer or in imported legacy
        // data, but presents one pool: newest price, combined quantity.
        $tracking = $rows->isEmpty()
            ? []
            : Product::query()
                ->whereIn('id', $rows->pluck('product_id')->unique()->all())
                ->toBase()
                ->get(['id', 'is_batch_tracked', 'is_expiry_tracked', 'markup_percentage'])
                ->keyBy('id');
        $tracking = collect($tracking);
        app(ProductTrackingSettings::class)->overlay($tracking);

        $limitOf = $this->discountLimitResolver($tracking, $branchId);
        $costTrackingEnabled = app(CostTracking::class)->enabled();
        $poolCosts = $costTrackingEnabled
            ? app(DiscountLimits::class)->poolCosts(
                $tracking->filter(fn (object $product): bool => ! $product->is_batch_tracked)
                    ->keys()->map(fn ($id): int => (int) $id)->all(),
                $branchId,
            )
            : [];
        // Sold out or below zero, there is no stock to average a cost over: what
        // the goods last cost stands in. Stock on hand of unknown cost stays unknown.
        $noStock = static fn (object $row): bool => $tracking->get((int) $row->product_id)?->is_batch_tracked
            ? $row->batch_cost === null && (float) $row->available_quantity <= 0
            : ! array_key_exists((int) $row->product_id, $poolCosts);
        $lastCosts = $this->lastCosts($rows->filter($noStock)->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(), $branchId);
        $costOf = static function (object $row) use ($tracking, $poolCosts, $costTrackingEnabled, $noStock, $lastCosts): ?float {
            if (! $costTrackingEnabled) {
                return null;
            }

            $productId = (int) $row->product_id;
            $product = $tracking[$productId] ?? null;
            $cost = match (true) {
                $noStock($row) => $lastCosts[$productId] ?? null,
                (bool) $product?->is_batch_tracked => $row->batch_cost,
                default => $poolCosts[$productId] ?? null,
            };

            return $cost !== null && is_numeric($cost) && is_finite((float) $cost) && (float) $cost >= 0
                ? (float) $cost
                : null;
        };
        // The Max. Cashier Discount the terminal takes off as the item is rung up.
        $maxDiscountOf = app(CashierMaxDiscount::class)->resolver($rows);
        $levelsOf = function (object $row) use ($limitOf, $maxDiscountOf): array {
            $limit = $limitOf($row);

            return ['limit_price' => $limit, 'max_discount' => $maxDiscountOf($row, $limit)];
        };

        $byProduct = [];

        foreach ($rows as $row) {
            $productId = (int) $row->product_id;
            $price = (float) $row->sale_price;
            $expiry = $row->expiry_date !== null ? substr((string) $row->expiry_date, 0, 10) : null;
            $created = strtotime((string) $row->created_at) ?: 0;

            if (isset($tracking[$productId]) && ! $tracking[$productId]->is_batch_tracked) {
                if (! isset($byProduct[$productId])) {
                    $byProduct[$productId] = [
                        'price_min' => $price,
                        'price_max' => $price,
                        'lot_count' => 1,
                        '_latest' => $created,
                        '_available' => (float) $row->available_quantity,
                        'front' => [
                            ...$identity($row),
                            'internal_batch_number' => $row->internal_batch_number,
                            'sale_price' => $price,
                            'cost_price' => $costOf($row),
                            ...$levelsOf($row),
                            'expiry_date' => $expiry,
                            'available_quantity' => 0.0,
                        ],
                    ];
                } else {
                    $bucket = &$byProduct[$productId];
                    $bucket['_available'] += (float) $row->available_quantity;

                    // The newest receipt owns the current unified price.
                    if ($created >= $bucket['_latest']) {
                        $bucket['price_min'] = $price;
                        $bucket['price_max'] = $price;
                        $bucket['_latest'] = $created;
                        $bucket['front'] = [
                            ...$identity($row),
                            'internal_batch_number' => $row->internal_batch_number,
                            'sale_price' => $price,
                            'cost_price' => $costOf($row),
                            ...$levelsOf($row),
                            'expiry_date' => $expiry,
                            'available_quantity' => 0.0,
                        ];
                    }

                    unset($bucket);
                }

                continue;
            }

            // FEFO sorts no-date lots last, then by expiry, then by receipt;
            // FIFO by receipt alone. Expressed as a comparable tuple so the
            // front lot is just the smallest one.
            $rank = isset($tracking[$productId]) && $tracking[$productId]->is_expiry_tracked
                ? [$expiry === null ? 1 : 0, $expiry === null ? PHP_INT_MAX : (strtotime($expiry) ?: 0), $created]
                : [0, 0, $created];

            if (! isset($byProduct[$productId])) {
                $byProduct[$productId] = [
                    'price_min' => $price,
                    'price_max' => $price,
                    'lot_count' => 1,
                    '_rank' => $rank,
                    'front' => null,
                ];
                $front = true;
            } else {
                $bucket = &$byProduct[$productId];
                $bucket['lot_count']++;

                if ($price < $bucket['price_min']) {
                    $bucket['price_min'] = $price;
                }

                if ($price > $bucket['price_max']) {
                    $bucket['price_max'] = $price;
                }

                $front = $rank < $bucket['_rank'];

                if ($front) {
                    $bucket['_rank'] = $rank;
                }

                unset($bucket);
            }

            if ($front) {
                $byProduct[$productId]['front'] = [
                    ...$identity($row),
                    'internal_batch_number' => $row->internal_batch_number,
                    'sale_price' => $price,
                    'cost_price' => $costOf($row),
                    ...$levelsOf($row),
                    'expiry_date' => $expiry,
                    'available_quantity' => (float) $row->available_quantity,
                ];
            }
        }

        foreach ($byProduct as &$bucket) {
            unset($bucket['_rank']);
            if (isset($bucket['_available'])) {
                $bucket['front']['available_quantity'] = $bucket['_available'];
                unset($bucket['_available'], $bucket['_latest']);
            }
        }

        return $byProduct;
    }

    /**
     * The price to show for products with no lot to sell from at the branch, by
     * product id: that of the last lot they had here (an active one first), else
     * the item master's. Products priced nowhere are left out.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    protected function listPrices(array $productIds, int $branchId): array
    {
        if ($productIds === []) {
            return [];
        }

        // Oldest first, active lots last: pluck() keeps the last row of a product.
        // Too many ids for one IN list are asked about as the whole branch.
        $prices = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('sale_price', '>', 0)
            ->when(count($productIds) <= 1000, fn ($query) => $query->whereIn('product_id', $productIds))
            ->orderByRaw('CASE WHEN status_id = ? THEN 1 ELSE 0 END', [Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE)])
            ->orderBy('created_at')
            ->orderBy('id')
            ->toBase()
            ->pluck('sale_price', 'product_id')
            ->map(fn (mixed $price): float => (float) $price)
            ->all();

        $unlotted = array_values(array_filter($productIds, fn (int $id): bool => ! isset($prices[$id])));

        return $prices + array_map(fn (array $price): float => $price['sale_price'], app(NegativeStockLots::class)->prices($unlotted));
    }

    /**
     * What products with no stock in hand at the branch last cost, by product id:
     * the cost of their last lot here that has one, else the item master's
     * Supplier Price. To show at the till only: a sale records its cost from the
     * stock it draws on ({@see InvoiceCostService}).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    protected function lastCosts(array $productIds, int $branchId): array
    {
        if ($productIds === [] || ! app(CostTracking::class)->enabled()) {
            return [];
        }

        // Too many ids for one IN list are asked about as the whole branch.
        $few = count($productIds) <= 1000;

        $lots = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)
            ->where('batch_cost', '>=', 0)
            ->when($few, fn ($query) => $query->whereIn('product_id', $productIds))
            ->orderBy('created_at')
            ->orderBy('id')
            ->toBase()
            ->pluck('batch_cost', 'product_id')
            ->all();

        $master = Product::query()
            ->leftJoin('product_suppliers', 'product_suppliers.product_id', '=', 'products.id')
            ->when($few, fn ($query) => $query->whereIn('products.id', $productIds))
            ->toBase()
            ->selectRaw('products.id, COALESCE(products.default_supplier_price, product_suppliers.supplier_price) AS cost')
            ->pluck('cost', 'id')
            ->all();

        $costs = [];
        foreach ($productIds as $id) {
            $cost = $lots[$id] ?? $master[$id] ?? null;

            if ($cost !== null && (float) $cost >= 0) {
                $costs[$id] = (float) $cost;
            }
        }

        return $costs;
    }

    /**
     * A lot row, shaped like the ones sellableLotsByProduct() reads, for each
     * product with no lot at all at the branch but a Selling Price in the
     * item master: the lot its first negative-stock sale will open
     * ({@see NegativeStockLots}), priced the same way.
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, object>
     */
    protected function unopenedLotRows(array $productIds, int $branchId): Collection
    {
        $lots = app(NegativeStockLots::class);

        return collect($lots->prices($lots->productsWithoutLots($productIds, $branchId)))
            ->map(fn (array $price, int $productId): object => (object) [
                'id' => null,
                'product_id' => $productId,
                'grn_id' => null,
                'internal_batch_number' => null,
                'sale_price' => $price['sale_price'],
                'batch_cost' => null,
                'discount_limit_price' => $price['discount_limit_price'],
                'min_sale_price' => null,
                'expiry_date' => null,
                'available_quantity' => 0,
                'created_at' => null,
            ])
            ->values();
    }

    /**
     * Works out the Cashier Discount Limit of a lot row, from what is already
     * loaded — the terminal's catalogue is thousands of them. Always null while
     * the workspace does not hold its tills to limits.
     *
     * @param  iterable<int, object>  $products  id => row with is_batch_tracked and markup_percentage
     * @return \Closure(object): ?float
     */
    private function discountLimitResolver(iterable $products, int $branchId): \Closure
    {
        $limits = app(DiscountLimits::class);

        if (! $limits->enabled()) {
            return fn (object $row): ?float => null;
        }

        $products = collect($products);
        // Every pool has a minimum to work out from its cost: no markup counts as
        // 0%. Entered costs have none: a Last Price only (DiscountLimits::levels()).
        $pooled = ! app(PriceSettings::class)->costCalculated() ? [] : $limits->poolCosts(
            $products->filter(fn (object $p): bool => ! $p->is_batch_tracked)->keys()->map(fn ($id): int => (int) $id)->all(),
            $branchId,
        );

        return function (object $row) use ($limits, $products, $pooled): ?float {
            $product = $products->get((int) $row->product_id);
            $cost = $product?->is_batch_tracked ? $row->batch_cost : ($pooled[(int) $row->product_id] ?? null);

            return $limits->levels($row->sale_price, $cost, $product?->markup_percentage, $row->discount_limit_price, $row->min_sale_price ?? null)->limit;
        };
    }

    private function limitPriceOf(StockBatch $lot): ?float
    {
        $limits = app(DiscountLimits::class);

        return $limits->enabled() ? $limits->forLot($lot)->limit : null;
    }

    /**
     * Puts each line of a held or amended sale at the price its lot has now,
     * which is what checkout charges, not the one from when it was rung up. A
     * price the cashier typed, or a quotation agreed, stays. So does one with
     * nothing left to price it from: checkout decides about that line.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function withCurrentPrices(array $items, int $branchId): array
    {
        $follows = fn (array $item): bool => ! empty($item['product_id']) && empty($item['product_bundle_id'])
            && empty($item['is_unlisted']) && empty($item['price_override']) && empty($item['quotation_item_id']);

        $followed = array_filter($items, $follows);
        // Models, not a `where('is_batch_tracked', false)`: whether a product is
        // pooled is what the workspace reads it as, which Master Control's
        // locked mode can set against the product's own column.
        $pooledIds = Product::query()
            ->whereKey(array_unique(array_column($followed, 'product_id')))
            ->get(['id', 'is_batch_tracked'])
            ->reject(fn (Product $product): bool => (bool) $product->is_batch_tracked)
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $pools = $this->sellableLotsByProduct($pooledIds, $branchId);
        $prices = StockBatch::query()->withoutGlobalScope(BranchScope::class)
            ->whereKey(array_filter(array_column($followed, 'stock_batch_id')))
            ->whereNotNull('sale_price')
            ->pluck('sale_price', 'id');

        return array_map(function (array $item) use ($follows, $pooledIds, $pools, $prices): array {
            if (! $follows($item)) {
                return $item;
            }

            if (in_array((int) $item['product_id'], $pooledIds, true)) {
                $front = $pools[(int) $item['product_id']]['front'] ?? null;

                return $front === null ? $item : ['unit_price' => (float) $front['sale_price'], 'stock_batch_id' => $front['id']] + $item;
            }

            $price = $prices[(int) ($item['stock_batch_id'] ?? 0)] ?? null;

            return $price === null ? $item : ['unit_price' => (float) $price] + $item;
        }, $items);
    }

    /**
     * Adds each restored line's Cashier Discount Limit to a held or amended
     * sale's cart, whose lots are not the ones the catalogue was sent with.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function withDiscountLimits(array $items): array
    {
        $limits = app(DiscountLimits::class);
        $lotIds = array_filter(array_column($items, 'stock_batch_id'));

        $lots = $limits->enabled() && $lotIds !== []
            ? StockBatch::query()->withoutGlobalScope(BranchScope::class)->whereKey($lotIds)->get()
            : collect();
        $levels = $lots->isEmpty() ? [] : $limits->forLots($lots);
        $maxDiscounts = $lots->isEmpty() ? [] : app(CashierMaxDiscount::class)->forLots($lots);

        return array_map(fn (array $item): array => $item + [
            'limit_price' => ($levels[(int) ($item['stock_batch_id'] ?? 0)] ?? null)?->limit,
            'max_discount' => $maxDiscounts[(int) ($item['stock_batch_id'] ?? 0)] ?? null,
        ], $items);
    }

    /**
     * The sellable bundle catalog. A bundle is sellable only when it is
     * switched on AND inside its date window — starts_at (inclusive, if set)
     * through ends_at (inclusive, if set). An inactive, expired, or
     * not-yet-started bundle is neither visible here nor (re-checked
     * authoritatively in InvoiceService::sellBundleLine) purchasable.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function bundlesPayload(?int $branchId): array
    {
        $today = now()->toDateString();

        return ProductBundle::where('is_active', true)
            ->availableAtBranch($branchId)
            ->where(function ($q) use ($today) {
                $q->whereNull('starts_at')->orWhereDate('starts_at', '<=', $today);
            })
            ->where(function ($q) use ($today) {
                $q->whereNull('ends_at')->orWhereDate('ends_at', '>=', $today);
            })
            ->with('items.product:id,name')
            ->get()
            ->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'sku' => $b->sku,
                'sale_price' => (float) $b->sale_price,
                'image_url' => $b->image_display_url,
                'components' => $b->items->map(fn ($i) => ['name' => $i->product?->name, 'quantity' => (float) $i->quantity])->values()->all(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function heldSalesPayload(?int $branchId): array
    {
        if (! $branchId) {
            return [];
        }

        $heldSales = HeldSale::where('branch_id', $branchId)
            ->where('status', 'held')
            ->with(['items', 'customer:id,business_name', 'creator:id,name'])
            ->orderByDesc('held_at')
            ->get();

        if ($heldSales->isEmpty()) {
            return [];
        }

        // Batch all deal/cart-rule lookups once for the whole list instead of
        // per-sale (previously N held sales = N deal queries + N cart-rule queries).
        $allProductIds = $heldSales->flatMap(fn (HeldSale $sale) => $sale->items->pluck('product_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $dealsByProduct = app(DealService::class)->activeDealsForProducts($allProductIds);
        $vatEnabled = app(VatSettings::class)->enabled();
        $cartRules = app(CartDiscountService::class)->activeRules();

        return $heldSales
            ->map(fn (HeldSale $sale) => $this->heldSaleSummary($sale, $dealsByProduct, $vatEnabled, $cartRules))
            ->values()
            ->all();
    }

    /**
     * Same shape a held sale takes in heldSalesPayload()'s list — also used
     * by holdSale() to hand the freshly-created row straight back to the
     * client, so it can append to the held list locally instead of
     * re-fetching the whole page.
     *
     * @param  array<int, Deal>  $dealsByProduct
     * @param  Collection<int, CartDiscount>|null  $cartRules
     * @return array<string, mixed>
     */
    private function heldSaleSummary(HeldSale $sale, ?array $dealsByProduct = null, ?bool $vatEnabled = null, $cartRules = null): array
    {
        // One batched deal lookup per sale when called standalone (holdSale),
        // or reuse the pre-fetched map when called from heldSalesPayload().
        $dealsByProduct ??= app(DealService::class)->activeDealsForProducts(
            $sale->items->pluck('product_id')->filter()->unique()->values()->all(),
        );

        // A quotation sent to the till sells at its quoted prices, with no
        // deal and no "Spend & Save" (InvoiceService::createForQuotation()).
        $quotationNumber = str_starts_with((string) $sale->note, 'Quotation ') ? substr((string) $sale->note, 10) : null;

        $netEstimate = $sale->items->sum(function ($item) use ($dealsByProduct, $quotationNumber) {
            $gross = (float) $item->quantity * (float) $item->unit_price;
            $value = (float) $item->discount_value;
            if ($item->discount_type && $value > 0 && $gross > 0) {
                $discount = $item->discount_type === 'percentage' ? $gross * ($value / 100) : $value * (float) $item->quantity;
                $gross -= min(max($discount, 0), $gross);
            }
            if ($item->product_id && $quotationNumber === null) {
                $deal = $dealsByProduct[(int) $item->product_id] ?? null;
                if ($deal) {
                    $gross -= app(DealService::class)->computeDiscount($deal, (float) $item->quantity * (float) $item->unit_price, (float) $item->quantity);
                }
            }

            return max($gross, 0);
        });

        // Same eligible base the engine evaluates rules against
        // (net subtotal + VAT), so a held sale's threshold reads correctly
        // even when VAT carries it over — display-only, like the rest of
        // this summary.
        $vatEnabled ??= app(VatSettings::class)->enabled();
        $vatEstimate = $vatEnabled
            ? $sale->items->sum(fn ($item) => (float) $item->quantity * (float) $item->unit_price * ((float) ($item->vat_rate ?? 0) / 100))
            : 0.0;
        if ($quotationNumber !== null) {
            $cartRule = null;
            $cartRuleDiscount = 0.0;
        } elseif ($cartRules !== null) {
            $eligible = $netEstimate + $vatEstimate;
            $cartRule = null;
            foreach ($cartRules as $rule) {
                if ($eligible >= (float) $rule->min_cart_value) {
                    $cartRule = $rule;
                    break;
                }
            }
            $cartRuleDiscount = $cartRule ? app(CartDiscountService::class)->computeDiscount($cartRule, $eligible) : 0.0;
        } else {
            $cartRule = app(CartDiscountService::class)->bestRule($netEstimate + $vatEstimate);
            $cartRuleDiscount = $cartRule ? app(CartDiscountService::class)->computeDiscount($cartRule, $netEstimate + $vatEstimate) : 0.0;
        }

        return [
            'id' => $sale->id,
            'reference' => $sale->reference,
            'item_count' => (float) $sale->items->sum('quantity'),
            // Display-only estimate (gross minus each line's own discount and
            // any live deal on the line's product); the authoritative total is
            // recomputed by InvoiceService when the sale is actually resumed
            // and checked out.
            'total' => round(max(0, $netEstimate - $cartRuleDiscount), 2),
            'cart_rule_discount' => $cartRuleDiscount > 0 ? round($cartRuleDiscount, 2) : 0.0,
            'cart_rule_name' => $cartRule?->name,
            'customer_name' => $sale->customer?->business_name,
            // A quotation sent to the till (QuotationService::sendToPos()).
            'quotation_number' => $quotationNumber,
            'held_at' => $sale->held_at->toIso8601String(),
            'cashier_name' => $sale->creator?->name,
            // A held exchange, so the list can say so: the sale the goods came
            // back from and the credit they give against this bill.
            'exchange' => ! empty($sale->exchange['invoice_id']) ? [
                'invoice_number' => $sale->exchange['invoice_number'] ?? null,
                'amount' => round((float) ($sale->exchange['amount'] ?? 0), 2),
                'items' => (float) collect($sale->exchange['lines'] ?? [])->sum('quantity'),
            ] : null,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Customer-dependent lookups (deferred in the source behind Inertia
    // partial reloads; here they are explicit round-trips the client makes
    // only when a customer is actually selected).
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Every pure-read lookup on this page is `#[Renderless]`, and that is a
     * performance requirement, not a micro-optimisation.
     *
     * A Filament page renders through `BasePage::render()`, which calls
     * `getViewData()`. Livewire re-renders the component after *every*
     * `$wire.method()` call, so without this attribute a lookup that runs one
     * indexed query also rebuilds the entire terminal payload — the whole
     * product catalogue with its stock, price ranges, front lots and deals,
     * every bundle, every active customer, the held sales, the tender list,
     * the settings — then re-renders a ~3,500-line Blade view and ships the
     * resulting HTML back. That made clicking a product card feel like a page
     * load.
     *
     * And all of it was waste: the terminal's root carries `wire:ignore`, so
     * Livewire's morph never touches the Alpine subtree the cashier is looking
     * at. Nothing on this page is refreshed BY a re-render — the mutating
     * actions either return their new state to Alpine (completeCheckout, which
     * then ages the cart's stock client-side rather than paying for a reload)
     * or force a real navigation (chooseBranch, assignTill, startSession,
     * closeSession). So renderless is safe here for the same reason it is
     * valuable: the HTML was never read.
     *
     * Keep that in mind before dropping the attribute onto a *writing* action:
     * the reason to leave those alone is not the render, it is that they carry
     * side effects (uploads, `$this->dispatch`, Filament notifications) whose
     * plumbing is easier to reason about on the normal path.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function customerContext(?int $customerId): array
    {
        $loyaltyProgram = app(PosSettings::class)->loyaltyEnabled()
            ? app(LoyaltyService::class)->activeProgram()
            : null;

        $loyaltyBalance = ($loyaltyProgram && $customerId)
            ? CustomerLoyaltyBalance::with('tier')
                ->where('customer_id', $customerId)
                ->where('program_id', $loyaltyProgram->id)
                ->first()
            : null;

        return [
            // `amount` is what the terminal may still spend from each note, not
            // its face value: a note part-used on an earlier sale stays issued
            // and must be offered at what is LEFT on it. `face_amount` and
            // `applied_amount` ride along so the cashier can see the note's
            // history rather than just a number that shrank.
            'credit_notes' => $customerId
                ? CreditNote::where('customer_id', $customerId)
                    ->spendable()
                    ->orderBy('id')
                    ->get()
                    ->map(fn (CreditNote $cn): array => [
                        'id' => $cn->id,
                        'cn_number' => $cn->cn_number,
                        'amount' => $cn->remainingAmount(),
                        'face_amount' => (float) $cn->amount,
                        'applied_amount' => (float) $cn->applied_amount,
                    ])
                    ->all()
                : [],
            'credit_balance' => $customerId && ($customer = Customer::find($customerId))
                ? app(CustomerCreditService::class)->balance($customer)
                : 0.0,
            'loyalty_program' => $loyaltyProgram ? [
                'redemption_rate' => (float) $loyaltyProgram->redemption_rate,
                'minimum_points_to_redeem' => (float) $loyaltyProgram->minimum_points_to_redeem,
                'earn_trigger' => $loyaltyProgram->earn_trigger,
            ] : null,
            'loyalty_balance' => $loyaltyBalance ? (float) $loyaltyBalance->points_balance : 0.0,
            // Greeting furniture for the customer-facing display — "Hi Nimal,
            // Gold member, 1,240 points". Never shown at the terminal, so it
            // is only ever read, never used to price anything.
            'loyalty_tier' => $loyaltyBalance?->tier?->name,
            'loyalty_tier_color' => $loyaltyBalance?->tier?->color,
            'loyalty_tier_multiplier' => $loyaltyBalance?->tier?->earn_multiplier ?? 1,
            'lifetime_points' => $loyaltyBalance ? (float) $loyaltyBalance->lifetime_points : 0.0,
            'loyalty_next_expiry' => $customerId && $loyaltyProgram
                ? [
                    'points' => app(LoyaltyService::class)->expiringWithin(Customer::find($customerId), 30),
                    'days' => 30,
                ]
                : null,
            'loyalty_earn' => $loyaltyProgram ? app(LoyaltyService::class)->earnConfig() : null,
            // Whether this customer may leave a balance on this sale, and how
            // much: "Allow credit sales" on, the customer's own "Allow credit
            // purchases" on, and room under their credit limit (null = none).
            'till_credit' => app(CustomerCreditLimitService::class)->tillCreditFor($customerId ? Customer::find($customerId) : null),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Checkout lookups (ported from StockLookupController + VoucherController
    // + PosController::storePaymentAttachment — the read-only endpoints behind
    // the serial picker, voucher preview, and the custom payment
    // method file upload)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Sellable lots of a product at a branch, grouped by the receipt that
     * created them, FEFO-first within each receipt. Drives the POS lot
     * picker: every sale is priced from the selected lot, so the operator
     * picks the consignment the customer's units come from.
     *
     * Opening-balance lots (backfilled by migration, or received on an
     * "opening stock" GRN) group under a pseudo-header.
     *
     * @return array<int, array{
     *   grn_number: string|null, confirmed_at: string|null, supplier: string|null,
     *   reference: string|null, note: string|null, lots: array<int, array<string, mixed>>
     * }>
     */
    #[Renderless]
    public function productLots(int $productId, ?int $branchId = null): array
    {
        $branchId ??= $this->resolveBranchId($this->resolveActiveSession());
        // A list endpoint: fail loudly rather than returning "no lots",
        // which would read as "this product is out of stock everywhere".
        abort_unless($branchId, 409, 'Select a branch to sell from first.');
        $this->bindContextToBranch($branchId);

        $product = Product::find($productId);
        if ($product && ! $product->is_batch_tracked) {
            // Non-batch products are a single unified pool — no lot picker,
            // price comes from the active unified lot / branch stock directly.
            return [];
        }

        $batches = app(BatchService::class)->sellableFor(
            $productId,
            $branchId,
            includeEmpty: app(PosSettings::class)->allowNegativeStock(),
        );

        $costTrackingEnabled = app(CostTracking::class)->enabled();
        $levels = app(DiscountLimits::class)->enabled() ? app(DiscountLimits::class)->forLots($batches) : [];
        $maxDiscounts = app(CashierMaxDiscount::class)->forLots($batches);
        $lastCost = $batches->contains(fn (StockBatch $lot): bool => $lot->batch_cost === null && (float) $lot->available_quantity <= 0)
            ? ($this->lastCosts([$productId], $branchId)[$productId] ?? null)
            : null;

        $grouped = [];
        $fefoFrontMarked = false;
        $sellOrder = 0;
        foreach ($batches as $batch) {
            $grn = $batch->grn;
            $key = $grn?->id ? 'grn-'.$grn->id : 'opening';

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'grn_number' => $grn?->grn_number,
                    'confirmed_at' => $grn?->confirmed_at?->toIso8601String(),
                    'supplier' => $grn?->supplier?->name,
                    'reference' => $grn?->reference,
                    'note' => $grn?->note,
                    'lots' => [],
                ];
            }

            // sellableFor() is sell-ordered (FEFO for expiry-tracked
            // products, FIFO otherwise), so the very first lot is the
            // "next to sell" — the modal's default; everything else needs
            // the override permission, enforced on the server too.
            $isFefoFront = ! $fefoFrontMarked;
            $fefoFrontMarked = true;

            $grouped[$key]['lots'][] = [
                'id' => $batch->id,
                'internal_batch_number' => $batch->internal_batch_number,
                'sale_price' => (float) $batch->sale_price,
                'limit_price' => ($levels[$batch->id] ?? null)?->limit,
                'max_discount' => $maxDiscounts[$batch->id] ?? null,
                'batch_cost' => $costTrackingEnabled && $batch->batch_cost !== null ? (float) $batch->batch_cost : null,
                'cost_price' => $costTrackingEnabled && $batch->batch_cost !== null && (float) $batch->batch_cost >= 0
                    ? (float) $batch->batch_cost
                    : ($batch->batch_cost === null && (float) $batch->available_quantity <= 0 ? $lastCost : null),
                'expiry_date' => $batch->expiry_date?->toDateString(),
                'manufacture_date' => $batch->manufacture_date?->toDateString(),
                'available_quantity' => (float) $batch->available_quantity,
                'status' => $batch->status?->name,
                'days_to_expiry' => $batch->expiry_date
                    ? (int) ceil(now()->startOfDay()->diffInDays($batch->expiry_date, false))
                    : null,
                'is_fefo_front' => $isFefoFront,
                // Position in the product's sell order across ALL groups (0 =
                // next to sell). Groups are listed by receipt, not by sell
                // order, so the terminal needs this to mark the next lot to
                // sell among the ones it still has stock to offer - the very
                // first lot may already be wholly on the cart by then.
                'sell_order' => $sellOrder++,
            ];
        }

        // Opening-balance lots (no receipt) float to the top as their own
        // group; receipt groups come in receipt order.
        uksort($grouped, fn ($a, $b) => $a === 'opening' ? -1 : ($b === 'opening' ? 1 : strcmp($a, $b)));

        return array_values($grouped);
    }

    /**
     * Available serial numbers for a product at a branch, optionally scoped
     * to one lot — a serial must come from the same consignment the cart
     * line is priced from, so the picker only offers that lot's serials.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Renderless]
    public function availableSerials(int $productId, ?int $branchId = null, ?int $batchId = null): array
    {
        $branchId ??= $this->resolveBranchId($this->resolveActiveSession());
        // A list endpoint: fail loudly rather than returning "no serials",
        // which would read as "this product has no stock anywhere".
        abort_unless($branchId, 409, 'Select a branch to sell from first.');
        $this->bindContextToBranch($branchId);

        return ProductSerial::query()
            ->where('product_id', $productId)
            ->available()
            ->inBranch($branchId)
            ->when($batchId, fn ($q) => $q->where('stock_batch_id', $batchId))
            ->orderBy('serial_number')
            ->get(['id', 'serial_number'])
            ->toArray();
    }

    /**
     * Turns a scanned shop-printed label into a finished cart line.
     *
     * This is the whole point of the label module: a manufacturer's barcode
     * identifies a product and leaves the cashier picking a lot, a serial and a
     * quantity by hand, so a scan is the *start* of the interaction. A label
     * minted in BarcodeLabelResource already carries all three, so this returns
     * everything the terminal needs and the scan IS the interaction.
     *
     * The terminal only calls this for codes in the label namespace
     * (BarcodeLabel::CODE_PREFIX), so an ordinary SKU scan stays a
     * zero-round-trip client-side match — see scanAdd() in the view.
     *
     * Renderless for the same reason every other lookup here is: the terminal's
     * root carries wire:ignore, so re-rendering the whole catalog behind a
     * one-row lookup is pure waste at the busiest moment there is.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function resolveScan(string $code, ?int $branchId = null): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.access'), 403);

        $branchId ??= $this->resolveBranchId($this->resolveActiveSession());

        if (! $branchId) {
            return ['ok' => false, 'message' => 'Select a branch to sell from first.'];
        }

        $this->bindContextToBranch($branchId);

        return app(BarcodeLabelService::class)->resolve($code, (int) $branchId);
    }

    /**
     * One product card by exact barcode — the barcode-only lookup.
     *
     * `products` is uniquely indexed on (tenant_id, barcode), so this is a
     * single index seek: its cost is the same whether the catalogue holds 200
     * products or 200,000, and it never loads, scans or serialises the
     * catalogue to answer.
     *
     * The terminal still matches an ordinary scan against the catalogue it
     * already holds, which costs no round-trip at all. This is what it falls
     * back to when that match misses — a product created or re-barcoded at
     * another till since this terminal loaded resolves here rather than
     * silently doing nothing.
     *
     * @return array{ok: bool, product: array<string, mixed>|null, message?: string}
     */
    #[Renderless]
    public function lookupBarcode(string $code, ?int $branchId = null): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.access'), 403);

        $branchId ??= $this->resolveBranchId($this->resolveActiveSession());

        if (! $branchId) {
            return ['ok' => false, 'product' => null, 'message' => 'Select a branch to sell from first.'];
        }

        $this->bindContextToBranch($branchId);

        $code = trim($code);

        if ($code === '') {
            return ['ok' => true, 'product' => null];
        }

        // Same builder, same card shape the grid already knows how to render —
        // scoped to the one product rather than the whole catalogue.
        $payload = $this->productsPayload((int) $branchId, $code);

        return [
            'ok' => true,
            'product' => $payload['normal'][0] ?? $payload['packaging'][0] ?? null,
        ];
    }

    /**
     * Live voucher validation for the checkout sheet — mirrors
     * VoucherController::preview(). The discount shown is a preview only;
     * InvoiceService recomputes everything authoritatively on submit.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function previewVoucher(string $code, ?int $customerId = null, ?int $branchId = null, float $cartTotal = 0): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);
        abort_unless(Auth::user()->hasPermissionTo('pos.voucher'), 403);

        if (! app(PosSettings::class)->vouchersEnabled()) {
            return ['ok' => false, 'message' => 'Vouchers are disabled for this workspace.'];
        }

        $branchId ??= $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'message' => 'Select a branch to sell from first.'];
        }

        try {
            $voucher = app(VoucherService::class)->validate(
                $code,
                $customerId,
                (int) $branchId,
                $cartTotal,
            );

            return $this->voucherPreviewPayload($voucher, $cartTotal);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** @return array<string, mixed> what the till applies a checked voucher from */
    private function voucherPreviewPayload(Voucher $voucher, float $cartTotal): array
    {
        return [
            'ok' => true,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'discount' => app(VoucherService::class)->computeDiscount($voucher, $cartTotal),
            // The rule itself, so the till keeps the discount right as the
            // cart changes after the voucher was checked — the same sums as
            // VoucherService::computeDiscount(). The server re-checks it
            // when the sale arrives.
            'rule' => [
                'type' => $voucher->isBalanceBased()
                    ? 'balance'
                    : ($voucher->discountType?->code === DiscountType::PERCENTAGE ? 'percentage' : 'fixed'),
                'value' => (float) $voucher->discount_value,
                'maximum' => $voucher->maximum_discount !== null ? (float) $voucher->maximum_discount : null,
                'balance' => $voucher->remaining_balance !== null ? (float) $voucher->remaining_balance : null,
                'minimum' => $voucher->minimum_purchase !== null ? (float) $voucher->minimum_purchase : null,
                // A gift voucher is spent once: what the bill does not use is lost.
                'single_use' => (bool) $voucher->type?->isGift(),
            ],
        ];
    }

    /**
     * Whether a printed gift voucher can be sold at this till: the "Gift
     * voucher" dialog asks before the voucher goes on the bill. The sale
     * checks it again, under lock (PosCheckoutService).
     *
     * @return array{ok: bool, code?: string, name?: string, errors?: array<int, string>}
     */
    #[Renderless]
    public function checkGiftVoucher(string $code): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);

        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $this->bindContextToBranch($branchId);

        try {
            $voucher = app(VoucherService::class)->giftForIssue($code, (int) $branchId);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // Its print run's values (else its type's), for the cashier to
        // confirm or change before it goes on the bill.
        return ['ok' => true, 'code' => $voucher->code, 'name' => $voucher->name, 'terms' => app(VoucherService::class)->giftTerms($voucher)];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Issuing a voucher on the spot at the till
    // ─────────────────────────────────────────────────────────────────────

    private const VOUCHER_ISSUE_APPROVAL = 'pos.voucher_issue_approval';

    /** How long an Administrator's approval to issue a voucher stays good. */
    private const VOUCHER_ISSUE_APPROVAL_MINUTES = 10;

    /**
     * Whether this cashier may issue a voucher at the till, and how:
     *  - null: not at all (vouchers off, no `pos.voucher`, or nobody to approve);
     *  - 'password': once an Administrator approval password is entered;
     *  - 'direct': no prompt — they manage approval passwords themselves (the
     *    approvers), or the business does not use approval passwords and they
     *    may create vouchers in the back office (`isms_vouchers.create`).
     */
    public function voucherIssueMode(): ?string
    {
        $user = Auth::user();

        if (! $user || ! app(PosSettings::class)->vouchersEnabled() || ! $user->hasPermissionTo('pos.voucher')) {
            return null;
        }

        $approvals = app(ApprovalPasswords::class);

        if ($approvals->enabled()) {
            return $approvals->asks(ApprovalPasswords::POS_VOUCHER_ISSUE, $user) ? 'password' : 'direct';
        }

        return $user->hasPermissionTo('isms_vouchers.create') ? 'direct' : null;
    }

    /** @return array<int, array<string, mixed>> the active voucher types and their defaults */
    private function voucherTypesPayload(): array
    {
        return VoucherType::query()->active()->with('discountType')->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (VoucherType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'description' => $type->description,
                'is_balance_based' => $type->is_balance_based,
                'discount_type' => $type->is_balance_based ? null : ($type->isPercentage() ? 'percentage' : 'fixed'),
                'value' => (float) $type->default_value,
                'maximum_discount' => $type->maximum_discount !== null ? (float) $type->maximum_discount : null,
                'minimum_purchase' => (float) $type->minimum_purchase,
                'usage_limit' => $type->usage_limit,
                'validity_days' => $type->validity_days,
            ])->values()->all();
    }

    /**
     * Checks the Administrator approval password for issuing a voucher. The
     * approval is held server-side (in the session, for this cashier, for a
     * few minutes) and spent by issueVoucher() — the till's word is not enough.
     *
     * @return array{ok: bool, errors?: array<int, string>}
     */
    #[Renderless]
    public function verifyVoucherIssueApproval(string $password): array
    {
        if ($this->voucherIssueMode() === null) {
            return ['ok' => false, 'errors' => ['You cannot issue vouchers at the till.']];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $approval = $approvals->approverFor(ApprovalPasswords::POS_VOUCHER_ISSUE, $password);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        if (! $approval) {
            return ['ok' => false, 'errors' => ['Invalid Administrator password.']];
        }

        $approvals->markUsed($approval);

        session()->put(self::VOUCHER_ISSUE_APPROVAL, [
            'cashier_id' => Auth::id(),
            'approver_id' => $approval->user_id,
            'approver' => $approval->user?->name,
            'category' => $approval->categoryLabel(),
            'at' => now()->getTimestamp(),
        ]);

        return ['ok' => true, 'approver' => $approval->user?->name];
    }

    /**
     * Issue a voucher from the till and hand it back checked against the cart
     * on screen, so the terminal applies it straight away. The voucher is only
     * kept if it is usable on this sale: anything that would make the checkout
     * refuse it (minimum purchase, branch, …) rolls the voucher back.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function issueVoucher(array $payload, ?int $customerId = null, float $cartTotal = 0): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);

        $mode = $this->voucherIssueMode();
        if ($mode === null) {
            return ['ok' => false, 'errors' => ['You cannot issue vouchers at the till.']];
        }

        $approval = null;
        if ($mode === 'password') {
            $approval = session()->get(self::VOUCHER_ISSUE_APPROVAL);
            $fresh = is_array($approval)
                && (int) ($approval['cashier_id'] ?? 0) === (int) Auth::id()
                && now()->getTimestamp() - (int) ($approval['at'] ?? 0) <= self::VOUCHER_ISSUE_APPROVAL_MINUTES * 60;

            if (! $fresh) {
                session()->forget(self::VOUCHER_ISSUE_APPROVAL);

                return ['ok' => false, 'approval_required' => true, 'errors' => ['Administrator approval is needed again. Enter the password.']];
            }
        }

        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $validator = Validator::make($payload, [
            'voucher_type_id' => ['required', 'integer', Rule::exists('voucher_types', 'id')->where('is_active', true)],
            'discount_type' => ['nullable', Rule::in([DiscountType::PERCENTAGE, DiscountType::FIXED])],
            'value' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'maximum_discount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'minimum_purchase' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'code' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'value.gt' => 'Enter the voucher amount.',
            'code.regex' => 'The code may only use letters, numbers, - and _.',
            'valid_until.after_or_equal' => 'The voucher cannot expire before today.',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $data = $validator->validated();
        $type = VoucherType::with('discountType')->findOrFail($data['voucher_type_id']);
        $isPercentage = ! $type->is_balance_based && ($data['discount_type'] ?? null) === DiscountType::PERCENTAGE;

        if ($isPercentage && (float) $data['value'] > 100) {
            return ['ok' => false, 'errors' => ['A percentage cannot be more than 100.']];
        }

        $code = filled($data['code'] ?? null) ? Str::upper(trim($data['code'])) : null;
        if ($code !== null && Voucher::withoutGlobalScope(NullableBranchScope::class)->withTrashed()->where('code', $code)->exists()) {
            return ['ok' => false, 'errors' => ["The code {$code} is already used by another voucher."]];
        }

        $this->bindContextToBranch($branchId);

        $approverNote = $approval
            ? 'approved by '.($approval['approver'] ?? 'an Administrator')
            : 'no approval needed';

        try {
            $result = DB::transaction(function () use ($type, $data, $isPercentage, $code, $branchId, $customerId, $cartTotal, $approverNote): array {
                $value = round((float) $data['value'], 2);
                $attributes = [
                    'name' => $type->name,
                    'voucher_type_id' => $type->id,
                    'discount_type_id' => $type->is_balance_based ? null : DiscountType::idOf($isPercentage ? DiscountType::PERCENTAGE : DiscountType::FIXED),
                    'discount_value' => $type->is_balance_based ? 0 : $value,
                    'initial_balance' => $type->is_balance_based ? $value : null,
                    'remaining_balance' => $type->is_balance_based ? $value : null,
                    'minimum_purchase' => (float) ($data['minimum_purchase'] ?? 0),
                    'maximum_discount' => $isPercentage && filled($data['maximum_discount'] ?? null) ? (float) $data['maximum_discount'] : null,
                    'usage_limit' => $data['usage_limit'] ?? null,
                    'is_partial_redemption' => $type->is_partial_redemption,
                    'is_stackable' => $type->is_stackable,
                    'is_active' => true,
                    'valid_from' => now()->startOfDay(),
                    'valid_until' => filled($data['valid_until'] ?? null) ? Carbon::parse($data['valid_until'])->endOfDay() : null,
                    'notes' => trim('Issued at the till by '.Auth::user()->name.' ('.$approverNote.').'.(filled($data['notes'] ?? null) ? ' '.$data['notes'] : '')),
                    'created_by' => Auth::id(),
                ];

                if ($code !== null) {
                    $attributes['code'] = $code;
                }

                $voucher = app(VoucherService::class)->generate($attributes);

                // It must work on the sale it was issued for: the same check
                // the voucher box runs, and that checkout runs again.
                $voucher = app(VoucherService::class)->validate($voucher->code, $customerId, $branchId, $cartTotal);

                return $this->voucherPreviewPayload($voucher->loadMissing('discountType'), $cartTotal);
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // One approval, one voucher.
        session()->forget(self::VOUCHER_ISSUE_APPROVAL);

        AuditLog::record('pos.voucher.issued', Voucher::where('code', $result['code'])->first(), [
            'code' => $result['code'],
            'type' => $type->name,
            'value' => (string) $data['value'],
            'cashier' => Auth::user()->name,
            'approver' => $approval['approver'] ?? null,
            'approver_id' => $approval['approver_id'] ?? null,
            'approval_category' => $approval['category'] ?? null,
        ]);

        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Cashing a voucher out at the till (e.g. a government school voucher)
    // ─────────────────────────────────────────────────────────────────────

    private const VOUCHER_ENCASH_APPROVAL = 'pos.voucher_encash_approval';

    /**
     * Whether this cashier may cash vouchers out at the till, and how:
     * null = not at all (vouchers off, or no `pos.voucher_encash`);
     * 'password' = once an Administrator approval password is entered;
     * 'direct' = no prompt.
     */
    public function voucherEncashMode(): ?string
    {
        $user = Auth::user();

        if (! $user || ! app(PosSettings::class)->vouchersEnabled() || ! $user->hasPermissionTo('pos.voucher_encash')) {
            return null;
        }

        return app(ApprovalPasswords::class)->asks(ApprovalPasswords::POS_VOUCHER_ENCASH, $user) ? 'password' : 'direct';
    }

    /** @return array<int, array<string, mixed>> the types a voucher can be cashed out as */
    private function encashableTypesPayload(): array
    {
        $symbol = app(CurrentContext::class)->currencySymbol();

        return VoucherType::query()->encashable()->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (VoucherType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'value' => (float) $type->default_value,
                'commission_type' => $type->encashment_commission_type,
                'commission_rate' => (float) $type->encashment_commission_value,
                'commission_label' => $type->describeCommission($symbol),
            ])->values()->all();
    }

    /**
     * Checks the Administrator approval password for cashing a voucher out;
     * held server-side for this cashier for a few minutes and spent by
     * encashVoucher(), like the voucher-issue approval.
     *
     * @return array{ok: bool, errors?: array<int, string>, approver?: ?string}
     */
    #[Renderless]
    public function verifyVoucherEncashApproval(string $password): array
    {
        if ($this->voucherEncashMode() === null) {
            return ['ok' => false, 'errors' => ['You cannot cash out vouchers at the till.']];
        }

        $approvals = app(ApprovalPasswords::class);

        try {
            $approval = $approvals->approverFor(ApprovalPasswords::POS_VOUCHER_ENCASH, $password);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        if (! $approval) {
            return ['ok' => false, 'errors' => ['Invalid Administrator password.']];
        }

        $approvals->markUsed($approval);

        session()->put(self::VOUCHER_ENCASH_APPROVAL, [
            'cashier_id' => Auth::id(),
            'approver_id' => $approval->user_id,
            'approver' => $approval->user?->name,
            'category' => $approval->categoryLabel(),
            'at' => now()->getTimestamp(),
        ]);

        return ['ok' => true, 'approver' => $approval->user?->name];
    }

    /**
     * Looks a voucher code up for cashing out: what it is worth, the
     * commission kept and the cash to pay. A code the business has never
     * seen (a government voucher, say) comes back `found: false`, and the
     * cashier registers it by picking its type and value.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function lookupVoucherForEncash(string $code): array
    {
        if ($this->voucherEncashMode() === null) {
            return ['ok' => false, 'errors' => ['You cannot cash out vouchers at the till.']];
        }

        $code = VoucherService::normaliseCode($code);
        if ($code === null) {
            return ['ok' => false, 'errors' => ['Enter the voucher code.']];
        }

        $voucher = Voucher::withoutGlobalScope(NullableBranchScope::class)->with('type', 'status')->where('code', $code)->first();

        if (! $voucher) {
            return ['ok' => true, 'found' => false, 'code' => $code];
        }

        $service = app(VoucherService::class);

        try {
            $service->assertEncashable($voucher, $this->resolveBranchId($this->resolveActiveSession()));
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return ['ok' => true, 'found' => true, 'code' => $voucher->code, 'type' => $voucher->type?->name] + $service->encashQuote($voucher);
    }

    /**
     * Cashes a voucher out: pays the holder its value less commission from
     * this till's drawer (VoucherService::encash()). A voucher the business
     * has not registered yet — the code printed on a government voucher — is
     * registered first from the type and value the cashier picked.
     *
     * @param  array<string, mixed>  $payload  code, and for a new code voucher_type_id + face_value; holder_name, note
     * @return array<string, mixed>
     */
    #[Renderless]
    public function encashVoucher(array $payload): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.access'), 403);

        $mode = $this->voucherEncashMode();
        if ($mode === null) {
            return ['ok' => false, 'errors' => ['You cannot cash out vouchers at the till.']];
        }

        $approval = null;
        if ($mode === 'password') {
            $approval = session()->get(self::VOUCHER_ENCASH_APPROVAL);
            $fresh = is_array($approval)
                && (int) ($approval['cashier_id'] ?? 0) === (int) Auth::id()
                && now()->getTimestamp() - (int) ($approval['at'] ?? 0) <= self::VOUCHER_ISSUE_APPROVAL_MINUTES * 60;

            if (! $fresh) {
                session()->forget(self::VOUCHER_ENCASH_APPROVAL);

                return ['ok' => false, 'approval_required' => true, 'errors' => ['Administrator approval is needed again. Enter the password.']];
            }
        }

        $session = $this->resolveActiveSession();
        if (! $session) {
            return ['ok' => false, 'errors' => ['Open the till first: the cash is paid from its drawer.']];
        }

        $validator = Validator::make($payload, [
            'code' => ['required', 'string', 'max:50', 'regex:'.VoucherService::CODE_PATTERN],
            'voucher_type_id' => ['nullable', 'integer'],
            'face_value' => ['nullable', 'numeric', 'gt:0', 'max:99999999.99'],
            'holder_name' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'code.regex' => 'The code may only use letters, numbers, -, _ and /.',
            'face_value.gt' => 'Enter the value printed on the voucher.',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $data = $validator->validated();
        $code = VoucherService::normaliseCode($data['code']);
        $service = app(VoucherService::class);
        $this->bindContextToBranch((int) $session->branch_id);

        try {
            $encashment = DB::transaction(function () use ($code, $data, $service, $session, $approval) {
                $voucher = Voucher::withoutGlobalScope(NullableBranchScope::class)->where('code', $code)->first();

                if (! $voucher) {
                    $type = VoucherType::query()->encashable()->find($data['voucher_type_id'] ?? 0);
                    if (! $type) {
                        throw new RuntimeException('Pick the kind of voucher this is.');
                    }
                    if (blank($data['face_value'] ?? null)) {
                        throw new RuntimeException('Enter the value printed on the voucher.');
                    }

                    $value = round((float) $data['face_value'], 2);
                    $voucher = $service->generate([
                        'code' => $code,
                        'name' => $type->name,
                        'voucher_type_id' => $type->id,
                        'initial_balance' => $value,
                        'remaining_balance' => $value,
                        'usage_limit' => 1,
                        'is_partial_redemption' => false,
                        'is_stackable' => $type->is_stackable,
                        'is_active' => true,
                        'notes' => 'Registered at the till by '.Auth::user()->name.' to be cashed out.',
                        'created_by' => Auth::id(),
                    ]);
                }

                return $service->encash(
                    $voucher,
                    $session,
                    $data['holder_name'] ?? null,
                    $data['note'] ?? null,
                    isset($approval['approver_id']) ? (int) $approval['approver_id'] : null,
                );
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // One approval, one voucher.
        session()->forget(self::VOUCHER_ENCASH_APPROVAL);

        $encashment->load('voucher.type');

        return [
            'ok' => true,
            'encashment' => [
                'id' => $encashment->id,
                'code' => $encashment->voucher?->code,
                'type' => $encashment->voucher?->type?->name,
                'face_value' => (float) $encashment->face_value,
                'commission' => (float) $encashment->commission_amount,
                'payout' => (float) $encashment->payout_amount,
            ],
            'expected_balance' => TillCash::expectedFor($session->refresh()),
        ];
    }

    /**
     * The 80mm slip for a voucher just cashed out — what was paid for which
     * voucher, with a line for the holder to sign. Kept with the voucher for
     * the claim to its issuer.
     *
     * @return array{ok: bool, html?: string, errors?: array<int, string>}
     */
    #[Renderless]
    public function voucherEncashmentSlip(int $encashmentId): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.access'), 403);

        $encashment = VoucherEncashment::with(['voucher.type', 'session.till.branch', 'encashedBy', 'approvedBy'])->find($encashmentId);

        if (! $encashment || (int) $encashment->encashed_by !== (int) Auth::id()) {
            return ['ok' => false, 'errors' => ['That cash-out was not found.']];
        }

        $context = app(CurrentContext::class);

        return ['ok' => true, 'html' => view('pos.print.voucher-encashment-80', [
            'business' => InvoiceBusiness::forTenant($context->tenant()),
            'encashment' => $encashment,
            'currencySymbol' => $context->currencySymbol(),
        ])->render()];
    }

    /**
     * Checks a discount authorization code against the cart it was entered for,
     * before the sale is rung up — so a cashier hears that a code is wrong, or
     * a price too low for any code, while the customer is still deciding.
     *
     * Nothing is spent here. Checkout checks the same code again, with its row
     * locked, and spends it in the transaction that creates the invoice.
     *
     * @param  array<string, mixed>  $payload  the cart as checkoutPayload() builds it
     * @return array<string, mixed>
     */
    #[Renderless]
    public function authorizeDiscount(string $code, array $payload): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);

        $activeSession = $this->resolveActiveSession();
        $branchId = $this->resolveBranchId($activeSession);

        if (! $branchId) {
            return ['ok' => false, 'message' => 'Select a branch to sell from first.'];
        }

        $this->bindContextToBranch($branchId);

        $ctx = new PosCheckoutContext(
            user: Auth::user(),
            branchId: $branchId,
            session: $activeSession,
            amendedFromInvoiceId: session('pos_amended_from_invoice_id') ? (int) session('pos_amended_from_invoice_id') : null,
        );

        // What the code allows is never more than the role does.
        $errors = $this->discountPermissionErrors($payload);
        if ($errors !== []) {
            return ['ok' => false, 'message' => implode(' ', $errors)];
        }

        if (collect($payload['items'] ?? [])->contains(fn ($item): bool => ! empty($item['price_override']))
            && ! Auth::user()->hasPermissionTo('pos.edit_price')) {
            return ['ok' => false, 'message' => 'You do not have permission to edit POS unit prices.'];
        }

        try {
            $authorized = app(PosCheckoutService::class)->authorizeDiscounts(['discount_code' => $code] + $payload, $ctx);
        } catch (CheckoutRejected $e) {
            return ['ok' => false, 'message' => implode(' ', $e->errors), 'needs_code' => (bool) ($e->context['needs_code'] ?? false)];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        // `approver` only when an approval password was entered: whose it was.
        return ['ok' => true] + $authorized;
    }

    /**
     * Stores a file for a custom payment method's "File Attachment" field
     * mid-checkout, before the sale is completed — the returned path is
     * submitted back as that field's value on completeCheckout.
     *
     * @return array<string, mixed>
     */
    public function uploadPaymentAttachment(): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);

        $validator = Validator::make(
            ['file' => $this->paymentAttachment],
            ['file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120']],
        );

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        try {
            $path = app(TenantStorage::class)->putFile('payment-attachments', $this->paymentAttachment);
        } catch (StorageQuotaExceededException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return ['ok' => true, 'path' => $path, 'url' => app(TenantStorage::class)->displayUrl($path)];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Checkout
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Ported from PosController::checkoutComplete(). Same validation rules,
     * same permission enforcement, same credit resolution, same transaction
     * boundary, same post-commit overpayment handling — all of it now lives in
     * PosCheckoutService, so the sale-sync endpoint and the manager's resolver
     * post a sale through exactly the rules this page applies.
     *
     * Marked Renderless so checkout never pays the cost of re-rendering the
     * full POS catalog (products, stock, deals, bundles, held sales) — the
     * terminal ages stock client-side and the server returns only the receipt
     * payload. This is the single largest latency win for "Create invoice".
     *
     * `$saleId` is the terminal's client-made sale id. With it, posting the
     * same sale twice (a double click, a retry after a timeout) returns the
     * first invoice instead of creating a second one.
     *
     * `$expectedTotal` is the total on the cashier's screen. A sale that comes
     * to anything else is refused as `price_changed`, with the current prices
     * (`prices`) for the terminal to put its bill right.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function completeCheckout(array $payload, ?string $saleId = null, ?float $expectedTotal = null): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos.checkout'), 403);

        // Precondition errors (no branch, no discount permission) must surface
        // before field validation, so the terminal shows the actionable
        // message rather than a pile of "batch_id required" noise when the
        // operator has never even picked a branch.
        $activeSession = $this->resolveActiveSession();
        $branchId = $this->resolveBranchId($activeSession);

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $uuid = SaleId::normalise($saleId);

        if ($saleId !== null && $uuid === null) {
            return ['ok' => false, 'errors' => ['That sale id is not valid. Reload the terminal and try again.']];
        }

        $this->bindContextToBranch($branchId);

        try {
            $invoice = app(PosCheckoutService::class)->checkout($payload, new PosCheckoutContext(
                user: Auth::user(),
                branchId: $branchId,
                session: $activeSession,
                amendedFromInvoiceId: session('pos_amended_from_invoice_id') ? (int) session('pos_amended_from_invoice_id') : null,
                uuid: $uuid,
                expectedNetTotal: $expectedTotal,
            ));
        } catch (CheckoutRejected $e) {
            return [
                'ok' => false,
                'errors' => $e->errors,
                'reason' => $e->reason,
                'needs_code' => (bool) ($e->context['needs_code'] ?? false),
            ] + ($e->reason === CheckoutRejected::PRICE_CHANGED
                ? ['prices' => $this->currentPrices(array_values($payload['items']), array_values($e->context['lines'] ?? []))]
                : []);
        } catch (InsufficientStockException|RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        session()->forget('pos_cart');
        session()->forget('pos_amended_from_invoice_id');

        // Link held sale to invoice if this was a resumed sale
        $resumedHeldSaleId = session('pos_resumed_held_sale_id');
        if ($resumedHeldSaleId) {
            HeldSale::where('id', $resumedHeldSaleId)->update([
                'invoice_id' => $invoice->id,
            ]);
            session()->forget('pos_resumed_held_sale_id');
        }

        return PosSaleResponse::for($invoice, $activeSession);
    }

    /**
     * The price, lot levels and deal each line of a refused sale sells at now,
     * in the order of the cart, and the "Spend & Save" rules running.
     *
     * @param  list<array<string, mixed>>  $items  the payload's lines
     * @param  list<array{price: float, batch_id: ?int, deal_id: ?int}>  $priced  the same lines, as the server priced them
     * @return array{lines: list<array<string, mixed>>, cart_rules: array<int, array<string, mixed>>}
     */
    private function currentPrices(array $items, array $priced): array
    {
        // A lot the refused sale had opened went with it.
        $lotIds = StockBatch::query()->withoutGlobalScope(BranchScope::class)
            ->whereKey(array_filter(array_column($priced, 'batch_id')))->pluck('id')->flip();
        $deals = Deal::query()->with('discountType')
            ->whereKey(array_filter(array_column($priced, 'deal_id')))->get()->keyBy('id');

        $lines = $this->withDiscountLimits(array_map(fn (array $line): array => $line + [
            'stock_batch_id' => $lotIds->has((int) $line['batch_id']) ? (int) $line['batch_id'] : null,
        ], $priced));

        return [
            'lines' => array_map(function (array $line, array $item) use ($deals): array {
                $deal = $deals->get((int) $line['deal_id']);

                return [
                    'product_id' => $item['product_id'] ?? null,
                    'bundle_id' => $item['bundle_id'] ?? null,
                    'price' => round((float) $line['price'], 2),
                    'batch_id' => $line['stock_batch_id'],
                    'limit_price' => $line['limit_price'],
                    'max_discount' => $line['max_discount'],
                    'deal' => $deal ? app(DealService::class)->forTerminal($deal) : null,
                ];
            }, $lines, $items),
            'cart_rules' => $this->cartRulesPayload(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function cartRulesPayload(): array
    {
        return app(CartDiscountService::class)->activeRules()->map(fn (CartDiscount $rule): array => [
            'id' => $rule->id,
            'name' => $rule->name,
            'min_cart_value' => (float) $rule->min_cart_value,
            'discount_type' => $rule->discountType?->code,
            'discount_value' => (float) $rule->discount_value,
            'max_discount_amount' => $rule->max_discount_amount !== null ? (float) $rule->max_discount_amount : null,
        ])->values()->all();
    }

    /**
     * Renders the receipt for the sale-complete modal, inline, on the given
     * stock. Used to embed via an iframe pointed at InvoicePrintController —
     * that page is a standalone document with its own toolbar and auto-print
     * timer, meant for its own tab. Rendering the exact same partial here
     * instead lets the modal show the receipt directly in its own DOM, where
     * the client can scope `window.print()` to just this element rather than
     * hijacking the whole embedded document.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function receiptDocument(int $invoiceId, string $paper = 'thermal80'): array
    {
        abort_unless(in_array($paper, InvoicePrintController::PAPERS, true), 404);

        // Same reasoning as lastSale(): bind to the till's branch before
        // touching the branch-scoped Invoice model, rather than trusting
        // whatever the app-wide top-bar branch selector happens to hold —
        // that can legitimately differ from the branch this sale was rung
        // up under for a multi-branch cashier.
        $this->bindContextToBranch($this->resolveBranchId($this->resolveActiveSession()));

        return [
            'ok' => true,
            'paper' => $paper,
            'html' => $this->renderReceipt($invoiceId, $paper),
        ];
    }

    /**
     * One sale, rendered on one paper stock. Shared by receiptDocument() and
     * by completeCheckout(), which renders the thermal receipt in the same
     * request as the sale rather than sending the terminal back for it — the
     * rendering itself, and the print-permission check, live in
     * PosSaleResponse::receiptHtml().
     */
    protected function renderReceipt(int $invoiceId, string $paper): string
    {
        return PosSaleResponse::receiptHtml($invoiceId, $paper);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Held sales
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The terminal's unlisted item codes. Empty rather than an error when the
     * table is not there yet: code can reach a server before its migration
     * does, and the till must still open.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function unlistedCodesPayload(): array
    {
        try {
            return UnlistedItemCode::terminalOptions();
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * Whether the payload claims any unlisted line. holdSale() enforces the
     * master switch with the same rule checkout does (PosCheckoutService owns
     * it): the terminal never renders the control while the feature is off,
     * but a crafted payload must be refused too.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function hasUnlistedLine(array $payload): bool
    {
        return app(PosCheckoutService::class)->hasUnlistedLine($payload);
    }

    /**
     * The per-type discount permission errors in a hold payload. Shared with
     * checkout, which owns the rule, so a discount a user cannot apply at
     * checkout can also never be parked on a held sale.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    protected function discountPermissionErrors(array $payload): array
    {
        return app(PosCheckoutService::class)->discountErrorsFor($payload, Auth::user());
    }

    /**
     * Suspend the current cart so the cashier can serve another customer.
     * Never touches stock or creates an invoice.
     *
     * Renderless: the client appends the returned held_sale locally; no
     * full catalog re-render is needed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function holdSale(array $payload): array
    {
        // A gift voucher is issued by the sale that pays for it; a held bill
        // would only keep its card out of every other till's reach.
        if (collect($payload['items'] ?? [])->contains(fn ($item) => ! empty($item['gift_voucher_code']))) {
            return ['ok' => false, 'errors' => ['A bill selling a gift voucher cannot be held. Complete it, or clear it.']];
        }

        if (collect($payload['items'] ?? [])->contains(fn ($item) => ! empty($item['price_override']))
            && ! Auth::user()?->hasPermissionTo('pos.edit_price')) {
            return ['ok' => false, 'errors' => ['You do not have permission to edit POS unit prices.']];
        }

        // Same precedence as completeCheckout(): precondition errors
        // (branch, discount permissions) surface before field validation.
        $activeSession = $this->resolveActiveSession();
        $branchId = $this->resolveBranchId($activeSession);

        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $this->bindContextToBranch($branchId);

        // A held sale saves whatever discount the cart carries, so the same
        // per-type permissions completeCheckout() enforces are enforced here —
        // otherwise a user could hold a discounted cart and resume it past the
        // gate later.
        $discountErrors = $this->discountPermissionErrors($payload);
        if ($discountErrors !== []) {
            return ['ok' => false, 'errors' => $discountErrors];
        }

        $validator = Validator::make($payload, [
            'items' => 'required|array|min:1',
            // As completeCheckout(): an unlisted line is the one shape that
            // arrives with neither a product nor a bundle id.
            'items.*.is_unlisted' => 'nullable|boolean',
            'items.*.product_id' => 'required_without_all:items.*.bundle_id,items.*.is_unlisted|nullable|integer|exists:products,id',
            'items.*.bundle_id' => 'required_without_all:items.*.product_id,items.*.is_unlisted|nullable|integer|exists:product_bundles,id',
            'items.*.name' => 'required|string|max:255',
            'items.*.unit_id' => 'nullable|integer|exists:unit_of_measures,id',
            // An unlisted line's optional categories - shape only; see
            // PosCheckoutService for why an unknown id is not an error.
            'items.*.main_category_id' => 'nullable|integer|min:1',
            'items.*.sub_category_id' => 'nullable|integer|min:1',
            'items.*.unlisted_item_code_id' => 'nullable|integer|min:1',
            'items.*.quantity' => 'required|numeric|min:0.01|max:1000000',
            'items.*.price' => 'nullable|numeric|min:0|max:99999999.99',
            'items.*.price_override' => 'nullable|boolean',
            'items.*.price_sale_only' => 'nullable|boolean',
            'items.*.vat_rate' => 'nullable|numeric|min:0|max:100',
            // The lot IS the price (InvoiceService reprices from it
            // authoritatively when the held sale is checked out). A channel
            // without a lot picker may omit `batch_id`; the service then
            // falls back to the FEFO-front sellable lot. Bundle lines carry
            // no lot of their own, hence nullable.
            'items.*.batch_id' => 'nullable|integer|exists:stock_batches,id',
            'items.*.serial_ids' => 'nullable|array',
            'items.*.discount_type' => 'nullable|in:fixed,percentage',
            'items.*.discount_value' => 'nullable|numeric|min:0|max:99999999.99',
            'discount_type' => 'nullable|in:fixed,percentage',
            'discount_value' => 'nullable|numeric|min:0|max:99999999.99',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'exchange' => 'nullable|array',
            'quotation_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        // A quotation's cart held again stays that quotation's: it comes back
        // with its quoted prices when resumed (withQuotation()).
        $quotation = ! empty($payload['quotation_id'])
            ? Quotation::withoutGlobalScope(BranchScope::class)->whereKey((int) $payload['quotation_id'])
                ->where('branch_id', $branchId)->where('status', Quotation::STATUS_SENT_TO_POS)->first()
            : null;

        // A return staged as Refund With Exchange is held with the bill: it is
        // checked again now so the held bill stores what it is really worth,
        // and booked only when the bill is finally paid (PosExchange).
        $exchange = null;
        if (! empty($payload['exchange'])) {
            if (! Auth::user()->hasPermissionTo('isms_returns.create')) {
                return ['ok' => false, 'errors' => ['You do not have permission to take returns, so this bill\'s exchange cannot be held.']];
            }

            try {
                $exchange = app(PosExchange::class)->quote($payload['exchange']);
            } catch (RuntimeException $e) {
                return ['ok' => false, 'errors' => ['Exchange: '.$e->getMessage()]];
            }
        }

        // A held cart is resumed and checked out later, so the master switch is
        // enforced on the way in as well — otherwise a cart held while the
        // feature was on could carry an unlisted line past a switch that has
        // since been turned off.
        if (! app(PosSettings::class)->unlistedItemsEnabled() && $this->hasUnlistedLine($payload)) {
            return ['ok' => false, 'errors' => ['Unlisted items are disabled for this workspace.']];
        }

        $vatEnabled = app(VatSettings::class)->enabled();

        $lines = array_map(fn (array $item): array => [
            'product_id' => ! empty($item['product_id']) ? (int) $item['product_id'] : null,
            'product_bundle_id' => ! empty($item['bundle_id']) ? (int) $item['bundle_id'] : null,
            'is_unlisted' => ! empty($item['is_unlisted']),
            // As sent; HeldSaleService::hold() settles what may be stored.
            'main_category_id' => $item['main_category_id'] ?? null,
            'sub_category_id' => $item['sub_category_id'] ?? null,
            'unlisted_item_code_id' => $item['unlisted_item_code_id'] ?? null,
            'unit_id' => ! empty($item['unit_id']) ? (int) $item['unit_id'] : null,
            'product_name' => $item['name'],
            'quantity' => (float) $item['quantity'],
            'unit_price' => (float) $item['price'],
            'price_override' => ! empty($item['price_override']) && Auth::user()->hasPermissionTo('pos.edit_price'),
            'vat_rate' => $vatEnabled ? (float) ($item['vat_rate'] ?? 0) : 0.0,
            'discount_type' => $item['discount_type'] ?? null,
            'discount_value' => (float) ($item['discount_value'] ?? 0),
            'stock_batch_id' => isset($item['batch_id']) ? (int) $item['batch_id'] : null,
            'serial_ids' => $item['serial_ids'] ?? null,
        ], $payload['items']);

        $heldSale = app(HeldSaleService::class)->hold([
            'branch_id' => $branchId,
            'till_id' => $activeSession?->till_id,
            'pos_session_id' => $activeSession?->id,
            'customer_id' => ! empty($payload['customer_id']) ? (int) $payload['customer_id'] : null,
            'discount_type' => $payload['discount_type'] ?? null,
            'discount_value' => (float) ($payload['discount_value'] ?? 0),
            'exchange' => $exchange,
            'note' => $quotation ? 'Quotation '.$quotation->quotation_number : null,
        ], $lines);

        $quotation?->update(['held_sale_id' => $heldSale->id]);

        $heldSale->loadMissing(['customer:id,business_name', 'creator:id,name']);

        return [
            'ok' => true,
            'message' => "Sale held as {$heldSale->reference}.",
            'held_sale' => $this->heldSaleSummary($heldSale),
        ];
    }

    /**
     * Restore a held sale's cart contents — the client hydrates its Alpine
     * cart directly from this payload, with no page navigation.
     *
     * Renderless: the held sale is deleted server-side and the cart payload
     * is returned; the client removes the held row locally without a full
     * page reload.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function resumeSale(int $heldSaleId): array
    {
        $heldSale = HeldSale::findOrFail($heldSaleId);

        abort_unless(
            app(CurrentContext::class)->canAccessBranch((int) $heldSale->branch_id),
            403,
            'You do not have access to this held sale\'s branch.',
        );

        session()->put('pos_resumed_held_sale_id', $heldSaleId);

        $payload = app(HeldSaleService::class)->resume($heldSale);
        $payload = $this->withQuotation($payload, $heldSale);
        $payload['items'] = $this->withDiscountLimits($this->withCurrentPrices($payload['items'], (int) $heldSale->branch_id));

        // An exchange held with the bill comes back with it, valued afresh:
        // goods returned elsewhere meanwhile change what it is worth. When it
        // can no longer go through, it still comes back — with the reason —
        // so the cashier sees what was agreed and decides, rather than the
        // bill quietly losing it.
        if (! empty($payload['header']['exchange'])) {
            $held = $payload['header']['exchange'];
            $this->bindContextToBranch((int) $heldSale->branch_id);

            try {
                $payload['header']['exchange'] = app(PosExchange::class)->quote($held);
            } catch (RuntimeException $e) {
                $payload['header']['exchange'] = [...$held, 'error' => $e->getMessage()];
            }
        }

        return ['ok' => true, 'payload' => $payload];
    }

    /**
     * A held sale that a quotation was sent to the till as comes back as that
     * quotation's cart: each of its product lines names the quotation line it
     * came from and sells at the quoted price (PosCheckoutService honours it),
     * and the cart carries the quotation so checkout marks it invoiced.
     *
     * @param  array{header: array<string, mixed>, items: array<int, array<string, mixed>>}  $payload
     * @return array{header: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    private function withQuotation(array $payload, HeldSale $heldSale): array
    {
        $quotation = app(QuotationService::class)->forHeldSale($heldSale);

        if (! $quotation) {
            return $payload;
        }

        $payload['header']['quotation'] = ['id' => $quotation->id, 'number' => $quotation->quotation_number];
        $byProduct = $quotation->items->where('is_unlisted', false)->whereNotNull('product_id')->keyBy('product_id');
        $payload['items'] = array_map(function (array $item) use ($byProduct): array {
            $quoteItem = ! empty($item['product_id']) && empty($item['is_unlisted']) && empty($item['price_override'])
                ? $byProduct->get((int) $item['product_id'])
                : null;

            if ($quoteItem) {
                $item['quotation_item_id'] = $quoteItem->id;
                $item['quoted_price'] = (float) $quoteItem->unit_price;
                $item['unit_price'] = (float) $quoteItem->unit_price;
            }

            return $item;
        }, $payload['items']);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    #[Renderless]
    public function discardHeldSale(int $heldSaleId, ?string $password = null): array
    {
        $heldSale = HeldSale::findOrFail($heldSaleId);

        abort_unless(
            app(CurrentContext::class)->canAccessBranch((int) $heldSale->branch_id),
            403,
            'You do not have access to this held sale\'s branch.',
        );

        // Deleting a held sale for good takes an Administrator's approval
        // password wherever the business uses them (not for whoever manages
        // them). Checked here, not just asked for by the till.
        $approver = null;
        $approvals = app(ApprovalPasswords::class);

        if ($approvals->asks(ApprovalPasswords::POS_HELD_SALE_DELETE)) {
            try {
                $approver = $approvals->approverFor(ApprovalPasswords::POS_HELD_SALE_DELETE, (string) $password);
            } catch (RuntimeException $e) {
                return ['ok' => false, 'errors' => [$e->getMessage()]];
            }

            if ($approver === null) {
                return ['ok' => false, 'errors' => ['Enter a valid Administrator approval password.']];
            }

            $approvals->markUsed($approver);
        }

        app(HeldSaleService::class)->discard($heldSale, $approver);

        return ['ok' => true, 'message' => 'Held sale discarded.'];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Till & session
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Pins the POS to the chosen branch — persisted in the session so a reload
     * or a new shift on this device does not re-prompt. The selection only
     * sticks while no session is open; once a till session starts, the branch
     * is locked to the till's branch and this is ignored.
     *
     * @return array<string, mixed>
     */
    public function selectBranch(int $branchId): array
    {
        $context = app(CurrentContext::class);

        if (! $context->canAccessBranch($branchId)) {
            return ['ok' => false, 'errors' => ['You do not have access to that branch.']];
        }

        session([self::BRANCH_SESSION_KEY => $branchId]);

        return ['ok' => true];
    }

    /**
     * Connects this device to a till.
     *
     * Renderless, and the terminal does not reload afterwards. Both used to
     * happen, so picking a till built the whole terminal twice: once for a
     * render nobody read, once for the reload. Neither was needed: the till
     * comes from the current branch's own list, so the catalogue, customers
     * and held bills on screen are already right. Only three things change:
     * which till the Open Till dialog is for, the balance it carries forward,
     * and the till's shift if another device already opened it. This returns
     * those three. The terminal still reloads when the till belongs to a
     * different branch.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function assignTill(int $tillId): array
    {
        // Unscoped for the same reason as resolveActiveSession(): assigning a
        // till is what establishes the branch, so the lookup itself can't be
        // filtered by it. Access is verified explicitly by tillAccessError().
        $till = Till::withoutGlobalScope(BranchScope::class)->findOrFail($tillId);

        if ($refused = $this->tillAccessError($till)) {
            abort(403, $refused);
        }

        $this->connectTill($till);

        $session = $this->openSessionForTill((int) $till->id);

        return [
            'ok' => true,
            'till_id' => (int) $till->id,
            'branch_id' => (int) $till->branch_id,
            'previous_closing_balance' => $this->shownPreviousClosingBalance((int) $till->id),
            'previous_closing_hidden' => $this->previousClosingHidden((int) $till->id),
            'steady_cash_float' => app(PosSettings::class)->steadyCashFloat(),
            'session' => $session ? $this->sessionPayload($session) : null,
            'receipt_numbers' => $session ? $this->receiptNumbersFor((int) $till->id) : [],
        ];
    }

    /**
     * Why this user may not work this till, or null when they may.
     *
     * Never trust the frontend selection: this re-checks the branch and the
     * user's till-access grants on the server. Null (full admin) or empty (no
     * explicit restriction yet) means unrestricted. Every till in an
     * accessible branch may then be opened, so tills created in master data
     * appear immediately without being assigned to anyone.
     */
    protected function tillAccessError(Till $till): ?string
    {
        $context = app(CurrentContext::class);

        if (! $context->canAccessBranch((int) $till->branch_id)) {
            return 'You do not have access to this till\'s branch.';
        }

        $accessibleTillIds = $context->accessibleTillIds();

        if ($accessibleTillIds !== null && ! $accessibleTillIds->isEmpty() && ! $accessibleTillIds->contains($till->id)) {
            return 'You do not have access to this till.';
        }

        return null;
    }

    /**
     * Remembers the till this device works. A till is the more specific
     * choice, so its branch wins: the remembered branch and till can never
     * disagree.
     */
    protected function connectTill(Till $till): void
    {
        session([
            'pos_till_id' => $till->id,
            self::BRANCH_SESSION_KEY => (int) $till->branch_id,
        ]);
    }

    /**
     * Get the previous closed session's counted closing balance for a till.
     *
     * This is the amount that should carry forward as the next
     * session's opening cash balance. On a steady cash float it is the till's
     * previous opening balance instead, so the closing balance never reaches
     * the Open Till dialog.
     */
    protected function previousClosingBalance(int $tillId): ?float
    {
        if (app(PosSettings::class)->steadyCashFloat()) {
            return app(PosSessionService::class)->suggestedOpeningBalance($tillId);
        }

        $session = app(PosSessionService::class)->previousClosedSession($tillId);
        if (! $session) {
            return null;
        }

        return TillCash::normalOnly()
            ? app(CashMovementService::class)->normalClosingBalance($session)
            : (float) $session->closing_balance;
    }

    /**
     * previousClosingBalance() as this cashier may be shown it before any
     * password: null while the till's cash is behind the Till management
     * password (TillCash::behindPassword(), revealOpeningBalance()).
     */
    protected function shownPreviousClosingBalance(int $tillId): ?float
    {
        return $this->openingBehindPassword() ? null : $this->previousClosingBalance($tillId);
    }

    /**
     * Whether the Open Till dialog keeps its balance back until the Till
     * management password is entered. Not on a steady cash float: that balance
     * is only what the till was opened with, not what it took.
     */
    protected function openingBehindPassword(): bool
    {
        return TillCash::behindPassword() && ! app(PosSettings::class)->steadyCashFloat();
    }

    /**
     * The Open Till dialog's next balance, for the response that closes
     * $session: what it was closed with ($closingBalance), or on a steady cash
     * float what it was opened with.
     *
     * @return array{previous_closing_balance: ?float, previous_closing_hidden: bool, steady_cash_float: bool}
     */
    private function nextOpeningAfter(PosSession $session, float $closingBalance): array
    {
        $steady = app(PosSettings::class)->steadyCashFloat();

        return [
            'previous_closing_balance' => match (true) {
                $steady => app(PosSessionService::class)->steadyOpeningBalance($session),
                TillCash::behindPassword() => null,
                TillCash::normalOnly() => app(CashMovementService::class)->normalClosingBalance($session),
                default => $closingBalance,
            },
            'previous_closing_hidden' => $this->openingBehindPassword(),
            'steady_cash_float' => $steady,
        ];
    }

    /** Whether a carried-forward balance exists that shownPreviousClosingBalance() keeps back. */
    protected function previousClosingHidden(int $tillId): bool
    {
        return $this->openingBehindPassword()
            && app(PosSessionService::class)->previousClosedSession($tillId) !== null;
    }

    #[Renderless]
    public function latestPreviousClosingBalance(?int $tillId = null): ?float
    {
        if (! $tillId) {
            return null;
        }

        return $this->shownPreviousClosingBalance((int) $tillId);
    }

    /**
     * Opens the shift on this device's till.
     *
     * Renderless: the terminal patches itself from what this returns. Without
     * the attribute, Livewire rebuilt the whole page payload after every
     * opening (catalogue with stock and lots, customers, held bills) and
     * re-rendered the terminal view, only to throw the HTML away (see
     * customerContext()). That was nearly all the time opening a till took.
     *
     * $tillId is the till the Open Till dialog shows. Closing a shift
     * forgets the device's till, so before this, the first Open after a close
     * was refused with "Select a till first". When it differs from the
     * device's till, access is checked again exactly as assignTill() checks it.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function startSession(float $openingBalance, ?string $note = null, ?string $reason = null, ?int $tillId = null, bool $overrideOpeningBalance = false, ?string $approvalPassword = null): array
    {
        $chosen = null;

        if ($tillId !== null && $tillId !== (int) session('pos_till_id')) {
            $chosen = Till::withoutGlobalScope(BranchScope::class)->find($tillId);

            if (! $chosen) {
                return ['ok' => false, 'errors' => ['That till no longer exists. Reload the page and choose another.']];
            }

            if ($refused = $this->tillAccessError($chosen)) {
                return ['ok' => false, 'errors' => [$refused]];
            }

            $this->connectTill($chosen);
        }

        $tillId = session('pos_till_id');

        if (! $tillId) {
            return ['ok' => false, 'errors' => ['Select a till first.']];
        }

        // Unscoped for the same reason as assignTill(): the acting user's
        // ambient branch context may not yet match this till's branch.
        $till = $chosen ?? Till::withoutGlobalScope(BranchScope::class)->findOrFail($tillId);

        if ($approvalError = $this->tillManagementApprovalError($approvalPassword, tillId: (int) $till->id)) {
            return ['ok' => false, 'errors' => [$approvalError]];
        }

        if ($openingBalance < 0 || $openingBalance > 99999999.99) {
            return ['ok' => false, 'errors' => ['The opening balance is invalid.']];
        }

        $normalCashCarryForward = null;
        // A steady cash float carries nothing forward: the amount is what it
        // says, and the service asks for the reason when it was changed.
        if (TillCash::normalOnly() && ! app(PosSettings::class)->steadyCashFloat()) {
            $previous = app(PosSessionService::class)->previousClosedSession((int) $till->id);
            if ($previous && ! $overrideOpeningBalance) {
                $visibleBalance = app(CashMovementService::class)->normalClosingBalance($previous);
                if (round($openingBalance - $visibleBalance, 2) !== 0.0) {
                    return ['ok' => false, 'errors' => ['The previous closing balance has changed. Reload the page and try again.']];
                }
                // TA cash from an earlier shift is not part of this shift's
                // opening float. Store the normal-only amount shown in the
                // dialog instead of adding archived cash back into it.
                $normalCashCarryForward = false;
            } elseif ($previous) {
                $normalCashCarryForward = false;
                if (! $reason && ! $note) {
                    return ['ok' => false, 'errors' => ['Provide a reason for the different opening balance.']];
                }
            }
        }

        // The service refuses to open a second session on a till that already
        // has one, or one whose balance departs from the till's previous
        // closing balance without a reason — guards against double-submits,
        // stale tabs, and unexplained cash discrepancies.
        try {
            $session = app(PosSessionService::class)->open(
                branchId: (int) $till->branch_id,
                tillId: (int) $till->id,
                openingBalance: $openingBalance,
                note: $note,
                reason: $reason,
                normalCashCarryForward: $normalCashCarryForward,
            );
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // Handed straight to the client instead of the full-page reload this
        // used to trigger. That reload's expense was never the session — it
        // was re-fetching the whole catalog (stock, price ranges, front
        // lots, deals) plus bundles, customers and held sales, none of
        // which changed: the branch this session opens under is already the
        // till's own, set by assignTill() before this dialog could even
        // appear. All that actually needs to change client-side is the
        // "no session yet" gate, so that is all this returns — in the same
        // shape getViewData() gives it (sessionPayload()).
        return [
            'ok' => true,
            'session' => $this->sessionPayload($session),
            // The page loaded without a shift, so it had no receipt numbers
            // for this till. Another PC may have rung up sales on it in the
            // last two days; the terminal carries its numbering on from them.
            'receipt_numbers' => $this->receiptNumbersFor((int) $till->id),
        ];
    }

    /**
     * Renderless: the terminal updates itself from what this returns (the
     * carried-forward balance and the Z-report) and never reloads after a
     * close. Without it, Livewire rebuilt the whole page payload — the full
     * catalogue with stock and lots, every customer, the held bills — and
     * re-rendered the terminal's view after every close, only to throw the
     * HTML away (see customerContext()), which is most of what made closing
     * the till slow. Nothing about billing changes: sales never came through
     * here.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function closeSession(?float $closingBalance, ?string $note = null, ?string $reason = null, ?string $approvalPassword = null): array
    {
        $tillId = session('pos_till_id');

        if (! $tillId) {
            return ['ok' => true];
        }

        // Unscoped by branch, like openSessionForTill(): the till is the key,
        // and this request never pins the branch context. With the branch
        // scope, a user whose default branch is not the till's own found no
        // shift, so the till was reported closed while it stayed open. No eager
        // loads either: close() refreshes the session anyway.
        $session = PosSession::withoutGlobalScope(BranchScope::class)
            ->where('till_id', $tillId)
            ->inStatus(Status::SESSION_OPEN)
            ->latest()
            ->first();

        if (! $session) {
            session()->forget('pos_till_id');

            return ['ok' => true];
        }

        if ($approvalError = $this->tillManagementApprovalError($approvalPassword, tillId: (int) $session->till_id)) {
            return ['ok' => false, 'errors' => [$approvalError]];
        }

        // On a steady cash float the drawer is not counted at closing: the
        // cashier only confirms. Whatever an older page sends is ignored.
        if (app(PosSettings::class)->steadyCashFloat()) {
            $closingBalance = $note = $reason = null;
        }

        // Blank counted cash (null) closes on the system's expected balance,
        // so the next opening still carries the right amount forward. The
        // service works that balance out itself, inside the close, after the
        // queued sales below are posted. Worked out here first, it missed
        // their cash, and a blank count was refused as a variance.
        if ($closingBalance !== null && ($closingBalance < 0 || $closingBalance > 99999999.99)) {
            return ['ok' => false, 'errors' => ['The closing balance is invalid.']];
        }

        // Sales the terminals rang up instantly and sent a moment later: any
        // the server holds but has not posted are posted now, so the drawer is
        // counted against a complete set of invoices rather than with some of
        // its cash sitting in a queue.
        $sync = $this->settleQueuedSales($session);

        if ($sync['sync_pending'] > 0) {
            return ['ok' => false, 'errors' => [
                "{$sync['sync_pending']} sale(s) from this shift are still being posted to the server. Wait a moment, then close the till again.",
            ]];
        }

        // The service enforces the mandatory-reason-on-variance rule (a
        // shortage or overage cannot close without a reason explaining it) —
        // surfaced here exactly like every other guarded action on this page.
        try {
            app(PosSessionService::class)->closeCashier($session, $closingBalance, $note, $reason);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // Cashier close now fully closes the till
        return $this->closedTillResponse($session, $sync);
    }

    /**
     * What the terminal needs once its till is closed: the balance the next
     * opening carries forward and the Z-report.
     *
     * @param  array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}|null  $sync
     * @return array<string, mixed>
     */
    private function closedTillResponse(PosSession $session, ?array $sync = null): array
    {
        session()->forget('pos_till_id');

        return [
            'ok' => true,
            // The session just closed IS now the till's latest closed
            // session, so its own closing balance IS the exact figure the
            // next opening must carry forward — answered from what this
            // request already wrote, instead of the client immediately
            // asking latestPreviousClosingBalance() over a second
            // round-trip for a number this one already has in hand.
            // Behind the Till management password, the next Open Till
            // dialog shows it once that password is entered there.
            ...$this->nextOpeningAfter($session, (float) $session->closing_balance),
            // Rendered unconditionally — one cheap Blade view, no different
            // in cost from the sale receipt already rendered this way — so
            // the close-confirmation modal's "Print 80mm" button has
            // something ready the instant it opens. Printing itself stays
            // entirely optional: nothing here prints anything, it only
            // hands the client the HTML to print if the button is pressed.
            // Not on a steady cash float: the till just closes, and the
            // day's figures are never sent to it.
            'receipt' => app(PosSettings::class)->steadyCashFloat() ? null : [
                'html' => $this->renderSessionCloseReceipt($session, $sync),
            ],
        ];
    }

    /**
     * Shows a cashier whose till cash is behind the Till management password
     * (TillCash::behindPassword()) the balance the Open Till dialog carries
     * forward, once that password is entered. The till is the one the dialog
     * is for; access to it is checked as startSession() checks it. Opening
     * the till still asks for the password again, in startSession().
     *
     * @return array{ok: bool, previous_closing_balance?: float|null, errors?: array<int, string>}
     */
    #[Renderless]
    public function revealOpeningBalance(string $password, ?int $tillId = null): array
    {
        if (! $this->openingBehindPassword()) {
            return ['ok' => false, 'errors' => ['There is no hidden till balance to show.']];
        }

        $tillId ??= session('pos_till_id');
        $till = $tillId ? Till::withoutGlobalScope(BranchScope::class)->find($tillId) : null;

        if (! $till) {
            return ['ok' => false, 'errors' => ['Select a till first.']];
        }

        if ($refused = $this->tillAccessError($till)) {
            return ['ok' => false, 'errors' => [$refused]];
        }

        if ($approvalError = $this->tillManagementApprovalError($password, 'Showed the opening balance', (int) $till->id)) {
            return ['ok' => false, 'errors' => [$approvalError]];
        }

        return ['ok' => true, 'previous_closing_balance' => $this->previousClosingBalance((int) $till->id)];
    }

    /**
     * The Close Till dialog's reconciliation with its cash figures (expected
     * balance and what makes it up), for a cashier whose till cash is behind
     * the Till management password, once that password is entered. Closing
     * still asks for the password again, in closeSession().
     *
     * @return array{ok: bool, reconciliation?: array<string, mixed>, errors?: array<int, string>}
     */
    #[Renderless]
    public function revealCloseReconciliation(string $password): array
    {
        if (! TillCash::behindPassword()) {
            return ['ok' => false, 'errors' => ['There is no hidden till balance to show.']];
        }

        $session = $this->resolveActiveSession();

        if (! $session) {
            return ['ok' => false, 'errors' => ['No active till session.']];
        }

        if ($approvalError = $this->tillManagementApprovalError($password, 'Showed the expected balance', (int) $session->till_id)) {
            return ['ok' => false, 'errors' => [$approvalError]];
        }

        return [
            'ok' => true,
            'reconciliation' => TillCash::reconciliationFor($session, null, true),
        ];
    }

    /**
     * Validate and record the password that authorizes opening or closing a
     * till. $action, when given, says in the audit log what it was entered
     * for other than opening or closing (showing the till's cash).
     */
    private function tillManagementApprovalError(?string $password, ?string $action = null, ?int $tillId = null): ?string
    {
        $approvals = app(ApprovalPasswords::class);
        $purpose = ApprovalPasswords::POS_TILL_MANAGEMENT;

        if (! $approvals->asks($purpose)) {
            return null;
        }

        if (trim((string) $password) === '') {
            return 'Enter the Till management approval password.';
        }

        try {
            $approver = $approvals->approverFor($purpose, (string) $password, $tillId);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        if ($approver === null) {
            return 'Enter a valid 4-digit Till management password assigned to this till.';
        }

        $approvals->markUsed($approver);
        AuditLog::record('approval_password.used', null, $approvals->auditContext($approver) + [
            'purpose' => ApprovalPasswords::purposeLabel($purpose),
            'till_id' => $tillId,
        ] + ($action !== null ? ['action' => $action] : []));

        return null;
    }

    /**
     * Posts every sale of this shift that the server holds but has not yet
     * turned into an invoice, then says whether any is still in flight.
     *
     * A sale a manager still has to resolve (`needs_review`) does NOT hold the
     * close up: it is safe on the server and the close dialog already warned
     * about it. Only one that is actively being posted elsewhere does, and only
     * for the moment it takes.
     *
     * Returns the shift's sync summary after posting (PosSessionService::
     * syncSummary()). `sync_pending` above zero refuses the close. Otherwise
     * the same summary goes on the Z-report, so it is not read twice.
     *
     * @return array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}
     */
    protected function settleQueuedSales(PosSession $session): array
    {
        $processor = app(QueuedSaleProcessor::class);
        // This shift's stuck sales only: the scheduled worker handles the
        // rest of the business's queue.
        $processor->releaseStale($session->id);

        QueuedSale::withoutGlobalScope(BranchScope::class)
            ->where('pos_session_id', $session->id)
            ->where('status', QueuedSale::RECEIVED)
            ->orderBy('id')
            ->get()
            ->each(fn (QueuedSale $sale) => $processor->process($sale));

        // Whatever the server could not post by itself and a manager would
        // only have clicked through (stock, lots, a moved price) is posted
        // now, so the drawer is counted against its invoices.
        app(QueuedSaleAutoResolver::class)->settleSession((int) $session->id);

        return app(PosSessionService::class)->syncSummary($session);
    }

    /**
     * The 80mm till-closing report ("Z-report") — see
     * resources/views/pos/print/session-close-80.blade.php. Built from the
     * session exactly as it was just frozen by PosSessionService::close(),
     * so what prints can never drift from what was actually recorded.
     *
     * @param  array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}|null  $sync
     */
    protected function renderSessionCloseReceipt(PosSession $session, ?array $sync = null, bool $cashierClose = false): string
    {
        $session->loadMissing(['till.branch', 'openedBy', 'closedBy', 'cashierClosedBy']);

        $context = app(CurrentContext::class);
        $tenant = $context->tenant();
        $showExtended = (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false);

        return view('pos.print.session-close-80', [
            'business' => InvoiceBusiness::forTenant($tenant),
            'session' => $session,
            'reconciliation' => $cashierClose
                ? TillCash::cashierReconciliationFor($session, $sync)
                : TillCash::reconciliationFor($session, $sync),
            'currencySymbol' => $context->currencySymbol(),
            'cashierClose' => $cashierClose,
            'showExtendedCloseReport' => $showExtended,
        ])->render();
    }

    /**
     * @return array<string, mixed>
     */
    #[Renderless]
    public function sessionReconciliation(): array
    {
        $activeSession = $this->resolveActiveSession();

        if (! $activeSession) {
            return ['ok' => false, 'errors' => ['No active till session.']];
        }

        // Asked for when the Close Till dialog opens: sales waiting for a
        // manager over a cause the server can put right itself are posted
        // first, so the dialog neither warns about them nor leaves their cash
        // out of the expected balance.
        app(QueuedSaleAutoResolver::class)->settleSession((int) $activeSession->id);

        return [
            'ok' => true,
            'reconciliation' => TillCash::reconciliationFor($activeSession),
        ];
    }

    /**
     * Print the actual (non-TA) report for the current session.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function printTaReport(): array
    {
        $activeSession = $this->resolveActiveSession();

        if (! $activeSession) {
            return ['ok' => false, 'errors' => ['No active till session.']];
        }

        abort_unless(Auth::user()->is_ta_user, 403);

        $context = app(CurrentContext::class);
        $tenant = $context->tenant();

        abort_unless($tenant?->is_ta_enabled, 403);

        $activeSession->loadMissing(['till.branch', 'openedBy']);

        // Get non-TA (actual) invoices for this session
        $actualInvoices = Invoice::query()
            ->where('pos_session_id', $activeSession->id)
            ->where('is_ta_invoice', false)
            ->whereNull('deleted_at')
            ->with(['items', 'orderStatus'])
            ->get();

        // Calculate actual reconciliation values
        $totalSales = $actualInvoices->sum('net_total');
        $totalPaid = $actualInvoices->sum('paid_amount');
        $totalBalance = $actualInvoices->sum('balance');

        // Calculate item discount from actual invoice items
        $itemDiscount = $actualInvoices->sum(function ($invoice) {
            return $invoice->items->sum('discount_value');
        });

        // Get transaction claims for actual invoices
        $invoiceIds = $actualInvoices->pluck('id');
        $transactionClaims = TransactionClaim::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->with('transaction.paymentMethod')
            ->get();

        // Calculate cash sales
        $cashPaymentMethod = PaymentMethod::where('code', 'cash')->first();
        $cashPaymentMethodId = $cashPaymentMethod ? $cashPaymentMethod->id : null;

        $cashSales = $transactionClaims
            ->filter(fn ($claim) => $claim->transaction->payment_method_id === $cashPaymentMethodId)
            ->sum(fn ($claim) => $claim->transaction->amount);

        // Calculate card sales
        $cardSales = $transactionClaims
            ->filter(fn ($claim) => $claim->transaction->payment_method_id !== $cashPaymentMethodId)
            ->sum(fn ($claim) => $claim->transaction->amount);

        // Get cancelled bills for this session
        $cancelledBills = DB::table('cancelled_carts')
            ->where('pos_session_id', $activeSession->id)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total_amount), 0) as amount')
            ->first();

        $cancelledBillsCount = (int) ($cancelledBills->count ?? 0);
        $cancelledBillsAmount = (float) ($cancelledBills->amount ?? 0);

        // Get onhold bills for this session (by branch, like PosSessionService does)
        $onholdBills = DB::table('held_sales as hs')
            ->where('hs.branch_id', $activeSession->till?->branch_id)
            ->where('hs.status', 'held')
            ->selectRaw('COUNT(*) as count, COALESCE(SUM((SELECT COALESCE(SUM(hsi.quantity * hsi.unit_price), 0) FROM held_sale_items hsi WHERE hsi.held_sale_id = hs.id)), 0) as amount')
            ->first();

        $onholdBillsCount = (int) ($onholdBills->count ?? 0);
        $onholdBillsAmount = (float) ($onholdBills->amount ?? 0);

        // Build actual reconciliation
        $actualReconciliation = [
            'opening_balance' => $activeSession->opening_balance,
            'sales_total' => $totalSales,
            'sales_cash' => $cashSales,
            'sales_card' => $cardSales,
            'refunds' => 0,
            'cash_in' => 0,
            'cash_out' => 0,
            'voucher_payouts' => 0,
            'expected_balance' => $activeSession->opening_balance + $cashSales,
            'invoice_count' => $actualInvoices->count(),
            'discounts' => $itemDiscount,
            'cancelled_bills_count' => $cancelledBillsCount,
            'cancelled_bills_amount' => $cancelledBillsAmount,
            'onhold_bills_count' => $onholdBillsCount,
            'onhold_bills_amount' => $onholdBillsAmount,
            'cash_bill_count' => $actualInvoices->count(),
        ];

        $showExtended = (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false);

        $html = view('pos.print.session-close-80', [
            'business' => InvoiceBusiness::forTenant($tenant),
            'session' => $activeSession,
            'reconciliation' => $actualReconciliation,
            'currencySymbol' => $context->currencySymbol(),
            'cashierClose' => false,
            'showExtendedCloseReport' => $showExtended,
            'reportTitle' => 'DAILY ACTUAL REPORT',
            'showTillInfo' => true,
            'reportDate' => Carbon::parse($activeSession->opened_at)->format('d M Y'),
        ])->render();

        return ['ok' => true, 'html' => $html];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Cash movements
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Withdraw cash from, or add cash to, the active till drawer. A reason
     * is mandatory for withdrawals and optional for cash-ins; a note is
     * additionally required when the chosen reason demands one (e.g.
     * "Other").
     *
     * Renderless: cash movements only affect the expected balance badge,
     * which the client can patch from the returned value without a full
     * catalog reload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function createCashMovement(array $payload): array
    {
        abort_unless(Auth::user()->hasPermissionTo('pos_cash_movements.create'), 403);

        $validator = Validator::make($payload, [
            'type' => 'required|in:in,out',
            'amount' => 'required|numeric|min:0.01|max:99999999.99',
            'reason_id' => 'required_if:type,out|nullable|integer|exists:cash_movement_reasons,id',
            'note' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $activeSession = $this->resolveActiveSession();
        if (! $activeSession) {
            return ['ok' => false, 'errors' => ['No active till session.']];
        }

        if (! empty($payload['reason_id'])) {
            $reason = CashMovementReason::find($payload['reason_id']);
            if ($reason?->requires_note && ! trim((string) ($payload['note'] ?? ''))) {
                return ['ok' => false, 'errors' => ['A note is required for this reason.']];
            }
        }

        $movement = null;
        try {
            if ($payload['type'] === 'out') {
                $movement = app(CashMovementService::class)->withdraw(
                    $activeSession,
                    (float) $payload['amount'],
                    (int) $payload['reason_id'],
                    $payload['note'] ?? null,
                );
            } else {
                $movement = app(CashMovementService::class)->cashIn(
                    $activeSession,
                    (float) $payload['amount'],
                    $payload['note'] ?? null,
                    ! empty($payload['reason_id']) ? (int) $payload['reason_id'] : null,
                );
            }
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // Return fresh expected balance so the Alpine badge can patch itself
        // without a full page re-render (renderless).
        $freshExpected = TillCash::expectedFor($activeSession->refresh());

        // Generate receipt HTML
        $receiptHtml = $this->renderCashMovementReceipt($movement, $activeSession);

        return ['ok' => true, 'message' => 'Cash movement recorded.', 'expected_balance' => $freshExpected, 'receipt_html' => $receiptHtml];
    }

    /**
     * Render a receipt for a cash movement (cash in or cash out).
     */
    protected function renderCashMovementReceipt(CashMovement $movement, PosSession $session): string
    {
        $balanceAfter = TillCash::expectedFor($session->refresh());
        $business = InvoiceBusiness::forTenant(app(CurrentContext::class)->tenant());

        return view('pos.print.cash-movement-80', [
            'movement' => $movement,
            'posSession' => $session,
            'balanceAfter' => $balanceAfter,
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'business' => $business,
        ])->render();
    }

    // ─────────────────────────────────────────────────────────────────────
    /** Validate administrator password before printing the day report. */
    #[Renderless]
    public function verifyDayReportApproval(string $password): array
    {
        $user = Auth::user();
        abort_unless($user?->hasPermissionTo('pos.access'), 403);

        if (! $user->hasPermissionTo('pos.view_till_cash')) {
            return ['ok' => false, 'errors' => ['You do not have permission to print the day report.']];
        }

        $approvals = app(ApprovalPasswords::class);
        if (! $approvals->enabled()) {
            return ['ok' => false, 'errors' => ['Approval passwords are disabled for this business.']];
        }

        try {
            $approver = $approvals->approverFor(ApprovalPasswords::POS_CASH_OUT, $password);
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'errors' => [$exception->getMessage()]];
        }

        if ($approver === null) {
            return ['ok' => false, 'errors' => ['Enter a valid Till management or Administrator approval password.']];
        }

        return ['ok' => true];
    }

    // ─────────────────────────────────────────────────────────────────────
    /** Validate a Price Change password before the POS opens its price editor. */
    #[Renderless]
    public function verifyPosPriceChangeApproval(string $password): array
    {
        $user = Auth::user();
        abort_unless($user?->hasPermissionTo('pos.access'), 403);

        if (! $user->hasPermissionTo('pos.edit_price')) {
            return ['ok' => false, 'errors' => ['You do not have permission to edit POS unit prices.']];
        }

        $approvals = app(ApprovalPasswords::class);
        if (! $approvals->enabled()) {
            return ['ok' => false, 'errors' => ['Price change approval passwords are disabled for this business.']];
        }

        try {
            $approver = $approvals->approverFor(ApprovalPasswords::POS_PRICE_CHANGE, $password);
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'errors' => [$exception->getMessage()]];
        }

        if ($approver === null) {
            return ['ok' => false, 'errors' => ['Enter a valid 4-digit Price Change approval password.']];
        }

        return ['ok' => true];
    }

    // Quick stock batch creation from the till
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Quickly create a small stock batch (a "match") with opening stock for an
     * existing product at this branch — the till-side shortcut for "receive and
     * price a little stock right now" without a full GRN.
     *
     * The quantity is required (opening stock is mandatory: you work things out
     * from what you actually have on hand), the sale price is required, and a
     * note is optional. The batch is created active and sellable, and its price
     * can immediately be used on a POS line.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function createBatch(array $payload): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.access'), 403);

        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $this->bindContextToBranch($branchId);

        $costTracking = app(CostTracking::class);
        $rules = [
            'product_id' => 'required|integer|exists:products,id',
            // A workspace that sells into minus stock may open a batch empty:
            // the sale that asked for it takes it below zero.
            'quantity' => ['required', 'numeric', app(PosSettings::class)->allowNegativeStock() ? 'min:0' : 'min:0.0001', 'max:99999999.99'],
            'sale_price' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'notes' => 'nullable|string|max:500',
            'price_approval_password' => 'nullable|string|max:20',
        ];
        if ($costTracking->enabled()) {
            $rules['batch_cost'] = [
                $costTracking->mode() === 'required' ? 'required' : 'nullable',
                'numeric',
                'min:0',
                'max:9999999999.999999',
                'decimal:0,6',
            ];
        }

        $validator = Validator::make($payload, $rules);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $product = Product::find((int) $payload['product_id']);
        if (! $product) {
            return ['ok' => false, 'errors' => ['Product not found.']];
        }

        $batchCost = $costTracking->validateReceipt($payload['batch_cost'] ?? null);

        if (filled($payload['price_approval_password'] ?? null)) {
            if (! Auth::user()->hasPermissionTo('pos.edit_price')) {
                return ['ok' => false, 'errors' => ['You do not have permission to edit POS unit prices.']];
            }

            $approvals = app(ApprovalPasswords::class);
            try {
                $approver = $approvals->approverFor(ApprovalPasswords::POS_PRICE_CHANGE, (string) $payload['price_approval_password']);
            } catch (RuntimeException $exception) {
                return ['ok' => false, 'errors' => [$exception->getMessage()]];
            }

            if (! $approver) {
                return ['ok' => false, 'errors' => ['Enter a valid 4-digit Price Change approval password.']];
            }

            $approvals->markUsed($approver);
            AuditLog::record('approval_password.used', null, $approvals->auditContext($approver) + [
                'purpose' => ApprovalPasswords::purposeLabel(ApprovalPasswords::POS_PRICE_CHANGE),
            ], Auth::id(), 'Approved a POS unit price change for a new batch.');
        }

        // Stock made at the till goes on sale under the limit the product
        // already has here: pricing a batch is not a way around it.
        $salePrice = (float) $payload['sale_price'];
        $limits = app(DiscountLimits::class);
        $limit = $limits->enabled() ? $limits->shelfLimit((int) $product->id, $branchId) : null;
        // And held to the floor entered for the stock beside it, if any.
        $minimum = $limits->enabled() ? $limits->shelfMinimum((int) $product->id, $branchId) : null;

        if ($limit !== null && $salePrice < $limit - 0.005 && ! Auth::user()->hasPermissionTo(DiscountAuthorization::MODULE.'.create')) {
            return ['ok' => false, 'errors' => ['“'.$product->name.'” cannot be priced below its cashier discount limit of '.number_format($limit, 2).' at the till.']];
        }

        try {
            $batch = app(BatchService::class)->createFromGrn([
                'branch_id' => $branchId,
                'product_id' => $product->id,
                'internal_batch_number' => null,
                'manufacture_date' => null,
                'expiry_date' => null,
                'received_quantity' => (float) $payload['quantity'],
                'batch_cost' => $batchCost,
                'sale_price' => $salePrice,
                'discount_limit_price' => $limit === null ? null : min($limit, $salePrice),
                'min_sale_price' => $minimum === null ? null : min($minimum, $salePrice),
                'grn_item_id' => null,
                'grn_id' => null,
                'notes' => $payload['notes'] ?? null,
            ]);
        } catch (\Exception $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        $batch->load(['product:id,name,sku,barcode', 'status']);

        return [
            'ok' => true,
            'message' => 'New batch created.',
            'batch' => [
                'id' => (int) $batch->id,
                'internal_batch_number' => $batch->internal_batch_number,
                'sale_price' => (float) $batch->sale_price,
                'limit_price' => $this->limitPriceOf($batch),
                'max_discount' => app(CashierMaxDiscount::class)->forLots([$batch])[$batch->id] ?? null,
                'available_quantity' => (float) $batch->available_quantity,
                'expiry_date' => $batch->expiry_date?->toDateString(),
                'product_id' => (int) $batch->product_id,
                'product_name' => $batch->product?->name,
                'notes' => $batch->notes,
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Quick product creation from the till
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Quickly create a product from the POS terminal itself: name, main
     * category and sub category (each may be created on the spot), plus
     * mandatory opening stock. The product is immediately sellable at this
     * branch and is handed back so the terminal can add it to the cart.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function createProduct(array $payload): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.access'), 403);

        $branchId = $this->resolveBranchId($this->resolveActiveSession());
        if (! $branchId) {
            return ['ok' => false, 'errors' => ['Select a branch to sell from first.']];
        }

        $this->bindContextToBranch($branchId);

        $validator = Validator::make($payload, [
            'name' => 'required|string|max:200',
            'department_id' => 'nullable|integer|min:1|exists:departments,id',
            'department_name' => 'nullable|string|max:100',
            'main_category_id' => 'nullable|integer|min:1|exists:main_categories,id',
            'main_category_name' => 'nullable|string|max:100',
            'sub_category_id' => 'nullable|integer|min:1|exists:sub_categories,id',
            'sub_category_name' => 'nullable|string|max:100',
            'unit_id' => 'nullable|integer|exists:unit_of_measures,id',
            'quantity' => ['required', 'numeric', 'min:0.0001', 'max:99999999.99'],
            'sale_price' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'vat_rate' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string|max:500',
            'barcode' => 'nullable|string|max:100',
            'sku' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        // Resolve (or create) the department.
        $departmentId = $payload['department_id'] ?? null;
        if (! $departmentId && filled($payload['department_name'])) {
            $department = Department::firstOrCreate(
                ['tenant_id' => app(CurrentContext::class)->tenantId(), 'name' => trim($payload['department_name'])],
                ['is_active' => true, 'sort_code' => strtoupper(Str::slug(trim($payload['department_name']), '_'))],
            );
            $departmentId = $department->id;
        }

        if (! $departmentId) {
            return ['ok' => false, 'errors' => ['Select or create a department.']];
        }

        $department = Department::find($departmentId);
        if (! $department) {
            return ['ok' => false, 'errors' => ['Department not found.']];
        }

        // Resolve (or create) the main category (must belong to the department).
        $mainCategoryId = $payload['main_category_id'] ?? null;
        if (! $mainCategoryId && filled($payload['main_category_name'])) {
            $mainCategory = MainCategory::firstOrCreate(
                ['tenant_id' => app(CurrentContext::class)->tenantId(), 'name' => trim($payload['main_category_name'])],
                ['is_active' => true, 'is_system' => false, 'sort_code' => strtoupper(Str::slug(trim($payload['main_category_name']), '_')), 'department_id' => $departmentId],
            );
            $mainCategoryId = $mainCategory->id;
        }

        if (! $mainCategoryId) {
            return ['ok' => false, 'errors' => ['Select or create a main category.']];
        }

        $mainCategory = MainCategory::find($mainCategoryId);
        if (! $mainCategory || (int) $mainCategory->department_id !== $departmentId) {
            return ['ok' => false, 'errors' => ['Main category not found or does not belong to the selected department.']];
        }

        // Resolve (or create) the sub category, which must belong to the main and department.
        $subCategoryId = $payload['sub_category_id'] ?? null;
        if (! $subCategoryId && filled($payload['sub_category_name'])) {
            $subCategory = SubCategory::firstOrCreate(
                ['main_category_id' => $mainCategoryId, 'tenant_id' => app(CurrentContext::class)->tenantId(), 'name' => trim($payload['sub_category_name'])],
                ['is_active' => true, 'sort_code' => strtoupper(Str::slug(trim($payload['sub_category_name']), '_')), 'department_id' => $departmentId],
            );
            $subCategoryId = $subCategory->id;
        }

        if ($subCategoryId) {
            $subCategory = SubCategory::find($subCategoryId);
            if (! $subCategory || (int) $subCategory->main_category_id !== $mainCategoryId) {
                return ['ok' => false, 'errors' => ['The sub category does not belong to the chosen main category.']];
            }
        }

        // Resolve the base unit: from the payload, else the sub category's
        // default, else the tenant's default unit.
        $unitId = $payload['unit_id'] ?? null;
        if (! $unitId && $subCategoryId) {
            $sub = SubCategory::find($subCategoryId);
            $unitId = $sub?->default_base_unit_id;
        }
        if (! $unitId) {
            $unitId = UnitOfMeasure::query()->where('is_active', true)->orderBy('id')->value('id');
        }

        // Barcode: use the given one, else auto-generate from the SKU/name.
        $barcode = null;
        if (filled($payload['barcode'])) {
            $barcode = ProductBarcodes::normalize($payload['barcode']);
        }

        $sku = filled($payload['sku']) ? trim($payload['sku']) : null;

        $tracking = app(ProductTrackingSettings::class);
        $forced = $tracking->forcedFlags();
        $isBatchTracked = true;
        $isSerialTracked = false;
        $isExpiryTracked = false;
        if ($forced !== null) {
            $isBatchTracked = $forced['is_batch_tracked'];
            $isSerialTracked = $forced['is_serial_tracked'];
            $isExpiryTracked = $forced['is_expiry_tracked'];
        }

        try {
            $product = Product::create([
                'uuid' => (string) Str::ulid(),
                'name' => trim($payload['name']),
                'sku' => $sku,
                'barcode' => $barcode,
                'vat_rate' => (float) ($payload['vat_rate'] ?? 0),
                'main_category_id' => $mainCategoryId,
                'sub_category_id' => $subCategoryId,
                'base_unit_id' => $unitId,
                'is_active' => true,
                'is_batch_tracked' => $isBatchTracked,
                'is_serial_tracked' => $isSerialTracked,
                'is_expiry_tracked' => $isExpiryTracked,
            ]);
        } catch (\Exception $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        // Mandatory opening stock: create the batch right away so the product
        // has something to sell and a price to sell at.
        $batch = app(BatchService::class)->createFromGrn([
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'internal_batch_number' => null,
            'manufacture_date' => null,
            'expiry_date' => null,
            'received_quantity' => (float) $payload['quantity'],
            'batch_cost' => null,
            'sale_price' => (float) $payload['sale_price'],
            'grn_item_id' => null,
            'grn_id' => null,
            'notes' => $payload['notes'] ?? 'Opening stock created from the POS terminal.',
        ]);

        $product->load(['mainCategory', 'subCategory', 'baseUnit']);
        $batch->load(['product:id,name,sku,barcode', 'status']);

        return [
            'ok' => true,
            'message' => 'Product created with opening stock.',
            'product' => [
                'id' => (int) $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'main_category_id' => (int) $product->main_category_id,
                'main_category' => $product->mainCategory?->name,
                'sub_category_id' => $product->sub_category_id ? (int) $product->sub_category_id : null,
                'sub_category' => $product->subCategory?->name,
                'base_unit' => $product->baseUnit ? [
                    'id' => (int) $product->baseUnit->id,
                    'code' => $product->baseUnit->code,
                    'name' => $product->baseUnit->name,
                    'is_fractional' => (bool) $product->baseUnit->is_fractional,
                ] : null,
                'is_batch_tracked' => (bool) $product->is_batch_tracked,
                'is_expiry_tracked' => (bool) $product->is_expiry_tracked,
                'vat_rate' => (float) $product->vat_rate,
            ],
            'batch' => [
                'id' => (int) $batch->id,
                'internal_batch_number' => $batch->internal_batch_number,
                'sale_price' => (float) $batch->sale_price,
                'limit_price' => $this->limitPriceOf($batch),
                'max_discount' => app(CashierMaxDiscount::class)->forLots([$batch])[$batch->id] ?? null,
                'available_quantity' => (float) $batch->available_quantity,
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Last sale / amendment
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    #[Renderless]
    public function lastSale(): ?array
    {
        $activeSession = $this->resolveActiveSession();
        if (! $activeSession) {
            return null;
        }

        // Invoice is branch-scoped, but this is an action method, not a page
        // render — nothing else has pinned CurrentContext to the till's
        // branch on this request yet (see bindContextToBranch()'s docblock).
        // Without this, the app-wide branch context (set independently, e.g.
        // by the top-bar selector) can silently hide the sale just rung up.
        $this->bindContextToBranch($this->resolveBranchId($activeSession));

        $lastInvoice = Invoice::query()
            ->with('customer:id,business_name')
            ->where('pos_session_id', $activeSession->id)
            ->where('channel', 'till')
            ->latest('id')
            ->first();

        if (! $lastInvoice) {
            return null;
        }

        return [
            'invoice' => $lastInvoice->toArray(),
            'can_amend' => app(PosSettings::class)->canAmendInvoice($lastInvoice->created_at),
        ];
    }

    #[Renderless]
    public function setSaleTaStatus(int $invoiceId, bool $isTaInvoice): array
    {
        abort_unless(
            app(CurrentContext::class)->isTaEnabled()
                && Auth::user()?->hasPermissionTo('isms_ta.mark_as_ta'),
            403,
        );

        $activeSession = $this->resolveActiveSession();
        if (! $activeSession) {
            return ['ok' => false, 'errors' => ['Open the till shift for this sale before marking it.']];
        }

        $this->bindContextToBranch($this->resolveBranchId($activeSession));

        $invoice = Invoice::query()
            ->where('pos_session_id', $activeSession->id)
            ->where('channel', 'till')
            ->latest('id')
            ->first();

        if (! $invoice || (int) $invoice->id !== $invoiceId) {
            return ['ok' => false, 'errors' => ['Only the latest sale on this till can be marked here.']];
        }

        // when the completed-sale shortcut or checkbox requests another mode.
        $cardMachineTaStatus = app(PaymentService::class)->cardMachineTaStatus($invoice);
        $effectiveTaStatus = $cardMachineTaStatus ?? $isTaInvoice;

        try {
            DB::transaction(function () use ($activeSession, $invoice, $effectiveTaStatus): void {
                app(PosSessionService::class)->lockCashierOpen((int) $activeSession->id);
                $invoice->update(['is_ta_invoice' => $effectiveTaStatus]);
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return [
            'ok' => true,
            'is_ta_invoice' => (bool) $invoice->is_ta_invoice,
            'pos_session_id' => $activeSession->id,
            'expected_cash' => TillCash::expectedFor($activeSession),
        ];
    }

    /**
     * Bills this till has rung up, newest first, for F2 (the last bill) and F3
     * (reprint a bill). With nothing typed: this shift's. With a number typed
     * or a receipt scanned: the branch's till bills whose invoice or bill
     * number contains it, from any shift. A scanned receipt carries digits
     * only (InvoiceCode), read back into its number first. Voided (amended)
     * sales are left out.
     *
     * @return array{ok: bool, message?: string, bills?: list<array<string, mixed>>}
     */
    #[Renderless]
    public function recentBills(?string $search = null, int $limit = 30): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.access'), 403);

        $activeSession = $this->resolveActiveSession();
        if (! $activeSession) {
            return ['ok' => false, 'message' => 'Open the till to see its bills.'];
        }

        // Same reasoning as lastSale(): the till's branch, not the top bar's.
        $this->bindContextToBranch($this->resolveBranchId($activeSession));

        $search = mb_substr(trim((string) $search), 0, 50);
        $like = '%'.addcslashes($search, '%_\\').'%';
        $bills = Invoice::query()
            ->with('customer:id,business_name')
            ->withCount('items')
            ->where('channel', 'till')
            ->when(
                $search === '',
                fn ($query) => $query->where('pos_session_id', $activeSession->id),
                fn ($query) => $query->where(fn ($match) => $match
                    ->whereIn('invoice_number', InvoiceCode::valuesFor($search, 'invoice_number'))
                    ->orWhereIn('offline_reference', InvoiceCode::valuesFor($search, 'offline_reference'))
                    ->orWhere('invoice_number', 'like', $like)
                    ->orWhere('offline_reference', 'like', $like)),
            )
            ->latest('id')
            ->limit(max(1, min($limit, 50)))
            ->get();

        return [
            'ok' => true,
            'bills' => $bills->map(fn (Invoice $invoice): array => [
                'id' => (int) $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'reference' => $invoice->offline_reference,
                // The digits each number's barcode carries, to land on a scanned one.
                'codes' => array_values(array_filter(array_unique([
                    $invoice->invoice_number,
                    $invoice->offline_reference,
                    InvoiceCode::barcode($invoice->invoice_number),
                    InvoiceCode::barcode($invoice->offline_reference),
                ]))),
                'at' => $invoice->created_at?->toIso8601String(),
                'this_shift' => (int) $invoice->pos_session_id === (int) $activeSession->id,
                'total' => (float) $invoice->net_total,
                'paid' => (float) $invoice->paid_amount,
                'tendered' => (float) $invoice->tendered_amount,
                'change' => (float) $invoice->change_amount,
                'balance' => (float) $invoice->balance,
                'items' => (int) $invoice->items_count,
                'customer' => $invoice->customer?->business_name,
                'can_print' => InvoiceResource::canPrintAtTill($invoice),
            ])->values()->all(),
        ];
    }

    /**
     * Void the sale just completed and return its contents so the cashier can
     * re-ring it. The replacement invoice records `amended_from_invoice_id`,
     * so the correction is never silently invisible.
     *
     * Only the shift's most recent sale — the one still on the screen, with
     * its receipt not yet torn off — can be taken back this way. Going back
     * into an older sale is a different thing with different consequences
     * (stock and takings have moved on since), and belongs to the invoice
     * itself, not to a cashier mid-queue.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function amendSale(int $invoiceId): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.checkout'), 403);

        $pendingId = (int) session('pos_amended_from_invoice_id');
        if ($pendingId && $pendingId !== $invoiceId) {
            return ['ok' => false, 'errors' => ['Finish the current corrected sale before starting another correction.']];
        }

        $activeSession = $this->resolveActiveSession();
        if (! $activeSession) {
            return ['ok' => false, 'errors' => ['Invoice does not belong to the active till session.']];
        }

        // Same reasoning as lastSale(): bind to the till's branch before
        // touching the branch-scoped Invoice model, rather than trusting
        // whatever CurrentContext happens to hold on this request.
        $this->bindContextToBranch($this->resolveBranchId($activeSession));

        $invoice = $pendingId
            ? Invoice::withTrashed()->findOrFail($invoiceId)
            : Invoice::findOrFail($invoiceId);

        if ($invoice->pos_session_id !== $activeSession->id || $invoice->channel !== 'till') {
            return ['ok' => false, 'errors' => ['Invoice does not belong to the active till session.']];
        }

        if (! $pendingId && ! app(PosSettings::class)->canAmendInvoice($invoice->created_at)) {
            return ['ok' => false, 'errors' => ['This sale can no longer be amended.']];
        }

        // A later sale means the cashier has moved on: this one is history.
        if (! $pendingId && Invoice::query()
            ->where('pos_session_id', $activeSession->id)
            ->where('channel', 'till')
            ->where('id', '>', $invoice->id)
            ->exists()
        ) {
            return ['ok' => false, 'errors' => ['Only the sale just completed can be taken back — this till has rung up another since.']];
        }

        if ($pendingId && ! $invoice->trashed()) {
            return ['ok' => false, 'errors' => ['The correction could not be restored because its original invoice is still active.']];
        }

        // The cash has left the drawer for goods that are already back.
        if (! $pendingId && ReturnDoc::query()->where('exchange_invoice_id', $invoice->id)->where('exchange_cash_back', '>', 0)->exists()) {
            return ['ok' => false, 'errors' => ['Cash was given back on this exchange, so the sale cannot be taken back. Take a return on it instead.']];
        }

        $invoice->load('items');
        $billDiscount = $this->billDiscountOf($invoice);

        // A gift voucher this bill sold goes back on the cart as the same
        // card, to be issued again when the corrected bill is paid.
        $gifts = Voucher::withoutGlobalScope(NullableBranchScope::class)
            ->whereIn('id', $invoice->items->pluck('voucher_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $payload = [
            'header' => [
                'customer_id' => $invoice->customer_id,
                'discount_type' => $billDiscount > 0 ? 'fixed' : null,
                'discount_value' => $billDiscount,
                // The corrected bill starts with the employees it had.
                'employee_ids' => app(PosSettings::class)->employeeCommissionEnabled()
                    ? array_column($this->saleEmployeeList($invoice), 'id')
                    : [],
            ],
            'items' => $invoice->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'product_bundle_id' => null,
                // Re-ringing an amended sale must put the unlisted lines back
                // as unlisted lines — they have no product to be rebuilt from.
                'is_unlisted' => (bool) $item->is_unlisted || $item->voucher_id !== null,
                'gift_voucher_code' => $item->voucher_id !== null ? $gifts->get($item->voucher_id)?->code : null,
                // What it was issued with, to be issued with again (the void
                // leaves these on it).
                'gift_voucher_terms' => $item->voucher_id !== null && $gifts->has($item->voucher_id) ? app(VoucherService::class)->giftTerms($gifts->get($item->voucher_id)) : null,
                'main_category_id' => $item->main_category_id,
                'sub_category_id' => $item->sub_category_id,
                'unlisted_item_code_id' => $item->unlisted_item_code_id,
                'unit_id' => $item->unit_id,
                'product_name' => $item->product_name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'vat_rate' => (float) $item->vat_rate,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) $item->discount_value,
                'stock_batch_id' => $item->stock_batch_id,
                'serial_ids' => $item->product_serial_id ? [$item->product_serial_id] : [],
            ])->values()->all(),
        ];
        $payload['items'] = $this->withDiscountLimits($this->withCurrentPrices($payload['items'], (int) $invoice->branch_id));

        // A lost Livewire response or page refresh must not void the invoice
        // again. The original was already reversed; return the same cart.
        if ($pendingId) {
            return ['ok' => true, 'payload' => $payload];
        }

        try {
            DB::transaction(function () use ($invoice, $activeSession): void {
                app(PosSessionService::class)->lockCashierOpen((int) $activeSession->id);
                $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                app(InvoiceService::class)->delete($locked);

                $cashMovement = CashMovement::where('pos_session_id', $activeSession->id)
                    ->where('source', CashMovement::SOURCE_SALE)
                    ->where('note', "Sale {$invoice->invoice_number}")
                    ->first();

                if ($cashMovement) {
                    $cashMovement->delete();
                }

                session(['pos_amended_from_invoice_id' => $invoice->id]);
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return ['ok' => true, 'payload' => $payload];
    }

    /**
     * The discount the cashier gave on the whole bill. `invoices.discount` is
     * every discount on the sale in one figure, but the re-rung cart brings the
     * line discounts back on their lines, and works the deals, "Spend & Save",
     * vouchers and points out again — putting the whole figure on the bill as
     * well would give all of them twice.
     */
    private function billDiscountOf(Invoice $invoice): float
    {
        $invoice->loadMissing(['items', 'voucherRedemptions', 'loyaltyTransactions.type', 'loyaltyTransactions.program']);

        // Reversed or not: the figure on the invoice is from when it was sold.
        $elsewhere = (float) $invoice->items->sum(fn ($item): float => (float) $item->discount_amount + (float) $item->deal_discount_amount)
            + (float) $invoice->cart_discount_amount
            + (float) $invoice->voucherRedemptions->sum(fn ($redemption): float => (float) $redemption->redeemed_amount)
            + (float) $invoice->loyaltyTransactions
                ->filter(fn ($transaction): bool => (float) $transaction->points < 0
                    && $transaction->type?->code !== 'clawback'
                    && (float) $transaction->program?->redemption_rate > 0)
                ->sum(fn ($transaction): float => round(abs((float) $transaction->points) / (float) $transaction->program->redemption_rate, 2));

        return max(0.0, round((float) $invoice->discount - $elsewhere, 2));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Returns at the till
    //
    // A customer coming back with goods is at the counter, not at a desk, so
    // the terminal takes the return itself — the same return the Returns
    // screen writes, through the same ReturnService, with the same refund
    // rules (RefundOptions). The till only brings what a counter needs: the
    // sale found by scanning the receipt, the lines on it with what each can
    // still give back, and one refund choice for the lot.
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The sale a scanned receipt (or a typed number) names, with what each of
     * its lines can still give back.
     *
     * Invoice is branch-scoped, so this finds the sales of the till's own
     * branch: goods come back to the counter they were sold over, and the
     * stock that goes back on the shelf is that branch's stock.
     *
     * @return array<string, mixed>
     */
    /**
     * What a till sale was paid with, for the "Edit payment" dialog.
     *
     * The money a customer hands over is not always the money the sale was
     * rung up against: they find a card, or a note they did not have a moment
     * ago, or they want the change in a different shape. Correcting that is
     * not an exchange — the goods, the prices and the discounts all stand —
     * so it does not go through amendSale()'s void-and-re-ring. Only the
     * tenders are rewritten (updateSalePayment()).
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function salePayment(int $invoiceId): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.checkout'), 403);

        [$invoice, $session, $refusal] = $this->correctableSale($invoiceId);

        if ($invoice === null) {
            return ['ok' => false, 'errors' => [$refusal]];
        }

        $paid = [];
        $blocked = null;

        foreach ($this->livePaymentClaims($invoice) as $claim) {
            $method = $claim->transaction?->paymentMethod;
            $code = $method?->code;

            $paid[] = [
                'method' => $code,
                'name' => $method?->name ?? $code,
                'amount' => round((float) $claim->amount, 2),
                'reference' => $claim->transaction?->reference,
                'card_machine_id' => $claim->transaction?->card_machine_id ? (int) $claim->transaction->card_machine_id : null,
            ];

            $blocked ??= $this->unrewritableTender($code, $method);
        }

        return [
            'ok' => true,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'net_total' => round((float) $invoice->net_total, 2),
            'paid_amount' => round((float) $invoice->paid_amount, 2),
            'balance' => round((float) $invoice->balance, 2),
            'tendered' => round((float) ($invoice->tendered_amount ?: $invoice->paid_amount), 2),
            'change' => round((float) $invoice->change_amount, 2),
            'customer' => $invoice->customer?->business_name,
            'has_customer' => $invoice->customer_id !== null,
            'payments' => $paid,
            'can_edit' => $blocked === null,
            'reason' => $blocked,
            'methods' => $this->rewritableMethods(),
            'card_machines' => $this->cardMachinesPayload((int) $invoice->branch_id),
        ];
    }

    /**
     * Rewrite what a till sale was paid with. The invoice itself — its lines,
     * its discounts, its vouchers and points, its stock — is untouched: the
     * old tenders are voided, the new ones settled in their place, the
     * drawer's record of this sale is replaced with the cash actually taken,
     * and the change on the receipt is restated.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Renderless]
    public function updateSalePayment(int $invoiceId, array $payload): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.checkout'), 403);

        [$invoice, $session, $refusal] = $this->correctableSale($invoiceId);

        if ($invoice === null) {
            return ['ok' => false, 'errors' => [$refusal]];
        }

        $activeCodes = PaymentMethod::where('is_active', true)
            ->whereNotIn('code', PaymentMethod::SYSTEM)
            ->pluck('code')
            ->all();

        $validator = Validator::make($payload, [
            'payments' => 'required|array|min:1|max:10',
            'payments.*.method' => ['required', Rule::in($activeCodes)],
            'payments.*.amount' => 'required|numeric|min:0.01|max:99999999.99',
            'payments.*.reference' => 'nullable|string|max:100',
            'payments.*.card_machine_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        $tenders = $payload['payments'];

        // A card names the machine it was taken on, as at checkout.
        foreach ($tenders as $tender) {
            if ($tender['method'] !== PaymentMethod::CARD) {
                continue;
            }

            try {
                app(CardMachineService::class)->machineForPayment($tender['card_machine_id'] ?? null, (int) $invoice->branch_id, required: true);
            } catch (RuntimeException $e) {
                return ['ok' => false, 'errors' => [$e->getMessage()]];
            }
        }
        $methods = PaymentMethod::whereIn('code', array_column($tenders, 'method'))->get()->keyBy('code');

        foreach ($tenders as $tender) {
            $method = $methods->get($tender['method']);

            if ($blocked = $this->unrewritableTender($tender['method'], $method)) {
                return ['ok' => false, 'errors' => [$blocked]];
            }

            if ($method?->requires_reference && ! trim((string) ($tender['reference'] ?? ''))) {
                return ['ok' => false, 'errors' => [$method->name.' needs a reference.']];
            }
        }

        // The goods that came back paid part of it: rewriting the tenders would
        // drop that part and charge for it again.
        if ($this->livePaymentClaims($invoice)->contains(fn ($claim): bool => $claim->transaction?->paymentMethod?->code === PaymentMethod::EXCHANGE)) {
            return ['ok' => false, 'errors' => [$this->unrewritableTender(PaymentMethod::EXCHANGE, null)]];
        }

        // What the existing payments already say about this sale, for the
        // audit entry and for the drawer: both are "before and after", not
        // "add this much".
        $wasPaid = round((float) $invoice->paid_amount, 2);
        $wasCash = $this->cashClaimed($invoice);

        $netTotal = round((float) $invoice->net_total, 2);
        $handedOver = round(array_sum(array_map(fn (array $t): float => (float) $t['amount'], $tenders)), 2);
        $cashHandedOver = round(array_sum(array_map(
            fn (array $t): float => $t['method'] === PaymentMethod::CASH ? (float) $t['amount'] : 0.0,
            $tenders,
        )), 2);

        // Over the sale total, the excess goes back across the counter as
        // change out of the drawer, so only cash can be over the total: a card
        // is not swiped for more than the sale and given back in notes.
        $change = max(0, round($handedOver - $netTotal, 2));

        if (round($handedOver - $cashHandedOver, 2) > $netTotal + 0.001) {
            return ['ok' => false, 'errors' => ['Only cash can be handed over above the sale total — change comes out of the drawer.']];
        }

        // Short of the total, the rest stays owing, which only a named
        // customer can carry. A walk-in leaves with the goods and no account
        // for the difference to sit on.
        if ($handedOver + 0.001 < $netTotal && $invoice->customer_id === null) {
            return ['ok' => false, 'errors' => ['A walk-in sale has to be paid in full — there is no account to leave '.number_format($netTotal - $handedOver, 2).' on.']];
        }

        // Each split is capped at what is still payable, exactly as the
        // checkout sheet caps them (buildSplits), so the sale is never settled
        // for more than it is worth: the excess is change, not a payment.
        //
        // Cash settles last whatever order it was entered in, because cash is
        // the tender the change comes out of. A card taken for its own figure
        // has to be recorded at that figure — capping IT would book half a
        // swipe against the sale and call the rest change.
        $ordered = array_merge(
            array_values(array_filter($tenders, fn (array $t): bool => $t['method'] !== PaymentMethod::CASH)),
            array_values(array_filter($tenders, fn (array $t): bool => $t['method'] === PaymentMethod::CASH)),
        );

        $budget = $netTotal;
        $splits = [];

        foreach ($ordered as $tender) {
            if ($budget <= 0.005) {
                break;
            }

            $amount = round(min((float) $tender['amount'], $budget), 2);
            $splits[] = [
                'method' => $tender['method'],
                'amount' => $amount,
                'reference' => trim((string) ($tender['reference'] ?? '')) ?: null,
                'card_machine_id' => $tender['method'] === PaymentMethod::CARD && ! empty($tender['card_machine_id'])
                    ? (int) $tender['card_machine_id']
                    : null,
            ];
            $budget = round($budget - $amount, 2);
        }

        // What the drawer actually keeps: the cash the sale SETTLED with, not
        // the note it was handed. The difference went back as change — the
        // same figure InvoiceService::create() banks on a fresh sale.
        $cashSettled = round(array_sum(array_map(
            fn (array $split): float => $split['method'] === PaymentMethod::CASH ? (float) $split['amount'] : 0.0,
            $splits,
        )), 2);

        try {
            DB::transaction(function () use ($invoice, $session, $splits, $handedOver, $change, $cashSettled, $wasPaid, $wasCash): void {
                app(PosSessionService::class)->lockCashierOpen((int) $session->id);
                $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                app(PaymentService::class)->replaceInvoicePayments($locked, $splits);

                $locked->refresh();

                // The receipt's tendered/change story. Only a settled sale has
                // change to show (see PosCheckoutService::checkout()), so a
                // sale left part-owing carries neither.
                $locked->update($locked->isFullyPaid() && $change > 0.001
                    ? ['tendered_amount' => round($handedOver, 2), 'change_amount' => $change]
                    : ['tendered_amount' => null, 'change_amount' => 0]);

                if ((float) $locked->balance > 0.001) {
                    app(CustomerCreditLimitService::class)->assertWithinLimit($locked->customer, (float) $locked->balance, atTill: true);
                }

                // The drawer holds the cash this sale actually took, not what
                // it first said: the shift's own row for the sale is replaced
                // rather than corrected with a second one, the same way
                // amendSale() removes it when the sale is reversed.
                CashMovement::where('pos_session_id', $session->id)
                    ->where('source', CashMovement::SOURCE_SALE)
                    ->where('note', "Sale {$locked->invoice_number}")
                    ->get()
                    ->each(fn (CashMovement $movement) => $movement->delete());

                app(CashMovementService::class)->recordSaleCash($locked, $cashSettled);

                AuditLog::record('invoice.payment_corrected', $locked, [
                    'reference' => $locked->invoice_number,
                    'was_paid' => 'Rs. '.number_format($wasPaid, 2),
                    'now_paid' => 'Rs. '.number_format((float) $locked->paid_amount, 2),
                    'was_cash' => 'Rs. '.number_format($wasCash, 2),
                    'now_cash' => 'Rs. '.number_format($cashSettled, 2),
                    'tenders' => collect($splits)
                        ->map(fn (array $split): string => $split['method'].' '.number_format($split['amount'], 2))
                        ->join(', '),
                ]);
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        $invoice->refresh();

        return [
            ...PosSaleResponse::for($invoice, $session),
            'message' => 'Payment for '.$invoice->invoice_number.' updated.',
            'tendered' => round((float) ($invoice->tendered_amount ?: $invoice->paid_amount), 2),
            'change' => round((float) $invoice->change_amount, 2),
            'balance' => round((float) $invoice->balance, 2),
            'methods_label' => collect($splits)
                ->map(fn (array $split): string => $methods->get($split['method'])?->name ?? $split['method'])
                ->unique()
                ->join(' + '),
        ];
    }

    /**
     * Who is on a till sale, for the "Edit employee" dialog.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function saleEmployees(int $invoiceId): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.checkout'), 403);

        if (! app(PosSettings::class)->employeeCommissionEnabled()) {
            return ['ok' => false, 'errors' => ['Employee selection is switched off for this business.']];
        }

        [$invoice, , $refusal] = $this->correctableSale($invoiceId);

        if ($invoice === null) {
            return ['ok' => false, 'errors' => [$refusal]];
        }

        return [
            'ok' => true,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer' => $invoice->customer?->business_name,
            'employees' => $this->saleEmployeeList($invoice),
        ];
    }

    /**
     * Change who made a till sale after its invoice was created. Nothing else
     * on the sale moves: its lines, its money and its stock all stand. The
     * share and the commission follow the new list, at the commission rate the
     * sale was made at. An empty list leaves the sale under "General".
     *
     * @param  array<int, string>  $employeeIds  employee codes, as at checkout
     * @return array<string, mixed>
     */
    #[Renderless]
    public function updateSaleEmployees(int $invoiceId, array $employeeIds): array
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.checkout'), 403);

        $settings = app(PosSettings::class);
        if (! $settings->employeeCommissionEnabled()) {
            return ['ok' => false, 'errors' => ['Employee selection is switched off for this business.']];
        }

        [$invoice, $session, $refusal] = $this->correctableSale($invoiceId);

        if ($invoice === null) {
            return ['ok' => false, 'errors' => [$refusal]];
        }

        $validator = Validator::make(['employee_ids' => $employeeIds], [
            'employee_ids' => 'present|array',
            'employee_ids.*' => 'required|string|max:30|distinct',
        ]);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->all()];
        }

        try {
            DB::transaction(function () use ($invoice, $session, $settings, $employeeIds): void {
                app(PosSessionService::class)->lockCashierOpen((int) $session->id);
                $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                $current = DB::table('invoice_employees')->where('invoice_id', $locked->id)->get(['employee_id', 'commission_rate']);
                $before = $this->saleEmployeeList($locked);

                // Someone already on the sale may stay on it after leaving;
                // only a current employee can be added.
                $chosen = Employee::query()
                    ->whereIn('employee_id', $employeeIds)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $current->pluck('employee_id')->all()))
                    ->pluck('id');

                if ($chosen->count() !== count($employeeIds)) {
                    throw new RuntimeException('Select valid employees for this sale.');
                }

                // The rate stays the one the sale was made at (a sale made
                // with nobody on it kept none, so it takes today's).
                $rate = $current->isEmpty() ? $settings->employeeCommissionRate() : $current->first()->commission_rate;

                $locked->employees()->sync($chosen->mapWithKeys(fn (int $id): array => [
                    $id => ['tenant_id' => $locked->tenant_id, 'contributor_count' => $chosen->count(), 'commission_rate' => $rate],
                ])->all());

                $after = $this->saleEmployeeList($locked);
                $names = fn (array $list): string => implode(', ', array_column($list, 'name')) ?: 'General';

                if ($before !== $after) {
                    AuditLog::record('invoice.employees_corrected', $locked, [
                        'reference' => $locked->invoice_number,
                        'was' => $names($before),
                        'now' => $names($after),
                    ]);
                }
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }

        return [
            ...PosSaleResponse::for($invoice, $session),
            'message' => 'Employees for '.$invoice->invoice_number.' updated.',
            'employees' => $this->saleEmployeeList($invoice),
        ];
    }

    /**
     * The employees on a sale, read fresh, in the terminal's own shape.
     *
     * @return list<array{id: string, name: string}>
     */
    private function saleEmployeeList(Invoice $invoice): array
    {
        return $invoice->employees()->orderBy('employees.id')->get()
            ->map(fn (Employee $employee): array => ['id' => (string) $employee->employee_id, 'name' => $employee->full_name])
            ->values()
            ->all();
    }

    /**
     * A sale of the open shift that may still have its payment rewritten, or
     * null and the reason why not. The same window the Exchange / Fix flow
     * uses: one rule for "this sale can still be corrected here", one switch
     * in Master Control that turns both off.
     *
     * @return array{0: ?Invoice, 1: ?PosSession, 2: ?string}
     */
    private function correctableSale(int $invoiceId): array
    {
        $activeSession = $this->resolveActiveSession();

        if (! $activeSession) {
            return [null, null, 'Open a till shift to correct one of its sales.'];
        }

        // Same reasoning as lastSale(): bind to the till's branch before
        // touching the branch-scoped Invoice model.
        $this->bindContextToBranch($this->resolveBranchId($activeSession));

        $invoice = Invoice::query()->with('customer:id,business_name')->find($invoiceId);

        if (! $invoice || $invoice->pos_session_id !== $activeSession->id || $invoice->channel !== 'till') {
            return [null, null, 'That sale does not belong to this till shift.'];
        }

        if (! app(PosSettings::class)->canAmendInvoice($invoice->created_at)) {
            return [null, null, 'This sale can no longer be corrected here.'];
        }

        return [$invoice, $activeSession, null];
    }

    /**
     * The claims still standing against an invoice — a voided payment's
     * transaction is soft-deleted, and those rows are history, not money.
     *
     * @return IlluminateSupportCollection<int, AppModelsSalesTransactionClaim>
     */
    private function livePaymentClaims(Invoice $invoice): Collection
    {
        return $invoice->claims()
            ->with('transaction.paymentMethod')
            ->whereHas('transaction', fn ($q) => $q->withoutTrashed())
            ->get();
    }

    private function cashClaimed(Invoice $invoice): float
    {
        return round((float) $this->livePaymentClaims($invoice)
            ->filter(fn ($claim) => $claim->transaction?->paymentMethod?->code === PaymentMethod::CASH)
            ->sum('amount'), 2);
    }

    /**
     * Why this tender cannot be written or rewritten from the till's payment
     * dialog, or null when it can.
     *
     * Credit draws down a credit note or the customer's account; a cheque is
     * a physical instrument with its own pending-and-approved life; a custom
     * method may demand details the dialog does not ask for. None of those
     * belong in a thirty-second correction at the counter — they are the
     * Exchange / Fix flow's business, or the invoice's own payment screen.
     */
    private function unrewritableTender(?string $code, ?PaymentMethod $method): ?string
    {
        if ($code === PaymentMethod::CREDIT) {
            return 'This sale was paid with credit — correct it from the credit note, or re-ring it with Exchange / Fix.';
        }

        if ($code === PaymentMethod::EXCHANGE) {
            return 'This sale was paid with returned goods (an exchange), so its payment cannot be changed here.';
        }

        if ($code === PaymentMethod::CHEQUE || $method?->requires_cheque_fields) {
            return 'A cheque payment cannot be corrected here — re-ring the sale with Exchange / Fix.';
        }

        if ($method && collect($method->fields ?? [])->contains(fn ($field) => (bool) ($field['required'] ?? false))) {
            return $method->name.' needs details this dialog does not ask for — re-ring the sale with Exchange / Fix.';
        }

        return null;
    }

    /**
     * The branch's active card machines, as the till's card-machine picker
     * shows them.
     *
     * @return array<int, array{id: int, name: string, label: string, is_ta_machine: bool}>
     */
    private function cardMachinesPayload(int $branchId): array
    {
        return CardMachine::activeForBranch($branchId)
            ->map(fn (CardMachine $machine): array => [
                'id' => (int) $machine->id,
                'name' => (string) $machine->name,
                'label' => $machine->label(),
                'is_ta_machine' => (bool) $machine->is_ta_machine,
            ])
            ->values()
            ->all();
    }

    /**
     * The tenders the payment dialog offers: everything this tenant accepts,
     * less the ones it cannot write (unrewritableTender()).
     *
     * @return array<int, array<string, mixed>>
     */
    private function rewritableMethods(): array
    {
        return PaymentMethod::where('is_active', true)
            ->whereNotIn('code', PaymentMethod::SYSTEM)
            ->orderBy('sort_order')
            ->get(['code', 'name', 'requires_reference', 'requires_cheque_fields', 'fields'])
            ->reject(fn (PaymentMethod $method) => $this->unrewritableTender($method->code, $method) !== null)
            ->map(fn (PaymentMethod $method) => [
                'code' => $method->code,
                'name' => $method->name,
                'requires_reference' => (bool) $method->requires_reference,
            ])
            ->values()
            ->all();
    }
}
