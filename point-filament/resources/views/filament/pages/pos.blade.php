{{--
    POS terminal — see App\Filament\Pages\Pos and docs/migration-plan.md §7.

    Presentation parity with the source React SPA (leolanka-inertia
    resources/js/Pages/pos.tsx + components/pos/*): full-height two-panel
    layout (products left, fixed cart column right), category/subcategory
    filters, combos strip, a fixed packaging/add-ons strip, image product
    cards, per-line quantity/price/discount/serial controls, and a checkout
    sheet with payment method tiles, custom method fields, credit notes,
    vouchers and loyalty redemption.

    Cart state (lines, quantities, discounts, running totals) is ENTIRELY
    client-side Alpine. Adding a line or nudging a quantity must never call the
    server: this replaces a zero-latency React SPA, and a Livewire round-trip
    per tap would be a severe regression. Server calls happen only at real
    boundaries — checkout, hold/resume, till/session changes, cash movements,
    amend, and the customer-dependent credit/loyalty lookup.

    Display state (expanded vs. minimized) is a persisted client-side flag in
    localStorage — deliberately NOT the browser Fullscreen API, which exits on
    print dialogs, focus changes, navigation and reloads. The flag drives a
    pure CSS overlay, survives every full-page reload (branch switch, till
    open/close, session start/end) and every print workflow, and is only ever
    changed by the minimize control (see toggleExpanded()).

    Keyboard billing is a second layout over the same component, for
    high-volume counters: the bill as a spreadsheet with an entry row for
    scanning, cells that take typing the moment the cursor lands on them,
    Space or Numpad Enter to pay; Space or Enter confirms. It lives in
    resources/views/filament/pos/keyboard/ (terminal, payment, overlays,
    script). Which one a till opens in is the tenant's default from Master
    Control (`defaultLayout`), unless the cashier has switched that till
    (`keyboardMode`; see kbStartingMode() and toggleKeyboardMode()).
--}}
<x-filament-panels::page>
    @include('filament.pos.catalog-store')
    <div
        wire:ignore
        x-data="posTerminal({
            products: [],
            packagingProducts: [],
            catalogKey: @js($catalogKey),
            bundles: @js($bundles),
            customers: @js($customers),
            employees: @js($employees),
            employeeCommissionEnabled: @js($employeeCommissionEnabled),
            canSeeTillCash: @js($canSeeTillCash),
            normalTillCashOnly: @js($normalTillCashOnly),
            heldSales: @js($heldSales),
            tills: @js($tills),
            selectedTillId: @js($selectedTillId),
            openingBalance: @js($openingBalance),
            previousClosingBalance: @js($previousClosingBalance),
            previousClosingHidden: @js($previousClosingHidden),
            steadyCashFloat: @js($steadyCashFloat),
            tillCashBehindPassword: @js($tillCashBehindPassword),
            activeSession: @js($activeSession),
            branches: @js($branches),
            selectedBranchId: @js($selectedBranchId),
            branchRequired: @js($branchRequired),
            cashMovementReasons: @js($cashMovementReasons),
            tillVarianceReasons: @js($tillVarianceReasons),
            serverPaymentMethods: @js($paymentMethods),
            serverCardMachines: @js($cardMachines),
            canCartDiscount: @js($canCartDiscount),
            canLineDiscount: @js($canLineDiscount),
            discountLimitsEnabled: @js($discountLimitsEnabled),
            canVoucher: @js($canVoucher),
            voucherIssueMode: @js($voucherIssueMode),
            voucherTypes: @js($voucherTypes),
            voucherEncashMode: @js($voucherEncashMode),
            encashableVoucherTypes: @js($encashableVoucherTypes),
            canRedeemLoyalty: @js($canRedeemLoyalty),
            canCheckout: @js($canCheckout),
            canEditUnitPrice: @js($canEditUnitPrice),
            canWithdrawCash: @js($canWithdrawCash),
            canCreateReturns: @js($canCreateReturns),
            canOverrideBatch: @js($canOverrideBatch),
            allowAmend: @js($allowAmend),
            {{-- The workspace's own switch; see the allowNegativeStock getter. --}}
            tenantAllowNegativeStock: @js($allowNegativeStock),
            lineAmountChangesQuantity: @js($lineAmountChangesQuantity),
            walkinOnly: @js($walkinOnly),
            loyaltyEnabled: @js($loyaltyEnabled),
            vouchersEnabled: @js($vouchersEnabled),
            giftVouchersEnabled: @js($giftVouchersEnabled),
            creditSalesEnabled: @js($creditSalesEnabled),
            unlistedEnabled: @js($unlistedEnabled),
            // Unlisted item codes ('*1', '*2', …): Enter on one in the search
            // box opens the unlisted item builder filled in from it
            // (openUnlistedCode()).
            unlistedCodes: @js($unlistedCodes),
            unitOptions: @js($unitOptions),
            departmentOptions: @js($departmentOptions),
            categoryOptions: @js($categoryOptions),
            cartRules: @js($cartRules),
            vatEnabled: @js($vatEnabled),
            businessName: @js($businessName),
            labelPrefix: @js($labelPrefix),
            currencySymbol: @js($currencySymbol),
            customerDisplayEnabled: @js($customerDisplayEnabled),
            customerDisplayNumpad: @js($customerDisplayNumpad),
            customerDisplayUrl: @js($customerDisplayUrl),
            defaultLayout: @js($defaultLayout),
            defaultLayoutChangedAt: @js($defaultLayoutChangedAt),
            cashReceivedConfirmationRequired: @js($cashReceivedConfirmationRequired),
            cashMovementsUrl: @js($cashMovementsUrl),
            tillsUrl: @js($tillsUrl),
            draftKey: @js($draftKey),
            amending: @js($amending),
            pendingAmendmentId: @js($pendingAmendmentId),
            canMarkAsTa: @js($canMarkAsTa),
            markAsTa: @js($canMarkAsTa),
            taStatusSaving: false,
            hasApprovalPasswordAccess: @js($hasApprovalPasswordAccess),
            approvalNeeded: @js($approvalNeeded),
            departments: @js($departments),
            departmentMapping: @js($departmentMapping),
            unlistedCategoryTree: @js($unlistedCategoryTree),
            cashierName: @js($cashierName),
            receiptLetterhead: @js($receiptLetterhead),
            receiptNumbers: @js($receiptNumbers),
            resumeHeldSaleId: @js($resumeHeldSaleId),
            isTaUser: @js($isTaUser),
            isTaEnabled: @js($isTaEnabled),
        })"
        class="fi-pos"
        {{-- `fi-pos-touch` while the touch layout is up: it covers that
             layout and every dialog and sheet it opens. Drawn for a finger —
             targets of about a fingertip (h-11 and up), chips instead of
             dropdowns, bordered fields, and an on-screen keypad for every
             number (openPad()). See the touch rules in
             resources/css/filament/app/theme.css. `fi-pos-keyboard` while
             keyboard billing is up: it only shares the bordered fields, since
             its dialogs (unlisted item, customer, payment…) use the same bare
             `fi-input`s. --}}
        :class="keyboardMode ? 'fi-pos-keyboard' : 'fi-pos-touch'"
        {{-- The page header's Fullscreen button (Pos::getHeaderActions()). --}}
        x-on:pos-expand.window="expanded || toggleExpanded()"
    >
        {{-- Two layouts over one terminal: the touchscreen layout below, and
             the keyboard billing layout (filament.pos.keyboard.*) for
             high-volume counters. Both read and write the same cart and
             checkout state; only the one in use is built (x-if), so a busy
             keyboard till is not also re-rendering a product grid it never
             shows. Master Control sets the layout tills open in; a cashier
             can switch their own till — see kbStartingMode(). --}}
        {{-- Only while the products are still on their way (loadCatalog()):
             the first time on a device, or on a slow connection. --}}
        <div
            x-cloak
            x-show="! catalogReady && (catalogWaiting || catalogProblem)"
            class="pointer-events-none fixed inset-0 z-50 flex items-center justify-center p-4"
            role="status"
        >
            <div class="flex items-center gap-2 rounded-full bg-gray-800 px-4 py-2 text-sm font-medium text-white shadow-lg">
                <x-filament::loading-indicator class="h-4 w-4" />
                <span x-text="catalogProblem || 'Loading products…'"></span>
            </div>
        </div>

        <template x-if="keyboardMode">
            @include('filament.pos.keyboard.terminal')
        </template>

        <template x-if="! keyboardMode">
        <div
            :class="expanded ? 'fixed inset-0 z-40 h-full w-full rounded-none shadow-none' : 'h-[calc(100dvh-10.5rem)] min-h-[30rem] rounded-xl shadow-sm'"
            class="flex overflow-hidden border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900"
        >
            {{-- ── Products panel ─────────────────────────────────────────── --}}
            <div
                :class="cartExpanded ? 'w-1/2 shrink-0' : 'flex-1'"
                class="flex min-w-0 flex-col border-r border-gray-200 dark:border-white/10"
            >
                <div class="shrink-0 border-b border-gray-200 dark:border-white/10">
                    <div class="p-3 pb-2">
                        <div class="flex gap-2">
                            <div class="relative min-w-0 flex-1">
                                <x-filament::icon icon="heroicon-m-magnifying-glass" class="pointer-events-none absolute inset-y-0 start-3.5 my-auto h-5 w-5 text-gray-400" />
                                <input
                                    x-ref="searchInput"
                                    type="search"
                                    autocomplete="off"
                                    x-model="search"
                                    x-on:keydown.enter="scanAdd()"
                                    :placeholder="barcodeOnly ? 'Scan or type barcode… (F1)' : 'Search or scan barcode… (F1)'"
                                    class="fi-input h-12 w-full rounded-xl border-gray-300 ps-11 pe-12 text-base dark:bg-gray-800"
                                    {{-- This box already owns Enter (scanAdd() above) — the
                                         page-wide scan listener must stay out of its way, or a
                                         scan while it is focused would be handled twice. See
                                         resources/views/filament/partials/scan-capture-script.blade.php. --}}
                                    data-scan-ignore
                                >
                                {{-- A finger cannot select-all and delete; one tap
                                     empties the box and brings the whole catalogue back. --}}
                                <button
                                    type="button"
                                    x-show="search"
                                    x-cloak
                                    x-on:click="search = ''"
                                    class="absolute inset-y-0 end-1 my-auto flex h-10 w-10 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200"
                                    aria-label="Clear search"
                                >
                                    <x-filament::icon icon="heroicon-m-x-circle" class="h-6 w-6" />
                                </button>
                            </div>
                            {{-- Barcode-only mode. Off, the box searches name, SKU,
                                 barcode and subcategory. On, it matches barcodes and
                                 nothing else — so "500" finds the codes containing it
                                 rather than every product named "500g", and a code the
                                 terminal has never seen is settled by one indexed
                                 lookup on the server instead of a guess. --}}
                            <button
                                type="button"
                                x-on:click="barcodeOnly = ! barcodeOnly; if (! touchInput) $refs.searchInput.focus()"
                                :class="barcodeOnly
                                    ? 'border-primary-600 bg-primary-600 text-white'
                                    : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/5'"
                                class="inline-flex h-12 shrink-0 items-center gap-1.5 rounded-xl border px-3.5 text-sm font-semibold transition"
                                :aria-pressed="barcodeOnly.toString()"
                                :title="barcodeOnly ? 'Searching barcodes only — tap for all fields' : 'Search all fields — tap for barcode only'"
                            >
                                <x-filament::icon icon="heroicon-m-qr-code" class="h-5 w-5" />
                                <span>Barcode</span>
                            </button>
                        </div>
                        <p class="mt-1 text-[10px] leading-snug text-gray-400 dark:text-gray-500">Barcode ON: finds codes only. OFF: searches names, codes and categories.</p>
                    </div>
                    {{-- Categories as chips, not dropdowns: one tap filters, the
                         row swipes sideways when there are more than fit, and
                         the subcategories of the chosen category appear under
                         it. A dropdown with a search box was two taps and the
                         on-screen keyboard for the same thing. Three levels:
                         Departments → Main categories → Subcategories.
                         If fewer than 3 departments, skip to main categories. --}}
                    <div class="space-y-2 px-3 pb-3">
                        {{-- Departments (first level) - only show if 3+ departments --}}
                        <template x-if="(departments || []).length >= 3">
                            <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                <button
                                    type="button"
                                    x-on:click="setDepartment('__all__')"
                                    :class="! departmentId
                                        ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                    class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                >All</button>
                                <template x-for="option in departments" :key="'dept' + option.id">
                                    <button
                                        type="button"
                                        x-on:click="setDepartment(option.id)"
                                        :class="String(departmentId) === String(option.id)
                                            ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                        class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                        x-text="option.name"
                                    ></button>
                                </template>
                            </div>
                        </template>
                        {{-- Main categories (second level) - show if department selected OR if < 3 departments --}}
                        <template x-if="(departments || []).length >= 3 ? department : true">
                            <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                <template x-for="option in mainCatOptions" :key="'mc' + option.id">
                                    <button
                                        type="button"
                                        x-on:click="setMainCat(option.id)"
                                        :class="(option.id === '__all__' ? ! mainCat : mainCat === String(option.id))
                                            ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                        class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                        x-text="option.name"
                                    ></button>
                                </template>
                            </div>
                        </template>
                        {{-- Subcategories (third level) --}}
                        <template x-if="mainCat && subCatOptions.length > 0">
                            <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                <template x-for="option in subCatOptions" :key="'sc' + option.id">
                                    <button
                                        type="button"
                                        x-on:click="setSubCat(option.id)"
                                        :class="(option.id === '__all__' ? ! subCat : subCat === String(option.id))
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-400/60 dark:bg-primary-500/15 dark:text-primary-300'
                                            : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10'"
                                        class="h-10 shrink-0 rounded-full border px-3.5 text-sm font-medium whitespace-nowrap transition-colors"
                                        x-text="option.name"
                                    ></button>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>

                <div class="flex gap-2 overflow-y-auto border-b border-gray-200 dark:border-white/10">
                    <template x-if="unlistedEnabled">
                        <div class="min-w-0 flex-1 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                            <button
                                type="button"
                                x-on:click="openUnlisted()"
                                class="flex h-11 w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-amber-400/70 bg-amber-50/60 px-3 text-sm font-semibold text-amber-700 transition hover:bg-amber-100 dark:border-amber-400/30 dark:bg-amber-400/5 dark:text-amber-400 dark:hover:bg-amber-400/10"
                                title="Sell something that is not in the system yet — no stock is recorded"
                            >
                                <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                <span>Unlisted item</span>
                            </button>
                        </div>
                    </template>

                    <template x-if="giftVouchersEnabled">
                        <div class="min-w-0 flex-1 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                            <button
                                type="button"
                                x-on:click="openGiftVoucher()"
                                class="flex h-11 w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-rose-400/70 bg-rose-50/60 px-3 text-sm font-semibold text-rose-700 transition hover:bg-rose-100 dark:border-rose-400/30 dark:bg-rose-400/5 dark:text-rose-400 dark:hover:bg-rose-400/10"
                                title="Sell a printed gift voucher for the amount the customer pays"
                            >
                                <x-filament::icon icon="heroicon-m-gift" class="h-5 w-5" />
                                <span>Gift voucher</span>
                            </button>
                        </div>
                    </template>

                    <div class="min-w-0 flex-1 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                        <button
                            type="button"
                            x-on:click="openQuickProduct()"
                            class="flex h-11 w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-blue-400/70 bg-blue-50/60 px-3 text-sm font-semibold text-blue-700 transition hover:bg-blue-100 dark:border-blue-400/30 dark:bg-blue-400/5 dark:text-blue-400 dark:hover:bg-blue-400/10"
                            title="Create a new product and add opening stock straight from the till"
                        >
                            <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                            <span>New product</span>
                        </button>
                    </div>
                </div>

                {{-- Combos strip ── --}}
                <template x-if="bundles.length > 0">
                    <div class="shrink-0 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                        <div class="mb-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">Combos</div>
                        <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                            <template x-for="bundle in bundles" :key="bundle.id">
                                <button
                                    type="button"
                                    x-on:click="addBundle(bundle)"
                                    :title="bundle.components.map(c => c.quantity + 'x ' + c.name).join(', ')"
                                    class="min-h-14 max-w-56 shrink-0 rounded-xl border border-primary-400/40 bg-primary-500/5 px-4 py-2 text-start hover:bg-primary-500/10"
                                >
                                    <div class="line-clamp-2 text-sm leading-snug font-medium" x-text="bundle.name"></div>
                                    <div class="text-sm font-bold text-primary-600 tabular-nums dark:text-primary-400" x-text="money(bundle.sale_price)"></div>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Packaging & add-ons strip ──
                    Ordinary products under the "Packaging & Add-ons" system
                    category, pinned here instead of scrolling away inside the
                    grid: a cashier reaches for a bag at the END of a sale, so
                    it has to stay put. Hidden entirely when the tenant has no
                    active packaging products. Cards are deliberately smaller
                    than the grid's, grouped under their subcategory, and add
                    to the cart through addProduct() like anything else. --}}
                <template x-if="packagingProducts.length > 0">
                    <div class="shrink-0 border-b border-gray-200 bg-amber-50/50 px-3 py-2 dark:border-white/10 dark:bg-amber-400/[0.04]">
                        <div class="mb-1.5 flex items-center gap-1.5">
                            <x-filament::icon icon="heroicon-m-shopping-bag" class="h-3.5 w-3.5 text-amber-600 dark:text-amber-400" />
                            <span class="text-[11px] font-semibold tracking-wide text-amber-700 uppercase dark:text-amber-400">Packaging &amp; Add-ons</span>
                        </div>
                        <div class="fi-pos-strip flex gap-3 overflow-x-auto pt-1.5 pb-1">
                            {{-- The separator is bound off the loop index, not
                                a `first:` variant: the x-for <template> is
                                itself the container's first child, so
                                :first-child would never match a real group. --}}
                            <template x-for="(group, i) in packagingGroups" :key="group.name">
                                <div
                                    class="flex shrink-0 flex-col gap-1"
                                    :class="i === 0 ? '' : 'border-s border-amber-500/20 ps-3'"
                                >
                                    <div class="text-[10px] font-medium tracking-wide text-gray-500 uppercase dark:text-gray-400" x-text="group.name"></div>
                                    <div class="flex gap-2">
                                        <template x-for="product in group.products" :key="'pk' + product.id">
                                            <button
                                                type="button"
                                                x-on:click="(product.quantity > 0 || allowNegativeStock) && addProduct(product)"
                                                :disabled="product.quantity <= 0 && ! allowNegativeStock"
                                                :title="product.name"
                                                class="relative min-h-14 w-28 shrink-0 rounded-xl border border-amber-500/30 bg-white px-2.5 py-2 text-start transition-colors disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-800"
                                                :class="product.quantity > 0 || allowNegativeStock ? 'hover:border-amber-500/60 hover:bg-amber-50 dark:hover:bg-amber-400/10' : ''"
                                            >
                                                <template x-if="cartLineFor(product)">
                                                    <span class="absolute -top-1.5 -end-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-primary-600 px-1 text-[10px] font-bold text-white" :title="formatQtyWithUnit(cartLineFor(product).quantity, product.base_unit) + ' in cart'" x-text="formatQty(cartLineFor(product).quantity)"></span>
                                                </template>
                                                <div class="line-clamp-2 text-xs leading-tight font-medium" x-text="product.name"></div>
                                                <div class="mt-0.5 text-xs font-bold text-amber-700 tabular-nums dark:text-amber-400" x-text="priceLabel(product)"></div>
                                                <template x-if="product.quantity <= 0 && ! allowNegativeStock">
                                                    <div class="text-[9px] font-bold text-red-500">OUT OF STOCK</div>
                                                </template>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Columns follow the panel's own width (a container query),
                     not the window's: the panel is half the screen in table
                     view and most of it in card view, and a card has to stay
                     wide enough to hit with a thumb either way. --}}
                <div class="@container min-h-0 flex-1 overflow-y-auto">
                    <div class="grid grid-cols-2 gap-3 p-3 @lg:grid-cols-3 @2xl:grid-cols-4 @4xl:grid-cols-5 @6xl:grid-cols-6">
                        <template x-for="p in visibleProducts" :key="'p' + p.id">
                            @include('filament.pos.product-card', [
                                'dimClass' => "(! allowNegativeStock && p.quantity <= 0) || p.lot_count === 0 ? 'pointer-events-none opacity-50' : 'cursor-pointer hover:shadow-md'",
                                'showSku' => false,
                                'noLotExpr' => "p.lot_count === 0",
                                'showNegativeStock' => true,
                            ])
                        </template>
                        <template x-if="catalogReady && filteredProducts.length === 0">
                            <div class="col-span-full py-12 text-center text-sm text-gray-500">No products found</div>
                        </template>
                        {{-- The grid draws at most VellixCatalog.RENDER_LIMIT cards.
                             Say so plainly rather than pretending the rest are not
                             there — the operator narrows with a category or a few
                             more characters. --}}
                        <template x-if="hiddenCount > 0">
                            <div class="col-span-full py-4 text-center text-xs text-gray-500 dark:text-gray-400">
                                Showing <span class="font-semibold" x-text="visibleProducts.length"></span>
                                of <span class="font-semibold" x-text="filteredProducts.length"></span> matches —
                                keep typing or pick a category to narrow it down.
                            </div>
                        </template>
                    </div>
                </div>
            </div>

            {{-- ── Cart panel ────────────────────────────────────────────── --}}
            <div
                :class="cartExpanded ? 'w-1/2' : 'w-80 xl:w-96'"
                class="flex shrink-0 flex-col bg-gray-50/50 dark:bg-gray-950/30"
            >
                {{-- Tenant identity — the configured business name, never the
                     system default (Master Control → Invoice → Business name). --}}
                <div class="shrink-0 border-b border-gray-200 bg-white px-3 py-2 dark:border-white/10 dark:bg-gray-900">
                    <div class="truncate text-center text-sm font-bold text-gray-800 dark:text-gray-100" x-text="businessName || 'POS'"></div>
                </div>
                {{-- Sales rung up instantly that have not reached the server yet.
                     Hidden while none are waiting. Here as well as in the top bar
                     because the terminal's fullscreen mode hides the top bar. --}}
                <div class="flex shrink-0 justify-center">
                    @include('filament.partials.pos-outbox-badge', ['block' => true])
                </div>
                {{-- This till cannot keep sales the proper way when the network
                     drops (signed in from Master Control, a browser whose store
                     will not open). Said up front, not when a sale fails. --}}
                <template x-if="offlineProblem">
                    <div class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                        <div class="font-semibold">Offline sales</div>
                        <div class="mt-0.5" x-text="offlineProblem"></div>
                    </div>
                </template>
                {{-- The server could not post an instant sale by itself. The
                     customer already has their goods and their receipt;
                     the sale is safe on the server and a manager has been told. --}}
                <template x-if="syncIssue">
                    <div class="shrink-0 border-b border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                        <div class="font-semibold">A sale is waiting for a manager's review</div>
                        <div class="mt-0.5">
                            <span class="font-mono" x-text="syncIssue.reference"></span>:
                            <span x-text="syncIssue.message"></span>
                        </div>
                        <button type="button" class="mt-1 underline" x-on:click="syncIssue = null">Dismiss</button>
                    </div>
                </template>
                <template x-if="amending">
                    <div class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                        Correction in progress: the original invoice is voided. Edit this cart and complete checkout to create its replacement.
                    </div>
                </template>
                {{-- Branch section ── --}}
                <div class="shrink-0 border-b border-gray-200 bg-gray-100/50 px-3 py-2 dark:border-white/10 dark:bg-white/5">
                    <div class="mb-1 flex flex-wrap items-center gap-1.5">
                        <div class="order-1 flex min-w-0 flex-1 items-center gap-1.5">
                            <x-filament::icon icon="heroicon-m-building-library" class="h-3.5 w-3.5 shrink-0 text-gray-500 dark:text-gray-400" />
                            <span class="truncate text-xs font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">Branch</span>
                        </div>
                        <div class="flex flex-wrap gap-1.5" :class="cartExpanded ? 'order-2' : 'order-3 basis-full'">
                        <div class="fi-pos-action-slot">
                        <button
                            type="button"
                            x-on:click="heldOpen = true"
                            aria-label="Held sales"
                            style="--fi-pos-action-expanded: 8rem; --fi-pos-action-label-width: 5rem"
                            class="fi-pos-action relative rounded-lg border transition"
                            :class="[
                                heldSales.length > 0
                                    ? 'border-amber-500 bg-amber-100 text-amber-700 hover:bg-amber-200 dark:border-amber-400 dark:bg-amber-500/20 dark:text-amber-300 dark:hover:bg-amber-500/30'
                                    : 'border-gray-300 bg-gray-100 text-gray-700 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10',
                            ]"
                        >
                            <span class="fi-pos-action-label text-xs font-semibold">Held sales</span>
                            <x-filament::icon
                                icon="heroicon-m-pause-circle"
                                class="h-5 w-5"
                            />

                            <template x-if="heldSales.length > 0">
                                <span
                                    class="absolute -top-1 -end-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold leading-none text-white ring-2 ring-white dark:ring-gray-900"
                                    x-text="heldSales.length"
                                ></span>
                            </template>
                        </button>
                        </div>
                        <div class="fi-pos-action-slot">
                        <button
                            type="button"
                            x-on:click="openStockWithdrawal()"
                            aria-label="Stock withdrawal"
                            style="--fi-pos-action-expanded: 10rem; --fi-pos-action-label-width: 7rem"
                            class="fi-pos-action rounded-lg border border-primary-300 text-primary-700 hover:bg-primary-50 dark:border-primary-500/40 dark:text-primary-300 dark:hover:bg-primary-500/10"
                        >
                            <span class="fi-pos-action-label text-xs font-semibold">Stock withdrawal</span>
                            <x-filament::icon icon="heroicon-m-archive-box-arrow-down" class="h-5 w-5" />
                        </button>
                        </div>
                        </div>
                        <div class="flex flex-wrap gap-1.5" :class="cartExpanded ? 'order-3' : 'order-2'">
                        <div class="fi-pos-action-slot">
                        <button
                            type="button"
                            x-on:click="toggleCartExpanded()"
                            :aria-label="cartExpanded ? 'Switch to compact cart' : 'Switch to full table view'"
                            style="--fi-pos-action-expanded: 11rem; --fi-pos-action-label-width: 8rem"
                            class="fi-pos-action rounded-lg border transition-colors"
                            :class="cartExpanded
                                ? 'border-primary-500 bg-primary-500/10 text-primary-600 dark:border-primary-400/40 dark:text-primary-400'
                                : 'border-gray-300 text-gray-500 hover:bg-gray-200 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10'"
                        >
                            <span class="fi-pos-action-label text-xs font-semibold" x-text="cartExpanded ? 'Compact cart' : 'Full table view'"></span>
                            <x-filament::icon icon="heroicon-m-table-cells" class="h-5 w-5" />
                        </button>
                        </div>
                        {{-- Keyboard billing layout (filament.pos.keyboard.*). --}}
                        <div class="fi-pos-action-slot">
                        <button
                            type="button"
                            x-on:click="toggleKeyboardMode()"
                            aria-label="Switch to keyboard billing"
                            aria-keyshortcuts="Control+Alt+K"
                            style="--fi-pos-action-expanded: 10rem; --fi-pos-action-label-width: 7rem"
                            class="fi-pos-action rounded-lg border border-gray-300 text-gray-500 transition-colors hover:bg-gray-200 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10"
                        >
                            <span class="fi-pos-action-label text-xs font-semibold">Keyboard billing</span>
                            <x-filament::icon icon="heroicon-m-command-line" class="h-5 w-5" />
                        </button>
                        </div>
                        <div class="fi-pos-action-slot">
                        <button
                            type="button"
                            x-on:click="toggleExpanded()"
                            :aria-label="expanded ? 'Exit fullscreen' : 'Enter fullscreen'"
                            style="--fi-pos-action-expanded: 9rem; --fi-pos-action-label-width: 6rem"
                            class="fi-pos-action rounded-lg border border-red-500 bg-red-500/10 text-red-400 hover:bg-red-500/20 dark:border-red-400/40 dark:text-red-400 dark:hover:bg-red-500/20"
                        >
                            <span class="fi-pos-action-label text-xs font-semibold" x-text="expanded ? 'Exit fullscreen' : 'Enter fullscreen'"></span>
                            <x-filament::icon x-show="!expanded" icon="heroicon-m-arrows-pointing-out" class="h-5 w-5" />
                            <x-filament::icon x-show="expanded" icon="heroicon-m-arrows-pointing-in" class="h-5 w-5" />
                        </button>
                        </div>
                        {{-- Customer-facing second screen. Only rendered while
                             Master Control has it switched on; the route it
                             opens re-checks the same switch, so this is an
                             affordance, never the permission. Green = a
                             display window is currently talking to us. --}}
                        <template x-if="customerDisplayEnabled">
                            <div class="fi-pos-action-slot">
                            <button
                                type="button"
                                x-on:click="toggleCustomerDisplay()"
                                :aria-label="displayConnected ? 'Close customer display' : 'Open customer display'"
                                style="--fi-pos-action-expanded: 10rem; --fi-pos-action-label-width: 7rem"
                                class="fi-pos-action rounded-lg border transition-colors"
                                :class="displayConnected
                                    ? 'border-emerald-500 bg-emerald-500/10 text-emerald-600 dark:border-emerald-400/40 dark:text-emerald-400'
                                    : 'border-gray-300 text-gray-500 hover:bg-gray-200 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10'"
                            >
                                <span class="fi-pos-action-label text-xs font-semibold">Customer display</span>
                                <x-filament::icon icon="heroicon-m-tv" class="h-5 w-5" />
                                <span
                                    x-show="displayConnected"
                                    class="absolute -top-1 -end-1 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-white dark:ring-gray-900"
                                ></span>
                            </button>
                            </div>
                        </template>
                        </div>
                    </div>
                    <template x-if="! activeSession && branches.length > 1">
                        <select
                            class="fi-input h-11 w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                            :value="selectedBranchId ?? ''"
                            x-on:change="switchBranch($event.target.value)"
                        >
                            <option value="" x-text="selectedBranchId ? branches.find(b => b.id === selectedBranchId)?.name ?? 'Branch' : 'Select branch…'"></option>
                            <template x-for="branch in branches" :key="branch.id">
                                <option :value="branch.id" x-text="branch.name"></option>
                            </template>
                        </select>
                    </template>
                    <template x-if="activeSession || branches.length <= 1">
                        <div class="text-xs font-medium" x-text="activeSession?.branch_name ?? branches.find(b => b.id === selectedBranchId)?.name ?? 'No branch assigned'"></div>
                    </template>
                </div>

                {{-- Till section ── --}}
                <div class="shrink-0 border-b border-gray-200 bg-gray-100/50 px-3 py-2 dark:border-white/10 dark:bg-white/5">
                    {{-- Same as the branch row: in the compact cart the till's
                         buttons take a full line rather than running off the edge. --}}
                    <div class="mb-1 flex flex-wrap items-center gap-1.5">
                        <x-filament::icon icon="heroicon-m-banknotes" class="h-3.5 w-3.5 text-gray-500 dark:text-gray-400" />
                        <span class="flex-1 text-xs font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">Till</span>
                        <template x-if="canCreateReturns">
                            <button
                                type="button"
                                x-on:click="openReturn()"
                                :class="cartExpanded ? '' : 'flex-1 justify-center'"
                                class="flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium whitespace-nowrap text-gray-600 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                            >
                                <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-4 w-4" />
                                Return
                            </button>
                        </template>
                        {{-- Cash a voucher out for its holder (a school voucher,
                             less commission) — see voucher-encash.blade.php. --}}
                        <template x-if="activeSession && voucherEncashMode">
                            <button
                                type="button"
                                x-on:click="voucherEncashOpen = true"
                                :class="cartExpanded ? '' : 'flex-1 justify-center'"
                                class="flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium whitespace-nowrap text-gray-600 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                title="Pay cash for a voucher (e.g. a school voucher), less commission"
                            >
                                <x-filament::icon icon="heroicon-m-ticket" class="h-4 w-4" />
                                Voucher Cash
                            </button>
                        </template>
                        <template x-if="activeSession && canWithdrawCash">
                            <div class="flex gap-1.5" :class="cartExpanded ? '' : 'basis-full'">
                                <button
                                    type="button"
                                    x-on:click="openWithdraw()"
                                    :class="cartExpanded ? '' : 'flex-1 justify-center'"
                                    class="flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium whitespace-nowrap text-gray-600 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                >
                                    <x-filament::icon icon="heroicon-m-arrow-path" class="h-4 w-4" />
                                    Cash Out
                                </button>
                                <button
                                    type="button"
                                    x-on:click="openCloseTill()"
                                    :class="cartExpanded ? '' : 'flex-1 justify-center'"
                                    class="flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium whitespace-nowrap text-gray-600 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                >
                                    <x-filament::icon icon="heroicon-m-lock-closed" class="h-4 w-4" />
                                    Close
                                </button>
                                <button
                                    type="button"
                                    x-on:click="printTaReport()"
                                    x-show="isTaUser && isTaEnabled"
                                    x-cloak
                                    :class="cartExpanded ? '' : 'flex-1 justify-center'"
                                    class="flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium whitespace-nowrap text-gray-600 hover:bg-gray-200 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                >
                                    <x-filament::icon icon="heroicon-m-printer" class="h-4 w-4" />
                                    Print Day Report
                                </button>
                            </div>
                        </template>
                    </div>
                    <template x-if="activeSession">
                        <div class="flex items-center justify-between text-xs">
                            <span class="flex items-center gap-1 font-medium">
                                <x-filament::icon icon="heroicon-m-lock-closed" class="h-3 w-3" />
                                <span x-text="activeSession.till_name"></span>
                            </span>
                            <a x-show="canSeeTillCash" :href="cashMovementsUrl" class="-my-2 inline-flex min-h-10 items-center text-primary-600 hover:underline dark:text-primary-400">
                                Expected: <span class="tabular-nums" x-text="money(activeSession.expected_cash)"></span>
                            </a>
                        </div>
                    </template>
                    <template x-if="! activeSession && tills.length === 0">
                        <div class="text-xs leading-tight text-gray-500 dark:text-gray-400">
                            No till available for this branch.
                            <br>
                            <a :href="tillsUrl" class="font-medium text-primary-600 hover:underline dark:text-primary-400">Create a till</a> to start selling.
                        </div>
                    </template>
                    <template x-if="! activeSession && tills.length === 1">
                        <div class="text-xs font-medium" x-text="tills[0].name"></div>
                    </template>
                    <template x-if="! activeSession && tills.length > 1">
                        <select
                            class="fi-input h-11 w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                            :value="selectedTillId ?? ''"
                            x-on:change="tillId = Number($event.target.value) || null; assignTill()"
                        >
                            <option value="">Select till…</option>
                            <template x-for="till in tills" :key="till.id">
                                <option :value="till.id" x-text="till.name"></option>
                            </template>
                        </select>
                    </template>
                </div>

                {{-- Customer section ── --}}
                <template x-if="! walkinOnly">
                    <div class="shrink-0 border-b border-gray-200 bg-gray-100/50 px-3 py-2 dark:border-white/10 dark:bg-white/5">
                        <div class="mb-1 flex items-center gap-2">
                            <span class="min-w-0 flex-1 truncate text-sm font-semibold" x-text="selectedCustomer?.business_name ?? `Customer's Name`"></span>
                            <template x-if="customerId">
                                <button type="button" class="flex h-10 shrink-0 items-center rounded-lg px-3 text-sm font-medium text-primary-600 hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-500/10" x-on:click="selectCustomer('')">Change</button>
                            </template>
                            <button
                                type="button"
                                x-on:click="$dispatch('open-quick-customer')"
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-primary-500 bg-primary-50 text-primary-600 transition hover:bg-primary-100 dark:border-primary-400/50 dark:bg-primary-500/10 dark:text-primary-400"
                                title="Add new customer"
                            >
                                <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />
                            </button>
                        </div>
                        <div class="relative" x-data="alpineCombobox({
                                get options() { return customers.map(c => ({ id: c.id, name: c.business_name, phone: c.phone, nic: c.nic })) },
                                get value() { return customerId },
                                placeholder: 'Walk-in Customer',
                                searchPlaceholder: 'Search customers…',
                                onchange: (id) => selectCustomer(id),
                            })" x-on:click.outside="open = false">
                            <button
                                type="button"
                                x-on:click="toggle"
                                class="flex h-11 w-full items-center justify-between rounded-lg border border-gray-300 bg-white px-3 text-sm shadow-sm hover:border-primary-400 dark:border-white/10 dark:bg-gray-800"
                            >
                                <span class="truncate text-gray-500 dark:text-gray-400" x-text="selected ? selected.name : placeholder"></span>
                                <x-filament::icon icon="heroicon-m-chevron-up-down" class="ms-2 h-5 w-5 shrink-0 text-gray-400" />
                            </button>
                            <div x-show="open" x-cloak class="absolute start-0 end-0 top-[calc(100%+4px)] z-30 overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900">
                                <div class="flex h-12 items-center gap-2 border-b border-gray-100 px-3 dark:border-white/10">
                                    <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-4 w-4 shrink-0 text-gray-400" />
                                    <input
                                        x-ref="search"
                                        type="text"
                                        x-model="query"
                                        x-on:keydown.enter="select(filtered[highlighted] ?? null)"
                                        x-on:keydown.arrow-down.prevent="highlighted = Math.min(highlighted + 1, filtered.length - 1)"
                                        x-on:keydown.arrow-up.prevent="highlighted = Math.max(highlighted - 1, 0)"
                                        x-on:keydown.escape="open = false"
                                        :placeholder="searchPlaceholder"
                                        class="h-full flex-1 bg-transparent text-base outline-none"
                                        autocomplete="off"
                                    >
                                </div>
                                <div class="max-h-72 overflow-y-auto py-1">
                                    <template x-if="filtered.length === 0">
                                        <p class="px-3 py-3 text-center text-sm text-gray-500">No results found.</p>
                                    </template>
                                    <template x-for="(option, i) in filtered" :key="option.id">
                                        <button
                                            type="button"
                                            role="option"
                                            x-on:mousedown.prevent
                                            x-on:click="select(option)"
                                            x-on:mouseenter="highlighted = i"
                                            class="flex min-h-11 w-full items-center gap-2 px-3 py-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-white/5"
                                            :class="highlighted === i ? 'bg-gray-50 dark:bg-white/5' : ''"
                                        >
                                            <x-filament::icon icon="heroicon-m-check" class="h-4 w-4 shrink-0" x-bind:class="selected && String(option.id) === String(selected.id) ? '' : 'opacity-0'" />
                                            <span x-text="option.name"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </div>

                        {{-- Member chip ── --}}
                        <template x-if="customerId && (loyaltyProgram || creditBalance > 0)">
                            <div class="mt-2 flex items-center gap-2 rounded-md bg-primary-50 px-2 py-1.5 text-xs dark:bg-primary-500/10">
                                <template x-if="customerContextData.loyalty_tier">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 font-semibold" x-text="customerContextData.loyalty_tier" x-bind:class="customerContextData.loyalty_tier_color ? 'bg-' + customerContextData.loyalty_tier_color + '-100 text-' + customerContextData.loyalty_tier_color + '-700 dark:bg-' + customerContextData.loyalty_tier_color + '-500/20 dark:text-' + customerContextData.loyalty_tier_color + '-400' : 'bg-primary-100 text-primary-700 dark:bg-primary-500/20 dark:text-primary-400'"></span>
                                </template>
                                <template x-if="loyaltyProgram">
                                    <span x-text="loyaltyBalance.toLocaleString() + ' pts'"></span>
                                </template>
                                <template x-if="creditBalance > 0">
                                    <span x-text="money(creditBalance) + ' store credit'"></span>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>

                {{-- Who is making the sale ── --}}
                @if ($employeeCommissionEnabled)
                    @include('filament.pos.bill-employees', ['touch' => true])
                @endif

                {{-- A return staged as Refund With Exchange ── --}}
                @include('filament.pos.exchange-strip')

                {{-- Cart lines ──
                     x-ref so a newly added line can be scrolled to — see
                     scrollCartToEnd(). A cart that grows off the bottom of its
                     own column is a cart the cashier has to go looking for. --}}
                <div x-ref="cartList" class="min-h-0 flex-1 overflow-y-auto">
                    <template x-if="cart.length === 0">
                        <div class="py-12 text-center text-sm text-gray-500">No Item Selected</div>
                    </template>

                    {{-- Compact card view (narrow column) ──
                         Laid out for a thumb: the stepper and the line total
                         share a row of their own, and the bin sits in the top
                         corner — away from "+", so reaching for one more never
                         lands on "remove". Under a finger the numbers open the
                         on-screen keypad (padQty / padLineAmount /
                         padUnitPrice); a mouse still types straight into them. --}}
                    <template x-if="! cartExpanded">
                    <div>
                    <template x-for="line in cart" :key="line.key">
                        <div class="border-b border-gray-200 px-3 py-3 dark:border-white/10">
                            {{-- Bundle line ── --}}
                            <template x-if="line.bundle_id">
                                <div>
                                    <div class="flex items-start gap-2">
                                        <div class="min-w-0 flex-1">
                                            <div class="text-sm leading-snug font-medium" x-text="line.name + ' (combo)'"></div>
                                            <div class="text-sm font-semibold text-primary-600 tabular-nums dark:text-primary-400" x-text="money(line.price)"></div>
                                        </div>
                                        <button type="button" x-on:click="removeItem(line)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Remove" title="Remove">
                                            <x-filament::icon icon="heroicon-m-trash" class="h-5 w-5" />
                                        </button>
                                    </div>
                                    <div class="mt-2 flex items-center justify-between gap-2">
                                        <div class="flex items-center gap-1.5">
                                            <button type="button" x-on:click="bumpQty(line, -1)" class="flex h-11 w-11 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One less">
                                                <x-filament::icon icon="heroicon-m-minus" class="h-5 w-5" />
                                            </button>
                                            <span class="w-10 text-center text-base font-semibold tabular-nums" x-text="formatQty(line.quantity)"></span>
                                            <button type="button" x-on:click="bumpQty(line, 1)" class="flex h-11 w-11 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One more">
                                                <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                            </button>
                                        </div>
                                        <span class="text-base font-bold tabular-nums" x-text="money(line.price * line.quantity)"></span>
                                    </div>
                                </div>
                            </template>

                            {{-- Product line ── --}}
                            <template x-if="! line.bundle_id">
                                <div>
                                    <div class="flex items-start gap-2">
                                        <div class="min-w-0 flex-1">
                                            <div class="flex items-start gap-1">
                                                <div class="line-clamp-2 text-sm leading-snug font-medium" x-text="line.name"></div>
                                                <template x-if="line.is_unlisted">
                                                    <button type="button" x-on:click="line.gift_voucher_code ? editGiftVoucher(line) : editUnlisted(line)" :title="line.gift_voucher_code ? 'Change this gift voucher' : 'Edit this unlisted item'" class="-my-2 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-primary-600 dark:hover:bg-white/10 dark:hover:text-primary-400">
                                                        <x-filament::icon icon="heroicon-m-pencil-square" class="h-5 w-5" />
                                                    </button>
                                                </template>
                                            </div>
                                            <template x-if="line.gift_voucher_code">
                                                <div><div class="text-[10px] font-semibold tracking-wide text-rose-600 uppercase dark:text-rose-400">Gift voucher · issued on payment</div><div class="text-[11px] leading-snug text-gray-500 dark:text-gray-400" x-text="giftTermsLabel(line)"></div></div>
                                            </template>
                                            <template x-if="line.is_unlisted && ! line.gift_voucher_code">
                                                <div class="text-[10px] font-semibold tracking-wide text-amber-600 uppercase dark:text-amber-400">
                                                    <span x-text="unlistedTag(line) + ' · no stock'"></span>
                                                    {{-- The categories it was filed under, when the operator picked any. --}}
                                                    <span x-show="unlistedCategoryLabel(line)" x-text="'· ' + unlistedCategoryLabel(line)" class="font-medium tracking-normal text-gray-500 normal-case dark:text-gray-400"></span>
                                                </div>
                                            </template>
                                            <div class="flex items-center gap-1.5">
                                                <template x-if="lineDiscount(line) > 0 || lineDealDiscount(line) > 0">
                                                    <div class="flex items-center gap-1.5">
                                                        <span class="text-xs text-gray-500 line-through" x-text="money(lineGross(line))"></span>
                                                        <span class="text-sm font-semibold text-green-700 tabular-nums dark:text-green-400" x-text="money(lineNet(line))"></span>
                                                    </div>
                                                </template>
                                                <template x-if="! (lineDiscount(line) > 0 || lineDealDiscount(line) > 0)">
                                                    <span class="text-sm font-semibold text-primary-600 tabular-nums dark:text-primary-400" x-text="money(line.price)"></span>
                                                </template>
                                            </div>
                                            <template x-if="canEditUnitPrice && line.product_id && ! line.is_unlisted && (line.is_batch_tracked === false || hasLot(line))">
                                                <label class="mt-1.5 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                                    <span>Unit price Rs.</span>
                                                    <input type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01"
                                                        data-pad="decimal"
                                                        x-on:click="padUnitPrice($event, line)"
                                                        :value="line.price" x-on:change="setUnitPrice(line, $event.target)"
                                                        class="fi-input h-10 w-28 rounded-lg border-gray-300 px-2 text-end text-sm tabular-nums dark:bg-gray-800"
                                                        aria-label="Unit price">
                                                </label>
                                            </template>
                                        </div>
                                        <button type="button" x-on:click="removeItem(line)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Remove" title="Remove">
                                            <x-filament::icon icon="heroicon-m-trash" class="h-5 w-5" />
                                        </button>
                                    </div>

                                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                                        <div class="flex flex-col items-center gap-0.5">
                                            <div class="flex items-center gap-1.5">
                                                <button type="button" x-on:click="bumpQty(line, -stepFor(line))" title="Remove one step — 1 for whole units, 0.1 for kilos" class="flex h-11 w-11 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One less">
                                                    <x-filament::icon icon="heroicon-m-minus" class="h-5 w-5" />
                                                </button>
                                                <input
                                                    type="text" inputmode="decimal"
                                                    data-pad="decimal"
                                                    x-on:click="padQty($event, line)"
                                                    :value="line.quantity"
                                                    x-on:input="line._qtyText = $event.target.value"
                                                    x-on:change="setQty(line, $event.target.value)"
                                                    x-on:blur="line._qtyText = null"
                                                    class="fi-input h-11 w-14 rounded-lg border-gray-300 px-1 py-0 text-center text-base font-semibold tabular-nums dark:bg-gray-800"
                                                    aria-label="Quantity"
                                                >
                                                <button type="button" x-on:click="bumpQty(line, stepFor(line))" title="Add one step — 1 for whole units, 0.1 for kilos" class="flex h-11 w-11 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One more">
                                                    <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                                </button>
                                            </div>
                                            <span x-show="line.base_unit" class="text-[10px] leading-none text-gray-500 dark:text-gray-400" x-text="line.base_unit?.code || line.base_unit?.name"></span>
                                        </div>

                                        {{-- The Master Control switch chooses whether this amount edits quantity or unit price. --}}
                                        <div class="flex shrink-0 items-center gap-1">
                                            <span class="text-sm font-medium text-gray-500 dark:text-gray-400">Rs.</span>
                                            <input
                                                type="text" inputmode="decimal"
                                                data-pad="decimal"
                                                x-on:click="padLineAmount($event, line)"
                                                :value="(line.quantity * line.price).toFixed(2)"
                                                x-on:input="line._amtText = $event.target.value"
                                                x-on:change="setLineAmount(line, $event.target.value, $event.target)"
                                                x-on:blur="line._amtText = null"
                                                :readonly="!lineAmountChangesQuantity && !canEditUnitPrice"
                                                class="fi-input h-11 w-24 rounded-lg border-gray-300 px-1 py-0 text-center text-base font-bold tabular-nums dark:bg-gray-800"
                                                aria-label="Line amount"
                                            >
                                        </div>
                                    </div>

                                    <template x-if="line.deal || canLineDiscount">
                                        <div class="mt-2 flex flex-wrap items-center gap-2">
                                            <template x-if="line.deal">
                                                <span class="truncate rounded-md border border-amber-600 bg-amber-600/10 px-2 py-1 text-xs font-medium text-amber-700 dark:text-amber-400" x-text="line.deal.name + ' − ' + money(lineDealDiscount(line))"></span>
                                            </template>
                                            <template x-if="canLineDiscount">
                                                <div class="relative inline-block" x-on:click.outside="open = false" x-data="discountPopover({
                                                        title: 'Discount per unit',
                                                        hint: 'Rs. comes off each unit — total off = Rs. × quantity',
                                                        get limitText() { return discountLimitText(line) },
                                                        get type() { return line.discount_type },
                                                        get value() { return line.discount_value },
                                                        onapply: (type, value) => applyLineDiscount(line, type, value),
                                                        onclear: () => { line.discount_type = null; line.discount_value = 0 },
                                                    })">
                                                    <button
                                                        type="button"
                                                        x-on:click="toggle"
                                                        class="flex h-10 items-center gap-1.5 rounded-lg border px-3 text-sm font-medium transition-colors"
                                                        :class="hasDiscount ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10'"
                                                    >
                                                        <x-filament::icon icon="heroicon-m-tag" class="h-4 w-4" />
                                                        <span x-text="hasDiscount ? (type === 'percentage' ? '-' + value + '%' : '-' + money(value) + '/u') : 'Discount'"></span>
                                                    </button>
                                                    @include('filament.pos.discount-popover', ['heading' => 'Discount per unit', 'note' => 'Rs. applies to each unit — total off = Rs. × quantity', 'position' => 'start-0 top-full mt-1'])
                                                </div>
                                            </template>
                                        </div>
                                    </template>

                                    {{-- Selected lot — every product line prices from a lot, so the
                                         consignment the units come from is always shown and changeable.
                                         The WHOLE row is the click target (a real <button>, not a
                                         label plus a small separate button off to the side) so there's
                                         one obvious, generously-sized place to tap to change it. --}}
                                    <template x-if="line.product_id && line.is_batch_tracked !== false">
                                        <button
                                            type="button"
                                            x-on:click="openLotPicker(line.product_id, line)"
                                            :disabled="lotPickerLoading"
                                            class="mt-2 flex min-h-11 w-full items-center gap-2 rounded-lg border px-3 py-2 text-start text-xs transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                            :class="hasLot(line)
                                                ? 'border-gray-200 bg-gray-100/60 hover:border-primary-400 hover:bg-primary-50 dark:border-white/10 dark:bg-white/5 dark:hover:border-primary-500/40 dark:hover:bg-primary-500/10'
                                                : 'border-amber-400/60 bg-amber-50 hover:bg-amber-100 dark:border-amber-400/30 dark:bg-amber-400/10 dark:hover:bg-amber-400/20'"
                                        >
                                            <template x-if="hasLot(line)">
                                                <span class="min-w-0 flex-1 truncate text-gray-600 dark:text-gray-400" :title="lotTitle(line)">
                                                    <span class="font-semibold text-gray-800 dark:text-gray-200" x-text="lotNumber(line)"></span>
                                                    <template x-if="line._lot_expiry"> · exp <span x-text="line._lot_expiry"></span></template>
                                                    <template x-if="line._lot_avail !== undefined"> · <span x-text="formatQty(line._lot_avail)"></span> avail</template>
                                                </span>
                                            </template>
                                            <template x-if="! hasLot(line)">
                                                <span class="min-w-0 flex-1 truncate font-medium text-amber-700 dark:text-amber-400">No lot selected — choose the consignment to sell from</span>
                                            </template>
                                            <span class="flex shrink-0 items-center gap-0.5 font-semibold text-primary-600 dark:text-primary-400">
                                                <span x-text="hasLot(line) ? 'Change' : 'Select'"></span>
                                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4" />
                                            </span>
                                        </button>
                                    </template>
                                    <template x-if="line.product_id && line.is_batch_tracked === false">
                                        <div class="mt-2 flex items-center gap-1.5 rounded-lg border border-gray-200 bg-gray-100/60 px-3 py-2 text-xs dark:border-white/10 dark:bg-white/5">
                                            <span class="min-w-0 flex-1 truncate text-gray-600 dark:text-gray-400">Unified stock · <span x-text="formatQty(line.stock)"></span> avail</span>
                                            <span class="shrink-0 rounded-md bg-gray-200 px-2 py-0.5 font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">Unified pool</span>
                                        </div>
                                    </template>
                                    <template x-if="requiresSerial(line)">
                                        @include('filament.pos.serial-chips')
                                    </template>

                                    {{-- Item price breakdown when a deal is on the line ── --}}
                                    <template x-if="line.deal && lineDealDiscount(line) > 0">
                                        <div class="mt-2 space-y-0.5 border-l-2 border-amber-500/40 ps-2">
                                            <div class="flex justify-between text-xs text-gray-500 dark:text-gray-400">
                                                <span>Original price</span>
                                                <span class="tabular-nums" x-text="money(lineGross(line))"></span>
                                            </div>
                                            <div class="flex justify-between text-xs text-amber-600 dark:text-amber-400">
                                                <span class="truncate" x-text="'Deal discount · ' + line.deal.name"></span>
                                                <span class="tabular-nums" x-text="'-' + money(lineDealDiscount(line))"></span>
                                            </div>
                                            <div class="flex justify-between text-xs font-semibold text-gray-700 dark:text-gray-200">
                                                <span>Final price</span>
                                                <span class="tabular-nums" x-text="money(lineNet(line))"></span>
                                            </div>
                                        </div>
                                    </template>

                                </div>
                            </template>
                        </div>
                    </template>
                    </div>
                    </template>

                    {{-- Expanded table view — 50/50 layout, columns matching
                         the tablet-POS reference (item / qty / price /
                         discount / net amount). Every control here is the
                         same client-side mutation the card view uses
                         (bumpQty/setQty/setLineAmount/discountPopover/
                         removeItem/openLotPicker/setLineSerials), just laid
                         out horizontally — nothing here is read-only.

                         table-fixed + an explicit <colgroup> is deliberate:
                         with the default `table-layout: auto`, a sticky
                         <thead> can size its columns independently of the
                         <tbody> in some browsers (the header recalculates
                         column widths from its own — much shorter — content
                         instead of the widest cell per column), which is
                         what drifts the numbers out from under their
                         headings. Fixed column widths remove that ambiguity
                         entirely: header and body always share the exact
                         same grid. ── --}}
                    <template x-if="cartExpanded && cart.length > 0">
                        <table class="fi-pos-line-table w-full table-fixed border-collapse text-sm">
                            {{-- Qty and Discount hold real controls (a stepper
                                 either side of an input; a discount button that
                                 must not wrap), so they get the room they need
                                 at the expense of Item and Net Amount, which
                                 are text and a full-width input and shrink
                                 gracefully. The bin gets a column wide enough
                                 for a fingertip, well away from the stepper.
                                 `.fi-pos-touch .fi-pos-line-table` sets the floor
                                 below which the panel scrolls sideways rather
                                 than squeezing a control out of its cell — see
                                 resources/css/filament/app/theme.css. --}}
                            <colgroup>
                                <col style="width: 22%">
                                <col style="width: 23%">
                                <col style="width: 12%">
                                <col style="width: 14%">
                                <col style="width: 20%">
                                <col style="width: 9%">
                            </colgroup>
                            <thead class="sticky top-0 z-10 bg-gray-100 dark:bg-gray-900">
                                <tr class="border-b-2 border-gray-200 text-start text-[11px] font-semibold tracking-wide text-gray-500 uppercase dark:border-white/10 dark:text-gray-400">
                                    <th class="px-2 py-2.5 text-start">Item</th>
                                    <th class="px-1.5 py-2.5 text-center">Qty</th>
                                    <th class="px-2 py-2.5 text-end">Price</th>
                                    <th class="px-2 py-2.5 text-end">Discount</th>
                                    <th class="px-2 py-2.5 text-end">Net Amount</th>
                                    <th class="px-1 py-2.5"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="line in cart" :key="line.key">
                                    <tr class="border-b border-gray-200 odd:bg-white even:bg-gray-50/60 dark:border-white/10 dark:odd:bg-gray-900 dark:even:bg-white/[0.03]">
                                        {{-- Item ── --}}
                                        <td class="px-2 py-3 align-top">
                                            <template x-if="line.bundle_id">
                                                <div class="font-medium leading-snug" x-text="line.name + ' (combo)'"></div>
                                            </template>
                                            <template x-if="! line.bundle_id">
                                                <div>
                                                    <template x-if="! line.is_unlisted">
                                                        <div class="font-mono text-[10px] text-gray-400" x-text="line.code || '—'"></div>
                                                    </template>
                                                    <template x-if="line.gift_voucher_code">
                                                        <div><div class="text-[10px] font-semibold tracking-wide text-rose-600 uppercase dark:text-rose-400">Gift voucher · issued on payment</div><div class="text-[11px] leading-snug text-gray-500 dark:text-gray-400" x-text="giftTermsLabel(line)"></div></div>
                                                    </template>
                                                    <template x-if="line.is_unlisted && ! line.gift_voucher_code">
                                                        <div class="text-[10px] font-semibold tracking-wide text-amber-600 uppercase dark:text-amber-400">
                                                            <span x-text="unlistedTag(line) + ' · no stock'"></span>
                                                            <span x-show="unlistedCategoryLabel(line)" x-text="'· ' + unlistedCategoryLabel(line)" class="font-medium tracking-normal text-gray-500 normal-case dark:text-gray-400"></span>
                                                        </div>
                                                    </template>
                                                    <div class="flex items-start gap-1">
                                                        <div class="line-clamp-2 leading-snug font-medium" x-text="line.name"></div>
                                                        <template x-if="line.is_unlisted">
                                                            <button type="button" x-on:click="line.gift_voucher_code ? editGiftVoucher(line) : editUnlisted(line)" :title="line.gift_voucher_code ? 'Change this gift voucher' : 'Edit this unlisted item'" class="-my-2 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-primary-600 dark:hover:bg-white/10 dark:hover:text-primary-400">
                                                                <x-filament::icon icon="heroicon-m-pencil-square" class="h-5 w-5" />
                                                            </button>
                                                        </template>
                                                    </div>
                                                    <template x-if="line.deal">
                                                        <div class="mt-1">
                                                            <span class="truncate rounded border border-amber-600 bg-amber-600/10 px-1.5 py-0.5 text-[11px] font-medium text-amber-700 dark:text-amber-400" x-text="line.deal.name + ' − ' + money(lineDealDiscount(line))"></span>
                                                        </div>
                                                    </template>

                                                    {{-- Selected lot — same whole-row-clickable control as
                                                         the card view (see the card's comment for why): a
                                                         real <button> spanning the row, not a label plus a
                                                         small separate button off to the side. --}}
                                                    <template x-if="line.product_id && line.is_batch_tracked !== false">
                                                        <button
                                                            type="button"
                                                            x-on:click="openLotPicker(line.product_id, line)"
                                                            :disabled="lotPickerLoading"
                                                            class="mt-1.5 flex min-h-10 w-full items-center gap-1.5 rounded-lg border px-2 py-1.5 text-start text-[11px] transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                                            :class="hasLot(line)
                                                                ? 'border-gray-200 bg-gray-100/60 hover:border-primary-400 hover:bg-primary-50 dark:border-white/10 dark:bg-white/5 dark:hover:border-primary-500/40 dark:hover:bg-primary-500/10'
                                                                : 'border-amber-400/60 bg-amber-50 hover:bg-amber-100 dark:border-amber-400/30 dark:bg-amber-400/10 dark:hover:bg-amber-400/20'"
                                                        >
                                                            <template x-if="hasLot(line)">
                                                                <span class="min-w-0 flex-1 truncate text-gray-600 dark:text-gray-400" :title="lotTitle(line)">
                                                                    <span class="font-semibold text-gray-800 dark:text-gray-200" x-text="lotNumber(line)"></span>
                                                                    <template x-if="line._lot_avail !== undefined"> · <span x-text="formatQty(line._lot_avail)"></span> avail</template>
                                                                </span>
                                                            </template>
                                                            <template x-if="! hasLot(line)">
                                                                <span class="min-w-0 flex-1 truncate font-medium text-amber-700 dark:text-amber-400">No lot selected</span>
                                                            </template>
                                                            <span class="flex shrink-0 items-center gap-0.5 font-semibold text-primary-600 dark:text-primary-400">
                                                                <span x-text="hasLot(line) ? 'Change' : 'Select'"></span>
                                                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4" />
                                                            </span>
                                                        </button>
                                                    </template>
                                                    <template x-if="line.product_id && line.is_batch_tracked === false">
                                                        <div class="mt-1.5 flex items-center gap-1.5 rounded-lg border border-gray-200 bg-gray-100/60 px-2 py-1.5 text-[11px] dark:border-white/10 dark:bg-white/5">
                                                            <span class="min-w-0 flex-1 truncate text-gray-600 dark:text-gray-400">Unified stock · <span x-text="formatQty(line.stock)"></span> avail</span>
                                                        </div>
                                                    </template>

                                                    <template x-if="requiresSerial(line)">
                                                        @include('filament.pos.serial-chips')
                                                    </template>
                                                </div>
                                            </template>
                                        </td>

                                        {{-- Qty ── --}}
                                        <td class="px-1.5 py-3 align-top">
                                            <template x-if="line.bundle_id">
                                                <div class="flex items-center justify-center gap-1">
                                                    <button type="button" x-on:click="bumpQty(line, -1)" class="flex h-11 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One less">
                                                        <x-filament::icon icon="heroicon-m-minus" class="h-5 w-5" />
                                                    </button>
                                                    <span class="w-11 text-center text-base font-semibold tabular-nums" x-text="formatQty(line.quantity)"></span>
                                                    <button type="button" x-on:click="bumpQty(line, 1)" class="flex h-11 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One more">
                                                        <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                                    </button>
                                                </div>
                                            </template>
                                            <template x-if="! line.bundle_id">
                                                <div class="flex flex-col items-center gap-0.5">
                                                    <div class="flex items-center gap-1">
                                                        <button type="button" x-on:click="bumpQty(line, -stepFor(line))" title="Remove one step — 1 for whole units, 0.1 for kilos" class="flex h-11 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One less">
                                                            <x-filament::icon icon="heroicon-m-minus" class="h-5 w-5" />
                                                        </button>
                                                        <input
                                                            type="text" inputmode="decimal"
                                                            data-pad="decimal"
                                                            x-on:click="padQty($event, line)"
                                                            :value="line.quantity"
                                                            x-on:input="line._qtyText = $event.target.value"
                                                            x-on:change="setQty(line, $event.target.value)"
                                                            x-on:blur="line._qtyText = null"
                                                            class="fi-input h-11 w-11 min-w-0 rounded-lg border-gray-300 px-0.5 py-0 text-center text-base font-semibold tabular-nums dark:bg-gray-800"
                                                            aria-label="Quantity"
                                                        >
                                                        <button type="button" x-on:click="bumpQty(line, stepFor(line))" title="Add one step — 1 for whole units, 0.1 for kilos" class="flex h-11 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10" aria-label="One more">
                                                            <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                                        </button>
                                                    </div>
                                                    <span x-show="line.base_unit" class="text-[10px] leading-none text-gray-500 dark:text-gray-400" x-text="line.base_unit?.code || line.base_unit?.name"></span>
                                                </div>
                                            </template>
                                        </td>

                                        {{-- Price ── --}}
                                        <td class="px-2 py-3 text-end align-top whitespace-nowrap font-semibold tabular-nums text-primary-600 dark:text-primary-400">
                                            <template x-if="canEditUnitPrice && line.product_id && ! line.is_unlisted && (line.is_batch_tracked === false || hasLot(line))">
                                                <input type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01"
                                                    data-pad="decimal"
                                                    x-on:click="padUnitPrice($event, line)"
                                                    :value="line.price" x-on:change="setUnitPrice(line, $event.target)"
                                                    class="fi-input h-11 w-full min-w-0 rounded-lg border-gray-300 px-1.5 text-end text-sm tabular-nums dark:bg-gray-800"
                                                    aria-label="Unit price">
                                            </template>
                                            <template x-if="! canEditUnitPrice || ! line.product_id || line.is_unlisted || (line.is_batch_tracked !== false && ! hasLot(line))">
                                                <div class="flex min-h-11 items-center justify-end" x-text="money(line.price)"></div>
                                            </template>
                                        </td>

                                        {{-- Discount ── --}}
                                        <td class="px-2 py-3 text-end align-top">
                                            <template x-if="line.bundle_id">
                                                <div class="flex min-h-11 items-center justify-end text-gray-400">—</div>
                                            </template>
                                            <template x-if="! line.bundle_id && canLineDiscount">
                                                <div class="relative inline-block" x-on:click.outside="open = false" x-data="discountPopover({
                                                        title: 'Discount per unit',
                                                        hint: 'Rs. comes off each unit — total off = Rs. × quantity',
                                                        get limitText() { return discountLimitText(line) },
                                                        get type() { return line.discount_type },
                                                        get value() { return line.discount_value },
                                                        onapply: (type, value) => applyLineDiscount(line, type, value),
                                                        onclear: () => { line.discount_type = null; line.discount_value = 0 },
                                                    })">
                                                    <button
                                                        type="button"
                                                        x-on:click="toggle"
                                                        class="h-11 rounded-lg border px-2.5 text-sm font-medium whitespace-nowrap transition-colors"
                                                        :class="hasDiscount ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10'"
                                                    >
                                                        <span x-text="hasDiscount ? (type === 'percentage' ? '-' + value + '%' : '-' + money(value) + '/u') : 'Discount'"></span>
                                                    </button>
                                                    @include('filament.pos.discount-popover', ['heading' => 'Discount per unit', 'note' => null, 'position' => 'end-0 top-full mt-1'])
                                                </div>
                                            </template>
                                            <template x-if="! line.bundle_id && ! canLineDiscount">
                                                <div class="flex min-h-11 items-center justify-end text-gray-400">—</div>
                                            </template>
                                        </td>

                                        {{-- Net Amount ── --}}
                                        <td class="px-2 py-3 text-end align-top">
                                            <template x-if="line.bundle_id">
                                                <div class="flex min-h-11 items-center justify-end text-base font-bold tabular-nums" x-text="money(line.price * line.quantity)"></div>
                                            </template>
                                            <template x-if="! line.bundle_id">
                                                <div>
                                                    <div class="flex items-center justify-end gap-1.5 whitespace-nowrap">
                                                        <span class="shrink-0 text-sm font-medium text-gray-400 dark:text-gray-500">Rs.</span>
                                                        <input
                                                            type="text" inputmode="decimal"
                                                            data-pad="decimal"
                                                            x-on:click="padLineAmount($event, line)"
                                                            :value="(line.quantity * line.price).toFixed(2)"
                                                            x-on:input="line._amtText = $event.target.value"
                                                            x-on:change="setLineAmount(line, $event.target.value, $event.target)"
                                                            x-on:blur="line._amtText = null"
                                                            :readonly="!lineAmountChangesQuantity && !canEditUnitPrice"
                                                            class="fi-input h-11 w-full min-w-0 rounded-lg border-gray-300 px-2 py-0 text-end text-base font-bold tabular-nums text-gray-900 dark:bg-gray-800 dark:text-gray-100"
                                                            aria-label="Line amount"
                                                        >
                                                    </div>
                                                    <template x-if="lineDiscount(line) > 0 || lineDealDiscount(line) > 0">
                                                        <div class="mt-0.5 text-[11px] font-semibold text-green-700 dark:text-green-400" x-text="'net ' + money(lineNet(line))"></div>
                                                    </template>
                                                </div>
                                            </template>
                                        </td>

                                        {{-- Actions ── --}}
                                        <td class="px-1 py-3 align-top">
                                            <div class="flex items-center justify-end">
                                                <button type="button" x-on:click="removeItem(line)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Remove" title="Remove">
                                                    <x-filament::icon icon="heroicon-m-trash" class="h-5 w-5" />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </template>
                </div>

                {{-- Totals + actions ──
                     The three actions share one row in the table view and two
                     in the narrow card view, with Checkout last — at the
                     bottom, where the thumb already is. Clear Cart asks first:
                     a stray tap would otherwise throw away a whole sale. --}}
                <div class="shrink-0 space-y-1.5 border-t border-gray-200 p-3 dark:border-white/10">
                    <div class="flex justify-between text-base">
                        <span class="text-gray-500 dark:text-gray-400">Subtotal</span>
                        <span class="font-medium tabular-nums" x-text="money(grossSubtotal)"></span>
                    </div>
                    <template x-if="lineDiscountTotal > 0">
                        <div class="flex justify-between text-base text-green-700 dark:text-green-400">
                            <span>Product discounts</span>
                            <span class="font-medium tabular-nums" x-text="'-' + money(lineDiscountTotal)"></span>
                        </div>
                    </template>
                    <template x-if="dealDiscountTotal > 0">
                        <div class="flex justify-between text-base text-amber-600 dark:text-amber-400">
                            <span>Deal discounts</span>
                            <span class="font-medium tabular-nums" x-text="'-' + money(dealDiscountTotal)"></span>
                        </div>
                    </template>
                    <template x-if="cartRuleDiscount > 0">
                        <div class="flex justify-between text-base text-sky-600 dark:text-sky-400">
                            <span class="truncate" x-text="'Spend &amp; save · ' + (cartRule?.name ?? '')"></span>
                            <span class="font-medium tabular-nums" x-text="'-' + money(cartRuleDiscount)"></span>
                        </div>
                    </template>
                    <template x-if="canCartDiscount">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-base text-gray-500 dark:text-gray-400">Invoice discount</span>
                            <div class="relative inline-block shrink-0" x-on:click.outside="open = false" x-data="discountPopover({
                                    title: 'Invoice discount',
                                    hint: 'Applies to the whole invoice after line discounts.',
                                    get limitText() { return invoiceLimitText },
                                    get type() { return discountType },
                                    get value() { return discountValue },
                                    onapply: (type, value) => applyInvoiceDiscount(type, value),
                                    onclear: () => { discountType = 'fixed'; discountValue = 0 },
                                })">
                                <button
                                    type="button"
                                    x-on:click="toggle"
                                    class="flex h-10 items-center gap-1.5 rounded-lg border px-3 text-sm font-medium transition-colors"
                                    :class="hasDiscount ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10'"
                                >
                                    <x-filament::icon icon="heroicon-m-tag" class="h-4 w-4" />
                                    <span x-text="hasDiscount ? (type === 'percentage' ? '-' + value + '%' : '-' + money(value)) : 'Discount'"></span>
                                </button>
                                @include('filament.pos.discount-popover', ['heading' => 'Invoice discount', 'note' => 'Applies to the whole invoice after line discounts.', 'position' => 'end-0 bottom-full mb-1'])
                            </div>
                        </div>
                    </template>
                    @include('filament.pos.discount-approval-status')
                    <div class="flex justify-between text-gray-500 dark:text-gray-400" x-show="vatEnabled">
                        <span title="VAT charged at the rate set on each product">VAT</span>
                        <span class="tabular-nums" x-text="money(vatTotal)"></span>
                    </div>
                    <template x-if="quotation">
                        <div class="rounded-lg bg-sky-50 px-2 py-1 text-xs text-sky-800 dark:bg-sky-500/10 dark:text-sky-300"
                            x-text="'Quotation ' + quotation.number + ' · quoted prices · may sell below stock'"></div>
                    </template>
                    <div class="flex items-baseline justify-between gap-2 border-t border-gray-200 pt-2 dark:border-white/10">
                        <span class="shrink-0 text-lg font-bold tracking-wide text-gray-500 uppercase dark:text-gray-400">Total</span>
                        <span class="whitespace-nowrap text-3xl font-bold tabular-nums text-primary-600 dark:text-primary-400" x-text="money(netTotal)"></span>
                    </div>
                    <template x-if="exchange">
                        <div class="space-y-0.5">
                            <div class="flex justify-between text-base text-amber-700 dark:text-amber-400">
                                <span>Return amount (exchange)</span>
                                <span class="font-medium tabular-nums" x-text="'-' + money(exchangeCredit)"></span>
                            </div>
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-base font-bold text-gray-700 dark:text-gray-200" x-text="exchangeDueLabel"></span>
                                <span class="text-2xl font-bold tabular-nums" :class="exchangeDueClass" x-text="exchangeDueText"></span>
                            </div>
                        </div>
                    </template>
                    <template x-if="cartHasIncompleteTracking">
                        <p class="text-center text-xs font-medium text-amber-600">Select serial numbers for all items with serials on file before checkout.</p>
                    </template>
                    <template x-if="errors.length > 0 && ! checkoutOpen && ! closeTillOpen">
                        <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10">
                            <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                        </ul>
                    </template>
                    <div class="grid gap-2 pt-1" :class="cartExpanded ? 'grid-cols-4' : 'grid-cols-2'">
                        <button
                            type="button"
                            x-on:click="hold()"
                            :disabled="cart.length === 0 || holding"
                            class="flex h-14 items-center justify-center gap-1.5 rounded-xl border-2 border-green-600 bg-green-100 text-base font-semibold text-green-700 transition hover:bg-green-200 disabled:cursor-not-allowed disabled:opacity-100 dark:border-green-400 dark:bg-green-500/15 dark:text-green-300 dark:hover:bg-green-500/25 dark:disabled:opacity-50"
                        >
                            <x-filament::icon icon="heroicon-m-pause-circle" class="h-5 w-5" />
                            Hold <span class="text-xs opacity-70">(F4)</span>
                        </button>
                        <button
                            type="button"
                            x-on:click="confirmClearCart = true"
                            :disabled="cart.length === 0"
                            class="flex h-14 items-center justify-center gap-1.5 rounded-xl border-2 border-purple-600 bg-purple-100 text-base font-semibold text-purple-700 transition hover:bg-purple-200 disabled:cursor-not-allowed disabled:opacity-100 dark:border-purple-400 dark:bg-purple-500/15 dark:text-purple-300 dark:hover:bg-purple-500/25 dark:disabled:opacity-50"
                        >
                            <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                            Clear Cart <span class="text-xs opacity-70">(F6)</span>
                        </button>
                        <template x-if="canCheckout">
                            <button
                                type="button"
                                x-on:click="openCheckout()"
                                :disabled="cart.length === 0"
                                class="col-span-2 flex h-14 items-center justify-center gap-2 rounded-xl bg-primary-600 text-lg font-bold text-white shadow-sm hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <x-filament::icon icon="heroicon-m-shopping-cart" class="h-6 w-6" />
                                Checkout <span class="text-xs font-semibold opacity-60">(F8)</span>
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
        </template>

        <template x-if="keyboardMode">
            @include('filament.pos.keyboard.overlays')
        </template>

        {{-- ── Branch picker (blocking: no branch, no selling) ──────────────
             A sale, its stock movements and its held sales all belong to
             exactly one branch, so the terminal is inert until one is chosen.
             This never renders when a till session is open (the branch is
             locked to the till) or when the user has a single branch (it was
             selected automatically server-side).

             Sits at z-[70]: above the z-[60] dialogs — including "Open Till" —
             so a remembered till can never prompt ahead of the branch choice.
             All three utilities exist in the compiled stylesheet; do not swap
             in an arbitrary value without rebuilding (see docs/migration-plan.md). --}}
        <template x-if="branchRequired">
            <div data-kb-dialog class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
                <div class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                    <div class="mb-4 flex items-center gap-2">
                        <x-filament::icon icon="heroicon-m-building-library" class="h-5 w-5 text-primary-600 dark:text-primary-400" />
                        <h3 class="text-lg font-semibold">Select a branch</h3>
                    </div>
                    <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
                        Sales, stock and held sales are recorded against one branch. Choose the branch you are selling from to start.
                    </p>
                    <div class="space-y-2">
                        <template x-for="branch in branches" :key="branch.id">
                            <button
                                type="button"
                                x-on:click="chooseBranch(branch.id)"
                                :disabled="submitting"
                                class="flex w-full items-center justify-between rounded-lg border border-gray-300 px-4 py-3 text-start text-sm font-medium hover:border-primary-500 hover:bg-primary-50 disabled:opacity-50 dark:border-white/10 dark:hover:bg-primary-500/10"
                            >
                                <span x-text="branch.name"></span>
                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                            </button>
                        </template>
                        <template x-if="branches.length === 0">
                            <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-700 dark:bg-amber-500/10 dark:text-amber-400">
                                You have no branch access. Ask an administrator to assign you to a branch before using the terminal.
                            </p>
                        </template>
                        <template x-if="errors.length">
                            <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10">
                                <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                            </ul>
                        </template>
                    </div>
                </div>
            </div>
        </template>

        {{-- ── Open till dialog (blocking until the shift is started) ─────── --}}
        <template x-if="! branchRequired && ! activeSession && !! selectedTillId">
            <div data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
                <div class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">

                    <h3
                        class="mb-1 text-lg font-semibold"
                        x-text="'Open Till' + (tills.find(t => t.id === selectedTillId)?.name ? ' — ' + tills.find(t => t.id === selectedTillId).name : '')"
                    ></h3>

                    <p class="mb-5 text-sm text-gray-500 dark:text-gray-400">
                        <template x-if="steadyCashFloat && previousClosingBalance !== null">
                            <span>This is the amount the till was opened with last time. If you are starting with a different amount, change it and choose the reason.</span>
                        </template>
                        <template x-if="! steadyCashFloat && (previousClosingBalance !== null || previousClosingHidden)">
                            <span>The opening balance carries forward from this till's previous closing balance.</span>
                        </template>
                        <template x-if="previousClosingBalance === null && ! previousClosingHidden">
                            <span>Enter the amount of cash you are putting in the till at the start of this shift.</span>
                        </template>
                    </p>

                    <div class="space-y-4">

                        {{-- Carried-forward balance kept back until the Till
                             management password below is entered
                             (TillCash::behindPassword(), revealTillCash()). --}}
                        <template x-if="previousClosingHidden && previousClosingBalance === null">
                            <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                                <span class="block text-xs font-medium text-gray-500 dark:text-gray-400">
                                    Opening cash balance
                                </span>
                                <span class="mt-0.5 block text-2xl font-bold tracking-widest text-gray-400 dark:text-gray-500">••••••</span>
                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                    Enter the Till management password to see it.
                                </p>
                            </div>
                        </template>

                        {{-- Carried-forward balance: the default, locked source of truth --}}
                        <template x-if="previousClosingBalance !== null && ! overrideOpeningBalance && ! steadyCashFloat">
                            <div class="rounded-lg border border-primary-500/40 bg-primary-500/5 p-4 dark:border-primary-400/30">
                                <span class="block text-xs font-medium text-gray-500 dark:text-gray-400">
                                    Opening cash balance
                                </span>

                                <span
                                    class="mt-0.5 block text-2xl font-bold text-primary-600 dark:text-primary-400"
                                    x-text="money(previousClosingBalance)"
                                ></span>

                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                    Carried forward from the previous shift's closing count.
                                </p>

                                <button
                                    type="button"
                                    x-on:click="overrideOpeningBalance = true"
                                    class="-mx-2 mt-2 inline-flex min-h-10 items-center rounded-lg px-2 text-sm font-semibold text-primary-600 hover:bg-primary-500/10 dark:text-primary-400"
                                >
                                    Use a different amount instead
                                </button>
                            </div>
                        </template>

                        {{-- Manual entry: when there's nothing to carry forward, the cashier is overriding it, or the
                             business keeps a steady float (the last opening balance, filled in as a suggestion) --}}
                        <template x-if="(previousClosingBalance === null && ! previousClosingHidden) || overrideOpeningBalance || steadyCashFloat">
                            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">

                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Opening cash balance
                                </label>

                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    x-model.number="openingBalance"
                                    data-pad="decimal"
                                    x-on:click="padField($event, 'openingBalance', { title: 'Opening cash balance', money: true })"
                                    x-on:keydown.enter="startSession()"
                                    placeholder="Enter amount"
                                    class="fi-input h-12 w-full rounded-lg border-gray-300 text-xl font-semibold dark:bg-gray-800"
                                    autofocus
                                >

                                <p
                                    x-show="steadyCashFloat && previousClosingBalance !== null && ! needsOpeningReason"
                                    class="mt-2 text-xs text-gray-500 dark:text-gray-400"
                                >
                                    Same as the previous opening balance.
                                </p>

                                <template x-if="needsOpeningReason">
                                    <div class="mt-3 space-y-3">
                                        <div>
                                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                                Reason for the difference
                                            </label>

                                            <select
                                                x-model="openingReason"
                                                class="fi-input h-11 w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                                            >
                                                <option value="">Select a reason…</option>
                                                <template x-for="(label, key) in (tillVarianceReasons || {})" :key="key">
                                                    <option :value="key" x-text="label"></option>
                                                </template>
                                            </select>
                                        </div>

                                        <template x-if="openingReason === 'other' || openingReason === ''">
                                            <div>
                                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                                    <span x-text="openingReason === 'other' ? 'Describe the reason (required)' : 'Note (optional)'"></span>
                                                </label>

                                                <textarea
                                                    x-model="openingNote"
                                                    rows="2"
                                                    :placeholder="steadyCashFloat ? 'Why does this differ from the previous opening balance?' : 'Why does this differ from the previous closing balance?'"
                                                    class="fi-input w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                                                ></textarea>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <button
                                    type="button"
                                    x-show="previousClosingBalance !== null && (! steadyCashFloat || needsOpeningReason)"
                                    x-on:click="overrideOpeningBalance = false; openingNote = ''; openingReason = ''; openingBalance = previousClosingBalance"
                                    class="-mx-2 mt-2 inline-flex min-h-10 items-center rounded-lg px-2 text-sm font-semibold text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-white/10"
                                    x-text="steadyCashFloat ? 'Go back to ' + money(previousClosingBalance) : 'Use previous closing balance instead'"
                                ></button>
                            </div>
                        </template>

                        <template x-if="approvalNeeded?.pos_till_management">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Till management approval password</label>
                                <input type="password" inputmode="numeric" maxlength="4" autocomplete="new-password" x-model="tillManagementApprovalPassword" x-on:input="revealTillCash('open')" class="fi-input h-12 w-full rounded-lg border-gray-300 text-lg tracking-widest dark:bg-gray-800" placeholder="4-digit password">
                                <p x-show="tillCashRevealing" class="mt-1 text-xs text-gray-500 dark:text-gray-400">Checking the password…</p>
                                <p x-show="tillCashRevealError" x-text="tillCashRevealError" class="mt-1 text-xs text-red-600 dark:text-red-400"></p>
                            </div>
                        </template>

                        <template x-if="errors.length">
                            <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10">
                                <template x-for="error in errors" :key="error">
                                    <li x-text="error"></li>
                                </template>
                            </ul>
                        </template>

                        <button
                            type="button"
                            data-kb-primary
                            x-on:click="startSession()"
                            :disabled="submitting || !canOpenTill"
                            class="h-12 w-full rounded-xl bg-primary-600 text-base font-semibold text-white hover:bg-primary-500 disabled:opacity-50"
                        >
                            <span x-text="submitting ? 'Opening…' : 'Open Till'"></span>
                        </button>

                    </div>
                </div>
            </div>
        </template>

        {{-- ── Close till dialog (cash reconciliation) ───────────────────── --}}
        <div x-show="closeTillOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div x-on:click.outside="closeTillOpen = false" class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                <h3 class="mb-4 text-lg font-semibold" x-text="steadyCashFloat ? 'Close this till?' : 'Close Till Session'"></h3>

                {{-- Steady cash float: a plain confirmation. No count, no
                     figures, and nothing opens after it (Pos::closeSession()
                     sends no report). --}}
                <template x-if="steadyCashFloat">
                    <div class="space-y-4">
                        <p class="text-sm text-gray-600 dark:text-gray-300">This ends the shift on this till.</p>

                        <template x-if="approvalNeeded?.pos_till_management">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Till management approval password</label>
                                <input type="password" inputmode="numeric" maxlength="4" autocomplete="off" x-model="tillManagementApprovalPassword" class="fi-input h-12 w-full rounded-lg border-gray-300 text-lg tracking-widest dark:bg-gray-800" placeholder="4-digit password">
                            </div>
                        </template>

                        <template x-if="errors.length">
                            <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10" role="alert">
                                <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                            </ul>
                        </template>

                        <div class="flex justify-end gap-2 pt-2">
                            <x-filament::button size="xl" color="gray" x-on:click="closeTillOpen = false">Cancel</x-filament::button>
                            <x-filament::button size="xl" color="danger" data-kb-primary x-on:click="closeSession()" x-bind:disabled="submitting || ! canCloseTill">
                                <span x-text="submitting ? 'Closing Till…' : 'Close Till'"></span>
                            </x-filament::button>
                        </div>
                    </div>
                </template>

                <template x-if="! steadyCashFloat && reconciliation">
                    <div class="space-y-4">
                        <p x-show="! tillCashShown" class="rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300">
                            Count the cash in the drawer and enter the total, or leave it blank to close on the expected balance.
                            <span x-show="tillCashBehindPassword">Enter the Till management password to see the expected balance.</span>
                        </p>
                        <div x-show="tillCashShown" class="rounded-lg border border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <div class="border-b border-gray-200 px-4 py-3 text-sm font-medium dark:border-white/10">Cash Reconciliation</div>
                            <div class="space-y-2 px-4 py-3 text-sm">
                                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Opening Float</span><span class="tabular-nums" x-text="money(reconciliation.opening_balance)"></span></div>
                                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Cash Sales</span><span class="tabular-nums" x-text="'+' + money(reconciliation.sales_cash)"></span></div>
                                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Cash Refunds</span><span class="tabular-nums" x-text="'-' + money(Math.abs(reconciliation.refunds))"></span></div>
                                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Manual Cash In</span><span class="tabular-nums" x-text="'+' + money(reconciliation.cash_in)"></span></div>
                                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Manual Cash Out</span><span class="tabular-nums" x-text="'-' + money(Math.abs(reconciliation.cash_out))"></span></div>
                                <div x-show="Number(reconciliation.voucher_payouts) > 0" class="flex justify-between text-gray-500 dark:text-gray-400"><span>Voucher Cash-outs</span><span class="tabular-nums" x-text="'-' + money(Math.abs(reconciliation.voucher_payouts || 0))"></span></div>
                                <div class="mt-2 flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-white/10"><span>Expected Balance</span><span class="tabular-nums" x-text="money(reconciliation.expected_balance)"></span></div>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200" x-text="(normalTillCashOnly ? 'Counted cash (normal invoices only)' : 'Counted cash (Actual in drawer)') + ' - optional'"></label>
                            <input
                                type="number" min="0" step="0.01"
                                x-model.number="countedCash"
                                data-pad="decimal"
                                x-on:click="padField($event, 'countedCash', { title: 'Counted cash', hint: 'Leave it blank to use the expected balance.', money: true })"
                                placeholder="Leave blank to use expected balance"
                                class="fi-input h-12 w-full rounded-lg border-gray-300 text-xl font-semibold dark:bg-gray-800"
                                autofocus
                            >
                        </div>
                        <template x-if="tillCashShown && countedCash !== '' && countedCash !== null">
                            <div class="flex justify-between rounded px-3 py-2 text-sm font-medium" :class="hasVariance ? 'bg-red-50 text-red-700 dark:bg-red-500/10' : 'bg-green-50 text-green-700 dark:bg-green-500/10'">
                                <span>Variance</span>
                                <span class="tabular-nums" x-text="(variance > 0 ? '+' : '') + money(variance)"></span>
                            </div>
                        </template>

                        {{-- Mandatory once the drawer doesn't reconcile — the
                             server refuses to close without this too (see
                             PosSessionService::close()), so this is what
                             saves the round-trip, not what enforces the rule. --}}
                        <template x-if="hasVariance">
                            <div class="space-y-3">
                                <div>
                                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Reason for the variance (required)</label>
                                    <select
                                        x-model="closingReason"
                                        class="fi-input h-11 w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                                    >
                                        <option value="">Select a reason…</option>
                                        <template x-for="(label, key) in (tillVarianceReasons || {})" :key="key">
                                            <option :value="key" x-text="label"></option>
                                        </template>
                                    </select>
                                </div>

                                <template x-if="closingReason === 'other' || closingReason === ''">
                                    <div>
                                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                            <span x-text="closingReason === 'other' ? 'Describe the reason (required)' : 'Note (optional)'"></span>
                                        </label>
                                        <textarea
                                            x-model="closingNote"
                                            rows="2"
                                            placeholder="Why doesn't the counted cash match the expected balance?"
                                            class="fi-input w-full rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                                        ></textarea>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <template x-if="approvalNeeded?.pos_till_management">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Till management approval password</label>
                                <input type="password" inputmode="numeric" maxlength="4" autocomplete="new-password" x-model="tillManagementApprovalPassword" x-on:input="revealTillCash('close')" class="fi-input h-12 w-full rounded-lg border-gray-300 text-lg tracking-widest dark:bg-gray-800" placeholder="4-digit password">
                                <p x-show="tillCashRevealing" class="mt-1 text-xs text-gray-500 dark:text-gray-400">Checking the password…</p>
                                <p x-show="tillCashRevealError" x-text="tillCashRevealError" class="mt-1 text-xs text-red-600 dark:text-red-400"></p>
                            </div>
                        </template>

                        {{-- Close errors belong here, in front of the cashier
                             closing the till, not in the page behind. --}}
                        <template x-if="errors.length">
                            <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10" role="alert">
                                <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                            </ul>
                        </template>

                        <div class="flex justify-end gap-2 pt-2">
                            <x-filament::button size="xl" color="gray" x-on:click="closeTillOpen = false">Cancel</x-filament::button>
                            <x-filament::button size="xl" color="danger" x-on:click="closeSession()" x-bind:disabled="submitting || ! canCloseTill">
                                <span x-text="submitting ? 'Closing Till…' : 'Confirm & Close Till'"></span>
                            </x-filament::button>
                        </div>
                    </div>
                </template>
                <template x-if="! steadyCashFloat && ! reconciliation">
                    <div class="py-8 text-center text-sm text-gray-500">
                        <x-filament::icon icon="heroicon-m-arrow-path" class="mx-auto mb-2 h-6 w-6 animate-spin text-gray-400" />
                        Loading reconciliation…
                    </div>
                </template>
            </div>
        </div>

        {{-- ── Till closed: 80mm Z-report, printed only if asked for ────────
             The receipt HTML rides in on closeSession()'s own response (see
             Pos::closeSession() / renderSessionCloseReceipt()) — nothing
             here fetches anything. Printing is the "Print 80mm" button
             below; closing this modal without pressing it prints nothing
             at all, same contract as the sale-complete and cash-movement
             receipt modals. --}}
        <div x-show="tillClosedOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div x-on:click.outside="closeTillClosedModal()" class="flex max-h-[90vh] w-full max-w-sm flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900">
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/10 dark:text-green-400">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6" />
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold leading-tight">Till Closed</h3>
                            <span class="text-sm text-gray-500 dark:text-gray-400">Session reconciled and closed</span>
                        </div>
                    </div>
                    <button
                        type="button"
                        x-on:click="closeTillClosedModal()"
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200"
                        aria-label="Close"
                    >
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-auto bg-gray-100 p-4 dark:bg-gray-950">
                    <div class="mx-auto bg-white shadow" style="width: 80mm">
                        <div x-html="tillCloseReceiptHtml"></div>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4 dark:border-white/10">
                    <x-filament::button size="xl" color="gray" x-on:click="closeTillClosedModal()">
                        Close
                    </x-filament::button>
                    <x-filament::button size="xl" icon="heroicon-m-printer" x-on:click="printTillCloseReceipt()">
                        Print 80mm
                    </x-filament::button>
                </div>
            </div>
        </div>

        {{-- ── Withdraw / add cash dialog ────────────────────────────────── --}}
        <div x-show="withdrawOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div x-on:click.outside="withdrawOpen = false" class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                <h3 class="mb-4 text-lg font-semibold">Cash Movement</h3>
                <div class="space-y-3">
                    <div class="flex rounded-lg border border-gray-200 bg-gray-100/60 p-1 dark:border-white/10 dark:bg-white/5">
                        <button
                            type="button"
                            x-on:click="cmType = 'out'"
                            class="h-11 flex-1 rounded-md text-sm font-semibold transition-colors"
                            :class="cmType === 'out' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-800 dark:text-gray-100' : 'text-gray-500 hover:bg-gray-200/60 dark:text-gray-400 dark:hover:bg-white/10'"
                        >Withdraw Cash</button>
                        <button
                            type="button"
                            x-on:click="cmType = 'in'"
                            class="h-11 flex-1 rounded-md text-sm font-semibold transition-colors"
                            :class="cmType === 'in' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-800 dark:text-gray-100' : 'text-gray-500 hover:bg-gray-200/60 dark:text-gray-400 dark:hover:bg-white/10'"
                        >Add Cash</button>
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Amount</label>
                        <input type="number" min="0.01" step="0.01" x-model.number="cmAmount" placeholder="0.00" data-pad="decimal" x-on:click="padField($event, 'cmAmount', { title: cmType === 'out' ? 'Withdraw cash' : 'Add cash', money: true })" class="fi-input h-12 w-full rounded-lg border-gray-300 text-xl font-semibold dark:bg-gray-800" autofocus>
                        <template x-if="cmType === 'out'">
                            <p x-show="canSeeTillCash" class="mt-1 flex items-center justify-between text-xs" :class="cmExceedsAvailable ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400'">
                                <span x-text="'Available balance: ' + money(availableCash)"></span>
                                <span x-show="cmExceedsAvailable">exceeds available balance</span>
                            </p>
                        </template>
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                            <span x-text="cmType === 'out' ? 'Reason (required)' : 'Reason (optional)'"></span>
                        </label>
                        <select x-model.number="cmReasonId" class="fi-input h-11 w-full rounded-lg border-gray-300 dark:bg-gray-800">
                            <option :value="null">Select a reason…</option>
                            <template x-for="reason in cashMovementReasons" :key="reason.id">
                                <option :value="reason.id" x-text="reason.name"></option>
                            </template>
                        </select>
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200" x-text="noteRequired ? 'Note (required for this reason)' : 'Note (optional)'"></label>
                        <textarea x-model="cmNote" rows="2" class="fi-input w-full rounded-lg border-gray-300 dark:bg-gray-800"></textarea>
                    </div>

                    <template x-if="errors.length">
                        <ul class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10">
                            <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                        </ul>
                    </template>

                    <div class="flex justify-end gap-2 pt-1">
                        <x-filament::button size="xl" color="gray" x-on:click="withdrawOpen = false">Cancel</x-filament::button>
                        <x-filament::button size="xl" icon="heroicon-m-check" x-on:click="submitCashMovement()" x-bind:disabled="submitting || ! cmCanSubmit">
                            <span x-text="submitting ? 'Recording…' : (cmType === 'out' ? 'Withdraw Cash' : 'Add Cash')"></span>
                        </x-filament::button>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Cash movement recorded: 80mm receipt preview ───────────────
             The same cash-movements.print.thermal80 partial
             CashMovementPrintController serves as a bare document, rendered
             inline via cashMovementReceiptDocument() so the modal preview is
             exactly what lands on the roll. Printing is scoped to just
             #pos-cm-print by the shared print-only CSS below. --}}
        <div x-show="cmReceiptOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div x-on:click.outside="closeCmReceipt()" class="flex max-h-[90vh] w-full max-w-sm flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900">
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/10 dark:text-green-400">
                            <x-filament::icon icon="heroicon-o-banknotes" class="h-6 w-6" />
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold leading-tight">Cash Movement Recorded</h3>
                            <span class="truncate font-mono text-sm text-gray-500 dark:text-gray-400" x-text="'Receipt #CM-' + String(cmMovement?.id ?? '').padStart(6, '0')"></span>
                        </div>
                    </div>
                    <button
                        type="button"
                        x-on:click="closeCmReceipt()"
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200"
                        aria-label="Close"
                    >
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-auto bg-gray-100 p-4 dark:bg-gray-950">
                    <p x-show="cmReceiptLoading" class="px-5 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                        Loading receipt…
                    </p>
                    <div x-show="! cmReceiptLoading" class="mx-auto bg-white shadow" style="width: 80mm">
                        <div id="pos-cm-print" x-html="cmReceiptHtml"></div>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4 dark:border-white/10">
                    <x-filament::button size="xl" color="gray" x-on:click="closeCmReceipt()">
                        Close
                    </x-filament::button>
                    <x-filament::button size="xl" icon="heroicon-m-printer" x-on:click="printCmReceipt()">
                        Print
                    </x-filament::button>
                </div>
            </div>
        </div>

        {{-- ── Day Report approval password dialog ────────────────────── --}}
        <div
            x-show="dayReportApprovalOpen"
            x-cloak
            data-kb-dialog
            x-on:click.stop
            class="fixed inset-0 z-[95] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-label="Approval password required"
        >
            <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                        <h3 class="text-lg font-semibold">Approval password required</h3>
                    </div>
                    <button type="button" x-on:click="closeDayReportApproval()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
                    </button>
                </div>

                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Printing the day report requires a Till management or Administrator approval password.</p>

                <template x-if="dayReportApprovalOpen"><input
                    x-ref="dayReportApprovalInput"
                    type="password"
                    inputmode="numeric"
                    autocomplete="new-password"
                    autofocus
                    data-scan-ignore
                    data-pad="numeric"
                    maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
                    x-model="dayReportApprovalCode"
                    x-on:click="padField($event, 'dayReportApprovalCode', { title: 'Approval password', decimals: 0 })"
                    x-on:keydown.enter.prevent="submitDayReportApproval()"
                    :disabled="dayReportApprovalBusy"
                    placeholder="Approval password"
                    aria-label="Till management or Administrator approval password"
                    class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
                ></template>

                <p x-show="dayReportApprovalError" x-text="dayReportApprovalError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button size="xl" color="gray" x-on:click="closeDayReportApproval()">Cancel</x-filament::button>
                    <x-filament::button size="xl" data-kb-primary x-on:click="submitDayReportApproval()" x-bind:disabled="dayReportApprovalBusy">
                        <span x-text="dayReportApprovalBusy ? 'Checking…' : 'Approve'"></span>
                    </x-filament::button>
                </div>
            </div>
        </div>

        {{-- ── Unlisted item builder ────────────────────────────
             Goods on the counter that the system has not caught up with. The
             four numbers are bound together — fill any three and the fourth
             works itself out (window.VellixUnlisted) — because at a rush
             counter the operator knows a different three every time.

             Shaped by the layout it opens over. Touch: unit and categories
             are chips (one tap, no dropdown), the quantity has − / + and every
             number opens the keypad. Keyboard billing: dropdowns, which take
             letters and arrows; Enter walks Name → Quantity → Unit price and
             adds from there, ↑ ↓ step through the boxes, Tab stays in the
             dialog (kbUnlistedKeys()), and the keys are listed at the foot.
             Every box that takes typing carries data-unlisted-field. --}}
        {{-- Gift voucher: a printed one (bulk created, Not issued) sold for
             what the customer pays. Two steps: its number, then its details,
             pre-filled with what its print run was given (else its type's
             defaults) to confirm or change. It goes on the bill as a line of
             its own; paying the bill issues it on those details
             (PosCheckoutService), and the receipt is the proof. A bill that
             sells gift vouchers sells nothing else. Enter walks the boxes and
             adds from the last; Esc cancels. --}}
        <div x-show="giftOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm" x-on:keydown.escape.window="giftOpen && closeGiftVoucher()">
            <div x-on:click.outside="closeGiftVoucher()" class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div>
                        <h3 class="flex items-center gap-2 text-lg font-semibold">
                            <x-filament::icon icon="heroicon-m-gift" class="h-5 w-5 text-rose-600 dark:text-rose-400" />
                            <span x-text="giftStep === 'terms' ? 'Gift voucher ' + giftCode : 'Sell a gift voucher'"></span>
                        </h3>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400"
                           x-text="giftStep === 'terms'
                               ? 'Check the details. They are filled in from when the voucher was created — change anything that is not right, then add it to the bill. Taking payment issues it, and it can then be used once.'
                               : 'Scan or type the number on the voucher.'"></p>
                    </div>
                    <button type="button" x-on:click="closeGiftVoucher()" class="-m-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="space-y-3">
                    <template x-if="giftStep === 'code'">
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Voucher number <span class="text-danger-600">*</span></span>
                            {{-- A scanner types straight in (data-scan-ignore); its Enter looks the voucher up. --}}
                            <input
                                x-ref="giftCodeInput"
                                data-gift-field
                                data-scan-ignore
                                autofocus
                                x-model="giftCode"
                                x-on:keydown.enter.prevent="lookupGiftVoucher()"
                                autocomplete="off"
                                placeholder="e.g. GV1001"
                                class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 font-mono text-base uppercase dark:bg-gray-800"
                            >
                        </label>
                    </template>

                    <template x-if="giftStep === 'terms'">
                        <div class="grid grid-cols-2 gap-3">
                            <label class="col-span-2 block">
                                <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200"
                                      x-text="giftTerms.balance_based ? 'Value — the customer pays this' : 'Price — what the customer pays'"></span>
                                <input x-ref="giftPriceInput" data-gift-field autofocus x-model="giftPrice" x-on:keydown.enter.prevent="giftNext($event)"
                                       type="text" inputmode="decimal" autocomplete="off" placeholder="0.00"
                                       class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-end text-lg font-semibold tabular-nums dark:bg-gray-800">
                            </label>
                            <template x-if="! giftTerms.balance_based">
                                <label class="block">
                                    <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Discount type</span>
                                    <select data-gift-field x-model="giftTerms.discount_type" x-on:keydown.enter.prevent="giftNext($event)"
                                            class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 dark:bg-gray-800">
                                        <option value="fixed">Amount off</option>
                                        <option value="percentage">Percentage off</option>
                                    </select>
                                </label>
                            </template>
                            <template x-if="! giftTerms.balance_based">
                                <label class="block">
                                    <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200" x-text="giftTerms.discount_type === 'percentage' ? 'Discount %' : 'Discount amount'"></span>
                                    <input data-gift-field x-model="giftTerms.value" x-on:keydown.enter.prevent="giftNext($event)"
                                           type="text" inputmode="decimal" autocomplete="off"
                                           class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-end tabular-nums dark:bg-gray-800">
                                </label>
                            </template>
                            <template x-if="! giftTerms.balance_based && giftTerms.discount_type === 'percentage'">
                                <label class="block">
                                    <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Maximum discount</span>
                                    <input data-gift-field x-model="giftTerms.maximum_discount" x-on:keydown.enter.prevent="giftNext($event)"
                                           type="text" inputmode="decimal" autocomplete="off" placeholder="No limit"
                                           class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-end tabular-nums dark:bg-gray-800">
                                </label>
                            </template>
                            <label class="block">
                                <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Minimum bill</span>
                                <input data-gift-field x-model="giftTerms.minimum_purchase" x-on:keydown.enter.prevent="giftNext($event)"
                                       type="text" inputmode="decimal" autocomplete="off" placeholder="None"
                                       class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-end tabular-nums dark:bg-gray-800">
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Valid until</span>
                                <input data-gift-field x-model="giftTerms.valid_until" x-on:keydown.enter.prevent="giftNext($event)"
                                       type="date" :min="giftToday()"
                                       class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 dark:bg-gray-800">
                            </label>
                            <p class="col-span-2 text-xs text-gray-500 dark:text-gray-400">One use only. Valid from the day it is sold<span x-show="! giftTerms.valid_until">, with no expiry date</span>.</p>
                        </div>
                    </template>

                    <template x-if="giftError">
                        <p class="rounded-lg bg-red-50 p-2.5 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300" role="alert" x-text="giftError"></p>
                    </template>
                </div>

                <div class="mt-5 flex items-center justify-end gap-2">
                    <template x-if="giftStep === 'terms' && giftEditKey === null">
                        <button type="button" x-on:click="giftBack()" class="mr-auto h-11 rounded-lg px-3 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">‹ Other voucher</button>
                    </template>
                    <button type="button" x-on:click="closeGiftVoucher()" class="h-11 rounded-lg px-4 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">Cancel</button>
                    <button
                        type="button"
                        data-kb-primary
                        x-on:click="giftStep === 'code' ? lookupGiftVoucher() : addGiftVoucher()"
                        :disabled="giftChecking"
                        class="h-11 rounded-lg bg-rose-600 px-4 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                        x-text="giftChecking ? 'Checking…' : (giftStep === 'code' ? 'Next' : (giftEditKey !== null ? 'Update the bill' : 'Add to bill'))"
                    ></button>
                </div>
            </div>
        </div>

        <div x-show="unlistedOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm" x-on:keydown.escape.window="closeUnlisted()">
            <div
                x-on:click.outside="closeUnlisted()"
                x-on:keydown="onUnlistedKeydown($event)"
                x-on:focusin="kbUnlistedFocusIn($event)"
                class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900"
            >
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div>
                        <h3 class="flex items-center gap-2 text-lg font-semibold">
                            <x-filament::icon icon="heroicon-m-pencil-square" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                            <span x-text="editingUnlisted ? 'Edit unlisted item' : 'Unlisted item'"></span>
                            {{-- Opened from an unlisted item code ("*1"): filled in from it. --}}
                            <span x-show="unlisted.code" x-cloak x-text="unlisted.code" class="rounded bg-amber-100 px-1.5 py-0.5 font-mono text-xs font-semibold text-amber-700 dark:bg-amber-400/15 dark:text-amber-400"></span>
                        </h3>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            Not in the system yet. Sells and prints normally, but keeps no stock — enter the product and its GRN afterwards.
                        </p>
                    </div>
                    <button type="button" x-on:click="closeUnlisted()" class="-m-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="space-y-3">
                    <div class="grid grid-cols-3 gap-3">
                        <div :class="keyboardMode ? 'col-span-2' : 'col-span-3'">
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                Name <span class="text-danger-600">*</span>
                            </label>
                            {{-- Pre-filled "Other 1", "Other 2", … and selected on
                                 open, so an operator with two seconds types over it
                                 and one with none just hits Add. --}}
                            <input
                                type="text"
                                x-ref="unlistedName"
                                data-unlisted-field="name"
                                x-model="unlisted.name"
                                maxlength="255"
                                class="fi-input h-11 w-full rounded-lg border-gray-300 text-base dark:bg-gray-800"
                            >
                        </div>
                        <div x-show="keyboardMode">
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Unit</label>
                            <select x-model="unlisted.unit_id" class="fi-input h-11 w-full rounded-lg border-gray-300 dark:bg-gray-800">
                                <option value="">—</option>
                                <template x-for="unit in unitOptions" :key="unit.id">
                                    <option :value="unit.id" x-text="unit.code || unit.name"></option>
                                </template>
                            </select>
                        </div>
                    </div>

                    {{-- Touch: the unit as chips, like the categories on the
                         touch layout — one tap, nothing to open and scroll. --}}
                    <div x-show="! keyboardMode && unitOptions.length > 0">
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                            Unit <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                        </label>
                        <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                            <button
                                type="button"
                                x-on:click="unlisted.unit_id = ''"
                                :aria-pressed="(! unlisted.unit_id).toString()"
                                :class="! unlisted.unit_id
                                    ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                            >None</button>
                            <template x-for="unit in unitOptions" :key="'uu' + unit.id">
                                <button
                                    type="button"
                                    x-on:click="unlisted.unit_id = String(unit.id)"
                                    :aria-pressed="(String(unlisted.unit_id) === String(unit.id)).toString()"
                                    :class="String(unlisted.unit_id) === String(unit.id)
                                        ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                    class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                    x-text="unit.code || unit.name"
                                ></button>
                            </template>
                        </div>
                    </div>

                    {{-- Touch: the categories as chips — departments, then main categories,
                         then sub categories. Same choice as the dropdowns below, same rules. --}}
                    <div x-show="! keyboardMode && (unlistedCategoryTree.length > 0 || categoryOptions.length > 0)" class="space-y-2">
                        {{-- Departments (first level) - always show if departments exist --}}
                        <template x-if="(unlistedCategoryTree || []).length > 0">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Departments <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                                </label>
                                <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                    <button
                                        type="button"
                                        x-on:click="unlisted.department_id = ''"
                                        :aria-pressed="(! unlisted.department_id).toString()"
                                        :class="! unlisted.department_id
                                            ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                        class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                    >None</button>
                                    <template x-for="dept in unlistedCategoryTree" :key="'ud' + dept.id">
                                        <button
                                            type="button"
                                            x-on:click="setUnlistedDepartment(dept.id)"
                                            :aria-pressed="(String(unlisted.department_id) === String(dept.id)).toString()"
                                            :class="String(unlisted.department_id) === String(dept.id)
                                                ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                            class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                            x-text="dept.name"
                                        ></button>
                                    </template>
                                </div>
                            </div>
                        </template>
                        {{-- Main categories (second level) - show if department selected OR if no departments --}}
                        <template x-if="(unlistedCategoryTree || []).length > 0 ? unlisted.department_id : true">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Main Categories <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                                </label>
                                <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                    <button
                                        type="button"
                                        x-on:click="pickUnlistedMainCategory('')"
                                        :aria-pressed="(! unlisted.main_category_id).toString()"
                                        :class="! unlisted.main_category_id
                                            ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                        class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                    >None</button>
                                    <template x-for="main in unlistedMainCategories" :key="'um' + main.id">
                                        <button
                                            type="button"
                                            x-on:click="pickUnlistedMainCategory(main.id)"
                                            :aria-pressed="(String(unlisted.main_category_id) === String(main.id)).toString()"
                                            :class="String(unlisted.main_category_id) === String(main.id)
                                                ? 'border-primary-600 bg-primary-600 text-white shadow-sm'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                                            class="h-11 shrink-0 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-colors"
                                            x-text="main.name"
                                        ></button>
                                    </template>
                                </div>
                            </div>
                        </template>
                        {{-- Subcategories (third level) --}}
                        <div x-show="unlistedSubCategories.length > 0">
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                Sub Categories <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                            </label>
                            <div class="fi-pos-strip flex gap-2 overflow-x-auto pb-1">
                                <button
                                    type="button"
                                    x-on:click="unlisted.sub_category_id = ''"
                                    :aria-pressed="(! unlisted.sub_category_id).toString()"
                                    :class="! unlisted.sub_category_id
                                        ? 'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-400/60 dark:bg-primary-500/15 dark:text-primary-300'
                                        : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10'"
                                    class="h-10 shrink-0 rounded-full border px-3.5 text-sm font-medium whitespace-nowrap transition-colors"
                                >Any</button>
                                <template x-for="sub in unlistedSubCategories" :key="'us' + sub.id">
                                    <button
                                        type="button"
                                        x-on:click="unlisted.sub_category_id = String(sub.id)"
                                        :aria-pressed="(String(unlisted.sub_category_id) === String(sub.id)).toString()"
                                        :class="String(unlisted.sub_category_id) === String(sub.id)
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-400/60 dark:bg-primary-500/15 dark:text-primary-300'
                                            : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10'"
                                        class="h-10 shrink-0 rounded-full border px-3.5 text-sm font-medium whitespace-nowrap transition-colors"
                                        x-text="sub.name"
                                    ></button>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- File the line under the categories its product would have.
                         Both are optional, independently: a main category on its
                         own is enough, and neither is fine -- nothing here gates
                         "Add to cart". Hidden outright when the workspace has no
                         categories to offer. Keyboard billing's version of the
                         chips above. --}}
                    <div x-show="keyboardMode && (unlistedCategoryTree.length > 0 || categoryOptions.length > 0)" class="space-y-3">
                        {{-- Department dropdown (always show if departments exist) --}}
                        <template x-if="(unlistedCategoryTree || []).length > 0">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Department <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                                </label>
                                <select
                                    x-model="unlisted.department_id"
                                    x-on:change="unlisted.main_category_id = ''; unlisted.sub_category_id = ''"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 dark:bg-gray-800"
                                >
                                    <option value="">— None —</option>
                                    <template x-for="dept in unlistedCategoryTree" :key="dept.id">
                                        <option :value="dept.id" x-text="dept.name"></option>
                                    </template>
                                </select>
                            </div>
                        </template>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Main category <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                                </label>
                                {{-- Changing the main category clears the sub category: it
                                     was one of the OLD main category's children. --}}
                                <select
                                    x-model="unlisted.main_category_id"
                                    x-on:change="unlisted.sub_category_id = ''"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 dark:bg-gray-800"
                                >
                                    <option value="">— None —</option>
                                    <template x-for="main in unlistedMainCategories" :key="main.id">
                                        <option :value="main.id" x-text="main.name"></option>
                                    </template>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Sub category <span class="text-xs font-normal text-gray-400 dark:text-gray-500">(optional)</span>
                                </label>
                                {{-- Not x-model: this list is rebuilt whenever the main
                                     category changes, and x-model would apply the saved
                                     choice before the new options exist. Each option
                                     decides its own `selected` as it is created instead. --}}
                                <select
                                    x-on:change="unlisted.sub_category_id = $event.target.value"
                                    :disabled="unlistedSubCategories.length === 0"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-gray-800"
                                >
                                    <option
                                        value=""
                                        :selected="! unlisted.sub_category_id"
                                        x-text="! unlisted.main_category_id ? 'Pick a main category first' : (unlistedSubCategories.length === 0 ? 'No sub categories' : '— None —')"
                                    ></option>
                                    <template x-for="sub in unlistedSubCategories" :key="sub.id">
                                        <option :value="sub.id" :selected="String(sub.id) === String(unlisted.sub_category_id)" x-text="sub.name"></option>
                                    </template>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="mb-2 text-[11px] text-gray-500 dark:text-gray-400">
                            Fill in any three — the fourth is worked out for you.
                        </p>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-700 dark:text-gray-200">
                                    <span>Quantity</span>
                                    <span x-show="unlistedSolved === 'quantity'" class="rounded bg-amber-100 px-1 py-0 text-[9px] font-semibold uppercase text-amber-700 dark:bg-amber-400/15 dark:text-amber-400">auto</span>
                                </label>
                                {{-- Touch: − / + either side, for the usual "two of
                                     these" without opening the keypad. --}}
                                <div class="flex gap-1.5">
                                    <button
                                        type="button"
                                        x-show="! keyboardMode"
                                        x-on:click="stepUnlistedQuantity(-1)"
                                        :disabled="Number(unlisted.quantity) < 2"
                                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-40 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5"
                                        aria-label="One less"
                                    >
                                        <x-filament::icon icon="heroicon-m-minus" class="h-5 w-5" />
                                    </button>
                                    <input
                                        type="text" inputmode="decimal"
                                        data-unlisted-field="quantity"
                                        x-model="unlistedText.quantity"
                                        data-pad="decimal"
                                        x-on:click="padUnlisted($event, 'quantity', 'Quantity')"
                                        x-on:input="onUnlistedInput('quantity')"
                                        :class="unlistedSolved === 'quantity' ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-400/5' : 'border-gray-300'"
                                        class="fi-input h-11 w-full min-w-0 rounded-lg text-base tabular-nums dark:bg-gray-800"
                                    >
                                    <button
                                        type="button"
                                        x-show="! keyboardMode"
                                        x-on:click="stepUnlistedQuantity(1)"
                                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5"
                                        aria-label="One more"
                                    >
                                        <x-filament::icon icon="heroicon-m-plus" class="h-5 w-5" />
                                    </button>
                                </div>
                            </div>
                            <div>
                                <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-700 dark:text-gray-200">
                                    <span>Unit price</span>
                                    <span x-show="unlistedSolved === 'unit_price'" class="rounded bg-amber-100 px-1 py-0 text-[9px] font-semibold uppercase text-amber-700 dark:bg-amber-400/15 dark:text-amber-400">auto</span>
                                </label>
                                <input
                                    type="text" inputmode="decimal"
                                    data-unlisted-field="unit_price"
                                    x-model="unlistedText.unit_price"
                                    data-pad="decimal"
                                    x-on:click="padUnlisted($event, 'unit_price', 'Unit price')"
                                    x-on:input="onUnlistedInput('unit_price')"
                                    :class="unlistedSolved === 'unit_price' ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-400/5' : 'border-gray-300'"
                                    class="fi-input h-11 w-full rounded-lg text-base tabular-nums dark:bg-gray-800"
                                >
                            </div>
                            <div>
                                <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-700 dark:text-gray-200">
                                    <span>Discount</span>
                                    <span x-show="unlistedSolved === 'discount'" class="rounded bg-amber-100 px-1 py-0 text-[9px] font-semibold uppercase text-amber-700 dark:bg-amber-400/15 dark:text-amber-400">auto</span>
                                    {{-- A code's default amount off each unit: the box
                                         shows what it comes to on this quantity. --}}
                                    <span x-show="unlisted.discount_rate?.type === 'fixed'" class="text-[11px] font-normal text-gray-500 dark:text-gray-400" x-text="(Number(unlisted.discount_rate?.value) || 0).toFixed(2) + ' off each unit'"></span>
                                </label>
                                <input
                                    type="text" inputmode="decimal"
                                    data-unlisted-field="discount"
                                    x-model="unlistedText.discount"
                                    data-pad="decimal"
                                    x-on:click="padUnlisted($event, 'discount', 'Discount')"
                                    x-on:input="onUnlistedInput('discount')"
                                    :class="unlistedSolved === 'discount' ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-400/5' : 'border-gray-300'"
                                    class="fi-input h-11 w-full rounded-lg text-base tabular-nums dark:bg-gray-800"
                                >
                            </div>
                            <div>
                                <label class="mb-1 flex items-center gap-1.5 text-sm font-medium text-gray-700 dark:text-gray-200">
                                    <span>Net amount</span>
                                    <span x-show="unlistedSolved === 'net'" class="rounded bg-amber-100 px-1 py-0 text-[9px] font-semibold uppercase text-amber-700 dark:bg-amber-400/15 dark:text-amber-400">auto</span>
                                </label>
                                <input
                                    type="text" inputmode="decimal"
                                    data-unlisted-field="net"
                                    x-model="unlistedText.net"
                                    data-pad="decimal"
                                    x-on:click="padUnlisted($event, 'net', 'Net amount')"
                                    x-on:input="onUnlistedInput('net')"
                                    :class="unlistedSolved === 'net' ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-400/5' : 'border-gray-300'"
                                    class="fi-input h-11 w-full rounded-lg text-base tabular-nums dark:bg-gray-800"
                                >
                            </div>
                        </div>
                    </div>

                    <div class="flex items-end gap-3">
                        <div x-show="vatEnabled" class="w-32">
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">VAT (%)</label>
                            <input type="number" min="0" max="100" step="0.01" data-unlisted-field="vat" x-model.number="unlisted.vat_rate" data-pad="decimal" x-on:click="padField($event, 'unlisted.vat_rate', { title: 'VAT', suffix: ' %', max: 100 })" class="fi-input h-11 w-full rounded-lg border-gray-300 tabular-nums dark:bg-gray-800">
                            <p class="mt-1 text-[10px] leading-snug text-gray-400 dark:text-gray-500">The tax rate charged — usually set per product.</p>
                        </div>
                        {{-- The figure that will actually print. It can sit a
                             cent off the net typed above, because the discount
                             is stored per unit and rounded there
                             (VellixUnlisted.serverNet) — better shown here than
                             discovered on the receipt. --}}
                        <div class="flex-1 rounded-lg bg-gray-100 px-3 py-2 text-end dark:bg-white/5">
                            <div class="text-[11px] text-gray-500 dark:text-gray-400">Line total</div>
                            <div class="text-lg font-bold tabular-nums text-gray-900 dark:text-white" x-text="money(unlistedLineTotal)"></div>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 pt-1">
                        <button
                            type="button"
                            x-on:click="saveUnlisted()"
                            x-bind:disabled="! unlistedIsValid"
                            class="inline-flex h-12 items-center gap-1.5 rounded-xl bg-primary-600 px-5 text-base font-semibold text-white shadow-sm transition hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            <x-filament::icon icon="heroicon-m-check" class="h-4 w-4" />
                            <span x-text="editingUnlisted ? 'Save changes' : 'Add to cart'"></span>
                            <kbd x-show="keyboardMode" class="rounded bg-white/20 px-1.5 font-sans text-xs font-normal">Ctrl+Enter</kbd>
                        </button>
                        <button type="button" x-on:click="closeUnlisted()" class="inline-flex h-12 items-center gap-1.5 rounded-xl px-4 text-base font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800">
                            Cancel
                            <kbd x-show="keyboardMode" class="font-sans text-xs font-normal opacity-60">Esc</kbd>
                        </button>
                        <p x-show="! unlistedIsValid" class="text-xs text-gray-400 dark:text-gray-500">
                            A name and a quantity are needed.
                        </p>
                    </div>
                </div>

                {{-- Keyboard billing: the keys for the box under the cursor,
                     like the strip under the bill. --}}
                <div x-show="keyboardMode" class="-mx-5 -mb-5 mt-4 flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-gray-200 bg-gray-50 px-5 py-2 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                    <template x-for="hint in kbUnlistedHints" :key="hint[0] + hint[1]">
                        <span class="inline-flex items-center gap-1 whitespace-nowrap">
                            <kbd class="rounded border border-gray-300 bg-white px-1 font-sans text-[10px] font-semibold text-gray-700 dark:border-white/15 dark:bg-gray-800 dark:text-gray-200" x-text="hint[0]"></kbd>
                            <span x-text="hint[1]"></span>
                        </span>
                    </template>
                </div>
            </div>
        </div>

        {{-- ── What a finished sale was paid with ──────────────────────────
             The money is the one part of a sale that can be wrong without
             anything else being wrong: the customer finds a card, or a note
             they did not have a moment ago, or wants their change in another
             shape. That is not an exchange — the goods and the prices stand —
             so it rewrites the tenders and nothing else (Pos::salePayment()).
             Above the sale-complete modal (z-70), since it is opened from it. --}}
        <div x-show="payEditOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[80] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div x-on:click.outside="closePayEdit()" class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold">Edit payment</h3>
                        <p
                            class="truncate text-xs text-gray-500 dark:text-gray-400"
                            x-text="payEditSale
                                ? 'Sale ' + payEditSale.invoice_number + (payEditSale.customer ? ' · ' + payEditSale.customer : ' · Walk-in')
                                : 'The sale just completed'"
                        ></p>
                    </div>
                    <button type="button" x-on:click="closePayEdit()" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <p x-show="payEditLoading" class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">Loading the payment…</p>

                {{-- Refused outright: a credit or cheque tender, a closed
                     shift, a sale too old to correct here. --}}
                <template x-if="! payEditLoading && payEditError && ! payEditSale?.can_edit">
                    <p class="py-5 text-sm font-medium text-amber-700 dark:text-amber-400" x-text="payEditError"></p>
                </template>

                <template x-if="! payEditLoading && payEditSale?.can_edit">
                    <div class="mt-4 space-y-3">
                        <div class="flex items-baseline justify-between rounded-lg bg-gray-50 px-3 py-2 dark:bg-white/5">
                            <span class="text-sm text-gray-600 dark:text-gray-300">Sale total</span>
                            <span class="text-lg font-bold tabular-nums" x-text="money(payEditTotal)"></span>
                        </div>

                        {{-- What the customer is paying with now. --}}
                        <div class="space-y-1">
                            <template x-for="(tender, i) in payEditTenders" :key="i">
                                <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-1.5 dark:border-white/10">
                                    <span class="min-w-0 flex-1 truncate text-sm" x-text="methodLabel(tender.method) + (tender.card_machine_id ? ' · ' + payEditMachineName(tender.card_machine_id) : '') + (tender.reference ? ' · ' + tender.reference : '')"></span>
                                    <span class="shrink-0 text-sm font-semibold tabular-nums" x-text="money(tender.amount)"></span>
                                    <button
                                        type="button"
                                        x-on:click="payEditRemove(i)"
                                        class="shrink-0 text-gray-400 hover:text-red-600 dark:hover:text-red-400"
                                        :aria-label="'Remove ' + methodLabel(tender.method)"
                                    >
                                        <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                                    </button>
                                </div>
                            </template>
                            <p x-show="! payEditTenders.length" class="px-1 py-2 text-sm text-gray-500 dark:text-gray-400">
                                Nothing added yet — put in what the customer actually paid.
                            </p>
                        </div>

                        {{-- Adding one. --}}
                        <div class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                            <div class="flex flex-wrap gap-1.5">
                                <template x-for="m in (payEditSale.methods ?? [])" :key="m.code">
                                    <button
                                        type="button"
                                        x-on:click="payEditMethod = m.code"
                                        class="rounded-lg px-2.5 py-1.5 text-xs font-semibold ring-1"
                                        :class="payEditMethod === m.code
                                            ? 'bg-primary-600 text-white ring-primary-600'
                                            : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15'"
                                        x-text="m.name"
                                    ></button>
                                </template>
                            </div>
                            {{-- A card names the card machine it went through, once
                                 the branch has any. --}}
                            <div x-show="payEditMethod === 'card' && payEditMachines.length" class="flex flex-wrap items-center gap-1.5">
                                <span class="text-xs text-gray-500 dark:text-gray-400">Card machine:</span>
                                <template x-for="machine in payEditMachines" :key="machine.id">
                                    <button
                                        type="button"
                                        x-on:click="payEditCardMachineId = machine.id"
                                        class="rounded-lg px-2.5 py-1.5 text-xs font-semibold ring-1"
                                        :class="payEditChosenMachineId === machine.id
                                            ? 'bg-primary-600 text-white ring-primary-600'
                                            : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15'"
                                        x-text="machine.name + (machine.is_ta_machine ? ' (Archive)' : '')"
                                    ></button>
                                </template>
                            </div>
                            <div class="flex gap-2">
                                <input
                                    type="text"
                                    inputmode="decimal"
                                    x-model="payEditAmount"
                                    :placeholder="payEditRemaining > 0 ? money(payEditRemaining) : '0.00'"
                                    x-on:keydown.enter.prevent="String(payEditAmount).trim() ? payEditAdd() : confirmPayEdit()"
                                    class="min-w-0 flex-1 rounded-lg border-gray-300 text-end text-sm tabular-nums dark:border-white/15 dark:bg-white/5"
                                />
                                <x-filament::button color="gray" x-on:click="payEditAdd()">Add</x-filament::button>
                            </div>
                            <input
                                x-show="payEditMethodNeedsReference"
                                type="text"
                                x-model="payEditReference"
                                placeholder="Reference"
                                class="w-full rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-white/5"
                            />
                            <button
                                type="button"
                                x-on:click="payEditAllCash()"
                                class="text-xs font-semibold text-primary-600 hover:underline dark:text-primary-400"
                            >
                                All cash, exact
                            </button>
                        </div>

                        <div class="space-y-0.5 text-sm">
                            <div class="flex justify-between">
                                <span class="text-gray-600 dark:text-gray-300">Paid</span>
                                <span class="font-semibold tabular-nums" x-text="money(payEditTendered)"></span>
                            </div>
                            <div x-show="payEditChange > 0.001" class="flex justify-between font-semibold text-green-700 dark:text-green-400">
                                <span>Change to return</span>
                                <span class="tabular-nums" x-text="money(payEditChange)"></span>
                            </div>
                            <div x-show="payEditRemaining > 0.001" class="flex justify-between font-semibold text-amber-700 dark:text-amber-400">
                                <span x-text="payEditSale.has_customer ? 'Left on account' : 'Still unpaid'"></span>
                                <span class="tabular-nums" x-text="money(payEditRemaining)"></span>
                            </div>
                        </div>

                        <p x-show="payEditError" class="text-sm font-medium text-red-600 dark:text-red-400" x-text="payEditError"></p>
                        <p x-show="! payEditError && payEditBlocker" class="text-sm text-gray-500 dark:text-gray-400" x-text="payEditBlocker"></p>
                    </div>
                </template>

                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button color="gray" x-on:click="closePayEdit()">Close</x-filament::button>
                    <x-filament::button
                        data-kb-primary
                        x-show="payEditSale?.can_edit"
                        x-on:click="confirmPayEdit()"
                        x-bind:disabled="payEditBusy || !! payEditBlocker"
                    >
                        <span x-text="payEditBusy ? 'Saving…' : 'Save payment'"></span>
                    </x-filament::button>
                </div>
            </div>
        </div>

        @include('filament.pos.return-panel')

        @include('filament.pos.employee-picker')

        @if ($employeeCommissionEnabled)
            @include('filament.pos.employee-edit')
        @endif

        @include('filament.pos.reprint-dialog')

        {{-- The Exchange / Fix dialog that asked WHICH of the shift’s sales
             to correct is gone: a sale is taken back while it is still the
             sale in front of the cashier — the Sale Complete screen’s own
             Edit sale (editLastSale(); Tab in keyboard billing) — and never
             picked out of a list once the till has moved on. --}}

        {{-- ── Held sales sheet ──────────────────────────────────────────── --}}
        <div x-show="heldOpen" x-cloak data-pos-modal class="fixed inset-0 z-[60] flex justify-end bg-gray-900/60 backdrop-blur-sm">
            <div x-on:click.outside="heldOpen = false" class="flex h-full w-full max-w-md flex-col bg-white shadow-xl dark:bg-gray-900">
                <div class="flex items-center justify-between border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <h3 class="text-lg font-semibold">Held Sales</h3>
                    <button type="button" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" x-on:click="heldOpen = false" aria-label="Close">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="flex-1 overflow-y-auto p-4">
                    <template x-if="heldSales.length === 0">
                        <div class="flex flex-col items-center justify-center py-16 text-sm text-gray-500 dark:text-gray-400">
                            <x-filament::icon icon="heroicon-m-pause-circle" class="mb-2 h-8 w-8 opacity-40" />
                            No held sales
                        </div>
                    </template>
                    <div class="space-y-2">
                        <template x-for="sale in heldSales" :key="sale.id">
                            <div class="space-y-3 rounded-xl border border-gray-200 bg-gray-50/50 p-4 dark:border-white/10 dark:bg-white/5">
                                <div class="flex items-center justify-between">
                                    <span class="flex items-center gap-2">
                                        <span class="font-mono text-sm font-semibold" x-text="sale.reference"></span>
                                        <span x-show="sale.exchange" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-amber-800 uppercase dark:bg-amber-500/20 dark:text-amber-300">Exchange</span>
                                        <span x-show="sale.quotation_number" class="rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-sky-800 uppercase dark:bg-sky-500/20 dark:text-sky-300" x-text="'Quotation ' + sale.quotation_number"></span>
                                    </span>
                                    <span class="text-sm font-semibold text-primary-600 tabular-nums dark:text-primary-400" x-text="money(sale.total)"></span>
                                </div>
                                <template x-if="sale.exchange">
                                    <div class="text-xs text-amber-800 dark:text-amber-300" x-text="'Returned from ' + sale.exchange.invoice_number + ' · ' + money(sale.exchange.amount) + ' off · payable ' + money(Math.max(0, sale.total - sale.exchange.amount))"></div>
                                </template>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                    <span x-text="formatQty(sale.item_count) + ' item(s)'"></span>
                                    <template x-if="sale.customer_name">
                                        <span class="flex items-center gap-1">
                                            <x-filament::icon icon="heroicon-m-user" class="h-3 w-3" />
                                            <span x-text="sale.customer_name"></span>
                                        </span>
                                    </template>
                                    <span class="flex items-center gap-1">
                                        <x-filament::icon icon="heroicon-m-clock" class="h-3 w-3" />
                                        <span x-text="timeAgo(sale.held_at)"></span>
                                        <template x-if="sale.cashier_name"><span x-text="'· ' + sale.cashier_name"></span></template>
                                    </span>
                                </div>
                                <div class="flex gap-2">
                                    <button type="button" x-on:click="resumeRequest(sale)" class="h-12 flex-1 rounded-xl bg-primary-600 px-3 text-base font-semibold text-white hover:bg-primary-500">Resume</button>
                                    <button type="button" x-on:click="confirmDiscardId = sale.id" class="flex h-12 w-12 items-center justify-center rounded-xl border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-500/30 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Discard">
                                        <x-filament::icon icon="heroicon-m-trash" class="h-5 w-5" />
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        {{-- Resume-with-cart confirm ── --}}
        <div x-show="confirmResumeId !== null" x-cloak data-pos-modal class="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                <h3 class="text-lg font-semibold">Replace the current cart?</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">The cart in progress has items in it. Resuming this held sale will replace it — nothing in the current cart is saved.</p>
                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button size="xl" color="gray" x-on:click="confirmResumeId = null">Cancel</x-filament::button>
                    <x-filament::button size="xl" x-on:click="resume(heldSales.find(s => s.id === confirmResumeId)); confirmResumeId = null">Resume</x-filament::button>
                </div>
            </div>
        </div>

        {{-- Discard confirm ── --}}
        <div x-show="confirmDiscardId !== null" x-cloak data-pos-modal class="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                <h3 class="text-lg font-semibold">Discard this held sale?</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">This cannot be undone — the held cart will be permanently removed.</p>
                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button size="xl" color="gray" x-on:click="confirmDiscardId = null">Cancel</x-filament::button>
                    <x-filament::button size="xl" color="danger" x-on:click="discard(heldSales.find(s => s.id === confirmDiscardId)); confirmDiscardId = null">Discard</x-filament::button>
                </div>
            </div>
        </div>

        @include('filament.pos.discount-approval')
        @include('filament.pos.price-change-approval')
        @include('filament.pos.return-approval')
        @include('filament.pos.exchange-cover')
        @include('filament.pos.held-delete')
        @include('filament.pos.quick-product-approval')
        @include('filament.pos.voucher-issue')
        @include('filament.pos.voucher-encash')
        @include('filament.pos.cash-out-approval')
        @include('filament.pos.stock-withdrawal-approval')

        {{-- Clear-cart confirm ── a stray tap on Clear Cart must not cost a whole sale. --}}
        <div x-show="confirmClearCart" x-cloak data-pos-modal class="fixed inset-0 z-[100] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
            <div class="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl dark:bg-gray-900">
                <h3 class="text-lg font-semibold">Clear this cart?</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" x-text="'All ' + cart.length + ' line' + (cart.length === 1 ? '' : 's') + ' come off, along with the customer and any discounts. Hold the sale instead to keep it for later.'"></p>
                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button size="xl" color="gray" x-on:click="confirmClearCart = false">Keep</x-filament::button>
                    <x-filament::button size="xl" color="danger" x-on:click="resetCart(); confirmClearCart = false">Clear Cart</x-filament::button>
                </div>
            </div>
        </div>

        {{-- ── Checkout sheet ──────────────────────────────────────────────
             Touch layout only: keyboard billing drives the same checkout
             state from its own payment panel (filament.pos.keyboard.payment).

             With the checkout keypad ($checkoutKeypad, Master Control → POS):
             two columns on a wide screen — what is being paid for on the
             left, taking the money on the right — so a sale is paid without
             scrolling. Taking money never needs the on-screen keyboard: the
             amount has its own keypad (pmKey()), and the likely amounts are
             one tap each (quickTenders / tenderQuick()).

             Without it: the one narrow column at every width, as the sheet
             always used to be — payment between loyalty and the order notes,
             the amount typed into its box, and Exact filling in what is owed. --}}
        <div x-show="checkoutOpen && ! keyboardMode" x-cloak class="fixed inset-0 z-[60] flex justify-end bg-gray-900/60 backdrop-blur-sm">
            <div x-on:click.outside="if (! $event.target.closest('[data-pos-checkout-customer-modal], [data-pos-voucher-issue]')) checkoutOpen = false" @class(['flex h-full w-full max-w-xl flex-col bg-white shadow-xl dark:bg-gray-900', 'lg:max-w-5xl' => $checkoutKeypad])>
                <div class="flex shrink-0 items-center justify-between border-b border-gray-200 px-5 py-3 dark:border-white/10">
                    <h3 class="text-lg font-semibold">Checkout</h3>
                    <button type="button" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" x-on:click="checkoutOpen = false" aria-label="Close">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
                    </button>
                </div>

                <template x-if="errors.length">
                    <ul class="mx-5 mt-4 shrink-0 rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10">
                        <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                    </ul>
                </template>

                <div @class(['min-h-0 flex-1 overflow-y-auto', 'lg:grid lg:grid-cols-2 lg:overflow-hidden' => $checkoutKeypad])>
                    {{-- What is being paid for ── --}}
                    <div @class(['space-y-4 p-5', 'lg:min-h-0 lg:overflow-y-auto' => $checkoutKeypad])>
                        {{-- Order summary ── --}}
                        <section class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                            <div class="mb-2 flex items-center gap-2">
                                <x-filament::icon icon="heroicon-m-squares-2x2" class="h-4 w-4 text-gray-500 dark:text-gray-400" />
                                <span class="text-sm font-semibold" x-text="formatQty(cartCount) + ' item(s)'"></span>
                            </div>
                            <div class="space-y-1.5 text-base">
                                <template x-if="exchange">
                                    <div class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                                        <div class="flex justify-between font-semibold">
                                            <span x-text="'Exchange · ' + exchange.invoice_number"></span>
                                            <span class="tabular-nums" x-text="'-' + money(exchangeCredit)"></span>
                                        </div>
                                        <div class="truncate text-xs" x-text="'Returned: ' + exchangeSummary()"></div>
                                    </div>
                                </template>
                                <div class="flex justify-between text-gray-500 dark:text-gray-400">
                                    <span>Subtotal</span>
                                    <span class="tabular-nums" x-text="money(grossSubtotal)"></span>
                                </div>
                                <template x-if="lineDiscountTotal > 0">
                                    <div class="flex justify-between text-green-700 dark:text-green-400">
                                        <span>Product discounts</span>
                                        <span class="tabular-nums" x-text="'-' + money(lineDiscountTotal)"></span>
                                    </div>
                                </template>
                                <div class="flex items-center gap-2 pt-1">
                                    <x-filament::icon icon="heroicon-m-tag" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                                    <span class="flex-1 text-base text-gray-500 dark:text-gray-400">Invoice discount</span>
                                    <template x-if="canCartDiscount">
                                        <div class="relative inline-block" x-on:click.outside="open = false" x-data="discountPopover({
                                                title: 'Invoice discount',
                                                hint: 'Applies to the whole invoice after line discounts.',
                                                get limitText() { return invoiceLimitText },
                                                get type() { return discountType },
                                                get value() { return discountValue },
                                                onapply: (type, value) => applyInvoiceDiscount(type, value),
                                                onclear: () => { discountType = 'fixed'; discountValue = 0 },
                                            })">
                                            <button
                                                type="button"
                                                x-on:click="toggle"
                                                class="h-10 rounded-lg border px-3 text-sm font-medium transition-colors"
                                                :class="hasDiscount ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10'"
                                            >
                                                <span x-text="hasDiscount ? (type === 'percentage' ? '-' + value + '%' : '-' + money(value)) : 'Discount'"></span>
                                            </button>
                                            @include('filament.pos.discount-popover', ['heading' => 'Invoice discount', 'note' => 'Applies to the whole invoice after line discounts.', 'position' => 'end-0 top-full mt-1'])
                                        </div>
                                    </template>
                                </div>
                                @include('filament.pos.discount-approval-status')
                            </div>
                        </section>

                        {{-- Customer ── --}}
                        <template x-if="! walkinOnly">
                            <section class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon icon="heroicon-m-user" class="h-4 w-4 text-green-600" />
                                        <span class="text-sm font-semibold">Customer</span>
                                    </div>
                                    <div class="flex items-center gap-1">
                                        <template x-if="selectedCustomer">
                                            <button type="button" class="-my-2 flex h-10 items-center rounded-lg px-3 text-sm font-medium text-green-700 hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-500/10" x-on:click="selectCustomer('')">Change</button>
                                        </template>
                                        <button
                                            type="button"
                                            x-on:click="$dispatch('open-quick-customer-checkout')"
                                            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-primary-500 bg-primary-50 text-primary-600 transition hover:bg-primary-100 dark:border-primary-400/50 dark:bg-primary-500/10 dark:text-primary-400"
                                            title="Add new customer"
                                            aria-label="Add customer from checkout"
                                        >
                                            <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>
                                <template x-if="selectedCustomer">
                                    <div class="flex items-center gap-3">
                                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-green-100 text-sm font-bold text-green-700" x-text="(selectedCustomer.business_name[0] || '?').toUpperCase()"></div>
                                        <div>
                                            <div class="text-sm font-semibold" x-text="selectedCustomer.business_name"></div>
                                            <template x-if="selectedCustomer.phone"><div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="selectedCustomer.phone"></div></template>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="! selectedCustomer">
                                    <div class="relative" x-data="alpineCombobox({
                                            get options() { return customers.map(c => ({ id: c.id, name: c.business_name, phone: c.phone, nic: c.nic })) },
                                            get value() { return customerId },
                                            placeholder: 'Walk-in Customer',
                                            searchPlaceholder: 'Search customers…',
                                            onchange: (id) => selectCustomer(id),
                                        })" x-on:click.outside="open = false">
                                        <button
                                            type="button"
                                            x-on:click="toggle"
                                            class="flex h-12 w-full items-center justify-between rounded-lg border border-gray-300 bg-white px-3 text-base shadow-sm hover:border-primary-400 dark:border-white/10 dark:bg-gray-800"
                                        >
                                            <span class="truncate text-gray-500 dark:text-gray-400" x-text="selected ? selected.name : placeholder"></span>
                                            <x-filament::icon icon="heroicon-m-chevron-up-down" class="ms-2 h-5 w-5 shrink-0 text-gray-400" />
                                        </button>
                                        <div x-show="open" x-cloak class="absolute start-0 end-0 top-[calc(100%+4px)] z-30 overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900">
                                            <div class="flex h-12 items-center gap-2 border-b border-gray-100 px-3 dark:border-white/10">
                                                <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-4 w-4 shrink-0 text-gray-400" />
                                                <input
                                                    x-ref="search"
                                                    type="text"
                                                    x-model="query"
                                                    x-on:keydown.enter="select(filtered[highlighted] ?? null)"
                                                    x-on:keydown.arrow-down.prevent="highlighted = Math.min(highlighted + 1, filtered.length - 1)"
                                                    x-on:keydown.arrow-up.prevent="highlighted = Math.max(highlighted - 1, 0)"
                                                    x-on:keydown.escape="open = false"
                                                    :placeholder="searchPlaceholder"
                                                    class="h-full flex-1 bg-transparent text-base outline-none"
                                                    autocomplete="off"
                                                >
                                            </div>
                                            <div class="max-h-72 overflow-y-auto py-1">
                                                <template x-if="filtered.length === 0">
                                                    <p class="px-3 py-3 text-center text-sm text-gray-500">No results found.</p>
                                                </template>
                                                <template x-for="(option, i) in filtered" :key="option.id">
                                                    <button
                                                        type="button"
                                                        role="option"
                                                        x-on:mousedown.prevent
                                                        x-on:click="select(option)"
                                                        x-on:mouseenter="highlighted = i"
                                                        class="flex min-h-11 w-full items-center gap-2 px-3 py-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-white/5"
                                                        :class="highlighted === i ? 'bg-gray-50 dark:bg-white/5' : ''"
                                                    >
                                                        <x-filament::icon icon="heroicon-m-check" class="h-4 w-4 shrink-0" x-bind:class="selected && String(option.id) === String(selected.id) ? '' : 'opacity-0'" />
                                                        <span x-text="option.name"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </section>
                        </template>

                        {{-- Credit notes ── --}}
                        <template x-if="! walkinOnly && creditNotes.length > 0">
                            <section class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon icon="heroicon-m-document-check" class="h-4 w-4 text-green-600" />
                                        <span class="text-sm font-semibold">Apply Credit Notes</span>
                                    </div>
                                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300" x-text="creditNotes.length + ' available'"></span>
                                </div>
                                <div class="space-y-2">
                                    <template x-for="cn in creditNotes" :key="cn.id">
                                        <label
                                            class="flex min-h-14 cursor-pointer items-center gap-3 rounded-xl border p-4 transition-colors"
                                            :class="selectedCreditNotes.includes(cn.id) ? 'border-green-600 bg-green-50 dark:bg-green-950/30' : 'hover:bg-gray-50 dark:hover:bg-white/5'"
                                        >
                                            <input
                                                type="checkbox"
                                                class="h-5 w-5 accent-green-700"
                                                :checked="selectedCreditNotes.includes(cn.id)"
                                                x-on:change="toggleCreditNote(cn.id, $event.target.checked)"
                                            >
                                            <div class="flex-1 text-sm font-medium">
                                                <span x-text="cn.cn_number"></span>
                                                {{-- `cn.amount` is what is LEFT on the note, not its
                                                     face value: a note part-spent on an earlier sale
                                                     stays available for its remainder. Show where the
                                                     rest went so the figure never looks like a
                                                     mistake to the cashier. --}}
                                                <template x-if="Number(cn.applied_amount) > 0">
                                                    <span class="block text-[11px] font-normal text-gray-500 dark:text-gray-400"
                                                          x-text="'of ' + money(cn.face_amount) + ' — ' + money(cn.applied_amount) + ' already used'"></span>
                                                </template>
                                            </div>
                                            <span class="text-sm font-semibold tabular-nums" :class="selectedCreditNotes.includes(cn.id) ? 'text-green-700' : 'text-gray-500 dark:text-gray-400'" x-text="money(cn.amount)"></span>
                                        </label>
                                    </template>
                                    <template x-if="creditNotesAmount > 0">
                                        <div class="flex justify-between border-t border-gray-200 pt-1 text-sm dark:border-white/10">
                                            <span class="text-gray-500 dark:text-gray-400">Total credit applied</span>
                                            <span class="font-semibold text-green-700 tabular-nums" x-text="'-' + money(creditNotesAmount)"></span>
                                        </div>
                                    </template>
                                    <template x-if="creditRemainder > 0">
                                        {{-- The unused part is simply not spent: a
                                             note keeps its own remaining balance
                                             now, rather than being retired and
                                             reissued as a fresh note for the
                                             leftover. --}}
                                        <p class="pt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="money(creditRemainder) + ' stays on the credit note for next time.'"></p>
                                    </template>
                                </div>
                            </section>
                        </template>

                        {{-- Voucher — unmounts entirely when the Master Control
                             "Vouchers & promotions" switch is off OR the cashier
                             lacks the `pos.voucher` permission, so a cashier
                             without it can never see or type into a dead field.
                             (The checkout payload is refused server-side too.) --}}
                        <template x-if="vouchersEnabled && canVoucher">
                            <section class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                                <div class="flex items-center gap-2">
                                    <x-filament::icon icon="heroicon-m-tag" class="h-4 w-4 text-primary-600 dark:text-primary-400" />
                                    <span class="text-sm font-semibold">Voucher Code</span>
                                </div>
                                <template x-if="appliedVoucher">
                                    <div class="flex items-center justify-between rounded-lg border border-primary-500/40 bg-primary-500/5 p-3">
                                        <div>
                                            <div class="text-sm font-medium" x-text="appliedVoucher.name"></div>
                                            <div class="font-mono text-xs" x-text="appliedVoucher.code"></div>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            <span class="text-sm font-semibold text-primary-600 tabular-nums dark:text-primary-400" x-text="'-' + money(appliedVoucher.discount)"></span>
                                            <button type="button" x-on:click="clearVoucher()" class="flex h-10 w-10 items-center justify-center rounded-lg text-gray-500 hover:bg-red-50 hover:text-red-600 dark:text-gray-400 dark:hover:bg-red-500/10 dark:hover:text-red-400" aria-label="Remove voucher">
                                                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                                            </button>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="appliedVoucher?.rule?.single_use">
                                    <p class="text-xs text-amber-700 dark:text-amber-400" x-text="giftVoucherForfeit > 0 ? 'Gift voucher: one use only. ' + money(giftVoucherForfeit) + ' left on it is lost once this bill is completed.' : 'Gift voucher: one use only. It is marked Redeemed when this bill is completed.'"></p>
                                </template>
                                <template x-if="! appliedVoucher">
                                    <div class="flex gap-2">
                                        <input
                                            type="text"
                                            data-pos-voucher
                                            x-model="voucherCode"
                                            x-on:keydown.enter="checkVoucher()"
                                            placeholder="Enter or scan voucher code"
                                            class="fi-input h-12 min-w-0 flex-1 rounded-lg border-gray-300 text-base dark:bg-gray-800"
                                        >
                                        <button
                                            type="button"
                                            x-on:click="checkVoucher()"
                                            :disabled="voucherChecking || ! voucherCode.trim()"
                                            class="h-12 rounded-lg border border-gray-300 px-5 text-sm font-semibold hover:bg-gray-100 disabled:opacity-50 dark:border-white/10 dark:hover:bg-white/5"
                                        >
                                            <span x-text="voucherChecking ? 'Checking…' : 'Apply'"></span>
                                        </button>
                                    </div>
                                </template>
                                {{-- Make a voucher on the spot (Administrator approval) and
                                     apply it here — see voucher-issue.blade.php. --}}
                                <template x-if="! appliedVoucher && canIssueVoucher">
                                    <button
                                        type="button"
                                        x-on:click="openVoucherIssue()"
                                        class="flex h-11 w-full items-center justify-center gap-2 rounded-lg border border-dashed border-primary-500/60 text-sm font-semibold text-primary-600 hover:bg-primary-500/5 dark:text-primary-400"
                                    >
                                        <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />
                                        <span>Issue a new voucher</span>
                                        <x-filament::icon x-show="voucherIssueMode === 'password'" icon="heroicon-m-lock-closed" class="h-3.5 w-3.5 opacity-70" />
                                    </button>
                                </template>
                                <template x-if="voucherError">
                                    <p class="text-xs text-red-600 dark:text-red-400" x-text="voucherError"></p>
                                </template>
                            </section>
                        </template>

                        {{-- Loyalty points — same rule: with the Master Control
                             "Loyalty programs" switch off, or without the
                             `pos.loyalty_redeem` permission, the whole section is
                             absent from the DOM, not merely disabled. --}}
                        <template x-if="loyaltyEnabled && canRedeemLoyalty && loyaltyProgram && selectedCustomer && loyaltyBalance > 0">
                            <section class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon icon="heroicon-m-trophy" class="h-4 w-4 text-primary-600 dark:text-primary-400" />
                                        <span class="text-sm font-semibold">Redeem Loyalty Points</span>
                                    </div>
                                    <span class="text-xs text-gray-500 dark:text-gray-400" x-text="'Balance: ' + loyaltyBalance.toLocaleString() + ' pts'"></span>
                                </div>
                                <div class="flex gap-2">
                                    <input
                                        type="number" min="0"
                                        :max="loyaltyBalance"
                                        x-model="redeemPointsInput"
                                        data-pad="numeric"
                                        x-on:click="padField($event, 'redeemPointsInput', { title: 'Redeem points', hint: 'Balance: ' + loyaltyBalance.toLocaleString() + ' pts', decimals: 0, max: loyaltyBalance, suffix: ' pts' })"
                                        :placeholder="'Up to ' + loyaltyBalance.toLocaleString() + ' pts'"
                                        class="fi-input h-12 min-w-0 flex-1 rounded-lg border-gray-300 text-base dark:bg-gray-800"
                                    >
                                    <template x-if="redeemPoints > 0">
                                        <span class="flex items-center text-sm font-semibold text-primary-600 whitespace-nowrap tabular-nums dark:text-primary-400" x-text="'-' + money(loyaltyDiscount)"></span>
                                    </template>
                                </div>
                                <template x-if="redeemPointsRequested > 0 && ! meetsLoyaltyMinimum">
                                    <p class="text-xs text-red-600 dark:text-red-400" x-text="'Minimum ' + loyaltyProgram.minimum_points_to_redeem + ' points required to redeem.'"></p>
                                </template>
                            </section>
                        </template>

                        @if ($employeeCommissionEnabled)
                            @include('filament.pos.checkout-employees')
                        @endif

                        @if ($checkoutKeypad)
                            @include('filament.pos.checkout-notes')
                        @endif
                    </div>

                    {{-- Taking the money ── its own column with the keypad;
                         without it, a card like the others, carrying on the
                         one column below them. --}}
                    <div @class(['space-y-4 p-5 pt-0', 'lg:min-h-0 lg:overflow-y-auto lg:border-s lg:border-gray-200 lg:pt-5 dark:lg:border-white/10' => $checkoutKeypad])>
                        <section @class(['space-y-4', 'rounded-xl border border-gray-200 p-4 dark:border-white/10' => ! $checkoutKeypad])>
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <x-filament::icon icon="heroicon-m-banknotes" class="h-4 w-4 text-green-600" />
                                    <span class="text-sm font-semibold">Payment</span>
                                </div>
                                <span class="text-sm text-gray-500 dark:text-gray-400">
                                    Remaining:
                                    <span :class="remaining > 0 ? 'font-semibold text-red-600 dark:text-red-400' : 'font-semibold text-green-700'">
                                        <span class="tabular-nums" x-text="money(remaining)"></span>
                                    </span>
                                </span>
                            </div>

                            <template x-if="payments.length > 0">
                                <div class="space-y-1.5">
                                    <template x-for="(payment, i) in payments" :key="i">
                                        <div class="flex min-h-12 items-center gap-2 rounded-lg border border-gray-200 bg-gray-50/60 ps-3 pe-1 dark:border-white/10 dark:bg-white/5">
                                            <span class="flex items-center">
                                                <x-filament::icon x-show="methodIcon(payment.method) === 'heroicon-m-banknotes'" icon="heroicon-m-banknotes" class="h-5 w-5 text-green-700" />
                                                <x-filament::icon x-show="methodIcon(payment.method) === 'heroicon-m-credit-card'" icon="heroicon-m-credit-card" class="h-5 w-5 text-green-700" />
                                                <x-filament::icon x-show="methodIcon(payment.method) === 'heroicon-m-building-library'" icon="heroicon-m-building-library" class="h-5 w-5 text-green-700" />
                                                <x-filament::icon x-show="methodIcon(payment.method) === 'heroicon-m-document-text'" icon="heroicon-m-document-text" class="h-5 w-5 text-green-700" />
                                                <x-filament::icon x-show="methodIcon(payment.method) === 'heroicon-m-wallet'" icon="heroicon-m-wallet" class="h-5 w-5 text-green-700" />
                                            </span>
                                            <span class="flex-1 text-sm" x-text="methodLabel(payment.method)"></span>
                                            <template x-if="payment.cheque_number"><span class="text-xs text-gray-500 dark:text-gray-400" x-text="payment.cheque_number"></span></template>
                                            <template x-if="payment.card_machine_id"><span class="text-xs text-gray-500 dark:text-gray-400" x-text="cardMachineName(payment.card_machine_id)"></span></template>
                                            <span class="text-base font-semibold tabular-nums" x-text="money(payment.amount)"></span>
                                            <button type="button" x-on:click="payments.splice(i, 1)" class="flex h-10 w-10 items-center justify-center rounded-lg text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Remove payment">
                                                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                                            </button>
                                        </div>
                                    </template>
                                    <div class="flex justify-between border-t border-gray-200 pt-1 text-sm dark:border-white/10">
                                        <span class="text-gray-500 dark:text-gray-400">Total paid</span>
                                        <span class="font-semibold text-green-700 tabular-nums" x-text="money(tendered)"></span>
                                    </div>
                                </div>
                            </template>

                            {{-- Nothing left to take: the tender box steps aside, so what
                                 shows is what was paid and the change. Removing a
                                 payment brings it back. --}}
                            <template x-if="remaining <= 0 && payments.length > 0">
                                <div class="flex items-center gap-3 rounded-xl border-2 border-green-600 bg-green-50 p-4 text-green-800 dark:bg-green-500/10 dark:text-green-300">
                                    <x-filament::icon icon="heroicon-m-check-circle" class="h-7 w-7 shrink-0" />
                                    <div>
                                        <div class="text-base font-bold">Paid in full</div>
                                        <div class="text-xs">Complete the sale below — or remove a payment to change it.</div>
                                    </div>
                                </div>
                            </template>

                            <div x-show="remaining > 0 || payments.length === 0" class="grid grid-cols-[repeat(auto-fill,minmax(6.5rem,1fr))] gap-2">
                                <template x-for="method in paymentMethods" :key="method.code">
                                    <button
                                        type="button"
                                        x-on:click="activeMethod = method.code; customFieldValues = {}"
                                        class="flex min-h-16 flex-col items-center justify-center gap-1 rounded-xl border-2 px-2 py-2 text-sm font-semibold transition-colors"
                                        :class="activeMethod === method.code ? 'border-green-600 bg-green-700/10 text-green-700 dark:text-green-400' : 'border-gray-200 text-gray-600 hover:bg-gray-50 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/5'"
                                    >
                                        <span class="flex items-center">
                                            <x-filament::icon x-show="method.icon === 'heroicon-m-banknotes'" icon="heroicon-m-banknotes" class="h-6 w-6" />
                                            <x-filament::icon x-show="method.icon === 'heroicon-m-credit-card'" icon="heroicon-m-credit-card" class="h-6 w-6" />
                                            <x-filament::icon x-show="method.icon === 'heroicon-m-building-library'" icon="heroicon-m-building-library" class="h-6 w-6" />
                                            <x-filament::icon x-show="method.icon === 'heroicon-m-document-text'" icon="heroicon-m-document-text" class="h-6 w-6" />
                                            <x-filament::icon x-show="method.icon === 'heroicon-m-wallet'" icon="heroicon-m-wallet" class="h-6 w-6" />
                                        </span>
                                        <span class="text-center leading-tight" x-text="method.label"></span>
                                    </button>
                                </template>
                            </div>

                            <div x-show="remaining > 0 || payments.length === 0" class="space-y-3 rounded-xl border border-gray-200 bg-gray-50/60 p-4 dark:border-white/10 dark:bg-white/5">
                                <template x-if="activeMethod === 'cheque'">
                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                                Cheque No.
                                                <template x-if="activeMethodConfig?.requiresChequeFields"><span class="text-red-600"> *</span></template>
                                            </label>
                                            <input x-model="pmChequeNumber" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                                Bank
                                                <template x-if="activeMethodConfig?.requiresChequeFields"><span class="text-red-600"> *</span></template>
                                            </label>
                                            <input x-model="pmChequeBank" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">Branch</label>
                                            <input x-model="pmChequeBranch" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                                Maturity Date
                                                <template x-if="activeMethodConfig?.requiresChequeFields"><span class="text-red-600"> *</span></template>
                                            </label>
                                            <input type="date" x-model="pmChequeDate" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                            <p class="mt-1 text-[10px] leading-snug text-gray-400 dark:text-gray-500">The date the cheque can be cashed.</p>
                                        </div>
                                    </div>
                                </template>
                                {{-- Card: which card machine it went through, once the
                                     branch has any (CardMachineService). --}}
                                <template x-if="activeMethod === 'card' && cardMachines.length">
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            Card machine <span class="text-red-600">*</span>
                                        </label>
                                        <div class="grid grid-cols-[repeat(auto-fill,minmax(8rem,1fr))] gap-2">
                                            <template x-for="machine in cardMachines" :key="machine.id">
                                                <button
                                                    type="button"
                                                    x-on:click="chooseCardMachine(machine.id)"
                                                    class="min-h-11 rounded-lg border-2 px-2 py-1.5 text-sm font-semibold transition-colors"
                                                    :class="chosenCardMachineId === machine.id ? 'border-green-600 bg-green-700/10 text-green-700 dark:text-green-400' : 'border-gray-200 text-gray-600 hover:bg-gray-50 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/5'"
                                                    :aria-pressed="chosenCardMachineId === machine.id"
                                                    x-text="machine.name + (machine.is_ta_machine ? ' (Archive)' : '')"
                                                ></button>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="activeMethod === 'card' || activeMethod === 'bank_transfer' || (activeMethodConfig?.requiresReference && activeMethod !== 'cheque')">
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            Reference / Transaction ID
                                            <template x-if="methodNeedsReference"><span class="text-red-600"> *</span></template>
                                        </label>
                                        <input x-model="pmReference" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                        <p class="mt-1 text-[10px] leading-snug text-gray-400 dark:text-gray-500">The bank or card reference for tracking — required for some methods.</p>
                                    </div>
                                </template>
                                {{-- Card: the card's last 4 digits, as on the slip. Never the
                                     full number — that may not be kept (see cardDigits()). --}}
                                <template x-if="activeMethod === 'card'">
                                    <div>
                                        <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                            Card number (last 4 digits, optional)
                                        </label>
                                        <input x-model="pmCardNumber" x-on:input="pmCardNumber = cardDigits($event.target.value)" inputmode="numeric" maxlength="4" placeholder="1234" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 font-mono text-base tracking-widest dark:bg-gray-800">
                                    </div>
                                </template>
                                <template x-if="activeCustomMethod">
                                    <template x-for="field in activeCustomMethod.fields ?? []" :key="field.key">
                                        <div>
                                            <label class="mb-1 block text-xs text-gray-500 dark:text-gray-400">
                                                <span x-text="field.label"></span>
                                                <template x-if="field.required"><span class="text-red-600"> *</span></template>
                                            </label>
                                            <template x-if="field.type === 'dropdown'">
                                                <select x-model="customFieldValues[field.key]" class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800">
                                                    <option value="">Select…</option>
                                                    <template x-for="opt in field.options ?? []" :key="opt">
                                                        <option :value="opt" x-text="opt"></option>
                                                    </template>
                                                </select>
                                            </template>
                                            <template x-if="field.type === 'file'">
                                                <div class="flex items-center gap-2">
                                                    <input
                                                        type="file"
                                                        class="fi-input w-full rounded-lg border-gray-300 px-2 py-2 text-sm dark:bg-gray-800"
                                                        :disabled="uploadingField !== null"
                                                        x-on:change="uploadCustomFieldFile(field, $event.target.files[0])"
                                                    >
                                                    <template x-if="uploadingField === field.key">
                                                        <x-filament::icon icon="heroicon-m-arrow-path" class="h-4 w-4 shrink-0 animate-spin text-gray-400" />
                                                    </template>
                                                    <template x-if="customFieldValues[field.key] && uploadingField !== field.key">
                                                        <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0 text-green-600" />
                                                    </template>
                                                </div>
                                            </template>
                                            <template x-if="field.type !== 'dropdown' && field.type !== 'file'">
                                                <input
                                                    :type="field.type === 'number' ? 'number' : 'text'"
                                                    x-model="customFieldValues[field.key]"
                                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800"
                                                >
                                            </template>
                                        </div>
                                    </template>
                                </template>
                                <div class="space-y-3 rounded-xl border-2 border-green-600 bg-green-50 p-4 dark:border-green-950/30">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon icon="heroicon-m-banknotes" class="h-5 w-5 shrink-0 text-green-700 dark:text-green-400" />
                                        <label class="text-base font-black tracking-wide text-green-800 uppercase dark:text-green-400">Enter Amount Paid</label>
                                    </div>
                                    {{-- data-pad, with the keypad: a finger on this box
                                         never brings up the device keyboard — the
                                         keypad below is the keyboard. A real keyboard
                                         still types into it. Without the keypad it is
                                         typed into like any field, device keyboard and
                                         all. Text, not a number field: that would show
                                         nothing at all for "12." halfway through
                                         keying "12.5". --}}
                                    <input
                                        type="text" inputmode="decimal"
                                        x-model="pmAmount"
                                        x-on:input="pmAmount = String(pmAmount).replace(/[^\d.]/g, '')"
                                        x-ref="paymentAmountInput"
                                        @if ($checkoutKeypad) data-pad="decimal" @endif
                                        :placeholder="remaining.toFixed(2)"
                                        autocomplete="off"
                                        class="w-full rounded-lg border-2 border-green-600 bg-white px-4 py-3 text-center text-3xl font-black tabular-nums text-gray-900 shadow-sm outline-none placeholder:text-gray-300 focus:ring-4 focus:ring-green-600/30 dark:bg-gray-800 dark:border-green-500 dark:text-gray-100"
                                    >

                                    @if ($checkoutKeypad)
                                    {{-- One tap takes the money: exactly what is owed,
                                         or the notes a customer is likely to hand over. --}}
                                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                        <button
                                            type="button"
                                            x-on:click="tenderQuick(remaining)"
                                            :disabled="remaining <= 0 || paymentBlocked"
                                            class="flex h-12 flex-col items-center justify-center rounded-xl border-2 border-green-600 bg-green-600 px-2 leading-tight text-white shadow-sm hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-40"
                                        >
                                            <span class="text-[11px] font-semibold tracking-wide uppercase opacity-90">Exact</span>
                                            <span class="text-sm font-bold tabular-nums" x-text="money(remaining)"></span>
                                        </button>
                                        <template x-for="amount in quickTenders" :key="'qt' + amount">
                                            <button
                                                type="button"
                                                x-on:click="tenderQuick(amount)"
                                                :disabled="paymentBlocked"
                                                class="h-12 rounded-xl border-2 border-green-600/40 bg-white px-2 text-base font-bold text-green-800 tabular-nums hover:bg-green-100 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-gray-800 dark:text-green-300 dark:hover:bg-white/10"
                                                x-text="money(amount)"
                                            ></button>
                                        </template>
                                    </div>

                                    <div class="grid grid-cols-4 gap-2">
                                        @foreach (['7', '8', '9', 'back', '4', '5', '6', '1', '2', '3', 'clear', '00', '0', '.'] as $key)
                                            @if ($key === 'back')
                                                <button type="button" x-on:click="pmKey('back')" class="row-span-2 flex items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-700 shadow-sm hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/10" aria-label="Delete">
                                                    <x-filament::icon icon="heroicon-m-backspace" class="h-7 w-7" />
                                                </button>
                                            @elseif ($key === 'clear')
                                                <button type="button" x-on:click="pmKey('clear')" class="row-span-2 flex items-center justify-center rounded-xl border border-gray-200 bg-white text-lg font-bold text-red-600 shadow-sm hover:bg-red-50 dark:border-white/10 dark:bg-gray-800 dark:text-red-400 dark:hover:bg-red-500/10" aria-label="Clear">
                                                    C
                                                </button>
                                            @else
                                                <button type="button" x-on:click="pmKey('{{ $key }}')" class="h-14 rounded-xl border border-gray-200 bg-white text-2xl font-semibold text-gray-800 tabular-nums shadow-sm hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-white/10">{{ $key }}</button>
                                            @endif
                                        @endforeach
                                    </div>
                                    @else
                                    {{-- Exact fills in what is still owed; Add below
                                         still takes it, as it always did. --}}
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-sm font-bold text-green-800 dark:text-green-400">
                                            Remaining:
                                            <span class="tabular-nums" x-text="money(remaining)"></span>
                                        </span>
                                        <button
                                            type="button"
                                            x-on:click="pmAmount = remaining.toFixed(2)"
                                            class="h-11 rounded-lg border-2 border-green-600 bg-white px-5 text-sm font-bold text-green-700 hover:bg-green-100 dark:border-green-400 dark:bg-gray-800 dark:text-green-400 dark:hover:bg-white/10"
                                        >
                                            Exact
                                        </button>
                                    </div>
                                    @endif

                                    <template x-if="cashChange > 0">
                                        <div class="rounded-lg border-2 border-green-600 bg-white p-3 text-center dark:bg-gray-800">
                                            <div class="text-xs font-black tracking-widest text-green-700 uppercase dark:text-green-400">Change to Return</div>
                                            <div class="text-4xl leading-tight font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(cashChange)"></div>
                                        </div>
                                    </template>
                                </div>
                                <button
                                    type="button"
                                    x-on:click="addPayment()"
                                    :disabled="remaining <= 0 || enteredAmount <= 0 || (activeMethod !== 'cash' && enteredAmount > remaining + 0.001) || paymentBlocked"
                                    class="flex h-14 w-full items-center justify-center gap-2 rounded-xl border-2 border-green-600 bg-white text-base font-semibold text-green-800 hover:bg-green-50 disabled:opacity-40 dark:bg-gray-800 dark:text-green-300 dark:hover:bg-white/5"
                                >
                                    <span class="flex items-center">
                                        <x-filament::icon x-show="methodIcon(activeMethod) === 'heroicon-m-banknotes'" icon="heroicon-m-banknotes" class="h-5 w-5" />
                                        <x-filament::icon x-show="methodIcon(activeMethod) === 'heroicon-m-credit-card'" icon="heroicon-m-credit-card" class="h-5 w-5" />
                                        <x-filament::icon x-show="methodIcon(activeMethod) === 'heroicon-m-building-library'" icon="heroicon-m-building-library" class="h-5 w-5" />
                                        <x-filament::icon x-show="methodIcon(activeMethod) === 'heroicon-m-document-text'" icon="heroicon-m-document-text" class="h-5 w-5" />
                                        <x-filament::icon x-show="methodIcon(activeMethod) === 'heroicon-m-wallet'" icon="heroicon-m-wallet" class="h-5 w-5" />
                                    </span>
                                    <span x-text="'Add ' + methodLabel(activeMethod) + ' — ' + money(enteredAmount > 0 ? enteredAmount : remaining)"></span>
                                </button>
                            </div>

                            <template x-if="overpaid > 0">
                                <div class="space-y-2 rounded-xl border border-green-500/30 bg-green-50 p-3 dark:bg-green-950/20">
                                    <div class="flex justify-between text-sm">
                                        <span class="font-medium text-green-700">Overpayment</span>
                                        <span class="font-bold text-green-700 tabular-nums" x-text="money(overpaid)"></span>
                                    </div>
                                    <template x-if="selectedCustomer">
                                        <div class="grid grid-cols-2 gap-2">
                                            <button
                                                type="button"
                                                x-on:click="overpayAction = 'cash'"
                                                class="flex h-12 items-center justify-center gap-1.5 rounded-xl border-2 text-sm font-semibold transition-colors"
                                                :class="overpayAction === 'cash' ? 'border-green-600 bg-green-700/10 text-green-700' : 'border-gray-300 text-gray-500 hover:bg-gray-50 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5'"
                                            >
                                                <x-filament::icon icon="heroicon-m-banknotes" class="h-5 w-5" />
                                                Return as Cash
                                            </button>
                                            <button
                                                type="button"
                                                x-on:click="overpayAction = 'credit_note'"
                                                class="flex h-12 items-center justify-center gap-1.5 rounded-xl border-2 text-sm font-semibold transition-colors"
                                                :class="overpayAction === 'credit_note' ? 'border-green-600 bg-green-700/10 text-green-700' : 'border-gray-300 text-gray-500 hover:bg-gray-50 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5'"
                                            >
                                                <x-filament::icon icon="heroicon-m-document-check" class="h-5 w-5" />
                                                Save as Credit Note
                                            </button>
                                        </div>
                                    </template>
                                    <template x-if="! selectedCustomer">
                                        <p class="text-xs text-green-700">Return change to customer</p>
                                    </template>
                                </div>
                            </template>

                            <p class="text-center text-xs text-gray-500 dark:text-gray-400" x-text="creditSalesEnabled ? 'A selected customer can leave part or all of this sale unpaid, within their credit limit — payment can be recorded later.' : 'Take the full amount — credit sales are not allowed at this point of sale.'"></p>
                        </section>

                        @unless ($checkoutKeypad)
                            @include('filament.pos.checkout-notes')
                        @endunless
                    </div>
                </div>

                {{-- Side by side under the two columns; stacked under the one. --}}
                <div class="shrink-0 border-t border-gray-200 p-4 dark:border-white/10">
                    <div @class(['flex flex-col gap-3', 'lg:flex-row lg:items-center' => $checkoutKeypad])>
                        <div @class(['flex gap-3', 'lg:flex-1' => $checkoutKeypad])>
                            <div class="min-w-0 flex-1 rounded-xl bg-green-700 px-5 py-3 text-white">
                                <div class="text-sm tracking-wide uppercase opacity-90">Amount Payable</div>
                                <div class="truncate text-3xl font-bold tabular-nums lg:text-4xl" x-text="(exchange && amountPayable > 0.001 ? '+' : '') + money(amountPayable)"></div>
                            </div>
                            <template x-if="exchangeCashBack > 0">
                                <div class="min-w-0 flex-1 rounded-xl bg-red-700 px-5 py-3 text-center text-white">
                                    <div class="text-sm font-black tracking-wide uppercase">Cash to give back</div>
                                    <div class="truncate text-3xl font-black tabular-nums lg:text-4xl" x-text="'-' + money(exchangeCashBack)"></div>
                                </div>
                            </template>
                            <template x-if="overpaid > 0">
                                <div class="min-w-0 flex-1 rounded-xl bg-emerald-600 px-5 py-3 text-center text-white">
                                    <div class="text-sm font-black tracking-wide uppercase opacity-90">Change to Return</div>
                                    <div class="truncate text-3xl font-black tabular-nums lg:text-4xl" x-text="money(overpaid)"></div>
                                </div>
                            </template>
                        </div>
                        <div @class(['flex flex-col gap-2', 'lg:w-[45%]' => $checkoutKeypad])>
                            <button
                                type="button"
                                x-on:click="completeSale()"
                                :disabled="! canComplete || !! creditBlocker"
                                class="flex h-16 w-full items-center justify-center gap-2 rounded-xl bg-green-700 px-3 text-lg font-bold text-white shadow-sm hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <x-filament::icon icon="heroicon-m-check-circle" class="h-6 w-6 shrink-0" />
                                <span class="truncate" x-text="submitting ? 'Processing…' : 'Complete Sale — ' + money(amountPayable)"></span>
                            </button>
                            <template x-if="requiresCustomer && ! selectedCustomer && ! creditBlocker">
                                <p class="text-center text-xs text-red-600 dark:text-red-400" x-text="! walkinOnly ? 'Select a customer to leave a balance on account or apply credit.' : 'Take the full ' + money(amountPayable) + ' — this business does not sell on account.'"></p>
                            </template>
                            {{-- Master Control's "Allow credit sales", and the customer's own
                                 credit rules: why what is owing cannot be left on account. --}}
                            <template x-if="creditBlocker">
                                <p class="text-center text-xs font-medium text-red-600 dark:text-red-400" x-text="creditBlocker"></p>
                            </template>
                            <template x-if="remaining > 0.005 && selectedCustomer && ! creditBlocker">
                                <p class="text-center text-xs text-gray-500 dark:text-gray-400" x-text="money(remaining) + ' will be left as a balance on this invoice.'"></p>
                            </template>
                            <template x-if="exchangeBlocker">
                                <p class="text-center text-xs font-medium text-red-600 dark:text-red-400" x-text="exchangeBlocker"></p>
                            </template>
                            <button type="button" x-on:click="checkoutOpen = false" class="h-12 w-full rounded-xl border border-gray-300 text-base font-medium text-gray-700 hover:bg-gray-100 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5">
                                Back to Cart
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Sale complete: receipt rendered right in the modal ─────────────
             Used to embed InvoicePrintController's `?preview=1` document in an
             iframe. That meant a second full HTTP round trip through a
             standalone page (its own toolbar, its own paper switch, its own
             auto-print timer suppressed by the `preview` flag) just to show a
             receipt the cashier already had the data for — and Alpine bindings
             on the iframe itself were fragile against the x-if/x-show timing
             around lastReceipt flipping to null (see git history).

             Instead, receiptDocument() renders the exact same
             invoices.print.{a4,thermal80} partial InvoicePrintController does
             and hands back the HTML, which lands here via x-html — this copy
             is the on-screen preview only. Printing re-renders that same HTML
             as its own document (printDocument() below) rather than trying to
             carve the sheet out of this page with print-only CSS.
             The modal is plain x-show markup (no x-if clone), so nothing here
             reads deeper than `lastReceipt?.` and there's nothing for a
             mid-transition Livewire DOM morph to catch half-built.

             The sheet itself is the exact fixed physical width
             (210mm / 72mm) invoices.print.{a4,thermal80} always render at —
             the same markup the Master Control live preview
             (invoice-preview.blade.php) shows and the same markup that
             prints. Rather than let a 210mm-wide A4 sheet get clipped by
             the modal's own width, or shrink the modal to something absurd,
             this scales it to fit exactly the way that Master Control
             preview does: `transform: scale()` on the doc wrapper (a purely
             visual scale, so nothing re-wraps between preview and print),
             sized by fitReceipt() below. Print bypasses the scale entirely
             (see the print-only CSS after this modal). --}}
        {{-- Keyboard billing shows a completed sale in its side panel instead
             (no modal to close between customers), so this is touch only. --}}
        <div
            x-show="saleCompleteOpen && ! keyboardMode"
            x-cloak
            data-pos-modal
            x-init="
                $watch('receiptHtml', () => { $nextTick(() => fitReceipt()); setTimeout(() => fitReceipt(), 400); });
                window.addEventListener('resize', () => fitReceipt());
            "
            class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
        >
            <div x-on:click.outside="closeSaleComplete()" class="flex h-full max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900">
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-500/10 dark:text-green-400">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6" />
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold leading-tight" x-text="lastReceipt?.recalled ? 'Last bill' : 'Sale Completed Successfully'">Sale Completed Successfully</h3>
                            <span class="block truncate font-mono text-sm text-gray-500 dark:text-gray-400" x-text="lastReceipt?.local ? lastReceipt.reference : (lastReceipt?.invoice_number || lastReceipt?.reference)"></span>
                            {{-- Where a sale completed here has got to. It is already
                                 finished for the cashier; this is only for reference. --}}
                            <span
                                x-show="lastReceipt?.local"
                                class="block truncate text-xs"
                                :class="{
                                    'text-gray-400 dark:text-gray-500': lastReceipt?.sync === 'sending',
                                    'text-amber-600 dark:text-amber-400': lastReceipt?.sync === 'waiting',
                                    'text-green-600 dark:text-green-400': lastReceipt?.sync === 'synced',
                                    'text-red-600 dark:text-red-400': lastReceipt?.sync === 'review',
                                }"
                                x-text="saleSyncText()"
                            ></span>
                        </div>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        {{-- A4 is the server's invoice: there once the sale has synced. --}}
                        <template x-if="lastReceipt?.can_print && (! lastReceipt?.local || lastReceipt?.invoice_id)">
                            <div class="flex items-center gap-0.5 rounded-lg bg-gray-100 p-0.5 dark:bg-white/5">
                                <template x-for="[key, label] in Object.entries({ thermal80: '80 mm', a4: 'A4' })" :key="key">
                                    <button
                                        type="button"
                                        x-on:click="setReceiptPaper(key)"
                                        x-bind:class="receiptPaper === key
                                            ? 'bg-white text-gray-900 shadow-sm dark:bg-white/10 dark:text-white'
                                            : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white'"
                                        class="h-10 rounded-md px-4 text-sm font-medium transition"
                                        x-text="label"
                                    ></button>
                                </template>
                            </div>
                        </template>
                        <button
                            type="button"
                            x-on:click="closeSaleComplete()"
                            class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200"
                            aria-label="Close"
                        >
                            <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                        </button>
                    </div>
                </div>

                <template x-if="lastReceipt?.cash_back > 0">
                    <div class="flex shrink-0 items-baseline justify-between gap-3 bg-red-700 px-5 py-3 text-white" role="status">
                        <span class="text-base font-bold">Cash to give back</span>
                        <span class="text-3xl font-black tabular-nums" x-text="'-' + money(lastReceipt?.cash_back)"></span>
                    </div>
                </template>

                <div class="min-h-0 flex-1 overflow-auto bg-gray-100 dark:bg-gray-950">
                    <template x-if="lastReceipt?.can_print">
                        <div>
                            {{-- Only an A4 invoice (or a sale posted the old way) is
                                 fetched; a sale completed here shows its receipt at once. --}}
                            <p x-show="receiptLoading" class="px-5 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                                Loading receipt…
                            </p>
                            <div
                                x-show="lastReceipt?.review"
                                x-cloak
                                class="mx-4 mt-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                            >
                                <p class="font-semibold">A manager will review this sale</p>
                                <p class="mt-1">
                                    The server could not post this sale by itself. It is safe on the server and a manager has been told.
                                    The customer's receipt stands; <span class="font-mono" x-text="lastReceipt?.reference"></span> finds the sale.
                                </p>
                            </div>
                            <div
                                x-show="! receiptLoading"
                                x-ref="receiptStage"
                                class="pos-receipt-stage"
                                x-bind:style="'height: ' + receiptStageHeight + 'px'"
                            >
                                <div
                                    x-ref="receiptDoc"
                                    class="pos-receipt-doc"
                                    x-bind:style="'transform: scale(' + receiptScale + '); margin-left: ' + receiptOffset + 'px'"
                                >
                                    <div id="pos-receipt-print" class="bg-white shadow" x-html="receiptHtml"></div>
                                </div>
                            </div>
                        </div>
                    </template>
                    <p x-show="lastReceipt && ! lastReceipt.can_print" class="px-5 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                        Sale <span class="font-mono" x-text="lastReceipt?.invoice_number"></span> completed, but you don't have permission to view or print invoices.
                    </p>
                </div>

                <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 dark:border-white/10">
                    <div class="flex flex-wrap items-center gap-2">
                        {{-- Both corrections live here, on the sale still in front
                             of the cashier: the money alone, or the whole sale. --}}
                        <x-filament::button
                            size="xl"
                            color="gray"
                            x-show="lastReceipt?.invoice_id"
                            x-on:click="openPayEdit()"
                            icon="heroicon-m-banknotes"
                            class="shrink-0"
                        >
                            Edit payment
                        </x-filament::button>
                        @if ($employeeCommissionEnabled)
                            <x-filament::button
                                size="xl"
                                color="gray"
                                x-show="lastReceipt?.invoice_id"
                                x-on:click="openEmpEdit()"
                                icon="heroicon-m-user-group"
                                class="shrink-0"
                            >
                                Edit employee
                            </x-filament::button>
                        @endif
                        <x-filament::button
                            size="xl"
                            color="danger"
                            x-show="canEditLastSale"
                            x-on:click="editLastSale()"
                            x-bind:disabled="amendLoading"
                            icon="heroicon-m-pencil-square"
                            class="shrink-0"
                        >
                            <span x-text="amendLoading ? 'Taking it back…' : 'Edit sale'"></span>
                        </x-filament::button>
                        @if ($canMarkAsTa)
                            <label
                                x-show="lastReceipt?.invoice_id"
                                class="flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-gray-200 px-4 text-sm dark:border-white/10"
                            >
                                <input
                                    type="checkbox"
                                    class="h-5 w-5 accent-green-700"
                                    :checked="Boolean(lastReceipt?.is_ta_invoice)"
                                    :disabled="taStatusSaving || ! lastReceipt?.invoice_id"
                                    x-on:change="touchSetSaleTaStatus($event.target.checked)"
                                >
                                <span class="font-semibold" x-text="lastReceipt?.is_ta_invoice ? 'TA invoice' : 'Normal invoice'"></span>
                            </label>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span x-show="lastReceipt?.can_print && ! lastReceipt?.recalled" class="text-sm font-medium text-gray-600 dark:text-gray-300">Would you like to print the invoice?</span>
                        <div class="ms-auto flex flex-wrap items-center gap-2">
                            <x-filament::button size="xl" color="gray" x-on:click="closeSaleComplete()" class="shrink-0">
                                Close <span class="ms-1 text-xs opacity-60">Esc</span>
                            </x-filament::button>
                            {{-- Has the keyboard when the sale completes (see init()), so
                                 Enter prints; printReceipt() turns a double press away. --}}
                            <x-filament::button size="xl" x-ref="saleCompletePrint" x-show="lastReceipt?.can_print" x-on:click="printReceipt()" x-bind:disabled="receiptLoading" class="shrink-0">
                                Print Invoice <span class="ms-1 text-xs opacity-60">Enter</span>
                            </x-filament::button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Lot picker — the consignment (GRN receipt) the units come from.
             Every sale is priced from the selected lot, so this modal drives
             the whole terminal: one sellable lot is taken silently on add,
             more than one prompts here EVERY time — a second scan of a product
             already on the cart included, so a sale can take some units from
             one lot and some from another at each lot's own price. Each lot
             shows what is left to add (stock less what is already on the
             cart and in unsent sales); a lot with nothing left is not listed.
             The lot marked "Next to sell" is only a hint — with "Cashiers may
             pick any lot" on (Master Control, the default) every listed lot
             can be picked; with it off, picking another needs
             inventory_batches.override, which the server enforces on checkout. --}}
        <div x-show="lotPickerOpen" x-cloak data-pos-modal class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm" x-on:keydown.escape="closeLotPicker()">
            {{-- x-ref / tabindex: keyboard billing puts the focus here while the
                 picker is up, and walks the lots with ↑ ↓ (kbLotKeys()). --}}
            <div
                x-ref="lotPanel"
                tabindex="-1"
                x-on:click.outside="closeLotPicker()"
                class="flex max-h-[85vh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-xl outline-none dark:bg-gray-900"
            >
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold leading-tight">Select lot</h3>
                        <p class="truncate text-sm text-gray-500 dark:text-gray-400" x-text="lotPickerProduct?.name"></p>
                        {{-- Every batch added up, so the cashier sees the product's whole stock, not one lot's. --}}
                        <p
                            x-show="! lotPickerLoading && lotPickerTotal.lots > 0"
                            class="mt-0.5 text-xs text-gray-500 dark:text-gray-400"
                            data-lot-total
                        >
                            <span class="font-semibold tabular-nums text-gray-700 dark:text-gray-200" x-text="formatQtyWithUnit(lotPickerTotal.qty, lotPickerProduct?.base_unit)"></span>
                            available in total across <span x-text="lotPickerTotal.lots"></span> <span x-text="lotPickerTotal.lots === 1 ? 'batch' : 'batches'"></span>
                        </p>
                    </div>
                    <button type="button" x-on:click="closeLotPicker()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-auto p-4">
                    <p x-show="lotPickerLoading" class="py-8 text-center text-sm text-gray-500 dark:text-gray-400">Loading lots…</p>
                    <p x-show="! lotPickerLoading && ! lotPickerError && lotPickerGroups.length === 0" class="py-8 text-center text-sm text-amber-600" x-text="lotPickerEmpty || 'No sellable lot for this product at this branch.'">
                        No sellable lot for this product at this branch.
                    </p>

                    <template x-for="group in lotPickerGroups" :key="group.grn_number ?? '__opening__'">
                        <div class="mb-4">
                            <div class="mb-1.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                <template x-if="group.grn_number">
                                    <span class="font-mono font-semibold text-gray-700 dark:text-gray-200" x-text="group.grn_number"></span>
                                </template>
                                <template x-if="! group.grn_number">
                                    <span class="font-semibold text-gray-700 dark:text-gray-200">Opening balance</span>
                                </template>
                                <template x-if="group.supplier"> · <span x-text="group.supplier"></span></template>
                                <template x-if="group.confirmed_at"> · <span x-text="timeAgo(group.confirmed_at)"></span></template>
                                <template x-if="group.reference"> · <span x-text="group.reference"></span></template>
                            </div>

                            <div class="space-y-2">
                                <template x-for="lot in group.lots" :key="lot.id">
                                    <button
                                        type="button"
                                        x-on:click="pickLot(group, lot, priceChangeSelectPrice ?? undefined)"
                                        :data-kb-lot-active="keyboardMode && kbLotId === lot.id ? '' : null"
                                        :class="keyboardMode && kbLotId === lot.id ? 'ring-2 ring-primary-500 border-primary-500' : ''"
                                        :disabled="! canOverrideBatch && ! lot.is_fefo_front"
                                        :title="(! canOverrideBatch && ! lot.is_fefo_front) ? 'You don\u0027t have permission to pick a lot other than the next one to sell (FEFO).' : null"
                                        class="min-h-16 w-full rounded-xl border border-gray-200 bg-white p-4 text-start transition hover:border-primary-400 hover:bg-primary-50/50 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:border-gray-200 disabled:hover:bg-white dark:border-white/10 dark:bg-gray-800 dark:hover:border-primary-500/40 dark:hover:bg-white/5 dark:disabled:hover:bg-gray-800"
                                    >
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="flex min-w-0 items-center gap-2">
                                                {{-- Keyboard billing: the number key that picks this lot. --}}
                                                <kbd
                                                    x-show="keyboardMode && kbLotChoiceNumber(lot)"
                                                    class="flex h-5 w-5 shrink-0 items-center justify-center rounded border border-gray-300 bg-gray-50 font-sans text-[11px] font-bold text-gray-600 dark:border-white/15 dark:bg-gray-700 dark:text-gray-200"
                                                    x-text="kbLotChoiceNumber(lot)"
                                                ></kbd>
                                                <span class="font-mono text-base font-semibold text-gray-800 dark:text-gray-200" x-text="lot.internal_batch_number"></span>
                                            </span>
                                            <span class="flex shrink-0 items-center gap-2">
                                                <span x-show="lot.is_next && (canOverrideBatch || lot.is_fefo_front)" class="rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400">Next to sell</span>
                                                <span x-show="lot.is_legacy" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700 dark:bg-amber-500/10 dark:text-amber-400">Legacy · no stock</span>
                                                <span class="text-base font-bold text-primary-600 tabular-nums dark:text-primary-400" x-text="money(lot.sale_price)"></span>
                                            </span>
                                        </div>
                                        <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-gray-500 dark:text-gray-400">
                                            <span x-text="formatQty(lot.remaining) + ' available'"></span>
                                            <template x-if="lot.in_cart > 0"> · <span class="font-semibold text-primary-600 dark:text-primary-400" x-text="formatQty(lot.in_cart) + ' on this sale'"></span></template>
                                            <template x-if="lot.manufacture_date"> · mfg <span x-text="lot.manufacture_date"></span></template>
                                            <template x-if="lot.expiry_date">
                                                · exp <span class="font-semibold" :class="Number(lot.days_to_expiry) <= 30 ? 'text-amber-600 dark:text-amber-400' : ''" x-text="lot.expiry_date + (Number(lot.days_to_expiry) <= 0 ? ' (expired)' : '')"></span>
                                            </template>
                                        </div>
                                        {{-- What this batch cost, and the lowest the till lets it go for without approval. --}}
                                        <div
                                            x-show="lot.cost_price != null || lot.limit_price != null"
                                            class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-gray-500 dark:text-gray-400"
                                        >
                                            <span x-show="lot.cost_price != null">Cost price <span class="font-semibold tabular-nums text-gray-700 dark:text-gray-200" x-text="money(lot.cost_price)"></span></span>
                                            <span x-show="lot.limit_price != null">Last price <span class="font-semibold tabular-nums text-gray-700 dark:text-gray-200" x-text="money(lot.limit_price)"></span></span>
                                        </div>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-200 px-5 py-3 dark:border-white/10">
                    <p x-show="lotPickerError" class="min-w-0 flex-1 truncate text-xs text-red-600" x-text="lotPickerError"></p>
                    <p x-show="keyboardMode && ! lotPickerError" class="min-w-0 flex-1 truncate text-xs text-gray-500 dark:text-gray-400">
                        <kbd class="font-sans font-semibold">1–9</kbd> or <kbd class="font-sans font-semibold">Enter</kbd> picks · a scan takes the highlighted one
                    </p>
                    {{-- Minus-stock workspaces only: batches with nothing left, to sell from into minus stock. --}}
                    <button
                        type="button"
                        x-show="allowNegativeStock && ! lotPickerLoading && ! lotPickerError && lotPickerLegacy.total > 0"
                        x-on:click="toggleLotLegacy()"
                        class="shrink-0 rounded-md px-2 py-1 text-xs font-medium text-gray-500 underline-offset-2 hover:bg-gray-100 hover:text-gray-700 hover:underline dark:text-gray-400 dark:hover:bg-white/10 dark:hover:text-gray-200"
                    >
                        <span x-text="lotPickerShowLegacy ? 'Hide legacy batches' : 'Show legacy batches (' + lotPickerLegacy.total + ')'"></span>
                        <kbd x-show="keyboardMode" class="ms-1 rounded border border-gray-300 bg-gray-50 px-1 font-sans text-[10px] font-bold dark:border-white/15 dark:bg-gray-700">L</kbd>
                    </button>
                    <div class="flex shrink-0 justify-end gap-2">
                        <x-filament::button size="xl" color="gray" x-on:click="closeLotPicker()">
                            Cancel
                        </x-filament::button>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Price change dialog ─────────────────────────────────────────
             Asked when a unit price is edited: this batch (or just this
             sale), another batch from the list, or a new batch. ↑ ↓ choose,
             Enter applies, Esc cancels (kbPriceChangeKeys() in keyboard
             billing, modalKeys() on the touch layout, where a tap on a choice
             applies it). The price is typed once, on the till line: nothing
             below asks for it again. --}}
        <div x-show="priceChangeOpen" x-cloak data-pos-modal class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm" x-on:keydown.escape="closePriceChange()">
            <div
                x-on:click.outside="closePriceChange()"
                class="flex max-w-lg w-full flex-col overflow-hidden rounded-xl bg-white shadow-xl outline-none dark:bg-gray-900"
            >
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <h3 class="text-base font-semibold leading-tight">Change unit price</h3>
                    <p class="min-w-0 flex-1 truncate text-sm text-gray-500 dark:text-gray-400" x-text="priceChangeLine?.name"></p>
                    <button type="button" x-on:click="closePriceChange()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-auto p-4">
                    <div class="mb-4">
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">New unit price</label>
                        <div class="flex items-end gap-2">
                            <span class="text-sm font-semibold text-gray-700 dark:text-gray-300">Rs.</span>
                            <input
                                type="text" inputmode="decimal"
                                x-model="priceChangeNewPrice"
                                x-on:keydown.enter.prevent="applyPriceChange()"
                                class="fi-input h-11 w-48 rounded-lg border-gray-300 px-2 text-end text-base tabular-nums dark:bg-gray-800"
                                placeholder="0.00"
                            />
                        </div>
                        <p class="mt-1 text-[10px] text-gray-400 dark:text-gray-500">Where should this price change go?</p>
                    </div>

                    <div class="space-y-2">
                        <button
                            type="button"
                            data-kb-primary
                            x-on:click="priceChangeMode = 'sale'; applyPriceChange()"
                            :class="priceChangeMode === 'sale'
                                ? 'border-primary-600 bg-primary-50 text-primary-700'
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                            class="w-full flex items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                        >
                            <span class="flex-1">
                                <span class="font-medium">This sale only</span>
                                <span class="block text-[10px] text-gray-500 dark:text-gray-400">Sell this line at the new price. The batch keeps its own price.</span>
                            </span>
                            <span x-show="priceChangeMode === 'sale'" class="text-primary-600"><x-filament::icon icon="heroicon-m-check" class="h-5 w-5" /></span>
                        </button>

                        <button
                            type="button"
                            x-on:click="priceChangeMode = 'current'; applyPriceChange()"
                            :class="priceChangeMode === 'current'
                                ? 'border-primary-600 bg-primary-50 text-primary-700'
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                            class="w-full flex items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                        >
                            <span class="flex-1">
                                <span class="font-medium" x-text="priceChangeLine?.is_batch_tracked === false ? 'Update the product price' : 'This batch only'"></span>
                                <span class="block text-[10px] text-gray-500 dark:text-gray-400" x-text="priceChangeLine?.is_batch_tracked === false ? 'Save the new price as the product\'s selling price.' : 'Change the selling price of the current batch (this consignment).'"></span>
                            </span>
                            <span x-show="priceChangeMode === 'current'" class="text-primary-600"><x-filament::icon icon="heroicon-m-check" class="h-5 w-5" /></span>
                        </button>

                        <button
                            type="button"
                            x-on:click="priceChangeMode = 'select'; applyPriceChange()"
                            :class="priceChangeMode === 'select'
                                ? 'border-primary-600 bg-primary-50 text-primary-700'
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                            class="w-full flex items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                        >
                            <span class="flex-1">
                                <span class="font-medium">Choose another batch</span>
                                <span class="block text-[10px] text-gray-500 dark:text-gray-400">List the batches of this product and pick which one to re-price.</span>
                            </span>
                            <span x-show="priceChangeMode === 'select'" class="text-primary-600"><x-filament::icon icon="heroicon-m-check" class="h-5 w-5" /></span>
                        </button>

                        <button
                            type="button"
                            x-on:click="priceChangeMode = 'new'; applyPriceChange()"
                            :class="priceChangeMode === 'new'
                                ? 'border-primary-600 bg-primary-50 text-primary-700'
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                            class="w-full flex items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                        >
                            <span class="flex-1">
                                <span class="font-medium">Create new batch</span>
                                <span class="block text-[10px] text-gray-500 dark:text-gray-400" x-text="allowNegativeStock
                                    ? 'A new batch at this price, with no opening stock: this sale takes it into minus stock.'
                                    : 'A new batch at this price. Only asks how many units it opens with.'"></span>
                            </span>
                            <span x-show="priceChangeMode === 'new'" class="text-primary-600"><x-filament::icon icon="heroicon-m-check" class="h-5 w-5" /></span>
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-200 px-5 py-3 dark:border-white/10">
                    <p class="min-w-0 flex-1 truncate text-xs text-gray-500 dark:text-gray-400">
                        <kbd class="font-sans font-semibold">↑ ↓</kbd> choose · <kbd class="font-sans font-semibold">Enter</kbd> applies · <kbd class="font-sans font-semibold">Esc</kbd> cancels
                    </p>
                    <div class="flex shrink-0 justify-end gap-2">
                        <button type="button" x-on:click="closePriceChange()" class="flex h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/5">
                            Cancel
                        </button>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── New batch dialog ──────────────────────────────────────────
             From "Create new batch" in the price dialog. The price is the one
             just typed, so this asks only for the opening stock. Enter creates,
             Esc cancels. (Where the workspace sells into minus stock it is
             skipped: that batch opens empty.) --}}
        <div x-show="quickBatchOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm" x-on:keydown.escape.stop="closeQuickBatch()">
            <div
                x-on:click.outside="closeQuickBatch()"
                class="flex max-w-lg w-full flex-col overflow-hidden rounded-xl bg-white shadow-xl outline-none dark:bg-gray-900"
            >
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                    <h3 class="text-base font-semibold leading-tight">New batch — opening stock</h3>
                    <p class="min-w-0 flex-1 truncate text-sm text-gray-500 dark:text-gray-400" x-text="quickBatchProduct?.name"></p>
                    <button type="button" x-on:click="closeQuickBatch()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-auto p-4 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Opening stock (required)</label>
                        <input
                            x-ref="quickBatchQty"
                            type="text" inputmode="decimal"
                            x-model="quickBatchQuantity"
                            x-on:keydown.enter.prevent="saveQuickBatch()"
                            class="fi-input h-11 rounded-lg border-gray-300 px-2 text-base tabular-nums dark:bg-gray-800"
                            placeholder="0"
                        />
                        <p class="mt-1 text-[10px] text-gray-400 dark:text-gray-500">How many units you have on hand right now.</p>
                    </div>
                    {{-- The price typed on the line: shown, not asked for again. --}}
                    <div x-show="priceChangePendingPrice !== null" class="flex items-baseline justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2 dark:bg-white/5">
                        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">Selling price</span>
                        <span class="text-base font-semibold tabular-nums text-gray-800 dark:text-gray-100" x-text="money(Number(quickBatchPrice) || 0)"></span>
                    </div>
                    <div x-show="priceChangePendingPrice === null">
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Selling price</label>
                        <div class="flex items-end gap-2">
                            <span class="text-sm font-semibold text-gray-700 dark:text-gray-300">Rs.</span>
                            <input
                                type="text" inputmode="decimal"
                                x-model="quickBatchPrice"
                                x-on:keydown.enter.prevent="saveQuickBatch()"
                                class="fi-input h-11 w-48 rounded-lg border-gray-300 px-2 text-end text-base tabular-nums dark:bg-gray-800"
                                placeholder="0.00"
                            />
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Note (optional)</label>
                        <input
                            type="text"
                            x-model="quickBatchNotes"
                            x-on:keydown.enter.prevent="saveQuickBatch()"
                            class="fi-input h-11 rounded-lg border-gray-300 px-2 text-base dark:bg-gray-800"
                            placeholder="e.g. received from supplier today"
                        />
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-200 px-5 py-3 dark:border-white/10">
                    <p class="min-w-0 flex-1 truncate text-xs text-gray-500 dark:text-gray-400">
                        <kbd class="font-sans font-semibold">Enter</kbd> creates · <kbd class="font-sans font-semibold">Esc</kbd> cancels
                    </p>
                    <div class="flex shrink-0 justify-end gap-2">
                        <button type="button" x-on:click="closeQuickBatch()" class="flex h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/5">
                            Cancel
                        </button>
                        <x-filament::button size="xl" color="primary" data-kb-primary x-on:click="saveQuickBatch()">
                            Create batch
                        </x-filament::button>
                    </div>
                </div>
            </div>
        </div>
        {{-- ── Quick product creation dialog ─────────────────────────────── --}}
        <div
            x-show="quickProductOpen"
            x-cloak
            data-pos-modal
            class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
            x-on:keydown.escape="closeQuickProduct()"
            x-on:keydown.ctrl.enter="saveQuickProduct()"
        >
            <div
                x-on:click.outside="closeQuickProduct()"
                class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl outline-none dark:bg-gray-900"
            >
                {{-- Header --}}
                <div class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 px-6 py-4 dark:border-white/10">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                            <x-filament::icon icon="heroicon-m-cube" class="h-5 w-5" />
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold leading-tight">New product</h3>
                            <p class="truncate text-xs text-gray-500 dark:text-gray-400">Create a product and add its opening stock straight from the till</p>
                        </div>
                    </div>
                    <button type="button" x-on:click="closeQuickProduct()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                {{-- Body --}}
                <div class="min-h-0 flex-1 space-y-6 overflow-y-auto px-6 py-5">

                    {{-- ① Basics --}}
                    <section class="space-y-3">
                        <h4 class="text-[11px] font-semibold tracking-wider text-gray-400 uppercase dark:text-gray-500">Product</h4>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                Product name <span class="text-danger-600">*</span>
                            </label>
                            <input
                                x-ref="quickProductName"
                                type="text"
                                x-model="quickProductName"
                                class="fi-input h-12 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                                placeholder="e.g. Cold Brew Coffee"
                            />
                        </div>
                    </section>

                    {{-- ② Category: pick an existing one OR type a new one --}}
                    <section class="space-y-3">
                        <div class="flex items-baseline justify-between gap-3">
                            <h4 class="text-[11px] font-semibold tracking-wider text-gray-400 uppercase dark:text-gray-500">Category</h4>
                            <p class="text-[11px] text-gray-400 dark:text-gray-500">Pick an existing one, or type a new name below it.</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-3">

                            {{-- Department --}}
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between">
                                    <label class="text-sm font-medium text-gray-700 dark:text-gray-200">
                                        Department <span class="text-danger-600">*</span>
                                    </label>
                                    <span
                                        x-show="quickProductDepartmentName.trim()"
                                        x-cloak
                                        class="rounded bg-emerald-100 px-1.5 py-0.5 text-[9px] font-semibold tracking-wide text-emerald-700 uppercase dark:bg-emerald-500/15 dark:text-emerald-400"
                                    >New</span>
                                </div>
                                <select
                                    x-model="quickProductDepartmentId"
                                    x-on:change="
                                        quickProductDepartmentName = '';
                                        quickProductMainCategoryId = '';
                                        quickProductMainCategoryName = '';
                                        quickProductSubCategoryId = '';
                                        quickProductSubCategoryName = '';
                                    "
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-sm dark:bg-gray-800"
                                >
                                    <option value="">Select…</option>
                                    <template x-for="dept in departmentOptions" :key="dept.id">
                                        <option :value="dept.id" x-text="dept.name"></option>
                                    </template>
                                </select>
                                <div class="flex items-center gap-2 text-[10px] font-medium tracking-wider text-gray-400 uppercase dark:text-gray-500">
                                    <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>or new<span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
                                </div>
                                <input
                                    type="text"
                                    x-model="quickProductDepartmentName"
                                    x-on:input="
                                        if (quickProductDepartmentName.trim()) {
                                            quickProductDepartmentId = '';
                                            quickProductMainCategoryId = '';
                                            quickProductSubCategoryId = '';
                                        }
                                    "
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-sm dark:bg-gray-800"
                                    placeholder="Type a new department…"
                                />
                            </div>

                            {{-- Main category --}}
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between">
                                    <label class="text-sm font-medium text-gray-700 dark:text-gray-200">
                                        Main category <span class="text-danger-600">*</span>
                                    </label>
                                    <span
                                        x-show="quickProductMainCategoryName.trim()"
                                        x-cloak
                                        class="rounded bg-emerald-100 px-1.5 py-0.5 text-[9px] font-semibold tracking-wide text-emerald-700 uppercase dark:bg-emerald-500/15 dark:text-emerald-400"
                                    >New</span>
                                </div>
                                <select
                                    x-model="quickProductMainCategoryId"
                                    x-on:change="
                                        quickProductMainCategoryName = '';
                                        quickProductSubCategoryId = '';
                                        quickProductSubCategoryName = '';
                                    "
                                    :disabled="! quickProductDepartmentId"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-sm disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-800"
                                >
                                    <option value="" x-text="quickProductDepartmentId ? 'Select…' : 'Pick a department first'"></option>
                                    <template x-for="cat in mainCategoriesFor(quickProductDepartmentId)" :key="cat.id">
                                        <option :value="cat.id" x-text="cat.name"></option>
                                    </template>
                                </select>
                                <div class="flex items-center gap-2 text-[10px] font-medium tracking-wider text-gray-400 uppercase dark:text-gray-500">
                                    <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>or new<span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
                                </div>
                                <input
                                    type="text"
                                    x-model="quickProductMainCategoryName"
                                    x-on:input="
                                        if (quickProductMainCategoryName.trim()) {
                                            quickProductMainCategoryId = '';
                                            quickProductSubCategoryId = '';
                                        }
                                    "
                                    :disabled="! quickProductDepartmentId && ! quickProductDepartmentName.trim()"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-sm disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-800"
                                    placeholder="Type a new main category…"
                                />
                            </div>

                            {{-- Sub category --}}
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between">
                                    <label class="text-sm font-medium text-gray-700 dark:text-gray-200">
                                        Sub category <span class="text-xs font-normal text-gray-400">(optional)</span>
                                    </label>
                                    <span
                                        x-show="quickProductSubCategoryName.trim()"
                                        x-cloak
                                        class="rounded bg-emerald-100 px-1.5 py-0.5 text-[9px] font-semibold tracking-wide text-emerald-700 uppercase dark:bg-emerald-500/15 dark:text-emerald-400"
                                    >New</span>
                                </div>
                                <select
                                    x-model="quickProductSubCategoryId"
                                    x-on:change="quickProductSubCategoryName = ''"
                                    :disabled="! quickProductMainCategoryId"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-sm disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-800"
                                >
                                    <option value="" x-text="quickProductMainCategoryId ? 'Select…' : 'Pick a main category first'"></option>
                                    <template x-for="sub in subCategoriesFor(quickProductMainCategoryId)" :key="sub.id">
                                        <option :value="sub.id" x-text="sub.name"></option>
                                    </template>
                                </select>
                                <div class="flex items-center gap-2 text-[10px] font-medium tracking-wider text-gray-400 uppercase dark:text-gray-500">
                                    <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>or new<span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
                                </div>
                                <input
                                    type="text"
                                    x-model="quickProductSubCategoryName"
                                    x-on:input="if (quickProductSubCategoryName.trim()) quickProductSubCategoryId = ''"
                                    :disabled="! quickProductMainCategoryId && ! quickProductMainCategoryName.trim()"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-sm disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-800"
                                    placeholder="Type a new sub category…"
                                />
                            </div>
                        </div>
                    </section>

                    {{-- ③ Stock & pricing --}}
                    <section class="space-y-3">
                        <h4 class="text-[11px] font-semibold tracking-wider text-gray-400 uppercase dark:text-gray-500">Stock &amp; pricing</h4>
                        <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Opening stock <span class="text-danger-600">*</span>
                                </label>
                                <input
                                    type="text" inputmode="decimal"
                                    x-model="quickProductQuantity"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base tabular-nums dark:bg-gray-800"
                                    placeholder="0"
                                />
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Base unit</label>
                                <select
                                    x-model="quickProductUnitId"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-2 text-sm dark:bg-gray-800"
                                >
                                    <option value="">Default</option>
                                    <template x-for="unit in unitOptions" :key="unit.id">
                                        <option :value="unit.id" x-text="unit.code || unit.name"></option>
                                    </template>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Selling price</label>
                                <div class="relative">
                                    <span class="pointer-events-none absolute inset-y-0 start-3 flex items-center text-sm font-semibold text-gray-400">Rs.</span>
                                    <input
                                        type="text" inputmode="decimal"
                                        x-model="quickProductPrice"
                                        class="fi-input h-11 w-full rounded-lg border-gray-300 ps-10 pe-3 text-end text-base tabular-nums dark:bg-gray-800"
                                        placeholder="0.00"
                                    />
                                </div>
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">VAT rate</label>
                                <div class="relative">
                                    <input
                                        type="text" inputmode="decimal"
                                        x-model="quickProductVatRate"
                                        class="fi-input h-11 w-full rounded-lg border-gray-300 ps-3 pe-8 text-end text-base tabular-nums dark:bg-gray-800"
                                        placeholder="0"
                                    />
                                    <span class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-sm font-semibold text-gray-400">%</span>
                                </div>
                            </div>
                        </div>
                    </section>

                    {{-- ④ Identifiers & note --}}
                    <section class="space-y-3">
                        <h4 class="text-[11px] font-semibold tracking-wider text-gray-400 uppercase dark:text-gray-500">Identifiers</h4>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    Barcode <span class="text-xs font-normal text-gray-400">(optional)</span>
                                </label>
                                <input
                                    type="text"
                                    x-model="quickProductBarcode"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                                    placeholder="Scan or type a barcode"
                                />
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                    SKU <span class="text-xs font-normal text-gray-400">(optional)</span>
                                </label>
                                <input
                                    type="text"
                                    x-model="quickProductSku"
                                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                                    placeholder="SKU"
                                />
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                Note <span class="text-xs font-normal text-gray-400">(optional)</span>
                            </label>
                            <input
                                type="text"
                                x-model="quickProductNotes"
                                class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                                placeholder="e.g. opening stock note"
                            />
                        </div>
                    </section>
                </div>

                {{-- Footer --}}
                <div class="flex shrink-0 items-center justify-between gap-3 border-t border-gray-200 bg-gray-50/60 px-6 py-4 dark:border-white/10 dark:bg-white/[0.03]">
                    <p class="hidden text-xs text-gray-400 sm:block dark:text-gray-500">
                        <kbd class="rounded border border-gray-300 bg-white px-1 font-sans text-[10px] font-semibold text-gray-600 dark:border-white/15 dark:bg-gray-800 dark:text-gray-300">Ctrl</kbd>
                        +
                        <kbd class="rounded border border-gray-300 bg-white px-1 font-sans text-[10px] font-semibold text-gray-600 dark:border-white/15 dark:bg-gray-800 dark:text-gray-300">Enter</kbd>
                        to create
                    </p>
                    <div class="ms-auto flex gap-2">
                        <button type="button" x-on:click="closeQuickProduct()" class="flex h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/5">
                            Cancel
                        </button>
                        <x-filament::button size="xl" color="primary" icon="heroicon-m-check" x-on:click="saveQuickProduct()">
                            Create product
                        </x-filament::button>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── On-screen keypad ─────────────────────────────────────────────
             Every number on this screen, under a finger: quantities, prices,
             line amounts, discounts, cash counts, points (openPad()). A
             touchscreen till nearly always has a barcode scanner plugged in,
             which Windows counts as a keyboard — so the system never offers
             its own on-screen keyboard, and without this a cashier would have
             no way to type a number at all.

             Only a finger opens it (padTap() looks at the pointer); a mouse
             types into the field as it always has. It takes no keys from a
             physical keyboard but Escape: at a touch till the only keyboard is
             the scanner, and a scan must never land in here as a quantity.
             Above every dialog (z-[90]) because any of them can open it, and
             `.stop` so a tap on it never counts as a tap outside the dialog
             underneath (their x-on:click.outside). --}}
        <div
            x-show="pad"
            x-cloak
            x-on:click.stop="$event.target === $el && padCancel()"
            class="fixed inset-0 z-[90] flex items-end justify-center bg-gray-900/60 p-4 backdrop-blur-sm sm:items-center"
        >
            <div data-pos-pad class="w-full max-w-sm rounded-2xl bg-white p-4 shadow-2xl dark:bg-gray-900" role="dialog" aria-modal="true" :aria-label="pad?.title">
                <div class="mb-3 flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="truncate text-base leading-tight font-semibold" x-text="pad?.title"></h3>
                        <p x-show="pad?.hint" class="mt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="pad?.hint"></p>
                    </div>
                    <button type="button" x-on:click="padCancel()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
                    </button>
                </div>

                {{-- Rs. or %, for a discount ── --}}
                <template x-if="pad?.modes">
                    <div class="mb-3 flex rounded-xl border border-gray-200 bg-gray-100/60 p-1 dark:border-white/10 dark:bg-white/5">
                        <template x-for="m in pad.modes" :key="m.key">
                            <button
                                type="button"
                                x-on:click="padSetMode(m.key)"
                                class="h-11 flex-1 rounded-lg text-base font-semibold transition-colors"
                                :class="pad.mode === m.key ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-800 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400'"
                                x-text="m.label"
                            ></button>
                        </template>
                    </div>
                </template>

                {{-- The value, tinted while the first key will replace it ── --}}
                <div class="mb-3 flex h-16 items-center justify-end gap-1 rounded-xl border-2 border-primary-500 bg-white px-4 text-3xl font-bold tabular-nums dark:bg-gray-800">
                    <span x-show="padPrefix" class="text-lg font-semibold text-gray-400" x-text="padPrefix"></span>
                    <span
                        class="min-w-0 truncate rounded-md px-1"
                        :class="pad?.fresh && pad?.text !== '' ? 'bg-primary-500/15 text-primary-700 dark:text-primary-300' : 'text-gray-900 dark:text-white'"
                        x-text="pad?.text === '' ? '0' : pad?.text"
                    ></span>
                    <span x-show="padSuffix" class="text-lg font-semibold text-gray-400" x-text="padSuffix"></span>
                </div>

                <div class="grid grid-cols-4 gap-2">
                    @foreach (['7', '8', '9', 'back', '4', '5', '6', 'clear', '1', '2', '3', 'ok', '00', '0', '.'] as $key)
                        @if ($key === 'back')
                            <button type="button" x-on:click="padPress('back')" class="flex h-14 items-center justify-center rounded-xl bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-white/10 dark:text-gray-200 dark:hover:bg-white/15" aria-label="Delete">
                                <x-filament::icon icon="heroicon-m-backspace" class="h-7 w-7" />
                            </button>
                        @elseif ($key === 'clear')
                            <button type="button" x-on:click="padPress('clear')" class="h-14 rounded-xl bg-gray-100 text-lg font-bold text-red-600 hover:bg-gray-200 dark:bg-white/10 dark:text-red-400 dark:hover:bg-white/15" aria-label="Clear">C</button>
                        @elseif ($key === 'ok')
                            <button type="button" x-on:click="padConfirm()" class="row-span-2 flex flex-col items-center justify-center gap-1 rounded-xl bg-primary-600 text-lg font-bold text-white shadow-sm hover:bg-primary-500">
                                <x-filament::icon icon="heroicon-m-check" class="h-7 w-7" />
                                OK
                            </button>
                        @elseif ($key === '.')
                            <button type="button" x-on:click="padPress('.')" :disabled="! padDecimals" class="h-14 rounded-xl border border-gray-200 bg-white text-2xl font-semibold text-gray-800 shadow-sm hover:bg-gray-50 disabled:opacity-30 dark:border-white/10 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-white/10">.</button>
                        @else
                            <button type="button" x-on:click="padPress('{{ $key }}')" class="h-14 rounded-xl border border-gray-200 bg-white text-2xl font-semibold text-gray-800 tabular-nums shadow-sm hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-white/10">{{ $key }}</button>
                        @endif
                    @endforeach
                </div>

                <template x-if="pad?.removeLabel">
                    <button type="button" x-on:click="padRemove()" class="mt-3 flex h-12 w-full items-center justify-center gap-1.5 rounded-xl border border-red-200 text-base font-semibold text-red-600 hover:bg-red-50 dark:border-red-500/30 dark:text-red-400 dark:hover:bg-red-500/10">
                        <x-filament::icon icon="heroicon-m-trash" class="h-5 w-5" />
                        <span x-text="pad.removeLabel"></span>
                    </button>
                </template>
            </div>
        </div>
    </div>

    <style>
        /* fitReceipt() sizes these — same technique as the Master Control live
           preview (resources/views/filament/central/tenant/invoice-preview.blade.php):
           the stage's height is set explicitly because a CSS transform shrinks
           what the doc *looks like* without shrinking the box it lays out in,
           so without this the stage would leave a tall gap below the visibly
           smaller sheet. */
        .pos-receipt-stage { position: relative; overflow: hidden; }

        /* The arrow keys move between a modal's buttons (modalKeys()): the one
           the keyboard is on has to be unmistakable, in every modal. */
        [data-kb-dialog] :is(button, a[href], [role="button"]):focus-visible,
        [data-pos-modal] :is(button, a[href], [role="button"]):focus-visible {
            outline: 3px solid #f59e0b;
            outline-offset: 2px;
        }
        .pos-receipt-doc { transform-origin: top left; width: max-content; }

        {{-- No @media print rules here on purpose. Printing used to happen out
             of this document: everything was hidden with `visibility: hidden`
             and the receipt was lifted out of the modal with
             `position: fixed; inset: 0`. Both halves of that were wrong.
             A hidden element still occupies its full layout box, so the POS
             page behind the modal kept generating its own pages — and a
             position:fixed element is painted onto EVERY page of a paged
             medium, so the receipt was stamped once per page. One click on
             Print produced a stack of identical copies (four, at the page
             heights this screen runs to).

             printDocument() below prints an isolated document instead, so the
             sheet is the entire print job: exactly one copy, no trailing
             blanks, and no dependence on what the POS screen happens to lay
             out behind it. --}}
    </style>

    @script
    <script>
        // ── Customer-facing display link ──────────────────────────────────
        // The second screen (resources/views/pos/customer-display.blade.php)
        // is a separate WINDOW, so the two talk over a same-origin
        // BroadcastChannel keyed to this till's id — never through the opener
        // handle, which is lost the moment either side reloads.
        //
        // These live at script scope on purpose: a Window handle and a
        // BroadcastChannel must never be assigned to an Alpine property,
        // where the reactive proxy would wrap them.
        let cdWindow = null;
        let cdChannel = null;
        let cdEffect = null;
        let cdHeartbeat = null;
        let cdTerminal = 'default';
        let cdLastPayload = '';
        let cdLastSeen = 0;
        // Every keypad answer carries one of these. Two identical answers in
        // a row (the same wrong number typed twice, or a number resolving to
        // the customer already on the sale) would otherwise be de-duplicated
        // away and leave the shopper's keypad stuck on "Looking you up…".
        let cdLookupSeq = 0;
        // Keeps two unlisted lines put on in the same millisecond (two codes
        // pressed quickly) from sharing a cart key (unlistedLineFromCode()).
        let unlistedLineSeq = 0;
        // Scans made before the catalogue was there, in order (waitsForCatalog()).
        const catalogScans = [];

        // BroadcastChannel where it exists, a localStorage ping where it does
        // not (older shop-floor browsers). Both windows are same-origin by
        // construction, so the two are interchangeable here. The display side
        // carries the identical helper.
        function cdLink(name, onMessage) {
            if ('BroadcastChannel' in window) {
                const bc = new BroadcastChannel(name);
                bc.onmessage = (e) => onMessage(e.data);
                return {
                    // Messages posted here carry `displaySnapshot()` data read
                    // straight off Alpine's reactive component state, so the
                    // object handed to `post()` is (or nests) Alpine's
                    // reactive Proxy, not a plain object. The structured-clone
                    // algorithm BroadcastChannel.postMessage() uses cannot
                    // clone that Proxy — it throws "DataCloneError: ... could
                    // not be cloned" — so every message is round-tripped
                    // through JSON first, which strips it down to plain data
                    // (exactly what the display side expects to receive
                    // anyway). Swallow a failure rather than let one bad
                    // frame (e.g. a stray `undefined`/circular value) take
                    // down the link.
                    post: (m) => {
                        try { bc.postMessage(JSON.parse(JSON.stringify(m))); } catch (e) {}
                    },
                    close: () => bc.close(),
                };
            }

            const KEY = 'bc:' + name;
            const onStorage = (e) => {
                if (e.key !== KEY || ! e.newValue) return;
                try { onMessage(JSON.parse(e.newValue).m); } catch (err) {}
            };
            window.addEventListener('storage', onStorage);

            return {
                post: (m) => {
                    try { localStorage.setItem(KEY, JSON.stringify({ n: Math.random(), m })); } catch (err) {}
                },
                close: () => window.removeEventListener('storage', onStorage),
            };
        }

        // ── Searchable combobox (category / subcategory / customer) ────────
        Alpine.data('alpineCombobox', (config) => ({
            open: false,
            query: '',
            highlighted: -1,

            get placeholder() { return config.placeholder || 'Select…' },
            get searchPlaceholder() { return config.searchPlaceholder || 'Search…' },

            get selected() {
                return (config.options || []).find((o) => String(o.id) === String(config.value)) || null;
            },

            get filtered() {
                const q = this.query.trim().toLowerCase();
                if (! q) return config.options || [];
                return (config.options || []).filter((o) => String(o.name).toLowerCase().includes(q));
            },

            toggle() {
                this.open = ! this.open;
                if (this.open) {
                    this.query = '';
                    this.highlighted = -1;
                    this.$nextTick(() => this.$refs.search?.focus());
                }
            },

            select(option) {
                if (! option) return;
                config.onchange?.(option.id);
                this.open = false;
            },
        }));

        // ── Fixed/percentage discount popover (cart lines + invoice level) ─
        Alpine.data('discountPopover', (config) => ({
            open: false,
            draftType: 'fixed',
            draftValue: '',

            get hasDiscount() { return !! config.type && Number(config.value) > 0 },

            get type() { return config.type },
            get value() { return config.value },
            get limitText() { return config.limitText || '' },

            init() {
                this.$watch('open', (opened) => {
                    if (opened) {
                        this.draftType = config.type || 'fixed';
                        this.draftValue = Number(config.value) > 0 ? String(config.value) : '';
                    }
                });
            },

            toggle() {
                // A finger gets the terminal's full-size keypad (openPad())
                // instead of this small popover, with the same Rs. / % choice
                // on it. `touchInput` and `openPad` are the POS terminal's —
                // this popover always sits inside it.
                if (this.touchInput && this.openPad) {
                    this.openPad({
                        title: config.title || 'Discount',
                        hint: [config.hint, this.limitText].filter(Boolean).join(' '),
                        modes: [
                            { key: 'fixed', label: 'Rs.', prefix: 'Rs.', decimals: 2 },
                            { key: 'percentage', label: '%', suffix: '%', decimals: 2, max: 100 },
                        ],
                        mode: config.type || 'fixed',
                        value: this.hasDiscount ? config.value : '',
                        allowEmpty: true,
                        removeLabel: this.hasDiscount ? 'Remove discount' : null,
                        done: (text, mode) => {
                            const value = parseFloat(text) || 0;
                            if (value <= 0) {
                                config.onclear?.();
                            } else {
                                config.onapply?.(mode, value);
                            }
                        },
                        remove: () => config.onclear?.(),
                    });

                    return;
                }

                this.open = ! this.open;
            },

            clear() {
                config.onclear?.();
                this.open = false;
            },

            apply() {
                const value = parseFloat(this.draftValue) || 0;
                if (value <= 0) {
                    config.onclear?.();
                } else {
                    config.onapply?.(this.draftType, value);
                }
                this.open = false;
            },
        }));

        @include('filament.pos.keyboard.script')

        // ── POS terminal ───────────────────────────────────────────────────
        // withPosKeyboard() adds the keyboard billing layout's members (all
        // `kb…`, plus keyboardMode / toggleKeyboardMode) to this component.
        Alpine.data('posTerminal', (config) => withPosKeyboard({
            ...config,

            // Client-only cart state
            cart: [],
            // The quotation this cart completes ({ id, number }), when it was
            // resumed from one sent to the POS (Pos::withQuotation()). Its
            // quoted lines keep their quoted price, take no deal and no
            // "Spend & Save", and checkout marks the quotation invoiced.
            quotation: null,
            // A quotation's sale may take stock negative whatever this
            // workspace's own setting is (InvoiceService::createForQuotation()).
            get allowNegativeStock() {
                return !! this.tenantAllowNegativeStock || !! this.quotation;
            },
            search: '',
            // Barcode-only search. Off: the box matches name, SKU, barcode and
            // subcategory, as it always has. On: barcodes alone, so a typed
            // code lands on one row instead of every product whose name
            // happens to contain the digits — and a miss is confirmed against
            // the server's indexed lookup rather than guessed at.
            barcodeOnly: false,
            departmentId: null,
            department: null,
            mainCat: null,
            subCat: null,

            setDepartment(id) {
                // Store the department ID for highlighting and name for filtering
                if (id === '__all__' || id === null) {
                    this.departmentId = null;
                    this.department = null;
                } else {
                    this.departmentId = String(id);
                    // Find the department name from the ID
                    const dept = (this.departments || []).find((d) => String(d.id) === String(id));
                    this.department = dept ? dept.name : null;
                }
                // A main category of the previous department no longer
                // applies once the department itself changes.
                this.mainCat = null;
                this.subCat = null;
            },

            setMainCat(id) {
                this.mainCat = (id === '__all__' || id === null) ? null : String(id);
                // A subcategory of the previous main category no longer
                // applies once the main category itself changes.
                this.subCat = null;
            },

            setSubCat(id) {
                this.subCat = (id === '__all__' || id === null) ? null : String(id);
            },

            // Display state — deliberately NOT the browser Fullscreen API.
            // Expanding is a persisted CSS overlay (see toggleExpanded()) so a
            // print dialog, focus change, navigation or reload can never
            // collapse the terminal; it restores from localStorage on init.
            expanded: false,
            // Cart panel layout: true (default) = 50/50 table view, false =
            // narrow card list (see toggleCartExpanded()). Independent of
            // `expanded` (fullscreen) so either can be toggled on its own.
            cartExpanded: true,
            customerId: null,
            customerContextData: {},
            discountType: 'fixed',
            discountValue: 0,

            // Unlisted-item builder. `unlisted` holds the numbers, `unlistedText`
            // the strings actually in the inputs (so re-solving never rewrites
            // the digits under the operator's caret), and `unlistedTouched`
            // remembers which fields they steered with, most recent first.
            unlistedOpen: false,
            // "Gift voucher": a printed gift voucher sold for what the
            // customer pays (openGiftVoucher()).
            giftOpen: false,
            // 'code': its number; 'terms': its details, to confirm.
            giftStep: 'code',
            giftCode: '',
            giftPrice: '',
            giftTerms: {},
            // The bill line being changed (Enter / ✎ on it), else null.
            giftEditKey: null,
            giftError: '',
            giftChecking: false,
            editingUnlisted: null,
            // `main_category_id` / `sub_category_id` are optional and start
            // blank ('' is "none", the way `unit_id` is): the builder never
            // needs a category to add the line.
            // `code_id` / `code`: the unlisted item code it was opened from
            // ('*1'), or null for a plain unlisted item.
            unlisted: { name: '', unit_id: '', department_id: '', main_category_id: '', sub_category_id: '', quantity: 1, unit_price: 0, discount: 0, net: 0, vat_rate: 0, code_id: null, code: '', discount_rate: null },
            unlistedText: { quantity: '1', unit_price: '', discount: '', net: '' },
            unlistedTouched: [],
            unlistedSolved: null,

            // Checkout state
            checkoutOpen: false,
            saleCompleteOpen: false,
            lastReceipt: null,
            // Reprint a bill (F3): this shift's bills, or those found by number.
            reprintOpen: false,
            reprintSearch: '',
            reprintBills: [],
            reprintIndex: 0,
            reprintLoading: false,
            reprintPrinting: false,
            reprintError: '',
            reprintRequest: 0,
            receiptPaper: 'thermal80',
            receiptHtml: '',
            receiptLoading: false,
            receiptScale: 1,
            receiptOffset: 0,
            receiptStageHeight: 0,
            payments: [],
            activeMethod: 'cash',
            pmAmount: '',
            pmReference: '',
            // A card payment's last 4 digits (cardDigits()).
            pmCardNumber: '',
            // The card machine the card went through (chosenCardMachineId).
            // Kept from one sale to the next: a till sits by its own terminal.
            pmCardMachineId: null,
            pmChequeNumber: '',
            pmChequeBank: '',
            pmChequeBranch: '',
            pmChequeDate: '',
            customFieldValues: {},
            uploadingField: null,
            selectedCreditNotes: [],
            voucherCode: '',
            appliedVoucher: null,
            voucherError: '',
            voucherChecking: false,
            // "Issue voucher": an Administrator-approved voucher made on the
            // spot and applied to this sale (issueVoucher()).
            // "Voucher Cash" (voucher-encash.blade.php keeps the rest of its
            // state): open here so the scanner and Escape know about it.
            voucherEncashOpen: false,
            voucherIssueOpen: false,
            voucherIssueStep: 'form',
            voucherIssueApprovalCode: '',
            voucherIssueBusy: false,
            voucherIssueError: '',
            voucherIssueApprovedBy: null,
            voucherIssueForm: {},
            redeemPointsInput: '',
            overpayAction: 'cash',
            orderNotes: '',
            selectedEmployeeIds: [],
            get selectedEmployeeNames() {
                return this.selectedEmployeeIds.map(id => this.employeeLabel(id)).join(', ');
            },
            employeeLabel(id) {
                return this.employees.find(employee => employee.id === id)?.name ?? id;
            },
            filteredEmployees(search) {
                const query = search.trim().toLowerCase();
                return query ? this.employees.filter(employee =>
                    employee.id.toLowerCase().includes(query) || employee.name.toLowerCase().includes(query)
                ) : this.employees;
            },
            toggleEmployeeSelection(id) {
                this.selectedEmployeeIds = this.selectedEmployeeIds.includes(id)
                    ? this.selectedEmployeeIds.filter(selected => selected !== id)
                    : [...this.selectedEmployeeIds, id];
            },

            // Held sales
            heldOpen: false,
            confirmResumeId: null,
            confirmDiscardId: null,

            // Prevent duplicate Hold requests from double-clicks.
            holding: false,
            confirmClearCart: false,

            // ── Touch ──
            // `touchInput`: the last press came from a finger or a pen, not a
            // mouse (see init()). `pad`: the on-screen keypad's state while it
            // is up, null otherwise — see openPad().
            touchInput: false,
            pad: null,

            // Lot picker (modal) state
            lotPickerOpen: false,
            lotPickerLoading: false,
            lotPickerProduct: null,
            lotPickerGroups: [],
            lotPickerTargetLine: null,
            lotPickerError: '',
            // Why the picker has nothing to offer, when the server did list
            // lots but none can be taken (sold out by this till's own unsent
            // sales, or already wholly on the cart). Empty = the plain
            // "no sellable lot" wording.
            lotPickerEmpty: '',
            // Legacy batches: ones with no stock left, listed only where the
            // workspace sells into minus stock. Hidden unless asked for (the
            // small toggle under the list, or L); every open starts hidden.
            // `lotPickerRaw` is the server's list, so the toggle needs no
            // second fetch; `lotPickerLegacy` how many such batches there are.
            lotPickerShowLegacy: false,
            lotPickerRaw: [],
            lotPickerLegacy: { total: 0, hidden: 0 },
            // What the product has on the shelf across every batch listed, and
            // how many batches that is — shown under the picker's title.
            lotPickerTotal: { qty: 0, lots: 0 },
            // Monotonic token identifying the newest lot fetch. A click that
            // supersedes an in-flight one wins, and the abandoned response is
            // discarded instead of overwriting the modal — a cashier's clicks
            // are never dropped just because a request was still open.
            lotPickerRequest: 0,

            // Till / session dialogs
            tillId: null,
            openingBalance: '',
            overrideOpeningBalance: false,
            openingNote: '',
            openingReason: '',
            tillManagementApprovalPassword: '',
            // The till's cash behind the Till management password
            // (tillCashBehindPassword): checking it, why it was refused, and
            // whether the Close Till dialog's figures are shown — see
            // revealTillCash(). The Open Till dialog's balance is shown once
            // previousClosingBalance arrives.
            tillCashRevealing: false,
            tillCashRevealError: '',
            tillCashRevealed: false,
            closeTillOpen: false,
            reconciliation: null,
            countedCash: null,
            closingNote: '',
            closingReason: '',
            // The Z-report handed back the instant the till closes — see
            // Pos::closeSession(). Shown in its own confirmation modal with
            // an optional print button; nothing here ever prints on its own.
            tillClosedOpen: false,
            tillCloseReceiptHtml: '',
            withdrawOpen: false,
            cmType: 'out',
            cmAmount: 0,
            cmReasonId: null,
            cmNote: '',
            cmReceiptOpen: false,
            cmReceiptHtml: '',
            cmReceiptLoading: false,
            cmMovement: null,
            cashOutApprovalOpen: false,
            cashOutApprovalCode: '',
            cashOutApprovalBusy: false,
            cashOutApprovalError: '',
            dayReportApprovalOpen: false,
            dayReportApprovalCode: '',
            dayReportApprovalBusy: false,
            dayReportApprovalError: '',
            stockWithdrawalApprovalOpen: false,
            stockWithdrawalApprovalCode: '',
            stockWithdrawalApprovalBusy: false,
            stockWithdrawalApprovalError: '',
            // ── Editing what a finished sale was paid with ──────────────
            // The goods, the prices and the discounts of a completed sale
            // stand; only the tenders are rewritten. See Pos::salePayment()
            // for why this is not the Exchange / Fix flow.
            payEditOpen: false,
            payEditLoading: false,
            payEditBusy: false,
            payEditError: '',
            payEditSale: null,
            payEditTenders: [],
            payEditMethod: 'cash',
            payEditAmount: '',
            payEditReference: '',
            payEditCardMachineId: null,

            // Taking the sale just completed back: no list to choose from and
            // nothing to open — it runs on the sale already on the screen.
            amendLoading: false,

            // ── Returns at the till ─────────────────────────────────────
            // One panel, both layouts (filament.pos.return-panel): the sale is
            // found from what is printed on the receipt, the lines say how much
            // is coming back, and the refund choices come from the server with
            // the sale so a credit note is only offered where it can exist.
            @include('filament.pos.return-state')

            // ── Refund With Exchange ─────────────────────────────────────
            // A return staged on the bill (App\Services\Returns\PosExchange):
            // checked and valued by the server, deducted from the bill, held
            // and resumed with it, and booked only when the bill is paid —
            // together with the replacement sale. Null on an ordinary bill.
            exchange: null,
            @include('filament.pos.exchange-cover-methods')
            @include('filament.pos.held-delete-methods')
            @include('filament.pos.modal-keys')

            // ── F1: employees on the sale (filament.pos.employee-picker) ──
            empPickerOpen: false,
            empPickerQuery: '',
            empPickerIndex: 0,

            // ── Who made a completed sale (filament.pos.employee-edit) ────
            // Its own selection: selectedEmployeeIds is the bill being built.
            empEditOpen: false,
            empEditLoading: false,
            empEditBusy: false,
            empEditError: '',
            empEditSale: null,
            empEditIds: [],
            empEditQuery: '',
            empEditIndex: -1,

            // A print already sent for this many ms: a second press inside
            // it (Enter held, a double click) is the same request, not another.
            printBusyUntil: 0,

            // Tracking lookup caches (keyed by product id)
            _serials: {},

            // Customer display. `displayConnected` drives the toolbar light;
            // `displayDone` is the frozen thank-you summary (see
            // captureDisplaySale) and `displayLookup` the keypad's answer.
            // All three are ordinary data — the Window and channel handles
            // deliberately are not (see cdWindow above).
            displayConnected: false,
            displayDone: null,
            displayLookup: null,
            _displayDoneTimer: null,

            submitting: false,
            errors: [],

            // ── Price change (unit price edit) ────────────────────────────
            // When a cashier edits a unit price, this dialog asks where the
            // change should go: current batch only, selected batches from the
            // full lot list, or a brand-new batch with opening stock.
            priceChangeOpen: false,
            priceChangeKeyboardTyping: false,
            priceChangeLine: null,
            priceChangeNewPrice: 0,
            priceChangeMode: 'sale',
            priceChangeSelectedBatches: [],
            priceChangePendingPrice: null,
            priceChangePendingLine: null,
            priceChangeSelectPrice: null,

            // ── Quick batch creation from the till ────────────────────────
            quickBatchOpen: false,
            quickBatchProduct: null,
            quickBatchQuantity: '',
            quickBatchPrice: '',
            quickBatchNotes: '',

            // ── Quick product creation from the till ──────────────────────
            quickProductOpen: false,
            quickProductName: '',
            quickProductDepartmentId: '',
            quickProductDepartmentName: '',
            quickProductMainCategoryId: '',
            quickProductMainCategoryName: '',
            quickProductSubCategoryId: '',
            quickProductSubCategoryName: '',
            quickProductUnitId: '',
            quickProductQuantity: '',
            quickProductPrice: '',
            quickProductVatRate: '',
            quickProductBarcode: '',
            quickProductSku: '',
            quickProductNotes: '',
            quickProductApprovalOpen: false,
            quickProductApprovalCode: '',
            quickProductApprovalBusy: false,
            quickProductApprovalError: '',

            // ── Instant checkout (window.VellixOutbox) ──────────────────────
            // `saleAttempt` is the sale id reused while the SAME cart is retried;
            // `amending` mirrors the server's "this sale replaces a voided one"
            // flag; `localReceiptHtml` is the receipt this till built for the
            // sale on screen; `syncIssue` is a sale the server parked for a
            // manager; `customerContextFor` is the customer whose balances
            // (credit notes, credit, points) are loaded from the server.
            saleAttempt: null,
            amending: !!config.amending,
            localReceiptHtml: '',
            syncIssue: null,
            outboxCount: 0,
            customerContextFor: null,
            // Why sales on this till are not kept the proper way (or at all)
            // when the network drops — shown on the till all the time, so it is
            // known before it matters. '' when all is well.
            offlineProblem: '',
            // Set when this device refused to keep the last sale, for the message.
            instantFailure: null,

            // Icons stay a client-side lookup keyed by code — the server only
            // owns which methods are active and their requirement flags.
            methodIconFor(code) {
                return {
                    cash: 'heroicon-m-banknotes',
                    card: 'heroicon-m-credit-card',
                    bank_transfer: 'heroicon-m-building-library',
                    cheque: 'heroicon-m-document-text',
                }[code] ?? 'heroicon-m-wallet';
            },

            get paymentMethods() {
                return (this.serverPaymentMethods || []).map((m) => ({
                    code: m.code,
                    label: m.name,
                    icon: this.methodIconFor(m.code),
                    isCustom: !! m.is_custom,
                    requiresReference: !! m.requires_reference,
                    requiresChequeFields: !! m.requires_cheque_fields,
                    fields: m.fields,
                }));
            },

            get activeMethodConfig() {
                return this.paymentMethods.find((m) => m.code === this.activeMethod) ?? null;
            },

            get activeCustomMethod() {
                return this.activeMethodConfig?.isCustom ? this.activeMethodConfig : null;
            },

            // A card or a bank transfer always carries its reference / transaction
            // ID; any other method when the tenant set it to.
            get methodNeedsReference() {
                return this.activeMethod === 'card' || this.activeMethod === 'bank_transfer'
                    || !! this.activeMethodConfig?.requiresReference;
            },

            get missingRequiredMethodFields() {
                const cfg = this.activeMethodConfig;
                if (! cfg) return false;

                if (this.methodNeedsReference && ! String(this.pmReference || '').trim()) return true;

                // The card's last 4 digits are optional — but 4 digits when given.
                const card = String(this.pmCardNumber || '');
                if (this.activeMethod === 'card' && card !== '' && ! /^\d{4}$/.test(card)) return true;

                // Once the branch has card machines, a card names the one it went through.
                if (this.activeMethod === 'card' && this.cardMachines.length && ! this.chosenCardMachineId) return true;

                if (cfg.requiresChequeFields && this.activeMethod === 'cheque') {
                    if (! String(this.pmChequeNumber || '').trim()) return true;
                    if (! String(this.pmChequeBank || '').trim()) return true;
                    if (! String(this.pmChequeDate || '').trim()) return true;
                }

                return false;
            },

            methodLabel(code) {
                return this.paymentMethods.find((m) => m.code === code)?.label ?? code;
            },

            methodIcon(code) {
                return this.paymentMethods.find((m) => m.code === code)?.icon ?? 'heroicon-m-wallet';
            },

            // The branch's active card machines. None = a card is taken as it
            // always was, with nothing more to ask (CardMachineService).
            get cardMachines() {
                return this.serverCardMachines || [];
            },

            // The machine a card tender goes on: the one picked (and still
            // active), else the only one there is.
            get chosenCardMachineId() {
                const ids = this.cardMachines.map((m) => m.id);
                if (ids.includes(this.pmCardMachineId)) return this.pmCardMachineId;

                return ids.length === 1 ? ids[0] : null;
            },

            chooseCardMachine(id) {
                this.pmCardMachineId = id;
                try {
                    localStorage.setItem(`pos.cardMachine.${this.selectedBranchId}`, String(id));
                } catch (e) {}
            },

            cardMachineName(id) {
                const machine = this.cardMachines.find((m) => m.id === id);
                return machine ? `${machine.name}${machine.is_ta_machine ? ' (Archive)' : ''}` : '';
            },

            init() {
                this.catalogPage = this.$root;
                this.tillId = this.selectedTillId;
                // The card machine this till used last (chooseCardMachine()).
                try {
                    const lastMachine = Number(localStorage.getItem(`pos.cardMachine.${this.selectedBranchId}`));
                    if (lastMachine) this.pmCardMachineId = lastMachine;
                } catch (e) {}
                // Refund With Exchange needs a bill to pay the replacement on,
                // which needs the right to take payment.
                this.retExchangeEnabled = !! this.canCheckout;
                // Default the opening balance to the till's carried-forward
                // closing balance; the cashier must explicitly opt in to
                // override it (see overrideOpeningBalance).
                this.openingBalance = this.previousClosingBalance !== null
                    ? Number(this.previousClosingBalance)
                    : '';
                // Master-control switches off mid-session must not leave a stale
                // applied voucher or points draft in the checkout payload.
                if (! this.vouchersEnabled) {
                    this.appliedVoucher = null;
                    this.voucherCode = '';
                    this.voucherError = '';
                }
                if (! this.loyaltyEnabled) {
                    this.redeemPointsInput = '';
                }
                // Restore the persisted expanded/minimized state on every load —
                // branch switches, till open/close and session start/end all
                // reload the page, and none of them may collapse the terminal.
                this.expanded = this.readExpanded();
                this.cartExpanded = this.readCartExpanded();
                // Through an arrow function: Alpine does not bind methods, so
                // passing `this.onKeydown` itself ran it with `this` as the
                // window, and every shortcut it handles threw or did nothing.
                window.addEventListener('keydown', (e) => this.onKeydown(e));

                // Which kind of pointer is driving (padTap() reads it), and —
                // before a tapped number field can take focus — no device
                // keyboard for a finger on one: the on-screen keypad stands in
                // for it. A field's own inputmode rides in its `data-pad` and
                // is put back the moment a mouse reaches for it. Capture
                // phase, so it runs before anything a press can trigger.
                window.addEventListener('pointerdown', (e) => {
                    const touch = e.pointerType === 'touch' || e.pointerType === 'pen';
                    this.touchInput = touch;

                    const field = e.target.closest?.('[data-pad]');
                    if (field) {
                        field.setAttribute('inputmode', touch ? 'none' : field.dataset.pad);
                    }
                }, true);

                // Terminal density: see `.fi-pos-scaled` in
                // resources/css/filament/app/theme.css. Every size in this
                // screen is a rem, so one root font size scales the whole
                // layout by a single ratio and a laptop gets the desktop
                // design at a size that fits it. Only these two screens opt
                // in, and only while they are on screen.
                document.documentElement.classList.add('fi-pos-scaled');

                // The products, then the cart that needs them (restoreDraft()).
                this.loadCatalog();

                // A cart longer than its column pushes every new line out of
                // sight, and the cashier who just scanned it has to scroll to
                // confirm what they rang up. Follow the tail instead — but
                // only when the cart GREW: clearing it after a sale, or
                // resuming a held one, is not "a line was just added".
                // Touch layout: a completed sale's modal opens with Print Invoice
                // focused, so Enter prints and Esc closes (keyboard billing
                // asks with its own prompt — kbAfterSale()).
                this.$watch('saleCompleteOpen', (open) => {
                    if (! open || this.keyboardMode || ! this.lastReceipt?.can_print || this.lastReceipt?.recalled) return;
                    this.$nextTick(() => setTimeout(() => {
                        if (this.saleCompleteOpen && ! this.keyboardMode) this.$refs.saleCompletePrint?.focus({ preventScroll: true });
                    }, 50));
                });

                // Touch layout, at a keyboard: a modal that only asks a question
                // has the keyboard when it opens (arrows choose, Enter presses).
                this.$watch('modalQuestion', () => this.$nextTick(() => setTimeout(() => this.modalTakeFocus(), 60)));

                let lastCartLength = this.cart.length;
                this.$watch('cart.length', (length) => {
                    // A restored cart is not "a line was just added".
                    if (length > lastCartLength && this.catalogReady) {
                        this.scrollCartToEnd();
                    }

                    lastCartLength = length;
                });

                // Page-wide scanner capture (see scan-capture-script.blade.php,
                // rendered into every tenant page): a scan reaches handleScan()
                // no matter what has focus, not only while the search box does.
                // Declined while a modal owns the screen — a scan mid-checkout
                // or mid-lot-pick must not silently start a second action
                // behind it.
                window.VellixScan?.register(this.$root, (code) => {
                    // The keypad is up over a field: a scan must not ring
                    // anything up behind it, in either layout.
                    if (this.pad) {
                        return true;
                    }

                    // "Voucher Cash" is open: the scan is the voucher being
                    // cashed out (voucher-encash.blade.php picks it up).
                    if (this.voucherEncashOpen) {
                        window.dispatchEvent(new CustomEvent('pos-voucher-encash-scan', { detail: { code } }));

                        return true;
                    }

                    // Keyboard billing decides for itself (kbOnScan()): it
                    // starts the next bill over a completed sale rather than
                    // refusing the scan, and says why when it does refuse.
                    if (this.keyboardMode) {
                        this.kbOnScan(code);

                        return true;
                    }

                    // A voucher card scanned into the voucher box.
                    if (this.scanIntoVoucher(code)) {
                        this.checkVoucher();

                        return true;
                    }

                    // Reprinting: a scanned receipt finds its bill.
                    if (this.reprintOpen) {
                        this.reprintScan(code);

                        return true;
                    }

                    // The return panel is open: a scan is the receipt being
                    // presented, not an item being sold.
                    if (this.retOpen) {
                        this.retOnScan(code);

                        return true;
                    }

                    if (this.giftOpen) {
                        if (this.giftStep === 'code') {
                            this.giftCode = code;
                            this.lookupGiftVoucher();
                        }

                        return true;
                    }

                    if (
                        this.lotPickerOpen || this.checkoutOpen || this.heldOpen
                        || this.closeTillOpen || this.withdrawOpen || this.cmReceiptOpen
                        || this.payEditOpen || this.saleCompleteOpen || this.tillClosedOpen
                        || this.confirmClearCart || this.unlistedOpen || this.empPickerOpen || this.empEditOpen
                    ) {
                        return true;
                    }

                    this.handleScan(code);

                    return true;
                });

                // The customer-facing second screen, when the tenant runs
                // dual-screen tills. Started last: it snapshots the state the
                // lines above have just settled.
                if (this.customerDisplayEnabled) {
                    this.initCustomerDisplay();
                }

                window.addEventListener('pos-customer-created', (event) => {
                    const customer = event.detail?.customer;

                    if (! customer) {
                        return;
                    }

                    this.customers = [
                        ...(this.customers || []).filter((c) => String(c.id) !== String(customer.id)),
                        customer,
                    ];

                    // Created from inside the return panel, for a sale that was
                    // rung up as a walk-in: they are that sale's customer, not
                    // the one for the bill being built behind it.
                    if (this.retOpen && this.retSale && ! this.retSale.has_customer) {
                        this.retNameCustomer(customer.id);

                        return;
                    }

                    this.selectCustomer(customer.id);
                });

                // Instant checkout: keep the waiting-sales count current, hear
                // the server's answers, and show stock as it will be once the
                // sales still on this device post.
                this.trackOutbox();

                // Keyboard billing: restores this device's layout choice and
                // starts following the cart (filament.pos.keyboard.script).
                this.kbInit();
            },

            // A sale this page was opened for: one being corrected, or a
            // quotation sent to the till.
            openWaitingSale() {
                if (this.amending && this.pendingAmendmentId && this.cart.length === 0) {
                    $wire.amendSale(this.pendingAmendmentId).then((result) => {
                        if (! result?.ok) {
                            this.errors = result?.errors ?? ['Could not restore the correction cart.'];
                            return;
                        }
                        this.hydrateCart(result.payload);
                        if (this.draftKey && window.VellixDraft) {
                            this.queueDraftSave();
                            window.VellixDraft.flush();
                        }
                    }).catch(() => {
                        this.errors = ['Could not restore the correction cart. Check the connection and reload.'];
                    });
                }

                // Arrived from a quotation's "Send to POS": open it straight
                // into the cart, unless this till is already in the middle of
                // a sale (then it waits in Held sales like any other).
                if (this.resumeHeldSaleId && ! this.amending) {
                    const waiting = (this.heldSales || []).find((sale) => sale.id === this.resumeHeldSaleId);
                    const url = new URL(window.location.href);
                    url.searchParams.delete('resume_held');
                    window.history.replaceState(window.history.state, '', url.toString());
                    if (waiting && this.cart.length === 0) {
                        this.resume(waiting);
                    } else if (waiting) {
                        setTimeout(() => new FilamentNotification()
                            .title('Quotation ' + (waiting.quotation_number ?? waiting.reference) + ' is in Held sales')
                            .body('Finish or hold the current sale, then resume it from Held sales.')
                            .info()
                            .send(), 500);
                    }
                }
            },

            // ── Draft cart (localStorage) ────────────────────────────────────
            // The cart lives only in this component, so a refresh, a crash or a
            // stray navigation used to throw a half-rung sale away — and the
            // longer the sale, the more it cost. It is mirrored to localStorage
            // as it changes (window.VellixDraft, keyed per tenant / user /
            // branch by App\Support\DraftKey) and put back on load.
            //
            // Cleared the moment the cart empties, and every way a sale ends —
            // checkout, Hold, Clear Cart — ends there, so the draft can only
            // ever be an UNFINISHED sale. A cart older than a shift is dropped
            // rather than restored into the next day.
            draftTtl: 12 * 60 * 60 * 1000,

            // Mirrors the cart into storage. The bare JSON.stringify is what
            // makes this deep: reading every property of every line registers
            // it as a dependency, so a quantity typed into one line re-runs
            // the effect — the same trick the customer display's effect relies
            // on. VellixDraft debounces, so a scan burst is one write.
            trackDraft() {
                if (! this.draftKey || ! window.VellixDraft) return;

                let armed = false;

                Alpine.effect(() => {
                    JSON.stringify(this.cart);
                    JSON.stringify(this.exchange);
                    JSON.stringify(this.quotation);

                    // The first run only registers the dependencies; it is the
                    // state we just restored (or nothing), not a change.
                    if (armed) this.queueDraftSave();

                    armed = true;
                });
            },

            // The staged exchange is kept beside the cart, under its own key:
            // a refresh must not turn an exchange bill into a full-price one.
            get draftExchangeKey() {
                return this.draftKey ? this.draftKey + ':exchange' : null;
            },

            // Likewise the quotation the cart completes: without it a refresh
            // would turn its quoted lines back into full-price ones.
            get draftQuotationKey() {
                return this.draftKey ? this.draftKey + ':quotation' : null;
            },

            queueDraftSave() {
                const draftCart = this.cart.map((line) => {
                    const { price_approval_password, _price_approval_for, ...safeLine } = line;
                    return safeLine;
                });
                window.VellixDraft.schedule(this.draftKey, () => draftCart.length ? draftCart : null);
                window.VellixDraft.schedule(this.draftExchangeKey, () => this.exchange ?? null);
                window.VellixDraft.schedule(this.draftQuotationKey, () => this.cart.length && this.quotation ? this.quotation : null);
            },

            clearDraft() {
                window.VellixDraft?.clear(this.draftKey);
                if (this.draftExchangeKey) window.VellixDraft?.clear(this.draftExchangeKey);
                if (this.draftQuotationKey) window.VellixDraft?.clear(this.draftQuotationKey);
            },

            restoreDraft() {
                if (! this.draftKey || ! window.VellixDraft) return;

                // Before the lines: they are reconciled as that quotation's.
                const savedQuotation = window.VellixDraft.read(this.draftQuotationKey, this.draftTtl);
                if (savedQuotation?.data && typeof savedQuotation.data === 'object' && savedQuotation.data.id) {
                    this.quotation = { id: Number(savedQuotation.data.id), number: String(savedQuotation.data.number ?? '') };
                }

                // The exchange first: it is shown with the cart, and checkout
                // re-checks it against the sale anyway (PosExchange).
                const savedExchange = window.VellixDraft.read(this.draftExchangeKey, this.draftTtl);
                if (savedExchange?.data && typeof savedExchange.data === 'object' && savedExchange.data.invoice_id) {
                    this.exchange = savedExchange.data;
                }

                const saved = window.VellixDraft.read(this.draftKey, this.draftTtl);
                if (! saved || ! Array.isArray(saved.data) || ! saved.data.length) {
                    this.quotation = null;
                    return;
                }

                const stats = { removed: 0, serials: 0, adjusted: 0 };
                const lines = saved.data
                    .map((line) => this.reconcileDraftLine(line, stats))
                    .filter(Boolean);
                if (! lines.length) this.quotation = null;

                if (lines.length) {
                    this.cart = [...lines, ...this.cart];
                    this.cart.forEach((line) => this.preferDeal(line));
                    // What is stored should be what is on screen, not what was
                    // saved before the reconcile dropped or clamped lines.
                    if (stats.removed || stats.adjusted || stats.serials) this.queueDraftSave();
                } else {
                    // Every line is gone from the catalogue — nothing to keep.
                    window.VellixDraft.clear(this.draftKey);
                }

                const notes = [];
                if (lines.length) notes.push(lines.length + ' line' + (lines.length === 1 ? '' : 's') + ' from ' + window.VellixDraft.ago(saved.savedAt) + '.');
                if (stats.adjusted) notes.push(stats.adjusted + ' cut back to the stock now available.');
                if (stats.removed) notes.push(stats.removed + ' no longer sellable here and removed.');
                if (stats.serials) notes.push('Serial numbers need selecting again.');

                // Deferred: the notification container is initialised after
                // the page content, so a toast sent from init() finds nobody
                // listening.
                setTimeout(() => new FilamentNotification()
                    .title(lines.length ? 'Unsaved cart restored' : 'Unsaved cart could not be restored')
                    .body(notes.join(' '))
                    .status(lines.length ? 'info' : 'warning')
                    .send(), 500);
            },

            // A saved line is a snapshot of what the catalogue said at the
            // time. Re-read the live one before it goes back on screen: a
            // product deactivated, sold out or re-priced since must not come
            // back looking sellable. InvoiceService reprices and re-checks
            // stock at checkout regardless, so this is about the cashier not
            // being surprised there, not about trusting the client.
            //
            // Returns the line (mutated), or null when it can no longer be sold.
            reconcileDraftLine(line, stats) {
                if (! line || typeof line !== 'object') return null;

                // No catalogue behind an unlisted line — it is exactly what was typed.
                if (line.is_unlisted) return line;

                if (line.bundle_id) {
                    const bundle = (this.bundles || []).find((b) => b.id === line.bundle_id);
                    if (! bundle) { stats.removed++; return null; }

                    line.name = bundle.name;
                    line.price = Number(bundle.sale_price) || 0;

                    return line;
                }

                // Packaging products are sold from their own strip, so they are
                // not in `products`.
                const product = window.VellixCatalog.byId(this.products, line.product_id)
                    ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);

                // Deactivated, or a front lot that is gone or empty: nothing to
                // sell from, and the cart would only fail at checkout. A quoted
                // line is the exception: a quotation's sale may take stock
                // negative, and it keeps its quoted price whatever the lot says.
                const quoted = line.quotation_item_id && this.quotation ? Number(line.quoted_price) || 0 : null;
                if (! product || (! product.front_lot && quoted === null)) { stats.removed++; return null; }
                if (quoted === null && line.quotation_item_id) {
                    line.quotation_item_id = null;
                    line.quoted_price = null;
                }

                Object.assign(line, {
                    name: product.name,
                    code: product.sku ?? null,
                    vat_rate: Number(product.vat_rate) || 0,
                    base_unit: product.base_unit ?? null,
                    deal: product.deal ?? null,
                    has_serials: !! product.has_serials,
                    is_batch_tracked: product.is_batch_tracked ?? true,
                });

                const lot = product.front_lot;

                if (quoted !== null) {
                    line.price = quoted;
                    line._base_price = quoted;
                    if (! lot) return line;
                }

                // Same rules as addLineWithLot(): a non-batch product is one
                // unified pool priced by its newest lot, so it always follows
                // the front lot; a batch-tracked line is refreshed only when it
                // is still on the front lot. A line on another lot (picked by
                // hand) cannot be verified without a round-trip — it keeps
                // what it had and checkout re-validates it.
                if (product.is_batch_tracked === false || lot.id === line.batch_id) {
                    const keepPriceEdit = this.canEditUnitPrice && !! line.price_override;
                    if (! keepPriceEdit && quoted === null) this.followAutoDiscount(line, product, lot);
                    Object.assign(line, {
                        batch_id: lot.id,
                        price: quoted ?? (keepPriceEdit ? Number(line.price) : (Number(lot.sale_price) || 0)),
                        _base_price: quoted ?? (Number(lot.sale_price) || 0),
                        cost_price: lot.cost_price ?? null,
                        limit_price: lot.limit_price ?? null,
                        max_discount: lot.max_discount ?? null,
                        price_override: keepPriceEdit,
                        stock: product.is_batch_tracked === false
                            ? Number(product.quantity) || 0
                            : Number(lot.available_quantity) || 0,
                        _lot_number: lot.internal_batch_number,
                        _new_lot: !! lot.is_new,
                        _lot_expiry: lot.expiry_date ?? null,
                        _lot_avail: Number(lot.available_quantity) || 0,
                    });

                    if (quoted === null && line.stock > 0 && Number(line.quantity) > line.stock) {
                        line.quantity = line.stock;
                        stats.adjusted++;
                    }
                }

                // A serial picked earlier may have been sold at another till
                // since; carrying it back would fail at checkout, long after
                // the cashier thought the line was ready.
                if (line.has_serials && (line.serial_ids ?? []).length) {
                    line.serial_ids = [];
                    stats.serials++;
                }

                return line;
            },

            // ── Expand: an app-level CSS overlay (fixed inset-0 z-50), NOT the
            // browser Fullscreen API. The native API exits fullscreen on print
            // dialogs, focus changes, navigation and reloads — collapsing the
            // terminal mid-shift — so the expanded/minimized flag is persisted
            // in localStorage, survives every reload and print workflow, and
            // only ever changes when the cashier clicks the expand/minimize
            // control. Escape and other keys never touch it.
            readExpanded() {
                try {
                    return localStorage.getItem('pos.expanded') === '1';
                } catch (e) {
                    return false;
                }
            },

            persistExpanded() {
                try {
                    if (this.expanded) {
                        localStorage.setItem('pos.expanded', '1');
                    } else {
                        localStorage.removeItem('pos.expanded');
                    }
                } catch (e) {}
            },

            toggleExpanded() {
                this.expanded = ! this.expanded;
                this.persistExpanded();
            },

            // ── Cart table view: switches the cart column from the narrow
            // card list to a 50/50 table layout (item / qty / price /
            // discount / net amount columns), matching the concept of the
            // tablet-style POS reference. Table view is the default; a
            // cashier who switches to the compact card list has that choice
            // persisted the same way `expanded` is — a page reload (branch
            // switch, till open/close, session start/end) must not silently
            // reset it. Absence of a stored value (first run, or a browser
            // predating this feature) means "no choice made yet", which
            // resolves to the default (table view), not to off.
            readCartExpanded() {
                try {
                    const stored = localStorage.getItem('pos.cartExpanded');
                    return stored === null ? true : stored === '1';
                } catch (e) {
                    return true;
                }
            },

            persistCartExpanded() {
                try {
                    localStorage.setItem('pos.cartExpanded', this.cartExpanded ? '1' : '0');
                } catch (e) {}
            },

            toggleCartExpanded() {
                this.cartExpanded = ! this.cartExpanded;
                this.persistCartExpanded();
            },

            // ── Customer-facing display ───────────────────────────────────
            // A second, outward screen mirroring this till (Master Control →
            // POS → Customer display). Everything it shows is pushed from
            // here: the display window issues no queries of its own and holds
            // no state the terminal did not hand it.

            // A stable id per till browser profile, so two lanes sharing one
            // machine each talk to their OWN display instead of both seeing
            // whichever cart was rung up last.
            displayTerminalId() {
                try {
                    let id = localStorage.getItem('pos.terminalId');
                    if (! id) {
                        id = 'T' + Math.random().toString(36).slice(2, 10);
                        localStorage.setItem('pos.terminalId', id);
                    }

                    return id;
                } catch (e) {
                    return 'default';
                }
            },

            initCustomerDisplay() {
                cdTerminal = this.displayTerminalId();
                cdChannel = cdLink('pos-customer-display:' + cdTerminal, (msg) => this.onDisplayMessage(msg));

                // Alpine's own reactivity decides when to push: this effect
                // READS the snapshot, so any change the snapshot depends on —
                // a line, a quantity, a discount, the customer, a tender —
                // re-runs it and the second screen follows with no polling and
                // no round-trip, the same rule the cart itself lives by.
                //
                // Nothing in here may WRITE reactive state, or the effect
                // would retrigger itself forever; the de-duplication token is
                // a plain script-scope string for exactly that reason.
                cdEffect = Alpine.effect(() => {
                    const payload = this.displaySnapshot();
                    const json = JSON.stringify(payload);

                    if (json === cdLastPayload) return;

                    cdLastPayload = json;
                    cdChannel?.post({ type: 'state', payload });
                });

                // Heartbeat. The display shows a "reconnecting" light when the
                // till window is closed or the machine sleeps; this is what
                // keeps it green, and what notices a display that went away
                // without saying goodbye (a killed window, a crashed tab).
                cdHeartbeat = setInterval(() => {
                    cdChannel?.post({ type: 'state', payload: this.displaySnapshot() });

                    if (this.displayConnected && Date.now() - cdLastSeen > 15000) {
                        this.displayConnected = false;
                    }
                }, 5000);

                window.addEventListener('beforeunload', () => {
                    try { cdChannel?.post({ type: 'bye' }); } catch (e) {}
                });
            },

            // Everything the second screen shows, in ONE plain object — no
            // component internals, no product catalogue, nothing the shopper
            // has no business seeing.
            displaySnapshot() {
                const done = this.displayDone;
                const complete = !! (this.saleCompleteOpen && done);

                return {
                    shop: {
                        branch: (this.branches || []).find((b) => String(b.id) === String(this.selectedBranchId))?.name ?? null,
                        // Sent every frame rather than read once at load, so a
                        // display left open across a currency change corrects
                        // itself instead of formatting the old symbol.
                        currency: this.currencySymbol,
                    },
                    // Pushed on every frame rather than read once by the
                    // display: a display window left open after Master Control
                    // switched the keypad off has to stop drawing one.
                    numpad: !! this.customerDisplayNumpad,
                    phase: complete
                        ? 'complete'
                        : (this.checkoutOpen ? 'payment' : (this.cart.length ? 'sale' : 'idle')),
                    count: this.cartCount,
                    lines: this.cart.map((line) => ({
                        k: line.key,
                        name: line.name,
                        qty: Number(line.quantity) || 0,
                        unit: line.base_unit?.code || line.base_unit?.name || null,
                        price: Number(line.price) || 0,
                        gross: this.lineGross(line),
                        discount: this.lineDiscount(line) + this.lineDealDiscount(line),
                        net: this.lineNet(line),
                        deal: line.deal?.name ?? null,
                    })),
                    // The rows foot exactly: gross − savings + VAT − credit
                    // note = payable. A shopper checking the screen against
                    // the arithmetic in their head must never come up short.
                    totals: {
                        gross: this.grossSubtotal,
                        vat: this.vatTotal,
                        savings: this.displaySavings(),
                        credit: this.creditNotesAmount,
                        payable: this.amountPayable,
                    },
                    cartRuleLabel: this.cartRuleDiscount > 0 ? (this.cartRule?.name ?? null) : null,
                    payment: this.checkoutOpen ? {
                        tendered: this.tendered,
                        remaining: this.remaining,
                        // What is actually going back across the counter:
                        // the settled overpayment, or — while the cashier is
                        // still typing an amount in — what that amount would
                        // give back.
                        change: Math.max(this.overpaid, this.cashChange) + this.exchangeCashBack,
                        methodLabel: this.methodLabel(this.activeMethod),
                    } : null,
                    customer: this.selectedCustomer ? {
                        id: this.selectedCustomer.id,
                        name: this.selectedCustomer.business_name,
                        points: this.loyaltyBalance,
                        tier: this.customerContextData.loyalty_tier ?? null,
                        lifetime: Number(this.customerContextData.lifetime_points) || 0,
                    } : null,
                    lookup: this.displayLookup,
                    done: complete ? done : null,
                };
            },

            // Every way this bill got cheaper, added up — line discounts,
            // automatic deals, the cart-value rule, the invoice discount, a
            // voucher and redeemed points. Credit notes are deliberately NOT
            // here: a credit note is a way of paying, not a saving.
            displaySavings() {
                return this.lineDiscountTotal
                    + this.dealDiscountTotal
                    + this.invoiceDiscountAmount
                    + this.cartRuleDiscount
                    + this.voucherDiscount
                    + this.loyaltyDiscount;
            },

            toggleCustomerDisplay() {
                const name = 'vellix-customer-display-' + cdTerminal;

                // Toggle-closed: a second click while the display is up
                // closes the window instead of just refocusing it forever.
                // `cdWindow` only survives while THIS page load is the one
                // that opened it, so if the POS tab was reloaded since, fall
                // back to reclaiming the window by its fixed NAME — a
                // same-origin window.open() against an existing named window
                // returns its handle without navigating it. That fallback is
                // gated on displayConnected (the live heartbeat) so it can
                // never itself pop a stray blank window when nothing is
                // actually out there.
                let target = (cdWindow && ! cdWindow.closed) ? cdWindow : null;
                if (! target && this.displayConnected) {
                    target = window.open('', name);
                }

                if (target && ! target.closed) {
                    target.close();
                    cdWindow = null;
                    this.displayConnected = false;

                    return;
                }

                if (! this.customerDisplayUrl) return;

                const url = this.customerDisplayUrl
                    + (this.customerDisplayUrl.includes('?') ? '&' : '?')
                    + 't=' + encodeURIComponent(cdTerminal);

                // A NAMED window: clicking again (once open) focuses the
                // display the cashier already dragged onto the second
                // monitor instead of stacking a second copy on top of it.
                const win = window.open(url, name, 'popup=yes,width=1280,height=800');

                if (! win) {
                    new FilamentNotification()
                        .title('Allow pop-ups for this site')
                        .body('The customer display opens in its own window. Allow pop-ups for this site, then click the screen icon again.')
                        .warning()
                        .send();

                    return;
                }

                cdWindow = win;
                cdWindow.focus();
            },

            onDisplayMessage(msg) {
                // Our own broadcasts come back on the same channel — only the
                // display's messages are inbound traffic.
                if (! msg || msg.from !== 'display') return;

                cdLastSeen = Date.now();
                this.displayConnected = true;

                if (msg.type === 'hello') {
                    // A display that just opened, or reopened mid-sale, gets
                    // the current picture immediately instead of sitting blank
                    // until the next scan.
                    cdChannel?.post({ type: 'state', payload: this.displaySnapshot() });

                    return;
                }

                if (msg.type === 'goodbye') {
                    this.displayConnected = false;

                    return;
                }

                if (msg.type === 'clear-customer') {
                    this.displayLookup = null;
                    this.selectCustomer('');

                    return;
                }

                if (msg.type === 'lookup') {
                    this.lookupCustomerByPhone(msg.phone);
                }
            },

            // The shopper typed their loyalty number on the outward screen.
            // The TERMINAL resolves it — against the active customer list it
            // already holds, so there is no round-trip and the display never
            // sees a record it was not handed — and attaches the match to the
            // sale exactly as if the cashier had picked it.
            lookupCustomerByPhone(raw) {
                // Both switches, re-read on every lookup: a display window
                // left open after Master Control turned the keypad (or
                // customers themselves) off must not keep resolving people.
                if (! this.customerDisplayEnabled || ! this.customerDisplayNumpad || this.walkinOnly) return;

                const norm = (v) => String(v ?? '').replace(/\D/g, '');
                const want = norm(raw);

                if (want.length < 7) return;

                // 0771234567, 771234567 and +94771234567 are one person — the
                // same number really is typed all three ways into customer
                // records. Suffix matching needs at least 9 significant digits
                // though, or a short landline could collide with a mobile.
                const matches = (this.customers || []).filter((c) => {
                    const have = norm(c.phone);

                    if (! have) return false;
                    if (have === want) return true;

                    const n = Math.min(have.length, want.length);

                    return n >= 9 && have.slice(-n) === want.slice(-n);
                });

                if (matches.length === 0) {
                    this.displayLookup = {
                        seq: ++cdLookupSeq,
                        status: 'notfound',
                        phone: want,
                        message: 'We could not find that number. Ask the cashier to sign you up.',
                    };

                    return;
                }

                if (matches.length > 1) {
                    // Two accounts on one number is a data problem, not a
                    // guess to make in front of the customer.
                    this.displayLookup = {
                        seq: ++cdLookupSeq,
                        status: 'notfound',
                        phone: want,
                        message: 'More than one account uses that number — please ask the cashier.',
                    };

                    return;
                }

                // Answered even when it resolves to the customer already on
                // the sale: the keypad is waiting on this frame, and "no
                // change" would leave it spinning.
                this.displayLookup = { seq: ++cdLookupSeq, status: 'found' };
                this.selectCustomer(matches[0].id);
            },

            // Freeze what the thank-you screen needs BEFORE resetCart() wipes
            // every figure it reads. Points come off the ledger the sale just
            // wrote (Pos::loyaltySummaryFor) rather than being recomputed
            // here, so the shopper's screen cannot disagree with their
            // account.
            captureDisplaySale(result, overpay) {
                if (! this.customerDisplayEnabled) return;

                // Change only goes back across the counter when the
                // overpayment is being handed over as cash — the same
                // condition completeSale() sends `overpay_action` under.
                const change = ((this.selectedCustomer && this.overpayAction !== 'cash')
                    ? 0
                    : Math.max(0, Number(overpay) || 0)) + this.exchangeCashBack;

                this.displayDone = {
                    invoice: result?.invoice_number ?? null,
                    total: this.amountPayable,
                    change,
                    savings: this.displaySavings(),
                    earned: Number(result?.loyalty?.earned) || 0,
                    balance: result?.loyalty ? Number(result.loyalty.balance) : null,
                };

                // A cashier may leave the sale-complete modal open. The
                // outward screen must not hold the last shopper's total in
                // front of the next one, so it drops back to the welcome loop
                // on its own.
                clearTimeout(this._displayDoneTimer);
                this._displayDoneTimer = setTimeout(() => { this.displayDone = null; }, 25000);
            },

            // Terminal density is put on <html>, which outlives this
            // component, so it is taken off again when the terminal goes.
            // Nothing but a full page load can reach here today (the panel
            // is not in SPA mode), but the class must not outlast the screen
            // that asked for it if that ever changes.
            destroy() {
                document.documentElement.classList.remove('fi-pos-scaled');

                // The display link outlives nothing: release the reactive
                // effect, stop the heartbeat and tell the second screen the
                // till has gone.
                if (cdEffect) { Alpine.release?.(cdEffect); cdEffect = null; }
                if (cdHeartbeat) { clearInterval(cdHeartbeat); cdHeartbeat = null; }
                clearTimeout(this._displayDoneTimer);
                if (cdChannel) {
                    try { cdChannel.post({ type: 'bye' }); } catch (e) {}
                    cdChannel.close();
                    cdChannel = null;
                }
            },

            // Keeps the newest line in view. Deferred twice: $nextTick gets
            // the row into the DOM, the animation frame gets it laid out, and
            // only then is scrollHeight the height that includes it.
            scrollCartToEnd() {
                this.$nextTick(() => {
                    requestAnimationFrame(() => {
                        const list = this.$refs.cartList;

                        if (! list) {
                            return;
                        }

                        list.scrollTo({ top: list.scrollHeight, behavior: 'smooth' });
                    });
                });
            },

            // ── Keyboard shortcuts: F1 search, F2 last bill, F3 reprint, F4 hold, F5 held, F6 clear, F8 checkout, Esc close ─
            // Keyboard billing has its own, much larger key map (kbOnKeydown()).
            onKeydown(e) {
                // The keypad is modal and takes no keys but Escape: at a
                // touch till the only keyboard is the barcode scanner.
                if (this.pad) {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        this.padCancel();
                    }

                    return;
                }

                // Arrows and Enter in whichever modal is open (modalKeys()).
                if (this.modalKeys(e)) return;

                if (this.keyboardMode) {
                    this.kbOnKeydown(e);
                    return;
                }

                if (this.kbIsModeToggle(e)) {
                    e.preventDefault();
                    this.toggleKeyboardMode();
                    return;
                }

                // The reprint dialog takes its own keys (reprintKeys()).
                if (this.reprintOpen) return;

                // The employee search takes its own keys (empPickerKeys()).
                if (this.empPickerOpen) return;

                // So does changing a finished sale's employees (empEditKeys()).
                if (this.empEditOpen) {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        this.closeEmpEdit();
                    } else if (/^F\d{1,2}$/.test(e.key)) {
                        e.preventDefault();
                    }
                    return;
                }

                // F1 employees, F2 the last bill, F3 reprint a bill, F4 hold,
                // F5 held bills, F6 clear the bill, F8 checkout: the same keys
                // as keyboard billing. F1 starts billing (back to the search
                // bar) where employees are not chosen on sales.
                if (e.key === 'F1' && ! e.shiftKey && ! e.ctrlKey && ! e.altKey && ! e.metaKey) {
                    e.preventDefault();
                    if (e.repeat) return;
                    if (this.retOpen || this.returnApprovalOpen || this.approvalOpen || this.priceChangeApprovalOpen) return;
                    if (this.saleCompleteOpen) this.closeSaleComplete();
                    if (! this.openEmployeePicker()) this.$refs.searchInput?.focus();
                } else if (e.key === 'F2') {
                    e.preventDefault();
                    if (! e.repeat) this.touchRecallLastBill();
                } else if (e.key === 'F3') {
                    e.preventDefault();
                    if (! e.repeat) this.openReprint();
                } else if (e.key === 'F6') {
                    e.preventDefault();
                    if (this.cart.length) this.confirmClearCart = true;
                } else if (e.key === 'F4') {
                    e.preventDefault();
                    this.hold();
                } else if (e.key === 'F5') {
                    e.preventDefault();
                    this.heldOpen = true;
                } else if (e.key === 'F8') {
                    e.preventDefault();
                    // Same conditions as the Checkout button it stands for.
                    if (this.canCheckout && this.cart.length > 0) this.openCheckout();
                } else if (e.key === 'Escape') {
                    // Innermost first: approval dialogs close before
                    // the panels they protect, which close before anything else.
                    if (this.heldDeleteOpen) {
                        this.closeHeldDelete();
                        return;
                    }
                    if (this.exchangeCoverOpen) {
                        this.closeExchangeCover();
                        return;
                    }
                    if (this.voucherEncashOpen) {
                        this.voucherEncashOpen = false;
                        return;
                    }
                    if (this.voucherIssueOpen) {
                        this.closeVoucherIssue();
                        return;
                    }
                    if (this.stockWithdrawalApprovalOpen) {
                        this.closeStockWithdrawalApproval();
                        return;
                    }
                    if (this.cashOutApprovalOpen) {
                        this.closeCashOutApproval();
                        return;
                    }
                    if (this.dayReportApprovalOpen) {
                        this.closeDayReportApproval();
                        return;
                    }
                    if (this.quickProductApprovalOpen) {
                        this.closeQuickProductApproval();
                        return;
                    }
                    if (this.returnApprovalOpen) {
                        this.closeReturnApproval();
                        return;
                    }
                    if (this.approvalOpen) {
                        this.closeApproval();
                        return;
                    }
                    if (this.priceChangeApprovalOpen) {
                        this.closePriceChangeApproval();
                        return;
                    }
                    if (this.retConfirmOpen) {
                        this.closeReturnConfirm();
                        return;
                    }
                    if (this.retOpen) {
                        this.closeReturn();
                        return;
                    }
                    if (this.payEditOpen) {
                        this.closePayEdit();
                        return;
                    }
                    if (this.saleCompleteOpen) {
                        this.closeSaleComplete();
                        return;
                    }
                    this.checkoutOpen = false;
                    this.heldOpen = false;
                    this.closeTillOpen = false;
                    this.withdrawOpen = false;
                    this.confirmResumeId = null;
                    this.confirmDiscardId = null;
                    this.confirmClearCart = false;
                }
            },

            // ── On-screen keypad ─────────────────────────────────────────────
            // Every number field in the touch layout, under a finger, opens
            // this instead of the device's keyboard — which a touch till with a
            // scanner plugged in never shows anyway (see the keypad's markup).
            // A mouse click leaves the field to take typing as always.

            // Opens the keypad for the field `event` came from, when a finger
            // tapped it. False when it was a mouse.
            padTap(event, options) {
                if (! this.touchInput) return false;

                event.preventDefault();
                event.target.blur?.();
                this.openPad(options);

                return true;
            },

            // options: title, hint, value, decimals (2), prefix / suffix, max,
            // modes ([{ key, label, prefix, suffix, decimals, max }], with
            // `mode` the one selected), allowEmpty, removeLabel, and the
            // callbacks done(text, mode) and remove().
            openPad(options) {
                const modes = options.modes ?? null;
                const mode = options.mode ?? null;
                const places = modes?.find((m) => m.key === mode)?.decimals ?? options.decimals ?? 2;

                // Shown as the number it is, to the places this keypad offers.
                let text = (options.value === null || options.value === undefined) ? '' : String(options.value).trim();
                if (text !== '' && Number.isFinite(Number(text))) {
                    text = String(Number(Number(text).toFixed(places)));
                }

                this.pad = {
                    title: options.title ?? '',
                    hint: options.hint ?? '',
                    prefix: options.prefix ?? '',
                    suffix: options.suffix ?? '',
                    decimals: options.decimals ?? 2,
                    max: options.max ?? null,
                    modes,
                    mode,
                    allowEmpty: !! options.allowEmpty,
                    removeLabel: options.removeLabel ?? null,
                    text,
                    // Like a selected field: the first key replaces the value.
                    fresh: true,
                    done: options.done ?? null,
                    remove: options.remove ?? null,
                };
            },

            get padMode() {
                return this.pad?.modes?.find((m) => m.key === this.pad.mode) ?? null;
            },

            get padDecimals() {
                return this.padMode?.decimals ?? this.pad?.decimals ?? 2;
            },

            get padPrefix() {
                return this.padMode?.prefix ?? this.pad?.prefix ?? '';
            },

            get padSuffix() {
                return this.padMode?.suffix ?? this.pad?.suffix ?? '';
            },

            // `text` with one more key pressed: digits, '00' or '.', within
            // `decimals` places and nine whole digits. A key that does not fit
            // leaves the text as it was. Shared with the checkout's own keypad.
            padAppend(text, key, decimals) {
                if (key === '.') {
                    if (! decimals || text.includes('.')) return text;

                    return (text === '' ? '0' : text) + '.';
                }

                const [whole, fraction] = text.split('.');
                if (fraction !== undefined) {
                    return fraction.length + key.length > decimals ? text : text + key;
                }
                if (whole.length + key.length > 9) return text;

                return (whole + key).replace(/^0+(?=\d)/, '');
            },

            padPress(key) {
                const pad = this.pad;
                if (! pad) return;

                if (key === 'clear' || (key === 'back' && pad.fresh)) {
                    pad.text = '';
                } else if (key === 'back') {
                    pad.text = pad.text.slice(0, -1);
                } else {
                    const next = this.padAppend(pad.fresh ? '' : pad.text, key, this.padDecimals);
                    const max = this.padMode?.max ?? pad.max;
                    if (max !== null && max !== undefined && parseFloat(next) > max) return;
                    pad.text = next;
                }

                pad.fresh = false;
            },

            // Rs. or %: the same figure means something else now, so OK applies
            // it even if no key is pressed — and a figure the new mode cannot
            // take (250 as a percentage) is cleared rather than carried over.
            padSetMode(key) {
                const pad = this.pad;
                if (! pad || pad.mode === key) return;

                pad.mode = key;
                const max = this.padMode?.max;
                if (max !== undefined && parseFloat(pad.text) > max) pad.text = '';
                pad.fresh = false;
            },

            // OK. Untouched, it changes nothing — a quantity worked back from
            // an amount is shown rounded, and must not be saved rounded.
            padConfirm() {
                const pad = this.pad;
                if (! pad) return;

                this.pad = null;
                if (pad.fresh) return;

                const text = pad.text.replace(/\.$/, '');
                if (text === '' && ! pad.allowEmpty) return;

                pad.done?.(text, pad.mode);
            },

            padCancel() {
                this.pad = null;
            },

            padRemove() {
                const pad = this.pad;
                this.pad = null;
                pad?.remove?.();
            },

            // ── The fields that open it ──
            padQty(event, line) {
                const unit = line.base_unit?.code || line.base_unit?.name || '';
                const available = Number(line.stock) > 0 ? ' · ' + this.formatQtyWithUnit(line.stock, line.base_unit) + ' available' : '';

                this.padTap(event, {
                    title: line.name,
                    hint: 'Quantity' + available + ' · 0 takes the line off',
                    value: line.quantity,
                    decimals: this.isSerialTracked(line) ? 0 : 3,
                    suffix: unit,
                    done: (text) => this.setQty(line, text),
                });
            },

            padLineAmount(event, line) {
                // setLineAmount() cannot work a quantity back from a zero price.
                if (Number(line.price) <= 0) return;
                if (! this.lineAmountChangesQuantity && ! this.canEditUnitPrice) return;

                this.padTap(event, {
                    title: line.name,
                    hint: this.lineAmountChangesQuantity
                        ? 'Line amount — the quantity is worked out from it'
                        : 'Line amount — the unit price changes; quantity stays fixed',
                    value: this.cents(Number(line.quantity) * Number(line.price)),
                    prefix: 'Rs.',
                    done: (text) => this.setLineAmount(line, text),
                });
            },

            padUnitPrice(event, line) {
                this.padTap(event, {
                    title: line.name,
                    hint: 'Unit price',
                    value: line.price,
                    prefix: 'Rs.',
                    // The same object-with-a-value keyboard billing hands it.
                    done: (text) => this.setUnitPrice(line, { value: text }),
                });
            },

            padUnlisted(event, field, title) {
                this.padTap(event, {
                    title,
                    hint: 'Unlisted item — fill in any three, the fourth is worked out',
                    // The keypad has no % key: a percentage starts it empty,
                    // and an amount typed there replaces the percentage.
                    value: String(this.unlistedText[field] ?? '').trim().endsWith('%') ? '' : this.unlistedText[field],
                    decimals: field === 'quantity' ? 3 : 2,
                    prefix: field === 'quantity' ? '' : 'Rs.',
                    allowEmpty: true,
                    done: (text) => {
                        this.unlistedText[field] = text;
                        this.onUnlistedInput(field);
                    },
                });
            },

            // A plain number held on this component — a till's cash counts, the
            // points to redeem, an unlisted item's VAT. `path` names it, dots
            // and all ('unlisted.vat_rate'). Each of these may be left blank.
            padField(event, path, options = {}) {
                const keys = path.split('.');
                const last = keys.pop();
                const owner = keys.reduce((object, key) => object[key], this);

                this.padTap(event, {
                    prefix: options.money ? 'Rs.' : '',
                    ...options,
                    value: owner[last],
                    allowEmpty: true,
                    done: (text) => { owner[last] = text === '' ? '' : Number(text); },
                });
            },

            // ── Derived values (pure client-side, no round-trip) ────────────
            get departmentOptions() {
                // Use the department options from the server (all departments in the database)
                return [{ id: '__all__', name: 'All' }, ...(this.departments || [])];
            },

            get mainCatOptions() {
                if (! this.department) {
                    // No department selected - show all main categories
                    const cats = [...new Set(window.VellixCatalog.plain(this.products).map((p) => p.main_category).filter(Boolean))].sort();
                    return [{ id: '__all__', name: 'All' }, ...cats.map((c) => ({ id: c, name: c }))];
                }
                // Filter main categories by selected department using the departmentMapping
                const mainCatDeptMap = this.departmentMapping || {};
                const cats = [...new Set(
                    window.VellixCatalog.plain(this.products)
                        .filter((p) => {
                            const mainCatDept = p.main_category_id ? mainCatDeptMap[p.main_category_id] : null;
                            return mainCatDept === this.department;
                        })
                        .map((p) => p.main_category)
                        .filter(Boolean),
                )].sort();
                return [{ id: '__all__', name: 'All' }, ...cats.map((c) => ({ id: c, name: c }))];
            },

            get subCatOptions() {
                // Filter subcategories by selected main category
                const cats = [...new Set(
                    window.VellixCatalog.plain(this.products)
                        .filter((p) => ! this.mainCat || p.main_category === this.mainCat)
                        .map((p) => p.sub_category)
                        .filter(Boolean),
                )].sort();
                return [{ id: '__all__', name: 'All' }, ...cats.map((c) => ({ id: c, name: c }))];
            },

            // The sub categories of a main category, for the quick product
            // builder. Picking a main category here re-filters this list.
            subCategoriesFor(mainCategoryId) {
                if (! mainCategoryId) return [];
                // Search through departments to find the main category
                for (const dept of (this.categoryOptions || [])) {
                    const mainCat = (dept.main_categories || []).find((c) => String(c.id) === String(mainCategoryId));
                    if (mainCat) {
                        return mainCat.sub_categories ?? [];
                    }
                }
                return [];
            },

            // Main categories for unlisted item - filtered by department if selected
            get unlistedMainCategories() {
                if (! this.unlisted.department_id) {
                    // No department selected - show all main categories from all departments
                    const all = [];
                    for (const dept of (this.unlistedCategoryTree || [])) {
                        all.push(...(dept.main_categories || []));
                    }
                    return all;
                }
                // Filter main categories by selected department
                const filtered = [];
                for (const dept of (this.unlistedCategoryTree || [])) {
                    if (String(dept.id) === String(this.unlisted.department_id)) {
                        filtered.push(...(dept.main_categories || []));
                    }
                }
                return filtered;
            },

            // Sub categories for unlisted item - filtered by main category
            get unlistedSubCategories() {
                if (! this.unlisted.main_category_id) return [];
                // Find the main category in the category tree
                for (const dept of (this.unlistedCategoryTree || [])) {
                    const mainCat = (dept.main_categories || []).find((c) => String(c.id) === String(this.unlisted.main_category_id));
                    if (mainCat) {
                        return mainCat.sub_categories || [];
                    }
                }
                return [];
            },



            // The main categories of a department, for the quick product
            // builder. Picking a department here re-filters this list.
            mainCategoriesFor(departmentId) {
                if (! departmentId) return [];
                const dept = (this.categoryOptions || [])
                    .find((c) => String(c.id) === String(departmentId));
                return dept?.main_categories ?? [];
            },

            get filteredProducts() {
                return window.VellixCatalog.filter(this.products, {
                    q: this.search,
                    department: this.department,
                    mainCat: this.mainCat,
                    subCat: this.subCat,
                    barcodeOnly: this.barcodeOnly,
                    departmentMapping: this.departmentMapping,
                });
            },

            // What the grid actually draws. Matching the whole catalogue is
            // cheap; building a card for every match is not, so the grid stops
            // at VellixCatalog.RENDER_LIMIT and says how many it is holding
            // back (see hiddenCount) rather than freezing the terminal.
            get visibleProducts() {
                return window.VellixCatalog.cap(this.filteredProducts);
            },

            get hiddenCount() {
                // One pass, not two: reading visibleProducts here would run the
                // whole filter a second time on every render.
                return Math.max(0, this.filteredProducts.length - window.VellixCatalog.RENDER_LIMIT);
            },

            /**
             * Packaging/add-ons bucketed under their subcategory, in the order
             * the server sent them (already sorted subcategory-then-name).
             * Products filed straight under the category with no subcategory
             * fall into one trailing "Add-ons" bucket rather than vanishing.
             */
            get packagingGroups() {
                const groups = [];
                for (const product of this.packagingProducts || []) {
                    const name = product.sub_category || 'Add-ons';
                    let group = groups.find((g) => g.name === name);
                    if (! group) {
                        group = { name, products: [] };
                        groups.push(group);
                    }
                    group.products.push(product);
                }
                return groups;
            },

            get selectedCustomer() {
                if (! this.customerId) return null;
                return (this.customers || []).find((c) => String(c.id) === String(this.customerId)) ?? null;
            },

cartLineFor(product) {
const lines = this.cart.filter((line) => line.product_id === product.id);
if (! lines.length) return null;
// A product may sit in the cart twice — once per lot — so the
// card badge shows the combined quantity across lots.
return { quantity: lines.reduce((sum, line) => sum + Number(line.quantity), 0) };
},

// Shared product-card contract (filament.pos.product-card): the POS guard
// lives here so the partial itself stays screen-agnostic.
tapProduct(product) {
if (product.quantity > 0 || this.allowNegativeStock) this.addProduct(product);
},

cartQtyFor(product) {
return this.cartLineFor(product)?.quantity ?? 0;
},

            get cartCount() {
                return this.cart.reduce((sum, line) => sum + (Number(line.quantity) || 0), 0);
            },

            isSerialTracked(line) {
                return line.has_serials === true;
            },

            requiresSerial(line) {
                return line.has_serials === true;
            },

            stepFor(line) {
                if (this.isSerialTracked(line)) return 1;
                return line.base_unit?.is_fractional ? 0.1 : 1;
            },

            // Whole cents, the way InvoiceService stores a line (round(x, 2)).
            // The cart is priced here and posted later, possibly minutes
            // later, with the total the cashier quoted — so every step that
            // the server rounds is rounded here too, or a long cart drifts a
            // few cents from the invoice and looks like a price change.
            cents(value) {
                return Math.round((Number(value) + Number.EPSILON) * 100) / 100;
            },

            // Quantity x price, UNROUNDED. InvoiceService takes a line's
            // discount and its net from this figure and rounds each result, so
            // the discount below has to be taken from it too — a percentage of
            // the already-rounded gross can land a cent away.
            lineRaw(line) {
                return (Number(line.quantity) || 0) * (Number(line.price) || 0);
            },

            lineGross(line) {
                return this.cents(this.lineRaw(line));
            },

            lineDiscount(line) {
                const raw = this.lineRaw(line);
                const value = Number(line.discount_value) || 0;
                if (! line.discount_type || value <= 0 || raw <= 0) return 0;
                const amount = line.discount_type === 'percentage' ? raw * (value / 100) : value * (Number(line.quantity) || 0);
                return this.cents(Math.min(Math.max(amount, 0), raw));
            },

            // The automatic deal discount on the line, recomputed client-side
            // from the deal the server attached to the product (same formula
            // as DealService::computeDiscount, fixed = per-unit × quantity).
            // Display only — InvoiceService::create() applies the deal
            // authoritatively at checkout, so the badge and totals can never
            // drift from what actually gets charged.
            lineDealDiscount(line) {
                const raw = this.lineRaw(line);
                const deal = line.deal;
                // A quoted price is already the negotiated one.
                if (! deal || raw <= 0 || line.quotation_item_id) return 0;
                const value = Number(deal.discount_value) || 0;
                if (value <= 0) return 0;
                const amount = deal.discount_type === 'percentage'
                    ? raw * (value / 100)
                    : value * (Number(line.quantity) || 0);
                const maxDeal = Math.max(0, raw - this.lineDiscount(line));
                return this.cents(Math.min(Math.max(amount, 0), maxDeal));
            },

            // round(gross - discount - deal), as InvoiceService::resolveLineTotals().
            lineNet(line) {
                return this.cents(this.lineRaw(line) - this.lineDiscount(line) - this.lineDealDiscount(line));
            },

            lineDiscountAmount(gross, type, value) {
                if (! type || value <= 0 || gross <= 0) return 0;
                const amount = type === 'percentage' ? gross * (value / 100) : value;
                return Math.min(Math.max(amount, 0), gross);
            },

            get grossSubtotal() {
                return this.cart.reduce((sum, line) => sum + this.lineGross(line), 0);
            },

            get lineDiscountTotal() {
                return this.cart.reduce((sum, line) => sum + this.lineDiscount(line), 0);
            },

            get dealDiscountTotal() {
                return this.cart.reduce((sum, line) => sum + this.lineDealDiscount(line), 0);
            },

            // The rule the current cart clears (highest threshold wins, ties →
            // lowest id — same resolution as CartDiscountService::bestRule()).
            get cartRule() {
                // None on a quotation's sale, nor on one selling gift
                // vouchers, as on the server.
                if (this.quotation || this.sellsGiftVoucher) return null;
                const eligible = this.netSubtotal + this.vatTotal;
                if (eligible <= 0) return null;
                const rules = [...(this.cartRules || [])].sort((a, b) => (Number(b.min_cart_value) || 0) - (Number(a.min_cart_value) || 0));
                return rules.find((r) => eligible >= (Number(r.min_cart_value) || 0)) ?? null;
            },

            // The automatic cart-value rule discount ("Spend & Save"),
            // recomputed client-side from the rules the server attached to
            // the page (same lookup, same formula — percentage of the cart
            // or a flat amount, clamped to the cart and the rule's max).
            // Display only — InvoiceService::create() evaluates the rule
            // against the same eligible base (net subtotal + VAT)
            // authoritatively at checkout, so what the cashier sees is
            // exactly what gets charged.
            get cartRuleDiscount() {
                const rule = this.cartRule;
                if (! rule) return 0;
                const eligible = this.netSubtotal + this.vatTotal;
                const value = Number(rule.discount_value) || 0;
                if (value <= 0) return 0;
                const amount = rule.discount_type === 'percentage' ? eligible * (value / 100) : value;
                let discount = Math.min(Math.max(amount, 0), eligible);
                const max = Number(rule.max_discount_amount);
                if (max > 0) discount = Math.min(discount, max);
                return Math.round(discount * 100) / 100;
            },

            // VAT on the NET line (after its own discount and deal), rounded
            // per line — exactly InvoiceService::resolveLineTotals(). Charging
            // it on the gross here overstated the total whenever a line was
            // discounted, and the server then refused the tender as an
            // overpayment.
            get vatTotal() {
                if (! this.vatEnabled) return 0;
                return this.cart.reduce((sum, line) => sum + this.cents(this.cents(this.lineNet(line)) * ((Number(line.vat_rate) || 0) / 100)), 0);
            },

            get netSubtotal() {
                return this.grossSubtotal - this.lineDiscountTotal - this.dealDiscountTotal;
            },

            // Whole cents: this is the figure sent as the sale's discount, and
            // the server adds it straight into the invoice total.
            get invoiceDiscountAmount() {
                return this.cents(this.lineDiscountAmount(this.netSubtotal, this.discountType, this.discountValue));
            },

            get netTotal() {
                return this.cents(Math.max(0, this.grossSubtotal - this.lineDiscountTotal - this.dealDiscountTotal - this.invoiceDiscountAmount - this.cartRuleDiscount + this.vatTotal));
            },

            // Worked out from the voucher's rule against the cart as it is NOW
            // (VoucherService::computeDiscount's sums), so it stays right when
            // the cart changes after the voucher was checked. The server
            // checks the same figure when the sale arrives.
            get voucherDiscount() {
                const v = this.appliedVoucher;
                if (! v) return 0;

                const rule = v.rule;
                if (! rule) return Number(v.discount) || 0;

                const eligible = this.netSubtotal + this.vatTotal;
                if (eligible <= 0 || eligible + 0.0001 < (Number(rule.minimum) || 0)) return 0;

                if (rule.type === 'balance') return Math.min(Number(rule.balance) || 0, eligible);

                let amount = rule.type === 'percentage'
                    ? eligible * ((Number(rule.value) || 0) / 100)
                    : (Number(rule.value) || 0);
                if (rule.maximum !== null && rule.maximum !== undefined) amount = Math.min(amount, Number(rule.maximum));

                return this.cents(Math.min(amount, eligible));
            },

            // A gift voucher is spent in one go: whatever this bill does not
            // use of it is lost, so the cashier is told before completing.
            get giftVoucherForfeit() {
                const rule = this.appliedVoucher?.rule;
                if (! rule?.single_use || rule.type !== 'balance') return 0;

                return this.cents(Math.max(0, (Number(rule.balance) || 0) - this.voucherDiscount));
            },

            get creditNotes() {
                return this.customerContextData.credit_notes ?? [];
            },

            get creditBalance() {
                return Number(this.customerContextData.credit_balance) || 0;
            },

            get loyaltyProgram() {
                return this.customerContextData.loyalty_program ?? null;
            },

            get loyaltyBalance() {
                return Number(this.customerContextData.loyalty_balance) || 0;
            },

            get redeemPointsRequested() {
                return Math.min(Number(this.redeemPointsInput) || 0, this.loyaltyBalance);
            },

            get meetsLoyaltyMinimum() {
                return this.redeemPointsRequested === 0
                    || this.redeemPointsRequested >= (Number(this.loyaltyProgram?.minimum_points_to_redeem) || 0);
            },

            get redeemPoints() {
                return this.meetsLoyaltyMinimum ? this.redeemPointsRequested : 0;
            },

            // The points actually redeemed and what they take off, exactly as
            // InvoiceService works it out: rounded to the cent, capped at what
            // is still owed after the other discounts (the points used shrink
            // to match), and nothing at all below the programme's minimum.
            get loyaltyRedemption() {
                if (! this.loyaltyProgram || this.redeemPoints <= 0) return { points: 0, discount: 0 };

                const rate = Number(this.loyaltyProgram.redemption_rate) || 1;
                let points = this.redeemPoints;
                let discount = this.cents(points / rate);
                const owed = Math.max(0, this.netSubtotal + this.vatTotal - this.invoiceDiscountAmount - this.voucherDiscount - this.cartRuleDiscount);

                if (discount > owed + 0.001) {
                    discount = this.cents(owed);
                    points = this.cents(discount * rate);
                }

                if (points < (Number(this.loyaltyProgram.minimum_points_to_redeem) || 0)) return { points: 0, discount: 0 };

                return { points, discount };
            },

            get loyaltyDiscount() {
                return this.loyaltyRedemption.discount;
            },

            get selectedCreditTotal() {
                return this.creditNotes
                    .filter((cn) => this.selectedCreditNotes.includes(cn.id))
                    .reduce((sum, cn) => sum + Number(cn.amount), 0);
            },

            get creditNotesAmount() {
                return Math.min(this.selectedCreditTotal, Math.max(0, this.netTotal - this.voucherDiscount - this.loyaltyDiscount - this.exchangeCredit), this.creditBalance);
            },

            get creditRemainder() {
                return Math.max(0, this.selectedCreditTotal - this.creditNotesAmount);
            },

            // What the staged exchange takes off the bill: the return amount the
            // server valued it at. Nothing while it can no longer go through.
            get exchangeCredit() {
                if (! this.exchange || this.exchange.error) return 0;

                return this.cents(Number(this.exchange.amount) || 0);
            },

            // Why this bill cannot be paid as it stands, because of its
            // exchange ('' = it can). The replacement has to cover the return
            // amount, unless the rest is given back in cash (exchangeShort).
            get exchangeBlocker() {
                if (! this.exchange) return '';
                if (this.exchange.error) return 'Exchange: ' + this.exchange.error + ' Remove the exchange to sell this bill.';
                if (! this.cart.length) return 'Add the replacement items to the bill.';
                if (this.exchangeShort) {
                    return 'Buy ' + this.money(this.exchangeUncovered) + ' more to cover the ' + this.money(this.exchangeCredit) + ' return amount.';
                }

                return '';
            },

            get amountPayable() {
                return Math.max(0, this.netTotal - this.voucherDiscount - this.loyaltyDiscount - this.creditNotesAmount - this.exchangeCredit);
            },

            get tendered() {
                return this.payments.reduce((sum, p) => sum + (Number(p.amount) || 0), 0);
            },

            get remaining() {
                return Math.max(0, this.amountPayable - this.tendered);
            },

            get overpaid() {
                return Math.max(0, this.tendered - this.amountPayable);
            },

            get enteredAmount() {
                return this.pmAmount ? parseFloat(this.pmAmount) : this.remaining;
            },

            get cashChange() {
                return this.activeMethod === 'cash' && this.pmAmount
                    ? Math.max(0, parseFloat(this.pmAmount) - this.remaining)
                    : 0;
            },

            get missingRequiredCustomField() {
                return this.activeCustomMethod?.fields?.some(
                    (f) => f.required && ! String(this.customFieldValues[f.key] ?? '').trim(),
                ) ?? false;
            },

            get requiresCustomer() {
                return this.remaining > 0.005 || this.creditNotesAmount > 0;
            },

            // Why what is still owing cannot be left on account ('' = it can,
            // or nothing is owing). Master Control → POS → "Allow credit
            // sales" first, then the customer's own "Allow credit purchases"
            // and credit limit (no limit = unlimited). Only a hint for the
            // cashier: the server checks the same rules again at checkout, and
            // decides alone while the customer's figures could not be fetched.
            get creditBlocker() {
                if (this.remaining <= 0.005) return '';

                const owing = this.money(this.remaining);

                if (! this.creditSalesEnabled) {
                    return this.walkinOnly
                        ? 'Take the full ' + this.money(this.amountPayable) + ' — this business does not sell on account.'
                        : 'Credit sales are not allowed — take the full amount (' + owing + ' is still owed).';
                }

                // A walk-in: the "select a customer" line says what to do.
                if (! this.selectedCustomer) return '';

                const credit = this.customerBalancesKnown ? this.customerContextData?.till_credit : null;
                if (! credit) return '';

                const name = this.selectedCustomer.business_name || 'This customer';

                if (! credit.allowed) {
                    return name + ' is not allowed to buy on credit — take the full amount (' + owing + ' is still owed).';
                }

                if (credit.available !== null && this.remaining > Number(credit.available) + 0.005) {
                    return name + ' has ' + this.money(credit.available) + ' of their ' + this.money(credit.limit)
                        + ' credit limit left — take at least ' + this.money(this.remaining - Number(credit.available)) + ' more.';
                }

                return '';
            },

            get canComplete() {
                return ! this.submitting
                    && this.cart.length > 0
                    && (! this.requiresCustomer || !! this.selectedCustomer)
                    && this.meetsLoyaltyMinimum
                    // Short of the return amount, it opens the ways to cover it.
                    && (! this.exchangeBlocker || this.exchangeShort);
            },

            get cartHasIncompleteTracking() {
                return this.cart.some((line) => this.requiresSerial(line) && line.serial_ids.length !== line.quantity);
            },

            money(value) {
                return 'Rs. ' + (Number(value) || 0).toFixed(2);
            },

            formatQty(value) {
                const n = Number(value) || 0;
                return Number.isInteger(n) ? String(n) : n.toFixed(3);
            },

            formatQtyWithUnit(value, unit) {
                const qty = this.formatQty(value);
                const label = unit?.code || unit?.name;
                return label ? qty + ' ' + label : qty;
            },

            timeAgo(iso) {
                const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
                if (minutes < 1) return 'just now';
                if (minutes < 60) return minutes + 'm ago';
                return Math.round(minutes / 60) + 'h ago';
            },

            // ── Cart mutations (client-only) ────────────────────────────────
            // The lot IS the price, so adding a product resolves its sellable
            // lots EVERY time: none → nothing to sell, one → taken silently
            // (growing that lot's line, or creating it), several → the modal
            // asks which consignment to sell from. A product already on the
            // cart is not a guard — the same product may sit on the cart once
            // per lot, at each lot's own price.
            //
            // Resolving them does NOT mean asking the server every time. The
            // page payload already carries each product's sellable-lot count
            // and its front lot (`lot_count` from BatchService::priceRangesFor,
            // `front_lot` from frontLotsPayload), built from the same filters
            // and the same sell order productLots() uses — so for the two
            // outcomes that involve no decision, the answer is already on the
            // client and a round-trip would only re-derive it. Only a genuine
            // choice between lots fetches, which is also the only case where
            // the cashier is about to sit and read the list anyway.
            //
            // That payload is a page-load snapshot, kept current for this
            // terminal's own sales by deductSoldLot(). What it cannot see is
            // another till's sale or a GRN received mid-shift, so on the
            // no-decision paths the server is the backstop rather than the
            // source: InvoiceService reprices from the lot and re-checks the
            // front-lot rule at checkout, so a stale lot is refused, never
            // mis-sold. The barcode path in scanAdd() has always worked this
            // way; this puts the click on the same footing.
            async addProduct(product) {
                if (! product) return;
                if (Number(product.quantity) <= 0 && ! this.allowNegativeStock) {
                    this.notifyOutOfStock(product);
                    return;
                }

                // Non-batch products: single unified pool — bypass lot picker entirely,
                // pull directly from branch stock at the current active price.
                if (product.is_batch_tracked === false) {
                    if (product.front_lot) {
                        this.addLineWithLot(product, product.front_lot);
                        return;
                    }
                    if (product.price_min !== null && Number(product.price_min) > 0) {
                        // Synthetic unified lot when front_lot not yet resolved but price exists.
                        const synthetic = { id: null, sale_price: product.price_min, available_quantity: product.quantity, internal_batch_number: 'UNIFIED', expiry_date: null, manufacture_date: null };
                        this.addLineWithLot(product, synthetic);
                        return;
                    }
                    this.lotPickerRequest++;
                    this.lotPickerLoading = false;
                    this.lotPickerError = 'No price on file — price this product on a GRN.';
                    this.showLotPicker(product, null, []);
                    this.notifyNoPriceOnFile(product);
                    return;
                }

                const lotCount = Number(product.lot_count) || 0;

                if (lotCount === 0) {
                    // No sellable lot on file — most likely no priced lot: the
                    // lot, not the product, is the price source of truth. Say
                    // so instead of silently doing nothing. Bumping the token
                    // stops an in-flight fetch from filling this modal in.
                    this.lotPickerRequest++;
                    this.lotPickerLoading = false;
                    this.lotPickerError = 'No price on file — price this product on a GRN.';
                    this.showLotPicker(product, null, []);
                    this.notifyNoPriceOnFile(product);
                    return;
                }

                if (lotCount === 1 && product.front_lot) {
                    // Exactly one sellable lot ⇒ the front lot IS that lot,
                    // and it carries every field addLineWithLot() reads.
                    this.addLineWithLot(product, product.front_lot);
                    return;
                }

                // Several lots: open the modal on the click, then fill it in.
                // This is the path EVERY scan or click of such a product takes,
                // the second one included: a product already on the cart is
                // not a reason to skip the question, because the same sale may
                // take some units from one lot and some from another.
                const token = ++this.lotPickerRequest;
                this.lotPickerLoading = true;
                this.lotPickerError = '';
                this.showLotPicker(product, null, []);
                try {
                    const groups = await $wire.productLots(product.id, this.selectedBranchId);
                    // Superseded by a newer click, or the cashier closed the
                    // modal — drop the response rather than reopening on them.
                    if (token !== this.lotPickerRequest) return;
                    // On this path the fetch, not the snapshot, decides: the
                    // count that sent us here may have shrunk since page load,
                    // so handle the none/one outcomes again. What each lot has
                    // LEFT to take is worked out here, not read off the server:
                    // see prepareLotGroups().
                    const prepared = this.prepareLotGroups(groups, null);
                    if (! prepared.rawCount) {
                        this.lotPickerGroups = [];
                        this.lotPickerError = 'No price on file — price this product on a GRN.';
                        this.notifyNoPriceOnFile(product);
                        return;
                    }
                    if (prepared.shelfCount === 1) {
                        // One lot with stock left: there is no choice to make
                        // (a lot sold out an instant ago is not on the list at
                        // all, so it can never be the one picked here).
                        this.closeLotPicker();
                        this.addLineWithLot(product, prepared.lots[0]);
                        return;
                    }
                    this.lotPickerRaw = groups;
                    this.lotPickerLegacy = { total: prepared.legacyTotal, hidden: prepared.legacyHidden };
                    this.lotPickerTotal = { qty: prepared.shelfQty, lots: prepared.stockedCount };
                    this.lotPickerGroups = prepared.groups;
                    this.lotPickerEmpty = this.lotPickerEmptyText(prepared);
                } catch (e) {
                    // A rejected lookup (dropped connection, 409, server error)
                    // must not fall through to the empty state — "no sellable
                    // lot" would tell the cashier this stock cannot be sold and
                    // send a customer away over a network blip.
                    if (token !== this.lotPickerRequest) return;
                    this.lotPickerGroups = [];
                    this.lotPickerError = 'Could not load lots — check the connection and try again.';
                } finally {
                    if (token === this.lotPickerRequest) this.lotPickerLoading = false;
                }
            },

            // A scan or click that cannot add anything because the cart line
            // already holds everything its lot has, unless negative-stock
            // sales are enabled for this tenant.
            notifyLotFull(line) {
                const where = line.is_batch_tracked === false ? 'stock' : this.lotNumber(line);
                new FilamentNotification()
                    .title('No more to add')
                    .body(`All ${this.formatQty(line.stock)} of "${line.name}" available (${where}) are already on this sale.`)
                    .warning()
                    .send();
            },

            // A scan of a product with nothing left to sell: its price is still
            // what the customer is asking for, so it is said with the refusal.
            notifyOutOfStock(product) {
                new FilamentNotification()
                    .title('Out of stock')
                    .body(`"${product.name}" has no stock at this branch.${this.knownPriceText(product)}`)
                    .warning()
                    .send();
            },

            // One wording for "this product cannot be sold because no lot
            // carries a price", shared by the click and the barcode paths.
            notifyNoPriceOnFile(product) {
                new FilamentNotification()
                    .title(this.knownPrice(product) ? 'Cannot be sold yet' : 'No price on file')
                    .body((this.allowNegativeStock
                        ? `"${product.name}" has no sellable lot with a price. Give it a Selling Price in the Item Master, or receive and price it on a GRN.`
                        : `"${product.name}" has no sellable lot with a price. Receive and price it on a GRN before it can be sold.`)
                        + this.knownPriceText(product))
                    .danger()
                    .send();
            },

            // Creates or mutates a cart line for a chosen lot: the client
            // prices it from the lot for display only — InvoiceService
            // reprices authoritatively from the lot at checkout. One line per
            // (product, lot): picking a lot already on the cart grows that
            // line (up to the lot's stock), picking a different lot adds a
            // new line. A tenant that permits negative stock can keep adding
            // past the lot's displayed on-hand quantity.
            addLineWithLot(product, lot, targetLine) {
                const serialTracked = !! product.has_serials;
                // Lots remain receiving/audit detail when batch tracking is
                // off. A transfer can therefore coexist with an older lot at
                // the destination; cap this line against the branch's unified
                // balance, never the one lot that supplied its current price.
                const availableStock = product.is_batch_tracked === false
                    ? Number(product.quantity) || 0
                    : Number(lot.available_quantity) || 0;
                const lotMeta = {
                    batch_id: lot.id,
                    price: Number(lot.sale_price) || 0,
                    _base_price: Number(lot.sale_price) || 0,
                    cost_price: lot.cost_price ?? null,
                    limit_price: lot.limit_price ?? null,
                    max_discount: lot.max_discount ?? null,
                    price_override: false,
                    stock: availableStock,
                    _lot_number: lot.internal_batch_number,
                    _new_lot: !! lot.is_new,
                    _lot_expiry: lot.expiry_date ?? null,
                    _lot_avail: Number(lot.available_quantity) || 0,
                };
                if (targetLine) {
                    // The lot being switched TO may already be on the sale as a
                    // line of its own. Two lines on one lot would each be capped
                    // against the lot's whole stock and together oversell it, so
                    // this line folds into that one instead.
                    const sameLot = product.is_batch_tracked === false
                        ? null
                        : this.cart.find((l) => l.key !== targetLine.key && l.product_id === product.id && l.batch_id === lot.id) ?? null;
                    if (sameLot) {
                        sameLot.quantity = this.allowNegativeStock
                            ? Number(sameLot.quantity) + (Number(targetLine.quantity) || 1)
                            : Math.min(Number(sameLot.quantity) + (Number(targetLine.quantity) || 1), availableStock || Infinity);
                        if (serialTracked) {
                            sameLot.serial_ids = [];
                            this.loadSerials(sameLot);
                        }
                        this.removeItem(targetLine);
                        return;
                    }
                    if (! targetLine.quotation_item_id) this.followAutoDiscount(targetLine, product, lot);
                    Object.assign(targetLine, lotMeta);
                    // Another lot, the same quoted price (PosCheckoutService).
                    if (targetLine.quotation_item_id) {
                        targetLine.price = Number(targetLine.quoted_price) || 0;
                        targetLine._base_price = targetLine.price;
                    }
                    targetLine.quantity = this.allowNegativeStock
                        ? (Number(targetLine.quantity) || 1)
                        : Math.min(Number(targetLine.quantity) || 1, targetLine.stock);
                    if (targetLine.quantity <= 0) {
                        this.removeItem(targetLine);
                        return;
                    }
                    if (serialTracked) {
                        targetLine.serial_ids = [];
                        this.loadSerials(targetLine);
                    }
                    return;
                }
                const existing = this.cart.find((line) => line.product_id === product.id && line.batch_id === lot.id) ?? null;
                if (existing) {
                    const grown = this.allowNegativeStock
                        ? Number(existing.quantity) + 1
                        : Math.min(Number(existing.quantity) + 1, existing.stock || Number(product.quantity) || 1);
                    // Already holding everything the lot has: say so, instead of
                    // a scan that appears to do nothing at all.
                    if (grown <= Number(existing.quantity)) {
                        this.notifyLotFull(existing);
                        return;
                    }
                    existing.quantity = grown;
                    if (serialTracked) {
                        existing.serial_ids = [];
                        this.loadSerials(existing);
                    }
                    this.scrollCartToEnd();
                    return;
                }
                const line = {
                    key: 'p' + product.id + '-' + Date.now(),
                    product_id: product.id,
                    bundle_id: null,
                    name: product.name,
                    code: product.sku ?? null,
                    vat_rate: Number(product.vat_rate) || 0,
                    // A lot holding less than one whole unit (0.4 kg left)
                    // can only start as what it has.
                    quantity: availableStock > 0 ? Math.min(1, availableStock) : 1,
                    discount_type: null,
                    discount_value: 0,
                    serial_ids: [],
                    has_serials: !! (product.has_serials ?? false),
                    base_unit: product.base_unit ?? null,
                    deal: product.deal ?? null,
                    is_batch_tracked: product.is_batch_tracked ?? true,
                    ...lotMeta,
                    // Rung up with its Max. Cashier Discount already off.
                    ...this.autoDiscount(product, lot),
                };
                this.cart.push(line);
                if (serialTracked) this.loadSerials(line);
            },

            setUnitPrice(line, input) {
                if (line.gift_voucher_code) return;
                const raw = String(input.value ?? '').trim();
                const price = Number(raw);
                if (! /^\d+(\.\d{1,2})?$/.test(raw) || ! Number.isFinite(price) || price < 0.01 || price > 99999999.99) {
                    input.value = line.price;
                    new FilamentNotification().title('Enter a unit price above zero with at most two decimals.').warning().send();
                    return;
                }

                if (this.approvalNeeded?.pos_price_change && ! line._price_change_approved) {
                    this.beginPriceChangeApproval(line, price, 'open_dialog');
                    input.value = line.price;
                    return;
                }

                // Don't apply silently: ask where the price change should go.
                this.openPriceChangeEditor(line, price);
                input.value = price.toFixed(2);
            },

            openPriceChangeEditor(line, price) {
                this.priceChangeLine = line;
                this.priceChangeNewPrice = price;
                this.priceChangeMode = 'sale';
                this.priceChangeSelectedBatches = [];
                this.priceChangeOpen = true;
                this.priceChangeKeyboardTyping = false;
            },

            // Apply the price change the cashier chose: current batch only,
            // selected batches from the full lot list, or a brand-new batch
            // created on the spot with opening stock.
            applyPriceChange() {
                const line = this.priceChangeLine;
                const price = Number(this.priceChangeNewPrice);

                if (! line || ! Number.isFinite(price)) {
                    this.closePriceChange();
                    return;
                }

                if (! Number.isFinite(Number(line._base_price))) line._base_price = Number(line.price);

                if (this.priceChangeMode === 'sale') {
                    // This sale only: the line sells at the new price, checkout leaves the batch's own price alone.
                    this.closePriceChange(true);
                    this.applyLinePrice(line, price);
                    line.price_sale_only = true;
                    return;
                }

                line.price_sale_only = false;

                if (this.priceChangeMode === 'current') {
                    // Just this line's batch: override the line price, the
                    // checkout writes it to this batch's sale_price. A price
                    // below what the cashier may give waits for a code.
                    this.closePriceChange(true);
                    this.applyLinePrice(line, price);
                    return;
                }

                if (this.priceChangeMode === 'select') {
                    // Pick which batch to re-price: open the lot picker so the
                    // cashier can select any of the available matches.
                    const product = window.VellixCatalog.byId(this.products, line.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);
                    if (! product) {
                        this.closePriceChange();
                        return;
                    }
                    this.closePriceChange(true);
                    this.priceChangeSelectPrice = price;
                    this.openLotPicker(line.product_id, line);
                    return;
                }

                if (this.priceChangeMode === 'new') {
                    // Quickly create a small batch with opening stock for this
                    // product, then apply the price to it.
                    const product = window.VellixCatalog.byId(this.products, line.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);
                    if (! product) {
                        this.closePriceChange();
                        return;
                    }
                    this.closePriceChange(true);
                    this.priceChangePendingPrice = price;
                    this.priceChangePendingLine = line;
                    this.openQuickBatch(product, price);
                    return;
                }

                this.closePriceChange();
            },

            closePriceChange(preserveApproval = false) {
                if (! preserveApproval && this.priceChangeLine) {
                    delete this.priceChangeLine._price_change_approved;
                }
                this.priceChangeOpen = false;
                this.priceChangeLine = null;
                this.priceChangeNewPrice = 0;
                this.priceChangeMode = 'sale';
                this.priceChangeSelectedBatches = [];
                this.priceChangePendingPrice = null;
                this.priceChangePendingLine = null;
                this.priceChangeSelectPrice = null;
            },

            // ── Quick batch creation from the till ─────────────────────────
            // The price is the one just typed on the line (`price`), so the
            // dialog never asks for it again. A workspace that sells into minus
            // stock has no use for opening stock either: the batch is made empty,
            // at once, and the sale takes it below zero.
            openQuickBatch(product, price) {
                this.quickBatchProduct = product;
                this.quickBatchQuantity = '';
                this.quickBatchPrice = price ?? '';
                this.quickBatchNotes = '';

                if (this.allowNegativeStock && price != null) {
                    this.quickBatchQuantity = '0';
                    this.saveQuickBatch(true);
                    return;
                }

                this.quickBatchOpen = true;
                if (! this.touchInput) this.$nextTick(() => this.$refs.quickBatchQty?.focus());
            },

            // `silent`: no dialog was shown, so a failure must also put the
            // pending price change away, not leave it waiting for a dialog.
            async saveQuickBatch(silent = false) {
                const product = this.quickBatchProduct;
                if (! product) return;

                const quantity = Number(this.quickBatchQuantity);
                const price = Number(this.quickBatchPrice);
                // Minus-stock workspaces may open a batch empty; others need stock to open it with.
                if (! Number.isFinite(quantity) || (this.allowNegativeStock ? quantity < 0 : quantity <= 0)) {
                    new FilamentNotification().title('Enter opening stock above zero.').warning().send();
                    if (silent) this.closeQuickBatch();
                    return;
                }
                if (! Number.isFinite(price) || price < 0.01) {
                    new FilamentNotification().title('Enter a selling price above zero.').warning().send();
                    if (silent) this.closeQuickBatch();
                    return;
                }

                const branchId = this.selectedBranchId;
                if (! branchId) {
                    new FilamentNotification().title('Select a branch first.').danger().send();
                    if (silent) this.closeQuickBatch();
                    return;
                }

                try {
                    const result = await $wire.createBatch({
                        product_id: product.id,
                        quantity: quantity,
                        sale_price: price,
                        notes: this.quickBatchNotes || null,
                        ...(this.priceChangePendingLine?.price_approval_password
                            ? { price_approval_password: this.priceChangePendingLine.price_approval_password }
                            : {}),
                    });

                    if (! result?.ok) {
                        new FilamentNotification()
                            .title('Batch could not be created')
                            .body((result?.errors ?? ['Unknown error.']).join(' '))
                            .danger()
                            .send();
                        if (silent) this.closeQuickBatch();
                        return;
                    }

                    const batch = result.batch;
                    this.quickBatchOpen = false;
                    this.quickBatchProduct = null;

                    // If a price change was pending, apply it to this new batch.
                    const pendingLine = this.priceChangePendingLine;
                    const pendingPrice = this.priceChangePendingPrice;
                    this.priceChangePendingLine = null;
                    this.priceChangePendingPrice = null;

                    if (pendingLine && Number.isFinite(pendingPrice)) {
                        // Add a fresh line from the new batch at the new price.
                        const lot = {
                            id: batch.id,
                            sale_price: batch.sale_price,
                            limit_price: batch.limit_price ?? null,
                            available_quantity: batch.available_quantity,
                            internal_batch_number: batch.internal_batch_number,
                            expiry_date: batch.expiry_date,
                        };
                        this.addLineWithLot(product, lot, pendingLine);
                        this.applyLinePrice(pendingLine, pendingPrice);
                        delete pendingLine._price_change_approved;
                    }

                    new FilamentNotification()
                        .title(quantity > 0 ? 'Batch created with opening stock.' : 'New batch created.')
                        .body(quantity > 0
                            ? `"${product.name}" — ${this.formatQty(quantity)} at ${this.money(price)}.`
                            : `"${product.name}" at ${this.money(price)}, with no stock: this sale takes it below zero.`)
                        .success()
                        .send();

                } catch (e) {
                    new FilamentNotification()
                        .title('Batch creation failed')
                        .body('Check the connection and try again.')
                        .danger()
                        .send();
                    if (silent) this.closeQuickBatch();
                }
            },

            // Cancelling the dialog cancels the price change that led to it.
            closeQuickBatch() {
                if (this.priceChangePendingLine) delete this.priceChangePendingLine._price_change_approved;
                this.quickBatchOpen = false;
                this.quickBatchProduct = null;
                this.quickBatchQuantity = '';
                this.quickBatchPrice = '';
                this.quickBatchNotes = '';
                this.priceChangePendingPrice = null;
                this.priceChangePendingLine = null;
            },

            // ── Quick product creation from the till ───────────────────────
            openQuickProduct() {
                // No prompt unless the business uses approval passwords, and never
                // for whoever manages them (ApprovalPasswords::asks()).
                if (! this.approvalNeeded?.pos_quick_product) {
                    this.openQuickProductForm();
                    return;
                }

                // Ask for Administrator approval first
                this.quickProductApprovalOpen = true;
                this.quickProductApprovalCode = '';
                this.quickProductApprovalError = '';
                this.$nextTick(() => this.$refs.quickProductApprovalInput?.focus());
            },

            closeQuickProductApproval() {
                this.quickProductApprovalOpen = false;
                this.quickProductApprovalCode = '';
                this.quickProductApprovalError = '';
            },

            async submitQuickProductApproval() {
                if (this.quickProductApprovalBusy) return;

                const code = String(this.quickProductApprovalCode ?? '').trim();
                if (code === '') {
                    this.quickProductApprovalError = 'Enter the Administrator password.';
                    return;
                }

                this.quickProductApprovalBusy = true;
                this.quickProductApprovalError = '';

                try {
                    const result = await $wire.verifyQuickProductApproval(code);
                    if (! result?.ok) {
                        this.quickProductApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.quickProductApprovalBusy = false;
                        return;
                    }

                    // Password verified - open the quick product form
                    this.quickProductApprovalOpen = false;
                    this.quickProductApprovalCode = '';
                    this.quickProductApprovalError = '';
                    this.quickProductApprovalBusy = false;

                    this.openQuickProductForm();
                } catch (_) {
                    this.quickProductApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.quickProductApprovalBusy = false;
                }
            },

            closeQuickProductApproval() {
                this.quickProductApprovalOpen = false;
                this.quickProductApprovalCode = '';
                this.quickProductApprovalError = '';
            },

            async submitQuickProductApproval() {
                if (this.quickProductApprovalBusy) return;

                const code = String(this.quickProductApprovalCode ?? '').trim();
                if (code === '') {
                    this.quickProductApprovalError = 'Enter the Administrator password.';
                    return;
                }

                this.quickProductApprovalBusy = true;
                this.quickProductApprovalError = '';

                try {
                    const result = await $wire.verifyQuickProductApproval(code);
                    if (! result?.ok) {
                        this.quickProductApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.quickProductApprovalBusy = false;
                        return;
                    }

                    // Password verified - open the quick product form
                    this.quickProductApprovalOpen = false;
                    this.quickProductApprovalCode = '';
                    this.quickProductApprovalError = '';
                    this.quickProductApprovalBusy = false;

                    this.openQuickProductForm();
                } catch (_) {
                    this.quickProductApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.quickProductApprovalBusy = false;
                }
            },

            openQuickProductForm() {
                this.quickProductName = '';
                this.quickProductDepartmentId = '';
                this.quickProductDepartmentName = '';
                this.quickProductMainCategoryId = '';
                this.quickProductMainCategoryName = '';
                this.quickProductSubCategoryId = '';
                this.quickProductSubCategoryName = '';
                this.quickProductUnitId = '';
                this.quickProductQuantity = '';
                this.quickProductPrice = '';
                this.quickProductVatRate = '';
                this.quickProductBarcode = '';
                this.quickProductSku = '';
                this.quickProductNotes = '';
                this.quickProductOpen = true;
                if (! this.touchInput) this.$nextTick(() => this.$refs.quickProductName?.focus());
            },

            async saveQuickProduct() {
                const name = this.quickProductName.trim();
                if (! name) {
                    new FilamentNotification().title('Enter a product name.').warning().send();
                    return;
                }

                const departmentId = this.quickProductDepartmentId || null;
                const departmentName = this.quickProductDepartmentName.trim() || null;
                if (! departmentId && ! departmentName) {
                    new FilamentNotification().title('Select or create a department.').warning().send();
                    return;
                }

                const mainCategoryId = this.quickProductMainCategoryId || null;
                const mainCategoryName = this.quickProductMainCategoryName.trim() || null;
                if (! mainCategoryId && ! mainCategoryName) {
                    new FilamentNotification().title('Select or create a main category.').warning().send();
                    return;
                }

                const subCategoryId = this.quickProductSubCategoryId || null;
                const subCategoryName = this.quickProductSubCategoryName.trim() || null;

                const quantity = Number(this.quickProductQuantity);
                const price = Number(this.quickProductPrice);
                if (! Number.isFinite(quantity) || quantity <= 0) {
                    new FilamentNotification().title('Opening stock is required — enter a quantity above zero.').warning().send();
                    return;
                }
                if (! Number.isFinite(price) || price < 0.01) {
                    new FilamentNotification().title('Enter a selling price above zero.').warning().send();
                    return;
                }

                const branchId = this.selectedBranchId;
                if (! branchId) {
                    new FilamentNotification().title('Select a branch first.').danger().send();
                    return;
                }

                try {
                    const result = await $wire.createProduct({
                        name: name,
                        department_id: departmentId,
                        department_name: departmentName,
                        main_category_id: mainCategoryId,
                        main_category_name: mainCategoryName,
                        sub_category_id: subCategoryId,
                        sub_category_name: subCategoryName || null,
                        unit_id: this.quickProductUnitId || null,
                        quantity: quantity,
                        sale_price: price,
                        vat_rate: this.quickProductVatRate ? Number(this.quickProductVatRate) : null,
                        notes: this.quickProductNotes || null,
                        barcode: this.quickProductBarcode || null,
                        sku: this.quickProductSku || null,
                    });

                    if (! result?.ok) {
                        new FilamentNotification()
                            .title('Product could not be created')
                            .body((result?.errors ?? ['Unknown error.']).join(' '))
                            .danger()
                            .send();
                        return;
                    }

                    const created = result.product;
                    const batch = result.batch;
                    this.quickProductOpen = false;

                    // Refresh the product catalogue so the new product shows in
                    // the grid, then add a line from the new batch.
                    const newProduct = {
                        id: created.id,
                        name: created.name,
                        sku: created.sku,
                        barcode: created.barcode,
                        price_min: batch.sale_price,
                        price_max: batch.sale_price,
                        lot_count: 1,
                        is_batch_tracked: created.is_batch_tracked,
                        vat_rate: created.vat_rate,
                        image_url: null,
                        main_category_id: created.main_category_id,
                        main_category: created.main_category,
                        sub_category: created.sub_category,
                        quantity: batch.available_quantity,
                        base_unit: created.base_unit,
                        front_lot: {
                            id: batch.id,
                            internal_batch_number: batch.internal_batch_number,
                            sale_price: batch.sale_price,
                            limit_price: batch.limit_price ?? null,
                            expiry_date: batch.expiry_date,
                            available_quantity: batch.available_quantity,
                        },
                    };

                    // Index it so lookups and the grid can find it.
                    window.VellixCatalog.index([newProduct]);
                    if (! (this.products || []).some((p) => p.id === newProduct.id)) {
                        this.products.push(newProduct);
                    }

                    this.addLineWithLot(newProduct, batch.front_lot);

                    new FilamentNotification()
                        .title('Product created with opening stock.')
                        .body(`"${created.name}" — ${this.formatQty(quantity)} at ${this.money(price)}.`)
                        .success()
                        .send();

                } catch (e) {
                    new FilamentNotification()
                        .title('Product creation failed')
                        .body('Check the connection and try again.')
                        .danger()
                        .send();
                }
            },

            closeQuickProduct() {
                this.quickProductOpen = false;
                this.quickProductName = '';
                this.quickProductDepartmentId = '';
                this.quickProductDepartmentName = '';
                this.quickProductMainCategoryId = '';
                this.quickProductMainCategoryName = '';
                this.quickProductSubCategoryId = '';
                this.quickProductSubCategoryName = '';
                this.quickProductUnitId = '';
                this.quickProductQuantity = '';
                this.quickProductPrice = '';
                this.quickProductVatRate = '';
                this.quickProductBarcode = '';
                this.quickProductSku = '';
                this.quickProductNotes = '';
            },

            // Enter in the search box, driven by a barcode scanner (scan →
            // Enter, same as a keyboard) or a cashier who just typed the full
            // SKU/barcode. Clears the box first so the next scan starts from a
            // full product list again, then hands off to handleScan() — the
            // same entry point the page-wide scan listener uses (see
            // resources/views/filament/partials/scan-capture-script.blade.php),
            // so a scan works identically whether or not this box has focus.
            async scanAdd() {
                const q = this.search.trim();
                this.search = '';
                if (q) await this.handleScan(q);
            },

            // The one place a scanned (or typed-then-Enter'd) code becomes a
            // cart line.
            //
            // Exact code match wins over an ambiguous text search; otherwise
            // the scan does nothing rather than guessing, unless the current
            // filter has already narrowed to exactly one product.
            //
            // A product match — whether it has one active lot or several — is
            // handed to addProduct(), the SAME path a manual card click takes.
            // A scan used to skip the lot picker and take the front lot
            // silently; it no longer does: which consignment gets sold is
            // always the cashier's call, never the scanner's. addProduct()
            // already adds straight through when there is only one lot to
            // choose from, so a single-lot product is no slower than before.
            async handleScan(code) {
                if (this.waitsForCatalog(() => this.handleScan(code))) return;

                // A label the shop printed itself outranks everything: it is
                // not a product identifier at all, it is a whole cart line —
                // product, lot, serial and quantity, decided when the label was
                // made. Checked first and by prefix, so an ordinary SKU/barcode
                // scan never pays for the lookup.
                if (await this.scanPrintedLabel(code)) return;

                // An unlisted item code ('*1') opens the builder filled in
                // from it. Before the catalogue: a code is set up on purpose
                // in the master, so it wins over a product with the same SKU.
                if (this.openUnlistedCode(code)) return;

                const q = code.trim().toLowerCase();
                if (! q) return;

                // In barcode-only mode a SKU is not a match: the mode exists so
                // a code means a code.
                const exact = window.VellixCatalog.exact(this.products, q, this.barcodeOnly);
                let target = exact || (this.filteredProducts.length === 1 ? this.filteredProducts[0] : null);

                // Nothing in the catalogue this terminal is holding. Ask the
                // server, which seeks the unique (tenant, barcode) index
                // directly: a product added or re-barcoded at another till
                // since this page loaded resolves here instead of the scan
                // silently doing nothing.
                if (! target) target = await this.lookupBarcode(q);
                if (! target) return;

                await this.addProduct(target);
            },

            // The barcode-only lookup: one indexed seek on the server for a
            // code the in-memory catalogue does not have. Costs the same on a
            // catalogue of 200 products or 200,000, because it never loads one.
            // The row it returns is the identical card shape the grid already
            // renders, so it is folded into the catalogue and then added by the
            // ordinary path.
            async lookupBarcode(code) {
                try {
                    const result = await $wire.lookupBarcode(code, this.branchId ?? null);
                    const product = result?.product ?? null;
                    if (! product) return null;

                    window.VellixCatalog.index([product]);

                    // Keep it, so a re-scan of the same code is instant and the
                    // card can be tapped again without another round-trip.
                    if (! (this.products || []).some((p) => p.id === product.id)) {
                        this.products.push(product);
                    }

                    return product;
                } catch (e) {
                    return null;
                }
            },

            // A scan of one of our own printed labels. Returns true when the
            // scan was handled here (whether it added a line or was refused),
            // so scanAdd() knows not to also try it as a product code.
            //
            // The prefix test is what keeps ordinary scanning free: only codes
            // in the label namespace ever reach the server, so a supplier
            // barcode is still matched entirely on the client.
            async scanPrintedLabel(code) {
                const prefix = this.labelPrefix || '';
                if (! prefix || ! code.toUpperCase().startsWith(prefix.toUpperCase())) return false;

                this.search = '';

                let result;
                try {
                    result = await $wire.resolveScan(code, this.selectedBranchId);
                } catch (e) {
                    // Same rule as the lot picker's failed fetch: a network
                    // blip must not read as "this label is invalid" and send a
                    // customer away.
                    new FilamentNotification()
                        .title('Could not read that label')
                        .body('Check the connection and scan again.')
                        .danger()
                        .send();

                    return true;
                }

                if (! result?.ok) {
                    new FilamentNotification()
                        .title('Label not usable')
                        .body(result?.message ?? 'That label could not be resolved.')
                        .danger()
                        .send();

                    return true;
                }

                // Everything from here on is local cart bookkeeping, not a
                // network call — but it must not fail silently either. An
                // uncaught throw here would otherwise reject scanPrintedLabel's
                // own promise with nothing awaiting it (this runs unawaited
                // from the page-wide scan listener), so the resolved label
                // would vanish with no sign anything happened at all, exactly
                // as if the scan had never been recognised.
                try {
                    this.addLabelLine(result);
                } catch (e) {
                    console.error('addLabelLine failed for a resolved label scan:', e, result);
                    new FilamentNotification()
                        .title('Could not add that label to the cart')
                        .body('The label read fine but something went wrong adding it — please add the product manually and report this.')
                        .danger()
                        .send();
                }

                return true;
            },

            // Puts a resolved label straight on the cart. Everything a manual
            // add would stop to ask is already decided, so nothing here opens a
            // modal: the lot came with the label, the serial came with the
            // label, and the quantity is whatever that label stands for (a
            // 250 g label scanned twice is half a kilo).
            addLabelLine(label) {
                const product = window.VellixCatalog.byId(this.products, label.product_id)
                    ?? window.VellixCatalog.byId(this.packagingProducts, label.product_id) ?? null;
                const lot = label.lot;
                const stock = Number(lot.available_quantity) || 0;
                const serialIds = label.serial_ids ?? [];
                const serialTracked = serialIds.length > 0 || !! product?.has_serials;

                const existing = this.cart.find(
                    (line) => line.product_id === label.product_id && line.batch_id === lot.id,
                ) ?? null;

                if (existing) {
                    if (serialIds.length) {
                        // One label, one physical item: scanning a second
                        // serial off the same lot grows the same line, and the
                        // quantity is simply how many serials are on it.
                        const merged = [...new Set([...existing.serial_ids, ...serialIds])];
                        existing.serial_ids = merged;
                        existing.quantity = merged.length;
                    } else {
                        existing.quantity = Math.min(
                            Math.round((Number(existing.quantity) + Number(label.quantity)) * 10000) / 10000,
                            stock > 0 ? stock : Infinity,
                        );
                    }

                    this.scrollCartToEnd();
                    return;
                }

                this.cart.push({
                    key: 'p' + label.product_id + '-' + Date.now(),
                    product_id: label.product_id,
                    bundle_id: null,
                    name: product?.name ?? label.product_name,
                    code: product?.sku ?? null,
                    vat_rate: Number(product?.vat_rate) || 0,
                    quantity: serialIds.length ? serialIds.length : Number(label.quantity) || 1,
                    discount_type: null,
                    discount_value: 0,
                    serial_ids: serialIds,
                    has_serials: serialTracked,
                    base_unit: product?.base_unit ?? null,
                    deal: product?.deal ?? null,
                    is_batch_tracked: product?.is_batch_tracked ?? true,
                    batch_id: lot.id,
                    price: Number(lot.sale_price) || 0,
                    _base_price: Number(lot.sale_price) || 0,
                    limit_price: lot.limit_price ?? null,
                    max_discount: lot.max_discount ?? null,
                    stock,
                    _lot_number: lot.internal_batch_number,
                    _lot_expiry: lot.expiry_date ?? null,
                    _lot_avail: stock,
                    // Rung up with its Max. Cashier Discount already off.
                    ...this.autoDiscount(product, lot),
                });
            },

            // ── Unlisted items ───────────────────────────────────
            // A line for goods that are on the counter but not in the system.
            // No product, no lot, no serials, no stock — see
            // PosSettings::unlistedItemsEnabled() and the 2026_09_06 migration.
            // The arithmetic lives in window.VellixUnlisted so this terminal,
            // the order desk and the order edit grid cannot drift apart.

            unlistedCount() {
                return this.cart.filter((line) => line.is_unlisted && ! line.gift_voucher_code).length;
            },

            // ── Unlisted item codes ─────────────────────────────
            // '*1', '*2', '2' … set up in Master Data → Unlisted Item Codes.
            // Each names a kind of uncatalogued goods once - its name, unit,
            // categories and usual price - so ringing it up is the code, Enter,
            // then the quantity and the price of this sale. The line is still
            // an ordinary unlisted one (no product, no stock); it only
            // remembers its code, for the Unlisted Item Sales report.

            // The code `text` names, or null. Matched whole and without regard
            // to case: '*1' is a code, '*12' is not '*1'.
            findUnlistedCode(text) {
                const typed = String(text ?? '').trim().toUpperCase();
                if (! typed) return null;

                return (this.unlistedCodes || []).find((c) => String(c.code).toUpperCase() === typed) ?? null;
            },

            // Enter on a code in the search box (or the page-wide scanner).
            // True when it was one - a lone '*' too, which is the plain
            // unlisted item - so the caller stops looking in the catalogue.
            openUnlistedCode(text, quantity = null) {
                if (! this.unlistedEnabled) return false;

                const typed = String(text ?? '').trim();
                const code = this.findUnlistedCode(typed);
                if (! code && typed !== '*') return false;
                // Busy with something else: the code is handled by doing
                // nothing, rather than falling through to a product search.
                if (this.unlistedOpen || this.giftOpen || this.checkoutOpen) return true;

                this.openUnlisted(code, quantity);

                return true;
            },

            // The box Enter moves to from `field` in a dialog opened from a
            // code - name, quantity, unit price, discount, in that order -
            // or null when Enter should add the line. A dropdown ('choice')
            // moves on to the quantity. Nothing priced yet: back to the unit
            // price rather than add a free line from one Enter too many (a
            // giveaway is still Ctrl+Enter / the button, on purpose).
            unlistedCodeNext(field) {
                const next = { name: 'quantity', choice: 'quantity', quantity: 'unit_price', unit_price: 'discount' }[field];
                if (next) return next;

                return Number(this.unlisted.unit_price) > 0 || Number(this.unlisted.net) > 0 ? null : 'unit_price';
            },

            focusUnlistedField(field) {
                const el = this.$root.querySelector('[data-unlisted-field=' + field + ']');
                if (! el || el.offsetParent === null) return;

                el.focus();
                el.select?.();
            },

            // A cart line's Unlisted tag, with its code when it has one.
            unlistedTag(line) {
                return 'Unlisted' + (line.unlisted_code ? ' ' + line.unlisted_code : '');
            },

            // The code text of a line's code id, for lines that come back from
            // the server (held, amended) with only the id.
            unlistedCodeText(id) {
                if (! id) return '';

                return (this.unlistedCodes || []).find((c) => String(c.id) === String(id))?.code ?? '';
            },

            // A code's default discount as a rate (VellixUnlisted.rate()), or null.
            unlistedCodeRate(code) {
                return window.VellixUnlisted.rate({
                    discount_rate: code?.default_discount_type
                        ? { type: code.default_discount_type, value: Number(code.default_discount_value) || 0 }
                        : null,
                });
            },

            // What the dialog's discount box shows for a rate: '10%' as typed,
            // or what so much off each unit comes to on this quantity — shown
            // even before there is a price for it to come off.
            unlistedRateText(rate, quantity, discount) {
                if (! rate) return Number(discount) > 0 ? this.formatUnlistedNumber('discount', discount) : '';
                if (rate.type === 'percentage') return rate.value + '%';

                return this.formatUnlistedNumber('discount', Math.max(Number(discount) || 0, rate.value * (Number(quantity) || 0)));
            },

            // An unlisted line rung up from a code straight onto the bill
            // (keyboard billing: no dialog), still waiting for its price. Payment
            // waits for it; a price of 0 typed on purpose is a giveaway and counts.
            unlistedNeedsPrice(line) {
                return !! line?.is_unlisted && ! line.gift_voucher_code && line.needs_price === true;
            },

            // The cart line an unlisted item code makes when it goes on the bill
            // directly - the line the dialog would add, filled in from the code:
            // its name, unit, categories, default price and default discount.
            unlistedLineFromCode(code) {
                const price = Number(code?.default_price) > 0 ? Math.round(Number(code.default_price) * 100) / 100 : 0;
                const rate = this.unlistedCodeRate(code);
                const unit = this.unitOptions.find((u) => String(u.id) === String(code?.unit_id ?? '')) ?? null;
                unlistedLineSeq += 1;

                return {
                    key: 'u' + Date.now() + '-' + unlistedLineSeq,
                    product_id: null,
                    bundle_id: null,
                    is_unlisted: true,
                    unlisted_item_code_id: code.id,
                    unlisted_code: code.code,
                    unit_id: code.unit_id ?? null,
                    main_category_id: code.main_category_id ?? null,
                    sub_category_id: code.sub_category_id ?? null,
                    name: String(code.name || '').trim() || 'Others',
                    code: null,
                    price,
                    vat_rate: 0,
                    quantity: 1,
                    discount_type: rate ? rate.type : null,
                    discount_value: rate ? rate.value : 0,
                    batch_id: null,
                    serial_ids: [],
                    has_serials: false,
                    base_unit: unit,
                    deal: null,
                    is_batch_tracked: false,
                    stock: 0,
                    // No default price: the price cell asks for one.
                    needs_price: ! (price > 0),
                };
            },

            // ── Gift vouchers ───────────────────────────────────
            // A printed gift voucher sold for what the customer pays: a line
            // of its own on a bill of its own, at its full value. Paying the
            // bill issues it (PosCheckoutService::post()).

            get sellsGiftVoucher() {
                return this.cart.some((line) => line.gift_voucher_code);
            },

            // Why a bill selling gift vouchers cannot be paid as it stands.
            get giftVoucherBlocker() {
                if (! this.sellsGiftVoucher) return '';
                if (this.cart.some((line) => ! line.gift_voucher_code)) {
                    return 'A gift voucher is sold on a bill of its own. Take the other items off, or the voucher.';
                }
                if (this.appliedVoucher || (Number(this.discountValue) || 0) > 0 || (Number(this.redeemPointsInput) || 0) > 0 || this.exchange) {
                    return 'A gift voucher is sold at its full value: take the discount, voucher, points or exchange off this bill.';
                }

                return '';
            },

            openGiftVoucher() {
                if (! this.giftVouchersEnabled) return;
                this.giftStep = 'code';
                this.giftCode = '';
                this.giftPrice = '';
                this.giftTerms = {};
                this.giftEditKey = null;
                this.giftError = '';
                this.giftChecking = false;
                this.checkoutOpen = false;
                this.giftOpen = true;
                this.giftFocus();
            },

            // ✎ / Enter on a gift voucher line: its details, to change.
            editGiftVoucher(line) {
                if (! line?.gift_voucher_code) return;
                this.giftCode = line.gift_voucher_code;
                this.giftPrice = String(line.price ?? '');
                this.giftTerms = this.giftFormTerms(line.gift_voucher_terms ?? {});
                this.giftEditKey = line.key;
                this.giftStep = 'terms';
                this.giftError = '';
                this.giftChecking = false;
                this.checkoutOpen = false;
                this.giftOpen = true;
                this.giftFocus();
            },

            closeGiftVoucher() {
                this.giftOpen = false;
                this.giftEditKey = null;
                this.giftError = '';
            },

            giftBack() {
                this.giftStep = 'code';
                this.giftError = '';
                this.giftFocus();
            },

            // The step's first box, or the one in trouble.
            giftFocus(ref = null) {
                this.$nextTick(() => {
                    const el = (ref ? this.$refs[ref] : null)
                        ?? (this.giftStep === 'code' ? this.$refs.giftCodeInput : this.$refs.giftPriceInput);
                    el?.focus();
                    el?.select?.();
                });
            },

            giftFail(message, ref = null) {
                this.giftError = message;
                this.giftFocus(ref);
            },

            giftToday() {
                const d = new Date();

                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            },

            // Server terms (numbers / nulls) as form text.
            giftFormTerms(terms) {
                const text = (v) => (v === null || v === undefined ? '' : String(v));

                return {
                    balance_based: !! terms.balance_based,
                    value: text(terms.value),
                    discount_type: terms.discount_type || 'fixed',
                    maximum_discount: text(terms.maximum_discount),
                    minimum_purchase: text(terms.minimum_purchase),
                    valid_until: text(terms.valid_until),
                };
            },

            // Enter in a box: on to the next, and from the last, add.
            giftNext(event) {
                const boxes = [...(event.target.closest('[data-kb-dialog]')?.querySelectorAll('[data-gift-field]') ?? [])];
                const next = boxes[boxes.indexOf(event.target) + 1];
                if (next) {
                    next.focus();
                    next.select?.();
                } else {
                    this.addGiftVoucher();
                }
            },

            async lookupGiftVoucher() {
                if (this.giftChecking) return;

                const code = String(this.giftCode ?? '').trim().toUpperCase();
                this.giftError = '';

                if (! code) return this.giftFail('Scan or type the number on the voucher.');
                if (this.cart.some((line) => ! line.gift_voucher_code)) {
                    return this.giftFail('A gift voucher is sold on a bill of its own. Finish or hold this bill first.');
                }
                if (this.cart.some((line) => line.gift_voucher_code === code)) {
                    return this.giftFail('Gift voucher ' + code + ' is already on this bill.');
                }

                this.giftChecking = true;
                let result;
                try {
                    result = await $wire.checkGiftVoucher(code);
                } catch (e) {
                    result = { ok: false, errors: ['Could not check the voucher. Check the connection and try again.'] };
                }
                this.giftChecking = false;

                if (! this.giftOpen) return;
                if (! result?.ok) return this.giftFail(result?.errors?.[0] ?? 'This voucher cannot be sold.');

                this.giftCode = result.code;
                this.giftTerms = this.giftFormTerms(result.terms ?? {});
                // A balance voucher is sold for its value.
                this.giftPrice = this.giftTerms.balance_based ? this.giftTerms.value : '';
                this.giftStep = 'terms';
                this.giftFocus();
            },

            addGiftVoucher() {
                if (this.giftChecking || this.giftStep !== 'terms') return;

                const t = this.giftTerms;
                const amount = (text) => {
                    const typed = String(text ?? '').trim();
                    if (typed === '') return null;

                    return /^(\d+(\.\d{0,2})?|\.\d{1,2})$/.test(typed) ? Number(typed) : NaN;
                };
                const price = amount(this.giftPrice);
                this.giftError = '';

                if (! (price >= 0.01) || price > 99999999.99) {
                    return this.giftFail(t.balance_based ? 'Enter the value of the voucher — what the customer pays.' : 'Enter what the customer pays for the voucher.', 'giftPriceInput');
                }

                const value = t.balance_based ? price : amount(t.value);
                if (! t.balance_based && (! (value > 0) || (t.discount_type === 'percentage' && value > 100))) {
                    return this.giftFail(t.discount_type === 'percentage' ? 'Enter a discount between 0 and 100%.' : 'Enter the discount amount.');
                }
                const maximum = ! t.balance_based && t.discount_type === 'percentage' ? amount(t.maximum_discount) : null;
                const minimum = amount(t.minimum_purchase);
                if (Number.isNaN(maximum) || Number.isNaN(minimum)) return this.giftFail('Enter amounts as numbers, like 1500 or 1500.50.');
                if (t.valid_until && t.valid_until < this.giftToday()) return this.giftFail('The voucher cannot expire before today. Change the date.');

                const terms = {
                    value,
                    discount_type: t.balance_based ? null : t.discount_type,
                    maximum_discount: maximum,
                    minimum_purchase: minimum,
                    valid_until: t.valid_until || null,
                    balance_based: !! t.balance_based,
                };

                const code = this.giftCode;
                const existing = this.giftEditKey !== null ? this.cart.find((line) => line.key === this.giftEditKey) : null;
                if (existing) {
                    existing.price = Math.round(price * 100) / 100;
                    existing.gift_voucher_terms = terms;
                } else {
                    this.cart.push({
                        key: 'g' + Date.now(),
                        product_id: null,
                        bundle_id: null,
                        // Rides as a product-less line; the code and the
                        // confirmed details are what the server issues
                        // (cartPayload()).
                        is_unlisted: true,
                        gift_voucher_code: code,
                        gift_voucher_terms: terms,
                        unit_id: null,
                        main_category_id: null,
                        sub_category_id: null,
                        name: 'Gift Voucher ' + code,
                        code,
                        price: Math.round(price * 100) / 100,
                        vat_rate: 0,
                        quantity: 1,
                        discount_type: null,
                        discount_value: 0,
                        batch_id: null,
                        serial_ids: [],
                        has_serials: false,
                        base_unit: null,
                        deal: null,
                        is_batch_tracked: false,
                        stock: 0,
                    });
                }

                this.closeGiftVoucher();
                if (! existing) this.scrollCartToEnd?.();
            },

            // One line on the bill saying what the voucher will be.
            giftTermsLabel(line) {
                const t = line?.gift_voucher_terms;
                if (! t) return '';
                const parts = [t.balance_based
                    ? 'Worth ' + this.money(line.price)
                    : (t.discount_type === 'percentage' ? t.value + '% off' : this.money(t.value) + ' off')
                        + (t.maximum_discount ? ' (max ' + this.money(t.maximum_discount) + ')' : '')];
                if (t.minimum_purchase) parts.push('min. bill ' + this.money(t.minimum_purchase));
                parts.push(t.valid_until ? 'until ' + t.valid_until : 'no expiry');

                return parts.join(' · ');
            },

            // `code`: an unlisted item code to fill the builder in from
            // (openUnlistedCode()); `quantity`: a quantity already typed for
            // it (keyboard billing's entry-row quantity). Neither: the plain builder.
            openUnlisted(code = null, quantity = null) {
                if (! this.unlistedEnabled) return;
                this.editingUnlisted = null;
                const qty = Number(quantity) > 0 ? Math.round(Number(quantity) * 10000) / 10000 : 1;
                const price = code && Number(code.default_price) > 0 ? Number(code.default_price) : 0;
                // A sub category the code names is only kept when it really
                // sits under the code's main category (LineCategory settles it
                // again on the server).
                const department = code?.department_id
                    ?? (this.unlistedCategoryTree || []).find((d) => (d.main_categories || []).some((m) => String(m.id) === String(code?.main_category_id ?? '')))?.id
                    ?? '';
                // The code's default discount goes on as a rate, so it is
                // there before the price is: 10% of whatever is typed, or so
                // much off each unit.
                const rate = this.unlistedCodeRate(code);
                const discount = window.VellixUnlisted.rateDiscount(rate, qty, price);
                this.unlisted = {
                    name: code ? code.name : window.VellixUnlisted.defaultName(this.unlistedCount()),
                    unit_id: code?.unit_id ? String(code.unit_id) : '',
                    department_id: department ? String(department) : '',
                    main_category_id: code?.main_category_id ? String(code.main_category_id) : '',
                    sub_category_id: code?.sub_category_id ? String(code.sub_category_id) : '',
                    quantity: qty,
                    unit_price: price,
                    discount,
                    net: window.VellixUnlisted.round(qty * price - discount),
                    vat_rate: 0,
                    code_id: code ? code.id : null,
                    code: code ? code.code : '',
                    discount_rate: rate,
                };
                this.unlistedText = {
                    quantity: this.formatUnlistedNumber('quantity', qty),
                    unit_price: price > 0 ? this.formatUnlistedNumber('unit_price', price) : '',
                    discount: this.unlistedRateText(rate, qty, discount),
                    net: price > 0 ? this.formatUnlistedNumber('net', this.unlisted.net) : '',
                };
                this.unlistedTouched = [];
                this.unlistedSolved = null;
                this.unlistedOpen = true;
                // Selected, not just focused: the pre-filled 'Other 3' is a
                // fallback, so an operator who HAS the name types straight over
                // it without reaching for backspace. Not under a finger, though:
                // that would bring the device keyboard up over the numbers the
                // operator is about to tap. Keyboard billing always wants it.
                if (this.keyboardMode || ! this.touchInput) this.$nextTick(() => this.$refs.unlistedName?.select());
            },

            editUnlisted(line) {
                if (line.gift_voucher_code) return;
                this.editingUnlisted = line;
                // A percentage stays one ('10%' in the box); an amount off
                // each unit reopens as the whole-line amount it comes to.
                const rate = line.discount_type === 'percentage' && Number(line.discount_value) > 0
                    ? { type: 'percentage', value: Number(line.discount_value) }
                    : null;
                const discount = window.VellixUnlisted.lineDiscountTotal({
                    discount_type: line.discount_type,
                    discount_value: line.discount_value,
                    quantity: line.quantity,
                    price: line.price,
                });
                const net = window.VellixUnlisted.round(Number(line.quantity) * Number(line.price) - discount);

                this.unlisted = {
                    name: line.name,
                    unit_id: line.unit_id ?? '',
                    main_category_id: line.main_category_id ?? '',
                    sub_category_id: line.sub_category_id ?? '',
                    quantity: Number(line.quantity) || 0,
                    unit_price: Number(line.price) || 0,
                    discount,
                    net,
                    vat_rate: Number(line.vat_rate) || 0,
                    code_id: line.unlisted_item_code_id ?? null,
                    code: line.unlisted_code ?? '',
                    discount_rate: rate,
                };
                // Everything is "typed" on a reopen — the operator supplied all
                // four last time — so solve() only steps in once they change
                // something, and then rebalances the number they touched
                // longest ago.
                this.unlistedText = {
                    quantity: this.formatUnlistedNumber('quantity', this.unlisted.quantity),
                    unit_price: this.formatUnlistedNumber('unit_price', this.unlisted.unit_price),
                    discount: rate ? this.unlistedRateText(rate, this.unlisted.quantity, discount) : this.formatUnlistedNumber('discount', this.unlisted.discount),
                    net: this.formatUnlistedNumber('net', this.unlisted.net),
                };
                this.unlistedTouched = ['net', 'discount', 'unit_price', 'quantity'];
                this.unlistedSolved = null;
                this.unlistedOpen = true;
                if (this.keyboardMode || ! this.touchInput) this.$nextTick(() => this.$refs.unlistedName?.select());
            },

            closeUnlisted() {
                this.unlistedOpen = false;
                this.editingUnlisted = null;
            },

            // Keys inside the dialog. Keyboard billing drives it
            // (kbUnlistedKeys()); in the touch layout Enter in a box adds, as
            // it always has. A scan's Enter arrives already handled.
            onUnlistedKeydown(e) {
                if (e.isComposing || e.defaultPrevented) return;
                if (this.keyboardMode) return this.kbUnlistedKeys(e);

                if (e.key === 'Enter' && e.target?.dataset?.unlistedField) {
                    e.preventDefault();
                    // Opened from a code: Enter walks the boxes in order,
                    // name → quantity → unit price → discount, then adds.
                    const next = this.unlisted.code_id && ! e.ctrlKey && ! e.metaKey
                        ? this.unlistedCodeNext(e.target.dataset.unlistedField)
                        : null;
                    if (next) this.focusUnlistedField(next);
                    else this.saveUnlisted();
                }
            },

            // A main category chip. Picking another one clears the sub
            // category — it was one of the old one's children — but tapping
            // the chosen one again keeps it.
            pickUnlistedMainCategory(id) {
                const next = id === '' || id === null ? '' : String(id);
                if (next === String(this.unlisted.main_category_id ?? '')) return;

                this.unlisted.main_category_id = next;
                this.unlisted.sub_category_id = '';
            },

            setUnlistedDepartment(id) {
                const next = id === '' || id === null ? '' : String(id);
                if (next === String(this.unlisted.department_id ?? '')) return;

                this.unlisted.department_id = next;
                // Clear main and sub category when department changes
                this.unlisted.main_category_id = '';
                this.unlisted.sub_category_id = '';
            },



            // The touch layout's − / + beside the quantity: a whole one up or
            // down, never below one. It counts as typed, like the keypad.
            stepUnlistedQuantity(delta) {
                const next = Math.round(((Number(this.unlisted.quantity) || 0) + delta) * 10000) / 10000;
                if (next < 1) return;

                this.unlistedText.quantity = this.formatUnlistedNumber('quantity', next);
                this.onUnlistedInput('quantity');
            },

            // Every keystroke in one of the four bound numbers: remember which
            // field the operator is steering with, re-solve, and write back
            // ONLY the field that was computed. The field being typed in is
            // never rewritten — solve() considers it last by construction — so
            // the caret is never yanked mid-number.
            onUnlistedInput(field) {
                // The discount box takes '10%' as well as an amount. A
                // percentage (or a code's amount off each unit, until the box
                // is typed in) follows the quantity and price instead of being
                // a fourth free number.
                if (field === 'discount') {
                    const typed = String(this.unlistedText.discount ?? '').trim();
                    const percent = typed.endsWith('%') ? parseFloat(typed) : NaN;
                    this.unlisted.discount_rate = Number.isFinite(percent) && percent > 0
                        ? { type: 'percentage', value: Math.min(percent, 100) }
                        : null;
                }

                this.unlistedTouched = window.VellixUnlisted.touch(this.unlistedTouched, field);

                for (const key of ['quantity', 'unit_price', 'discount', 'net']) {
                    const parsed = parseFloat(this.unlistedText[key]);
                    this.unlisted[key] = Number.isFinite(parsed) ? parsed : 0;
                }

                const result = window.VellixUnlisted.solve(this.unlisted, this.unlistedTouched);
                this.unlisted.quantity = result.quantity;
                this.unlisted.unit_price = result.unit_price;
                this.unlisted.discount = result.discount;
                this.unlisted.net = result.net;
                this.unlistedSolved = result.solved;

                if (result.solved && result.solved !== field) {
                    this.unlistedText[result.solved] = this.formatUnlistedNumber(result.solved, result[result.solved]);
                }

                // A rate's amount moved with the quantity or price: show it,
                // unless it is the box being typed in ('10%' stays as typed).
                const rate = window.VellixUnlisted.rate(this.unlisted);
                if (rate && field !== 'discount') {
                    this.unlistedText.discount = this.unlistedRateText(rate, result.quantity, result.discount);
                }
            },

            // Quantities carry up to four decimals (weights, lengths); money
            // is always two. Trailing zeros are trimmed so a solved quantity
            // reads "1.8", not "1.8000".
            formatUnlistedNumber(field, value) {
                const n = Number(value) || 0;

                return field === 'quantity'
                    ? String(Math.round(n * 10000) / 10000)
                    : n.toFixed(2);
            },

            get unlistedIsValid() {
                return window.VellixUnlisted.isValid(this.unlisted);
            },

            get unlistedLineTotal() {
                return window.VellixUnlisted.serverNet(this.unlisted);
            },



            // "Beverages › Juice" for a cart line, or '' when it has none --
            // both categories are optional, so most lines show nothing.
            unlistedCategoryLabel(line) {
                return window.VellixUnlisted.categoryLabel(this.categoryOptions, line.main_category_id, line.sub_category_id);
            },

            saveUnlisted() {
                // Not open: an Enter pressed twice quickly reaches the box
                // the first one already closed, and must not add it again.
                if (! this.unlistedOpen || ! this.unlistedEnabled || ! this.unlistedIsValid) return;

                const built = window.VellixUnlisted.toLine(this.unlisted);
                const unit = this.unitOptions.find((u) => String(u.id) === String(built.unit_id)) ?? null;

                if (this.editingUnlisted) {
                    Object.assign(this.editingUnlisted, {
                        name: built.name,
                        unlisted_item_code_id: this.unlisted.code_id ?? null,
                        unlisted_code: this.unlisted.code || null,
                        unit_id: built.unit_id,
                        main_category_id: built.main_category_id,
                        sub_category_id: built.sub_category_id,
                        base_unit: unit,
                        quantity: built.quantity,
                        price: built.unit_price,
                        vat_rate: built.vat_rate,
                        discount_type: built.discount_type,
                        discount_value: built.discount_value,
                    });
                    this.closeUnlisted();

                    return;
                }

                this.cart.push({
                    key: 'u' + Date.now(),
                    product_id: null,
                    bundle_id: null,
                    is_unlisted: true,
                    // The code it was rung up with ('*1'), if any.
                    unlisted_item_code_id: this.unlisted.code_id ?? null,
                    unlisted_code: this.unlisted.code || null,
                    unit_id: built.unit_id,
                    main_category_id: built.main_category_id,
                    sub_category_id: built.sub_category_id,
                    name: built.name,
                    code: null,
                    price: built.unit_price,
                    vat_rate: built.vat_rate,
                    quantity: built.quantity,
                    discount_type: built.discount_type,
                    discount_value: built.discount_value,
                    batch_id: null,
                    serial_ids: [],
                    has_serials: false,
                    // Reuses the cart's existing unit label rendering, so the
                    // chosen unit shows under the quantity like any other line.
                    base_unit: unit,
                    deal: null,
                    // No lot, no unified pool, nothing to cap the quantity at:
                    // there is no stock record behind this line at all.
                    is_batch_tracked: false,
                    stock: 0,
                });

                this.closeUnlisted();
                this.scrollCartToEnd?.();
            },

            addBundle(bundle) {
                const existing = this.cart.find((line) => line.bundle_id === bundle.id);
                if (existing) {
                    existing.quantity += 1;
                    return;
                }
                this.cart.push({
                    key: 'b' + bundle.id + '-' + Date.now(),
                    product_id: null,
                    bundle_id: bundle.id,
                    name: bundle.name,
                    price: Number(bundle.sale_price) || 0,
                    vat_rate: 0,
                    quantity: 1,
                    discount_type: null,
                    discount_value: 0,
                    batch_id: null,
                    serial_ids: [],
                    deal: null,
                });
            },

            bumpQty(line, delta) {
                this.setQty(line, (Number(line.quantity) || 0) + delta);
            },

            setQty(line, raw) {
                // One gift voucher per line; taking it off is the × button.
                if (line.gift_voucher_code) {
                    if ((parseFloat(raw) || 0) <= 0) this.removeItem(line);
                    return;
                }
                const parsed = parseFloat(raw);
                let qty = (! raw || isNaN(parsed)) ? 0 : parsed;
                if (this.isSerialTracked(line)) qty = Math.round(qty);
                const max = ! this.allowNegativeStock && Number(line.stock) > 0 ? Number(line.stock) : Infinity;
                qty = Math.min(Math.max(qty, 0), max);

                if (qty <= 0) {
                    this.removeItem(line);
                    return;
                }

                if (line.quantity !== qty) {
                    line.quantity = qty;
                    if (this.isSerialTracked(line)) line.serial_ids = [];
                }
            },

            setLineAmount(line, raw, input = null) {
                if (Number(line.price) <= 0 || line.gift_voucher_code) return;
                const parsed = parseFloat(raw);
                if (! this.lineAmountChangesQuantity) {
                    if (! this.canEditUnitPrice) {
                        if (input) input.value = (Number(line.quantity) * Number(line.price)).toFixed(2);
                        return;
                    }

                    const quantity = Number(line.quantity);
                    const price = this.cents(parsed / quantity);
                    if (! raw || ! Number.isFinite(parsed) || parsed <= 0 || ! Number.isFinite(price) || price <= 0) {
                        if (input) input.value = (quantity * Number(line.price)).toFixed(2);
                        new FilamentNotification().title('Enter a line amount that gives a positive unit price.').warning().send();
                        return;
                    }

                    if (input) input.value = (quantity * Number(line.price)).toFixed(2);
                    this.setUnitPrice(line, { value: price.toFixed(2) });
                    return;
                }

                if (! raw || isNaN(parsed)) {
                    this.setQty(line, 0);
                    return;
                }
                const max = ! this.allowNegativeStock && Number(line.stock) > 0 ? Number(line.stock) : Infinity;
                const qty = Math.min(Math.max(parsed / Number(line.price), 0), max);
                this.setQty(line, qty);
            },

            removeItem(line) {
                this.cart = this.cart.filter((l) => l.key !== line.key);
                // An emptied cart no longer completes the quotation it came from.
                if (! this.cart.length) this.quotation = null;
            },

            setLineSerials(line, ids) {
                line.serial_ids = ids;
            },

            // ── Lot picker (modal) ──────────────────────────────────────────
            priceLabel(product) {
                const min = Number(product.price_min);
                const max = Number(product.price_max);
                const count = Number(product.lot_count) || 0;
                if (! count || ! (min > 0)) {
                    const known = this.knownPrice(product);

                    return known ? this.money(known) : '—';
                }
                if (count === 1 || min === max) return this.money(min);
                return 'Rs. ' + min.toFixed(2) + ' – ' + max.toFixed(2);
            },

            // The price of a product with no lot to sell from: the one its lots
            // had until this till sold the last of them, else the server's
            // `list_price`. To show only, never to price a line. Null when none.
            knownPrice(product) {
                return Number(product.price_min) || Number(product.list_price) || null;
            },

            knownPriceText(product) {
                const price = this.knownPrice(product);

                return price ? ` Its price is ${this.money(price)}.` : '';
            },

            // ── What each lot has LEFT ──────────────────────────────────────
            // The server lists a lot with the stock it holds in the database.
            // That is not what this till can still sell from it: units already
            // on the cart are spoken for, and so are units in sales this till
            // has rung up but not yet sent (they leave the shelf only when the
            // server posts them — see reapplyPendingStock()). Offering a lot
            // by its database quantity is how a lot with nothing left came to
            // be listed, and picked, again. These two answer "how much of each
            // lot is already taken here"; prepareLotGroups() applies them.

            // lot id → units in sales waiting in the outbox at this branch.
            pendingSoldByLot() {
                const sold = {};
                const outbox = window.VellixOutbox;
                if (! outbox || typeof outbox.entries !== 'function') return sold;

                for (const entry of outbox.entries()) {
                    if (entry.branch_id !== this.selectedBranchId) continue;

                    for (const item of entry.payload?.items ?? []) {
                        if (! item.batch_id) continue;
                        sold[item.batch_id] = (sold[item.batch_id] || 0) + (Number(item.quantity) || 0);
                    }
                }

                return sold;
            },

            // lot id → units of it on the cart now. `exceptLine` is the line
            // being moved to another lot: its own units are not "taken" from
            // the lot it is about to leave (or come back to).
            cartQtyByLot(exceptLine) {
                const inCart = {};

                for (const line of this.cart) {
                    if (! line.batch_id || (exceptLine && line.key === exceptLine.key)) continue;
                    inCart[line.batch_id] = (inCart[line.batch_id] || 0) + (Number(line.quantity) || 0);
                }

                return inCart;
            },

            // Turns the lots the server listed into what the picker shows.
            //
            //  - A lot with nothing left on the shelf — sold out here or at
            //    another till — is dropped outright, never shown greyed out.
            //  - `remaining` is what can still be added to THIS sale; a lot
            //    wholly on the cart is not offered again, and one partly on it
            //    shows how much is.
            //  - The lot marked "next to sell" is the first of the lots still
            //    on offer in the product's sell order, so the hint is never
            //    pinned to a lot that has nothing more to give.
            //
            //  - A legacy batch (nothing left on the shelf) is listed only in a
            //    minus-stock workspace and only when asked for
            //    (lotPickerShowLegacy), so the list is the batches that can be
            //    sold from by default. A cashier who may only take the next lot
            //    to sell keeps that lot whatever its stock, as before.
            //
            // rawCount: lots the server listed. shelfCount: those with stock
            // left to sell. selectableCount: those with some left for this
            // sale. `lots` is the flat shelf list, `groups` the receipt
            // grouping of the selectable ones.
            prepareLotGroups(groups, targetLine) {
                const round = (n) => Math.round(n * 10000) / 10000;
                const sold = this.pendingSoldByLot();
                const inCart = this.cartQtyByLot(targetLine);
                const shelf = [];
                const shown = [];
                let rawCount = 0;
                let legacyTotal = 0;
                let legacyHidden = 0;
                const showLegacy = this.allowNegativeStock && this.lotPickerShowLegacy;

                for (const group of groups ?? []) {
                    const visible = [];

                    for (const lot of group.lots ?? []) {
                        rawCount++;

                        const onShelf = Math.max(0, round((Number(lot.available_quantity) || 0) - (sold[lot.id] || 0)));
                        if (onShelf <= 0 && ! this.allowNegativeStock) continue;

                        const legacy = onShelf <= 0;
                        if (legacy) {
                            legacyTotal++;
                            if (! showLegacy && (this.canOverrideBatch || ! lot.is_fefo_front)) {
                                legacyHidden++;
                                continue;
                            }
                        }

                        const taken = Math.min(onShelf, inCart[lot.id] || 0);
                        const prepared = {
                            ...lot,
                            // Net of unsent sales: this is also what the cart
                            // line will be capped at (addLineWithLot).
                            available_quantity: onShelf,
                            in_cart: taken,
                            remaining: this.allowNegativeStock ? 1 : round(onShelf - taken),
                            is_next: false,
                            is_legacy: legacy,
                        };

                        shelf.push(prepared);
                        if (prepared.remaining > 0) visible.push(prepared);
                    }

                    if (visible.length) shown.push({ ...group, lots: visible });
                }

                // Next to sell: the first of those with stock, else the first listed.
                const ordered = shelf
                    .filter((lot) => lot.remaining > 0)
                    .sort((a, b) => (Number(a.sell_order) || 0) - (Number(b.sell_order) || 0));
                const next = ordered.find((lot) => ! lot.is_legacy) ?? ordered[0];
                if (next) next.is_next = true;

                // The product's total on the shelf: every batch with stock
                // added up (net of unsent sales, as each batch's own figure
                // is), including one already wholly on this sale.
                const stocked = shelf.filter((lot) => lot.available_quantity > 0);

                return {
                    groups: shown,
                    lots: shelf,
                    rawCount,
                    shelfQty: round(stocked.reduce((sum, lot) => sum + lot.available_quantity, 0)),
                    stockedCount: stocked.length,
                    shelfCount: shelf.length,
                    selectableCount: shelf.filter((lot) => lot.remaining > 0).length,
                    legacyTotal,
                    legacyHidden,
                };
            },

            // The picker's "nothing to offer" wording, for the two cases where
            // the server did list lots but none can be taken now.
            lotPickerEmptyText(prepared) {
                if (! prepared.rawCount) return '';
                if (prepared.legacyHidden && ! prepared.selectableCount) {
                    return 'No batch with stock left. Show the legacy batches to sell from a sold-out one into minus stock.';
                }
                if (! prepared.shelfCount) return 'Nothing left in stock — every lot was sold out by sales this till has already rung up.';
                if (! prepared.selectableCount) return 'Every lot with stock is already on this sale in full.';
                return '';
            },

            // "Change lot" / "Select lot" on a cart line: always fetches, since
            // seeing the live lot list IS the point here — unlike addProduct(),
            // there is no single-lot shortcut to take. The modal opens on the
            // click and fills in, so the button never looks dead.
            async openLotPicker(productId, line) {
                // Packaging products are sold from their own strip, so a line
                // of one is not in `products`.
                const product = window.VellixCatalog.byId(this.products, productId)
                    ?? window.VellixCatalog.byId(this.packagingProducts, productId);
                if (! product) return;
                // Non-batch unified pool has no lots to pick from.
                if (product.is_batch_tracked === false) return;
                // Nor has a product never received here: the sale opens its lot.
                if (line?._new_lot && ! line.batch_id) {
                    new FilamentNotification()
                        .title('No lot yet')
                        .body(`"${product.name}" has not been received at this branch. The sale opens its lot at its supplier price and takes it below zero.`)
                        .info()
                        .send();
                    return;
                }
                const token = ++this.lotPickerRequest;
                this.lotPickerLoading = true;
                this.lotPickerError = '';
                this.showLotPicker(product, line, []);
                try {
                    const groups = await $wire.productLots(productId, this.selectedBranchId);
                    if (token !== this.lotPickerRequest) return;
                    const prepared = this.prepareLotGroups(groups, line);
                    this.lotPickerRaw = groups;
                    this.lotPickerLegacy = { total: prepared.legacyTotal, hidden: prepared.legacyHidden };
                    this.lotPickerTotal = { qty: prepared.shelfQty, lots: prepared.stockedCount };
                    this.lotPickerGroups = prepared.groups;
                    this.lotPickerEmpty = this.lotPickerEmptyText(prepared);
                } catch (e) {
                    // See addProduct(): an empty modal would read as "nothing
                    // sellable here" rather than "the lookup failed".
                    if (token !== this.lotPickerRequest) return;
                    this.lotPickerGroups = [];
                    this.lotPickerError = 'Could not load lots — check the connection and try again.';
                } finally {
                    if (token === this.lotPickerRequest) this.lotPickerLoading = false;
                }
            },

            // Legacy batches in or out of the picker's list (minus-stock workspaces).
            toggleLotLegacy() {
                if (! this.allowNegativeStock || ! this.lotPickerOpen || this.lotPickerLoading) return;

                this.lotPickerShowLegacy = ! this.lotPickerShowLegacy;
                const prepared = this.prepareLotGroups(this.lotPickerRaw, this.lotPickerTargetLine);
                this.lotPickerLegacy = { total: prepared.legacyTotal, hidden: prepared.legacyHidden };
                this.lotPickerTotal = { qty: prepared.shelfQty, lots: prepared.stockedCount };
                this.lotPickerGroups = prepared.groups;
                this.lotPickerEmpty = this.lotPickerEmptyText(prepared);
            },

            // Opens the modal with an already-fetched group list.
            showLotPicker(product, line, groups) {
                this.lotPickerProduct = product;
                this.lotPickerTargetLine = line ?? null;
                this.lotPickerGroups = groups;
                this.lotPickerRaw = [];
                this.lotPickerShowLegacy = false;
                this.lotPickerLegacy = { total: 0, hidden: 0 };
                this.lotPickerTotal = { qty: 0, lots: 0 };
                this.lotPickerEmpty = '';
                this.lotPickerOpen = true;
            },

            pickLot(group, lot, applyPrice) {
                if (! this.lotPickerProduct) return;
                if (! this.canOverrideBatch && ! lot.is_fefo_front) return; // server enforces too
                const target = this.lotPickerTargetLine;
                this.addLineWithLot(this.lotPickerProduct, lot, target);
                this.closeLotPicker();
                // When the lot picker was opened from the price-change dialog,
                // apply the chosen price to the line instead of the lot's own.
                if (applyPrice != null && target) this.applyLinePrice(target, Number(applyPrice));
            },

            closeLotPicker() {
                // Bumping the token abandons any in-flight fetch, so a response
                // that lands after the cashier dismissed the modal cannot pop it
                // back open.
                this.lotPickerRequest++;
                this.lotPickerOpen = false;
                this.lotPickerLoading = false;
                this.lotPickerProduct = null;
                this.lotPickerGroups = [];
                this.lotPickerTargetLine = null;
                this.lotPickerError = '';
                this.lotPickerEmpty = '';
                this.lotPickerRaw = [];
                this.lotPickerShowLegacy = false;
                this.lotPickerLegacy = { total: 0, hidden: 0 };
                this.lotPickerTotal = { qty: 0, lots: 0 };
                this.priceChangeSelectPrice = null;
            },

            lotNumber(line) {
                return line._lot_number ?? (line._new_lot ? 'New lot' : 'Lot #' + line.batch_id);
            },

            // Whether a line knows the lot it sells from. A product never
            // received at this branch, sold into negative stock, has no lot
            // yet: checkout opens one for it (NegativeStockLots), so there is
            // nothing for the cashier to choose.
            hasLot(line) {
                return !! line.batch_id || !! line._new_lot;
            },

            lotTitle(line) {
                const parts = [this.lotNumber(line)];
                if (line._lot_expiry) parts.push('exp ' + line._lot_expiry);
                if (line._lot_avail !== undefined) parts.push(this.formatQty(line._lot_avail) + ' available');
                return parts.join(' · ');
            },

            // ── Tracking lookups (cached, fetched once per product) ─
            serialsFor(line) {
                if (line.product_id == null) return [];
                if (! this._serials[line.product_id]) {
                    this._serials[line.product_id] = [];
                    this.loadSerials(line);
                }
                return this._serials[line.product_id];
            },

            // Serial pickers are scoped to the line's selected lot — a serial
            // must come from the same consignment the line is priced from.
            async loadSerials(line) {
                const serials = await $wire.availableSerials(line.product_id, this.selectedBranchId, line.batch_id ?? null);
                this._serials[line.product_id] = serials ?? [];
                if (line.serial_ids.length === 0 && this.requiresSerial(line)) {
                    // nothing to auto-select — serials stay manual
                }
            },

            serialLabel(line) {
                const n = Math.max(1, Math.round(line.quantity));
                return 'Select ' + n + ' serial' + (n === 1 ? '' : 's') + ' (' + line.serial_ids.length + '/' + n + ' selected)';
            },

            // One tap on a serial chip (filament.pos.serial-chips): on, or off.
            // A line already holding as many serials as units takes no more.
            toggleLineSerial(line, id) {
                if (line.serial_ids.includes(id)) {
                    this.setLineSerials(line, line.serial_ids.filter((x) => x !== id));
                    return;
                }

                if (line.serial_ids.length >= Math.max(1, Math.round(line.quantity))) return;

                this.setLineSerials(line, [...line.serial_ids, id]);
            },

            // ── Server boundaries ───────────────────────────────────────────
            cartPayload(includePriceApproval = false) {
                return this.cart.map((line) => ({
                    product_id: line.product_id,
                    bundle_id: line.bundle_id,
                    // The third line shape: neither product nor bundle. The
                    // server keys off this to skip repricing and every stock
                    // write (Pos::completeCheckout()).
                    is_unlisted: !! line.is_unlisted,
                    unit_id: line.unit_id ?? null,
                    // An unlisted line's optional categories; the server keeps
                    // them for that shape only (App\Support\LineCategory).
                    main_category_id: line.main_category_id ?? null,
                    sub_category_id: line.sub_category_id ?? null,
                    // Only on a line rung up from an unlisted item code, so
                    // every other payload (and its sale id) stays as it was.
                    ...(line.is_unlisted && line.unlisted_item_code_id ? { unlisted_item_code_id: line.unlisted_item_code_id } : {}),
                    name: line.name,
                    quantity: Number(line.quantity),
                    price: Number(line.price),
                    price_override: !! line.price_override && this.canEditUnitPrice && !! line.product_id,
                    price_sale_only: !! line.price_sale_only,
                    ...(includePriceApproval && line.price_override && line.price_approval_password
                        ? { price_approval_password: line.price_approval_password }
                        : {}),
                    vat_rate: Number(line.vat_rate) || 0,
                    batch_id: line.batch_id ?? null,
                    serial_ids: line.serial_ids ?? [],
                    discount_type: line.discount_type ?? null,
                    discount_value: Number(line.discount_value) || 0,
                    // Only on a quotation's lines, so every other payload (and
                    // its sale id) is exactly what it always was.
                    ...(line.quotation_item_id ? { quotation_item_id: line.quotation_item_id } : {}),
                    // A gift voucher this bill sells (addGiftVoucher()).
                    ...(line.gift_voucher_code ? { gift_voucher_code: line.gift_voucher_code, gift_voucher_terms: line.gift_voucher_terms ?? null } : {}),
                }));
            },

            /**
             * Branch switcher in the cart sidebar — a full navigation, because
             * the entire catalog, stock, bundles and held-sale list are branch
             * scoped and are rebuilt server-side.
             */
            switchBranch(branchId) {
                if (! branchId) return;
                const url = new URL(window.location.href);
                url.searchParams.set('branch_id', String(branchId));
                window.location.href = url.toString();
            },

            /**
             * Blocking picker: persist the choice server-side first, then
             * reload clean so the catalog and till list come back scoped to it.
             * Going through $wire rather than a query param keeps the branch
             * remembered for the next visit to this device.
             */
            async chooseBranch(branchId) {
                if (! branchId || this.submitting) return;
                this.submitting = true;
                this.errors = [];
                const result = await $wire.selectBranch(branchId);
                if (! result?.ok) {
                    this.submitting = false;
                    this.errors = result?.errors ?? ['Could not select that branch.'];
                    return;
                }
                window.location.reload();
            },

            // No reload: the till comes from this branch's own list, so the
            // catalogue, customers and held bills already on screen are the
            // right ones. Pos::assignTill() answers with the only things that
            // change: the till the Open Till dialog is for, its carried-forward
            // balance, and its shift if another device already opened it. A
            // reload remains the fallback when the till turns out to belong to
            // another branch, or when the answer is not one this understands.
            async assignTill() {
                if (! this.tillId || this.submitting) return;
                this.submitting = true;
                this.errors = [];

                let result;

                try {
                    result = await $wire.assignTill(this.tillId);
                } catch (e) {
                    result = null;
                }

                this.submitting = false;

                if (! result?.ok || result.branch_id !== this.selectedBranchId) {
                    window.location.reload();
                    return;
                }

                this.selectedTillId = result.till_id;
                this.tillId = result.till_id;
                this.previousClosingBalance = result.previous_closing_balance ?? null;
                this.previousClosingHidden = !! result.previous_closing_hidden;
                this.steadyCashFloat = !! result.steady_cash_float;
                this.tillCashRevealError = '';
                this.overrideOpeningBalance = false;
                this.openingNote = '';
                this.openingReason = '';
                this.openingBalance = this.previousClosingBalance !== null
                    ? Number(this.previousClosingBalance)
                    : '';

                if (result.session) {
                    this.adoptReceiptNumbers(result.receipt_numbers);
                    this.activeSession = result.session;
                }
            },

            // Carries this till's receipt numbering on from what the server
            // holds, for a till whose shift began after the page loaded.
            adoptReceiptNumbers(map) {
                if (! map || typeof map !== 'object') return;
                this.receiptNumbers = { ...(this.receiptNumbers || {}), ...map };
                window.VellixOutbox?.seedSequence?.(map);
            },

            // True once the entered amount departs from the carried-forward
            // closing balance — that's when a reason becomes mandatory. With
            // steadyCashFloat, previousClosingBalance holds the till's previous
            // opening balance: the server never sends the closing one.
            get needsOpeningReason() {
                if (this.previousClosingBalance === null) return false;
                if (this.normalTillCashOnly && this.overrideOpeningBalance) return true;
                const amount = Number(this.openingBalance);
                if (!Number.isFinite(amount)) return true;
                return Math.abs(amount - Number(this.previousClosingBalance)) > 0.001;
            },

            get openingReasonValid() {
                if (! this.needsOpeningReason) return true;
                if (! this.openingReason) return false;
                if (this.openingReason === 'other' && ! (this.openingNote || '').trim()) return false;
                return true;
            },

            // Opening and closing a till are the two things that only make
            // sense with the server: the float and the drawer count are records
            // there, and every sale in the shift is attached to them. Said
            // plainly, so a cashier who is offline knows why and what to do.
            tillNeedsConnection(what) {
                const opening = what === 'open';
                const title = opening ? 'Cannot open the till offline' : 'Cannot close the till offline';
                const body = opening
                    ? 'Opening a till records its cash float on the server, and every sale in the shift is attached to that record. Reconnect and try again.'
                    : 'Closing a till records the drawer count on the server, and the count is only right once every sale has reached it. Reconnect and try again.';

                if (window.FilamentNotification) {
                    new FilamentNotification().title(title).body(body).danger().send();
                } else {
                    this.errors = [body];
                }
            },

            // Whether the drawer's cash may be shown in the Close Till dialog:
            // always with pos.view_till_cash, otherwise once the Till
            // management password has been entered there (revealTillCash()).
            get tillCashShown() {
                return !! this.canSeeTillCash || this.tillCashRevealed;
            },

            // Behind the Till management password (tillCashBehindPassword),
            // the moment four digits are typed into the dialog's password
            // field they are checked on the server, which answers with the
            // figures this cashier may then see: the carried-forward opening
            // balance ('open') or the Close Till reconciliation ('close').
            // Opening or closing still sends the password again; the server
            // checks it there too.
            async revealTillCash(what) {
                this.tillCashRevealError = '';

                if (! this.tillCashBehindPassword || this.tillCashRevealing) return;
                if (what === 'open' && (! this.previousClosingHidden || this.previousClosingBalance !== null)) return;
                if (what === 'close' && this.tillCashRevealed) return;

                const password = String(this.tillManagementApprovalPassword ?? '');
                if (! /^\d{4}$/.test(password)) return;

                this.tillCashRevealing = true;

                let result;

                try {
                    result = what === 'open'
                        ? await $wire.revealOpeningBalance(password, this.selectedTillId ?? this.tillId ?? null)
                        : await $wire.revealCloseReconciliation(password);
                } catch (e) {
                    result = { ok: false, errors: ['Could not check the password. Check the connection and try again.'] };
                }

                this.tillCashRevealing = false;

                if (! result?.ok) {
                    this.tillCashRevealError = (result?.errors ?? ['Could not check the password.'])[0];
                    return;
                }

                if (what === 'open') {
                    this.previousClosingBalance = result.previous_closing_balance ?? null;
                    // Nothing to carry forward after all (unlikely, but the
                    // dialog then asks for the amount as for a first shift).
                    if (this.previousClosingBalance === null) this.previousClosingHidden = false;
                    this.overrideOpeningBalance = false;
                    this.openingNote = '';
                    this.openingReason = '';
                    this.openingBalance = this.previousClosingBalance !== null
                        ? Number(this.previousClosingBalance)
                        : '';
                    return;
                }

                // The dialog may have been closed while the password was checked.
                if (! this.closeTillOpen) return;

                this.reconciliation = result.reconciliation;
                this.tillCashRevealed = true;
            },

            async startSession() {
                if (navigator.onLine === false) {
                    this.tillNeedsConnection('open');
                    return;
                }

                this.submitting = true;
                this.errors = [];

                if (this.previousClosingHidden && this.previousClosingBalance === null) {
                    this.submitting = false;
                    this.errors = ['Enter the Till management password to see the opening balance first.'];
                    return;
                }

                const amount = Number(this.openingBalance);

                if (!Number.isFinite(amount) || amount < 0) {
                    this.submitting = false;
                    this.errors = ['Please enter a valid opening balance.'];
                    return;
                }

                if (this.approvalNeeded?.pos_till_management && !/^\d{4}$/.test(String(this.tillManagementApprovalPassword ?? ''))) {
                    this.submitting = false;
                    this.errors = ['Enter the 4-digit Till management approval password.'];
                    return;
                }

                if (this.needsOpeningReason && ! this.openingReason) {
                    this.submitting = false;
                    this.errors = ['Please select a reason for the different opening balance.'];
                    return;
                }

                if (this.needsOpeningReason && this.openingReason === 'other' && ! (this.openingNote || '').trim()) {
                    this.submitting = false;
                    this.errors = ['Please describe the reason for the different opening balance.'];
                    return;
                }

                let result;

                try {
                    result = await $wire.startSession(
                        amount,
                        this.needsOpeningReason ? ((this.openingNote || '').trim() || null) : null,
                        this.needsOpeningReason ? (this.openingReason || null) : null,
                        // The till this dialog is for. Closing a shift forgets the
                        // device's till on the server, so it is sent every time.
                        this.selectedTillId ?? this.tillId ?? null,
                        this.overrideOpeningBalance,
                        this.tillManagementApprovalPassword || null
                    );
                } catch (e) {
                    this.submitting = false;
                    this.tillNeedsConnection('open');
                    return;
                }

                this.submitting = false;

                if (! result?.ok) {
                    this.errors = result?.errors ?? ['Could not open the session.'];
                    return;
                }

                // No reload: the branch (and everything branch-scoped —
                // catalog, bundles, customers, held sales) is already loaded
                // and already correct, since assignTill() fixed the branch
                // before this dialog could even open. Patching activeSession
                // (and the till's receipt numbering) is all that changed.
                this.adoptReceiptNumbers(result.receipt_numbers);
                this.activeSession = result.session;
                this.tillManagementApprovalPassword = '';
                this.tillCashRevealError = '';
            },

            // Sales still only on this device are not in the drawer's books yet,
            // so closing now would count the cash against invoices that are
            // missing theirs. The list says so and offers a backup.
            closeBlockedByOutbox() {
                if ((window.VellixOutbox?.count() ?? 0) === 0) return false;

                window.VellixOutbox.openModal('till');

                return true;
            },

            openCloseTill() {
                if (this.closeBlockedByOutbox()) return;

                if (navigator.onLine === false) {
                    this.tillNeedsConnection('close');
                    return;
                }

                this.closeTillOpen = true;
                this.errors = [];
                this.tillManagementApprovalPassword = '';
                this.tillCashRevealed = false;
                this.tillCashRevealError = '';
                this.countedCash = null;
                this.closeNeedsReason = false;
                this.closingNote = '';
                this.closingReason = '';
                this.reconciliation = null;
                // A steady cash float only asks to confirm: no figures to load.
                if (! this.steadyCashFloat) this.loadReconciliation();
            },

            async loadReconciliation() {
                let result;

                try {
                    result = await $wire.sessionReconciliation();
                } catch (e) {
                    this.closeTillOpen = false;
                    this.tillNeedsConnection('close');
                    return;
                }

                if (result?.ok) {
                    // Not over figures the password has already shown.
                    if (! this.tillCashRevealed) this.reconciliation = result.reconciliation;
                } else {
                    this.closeTillOpen = false;
                }
            },

            get hasVariance() {
                // Counted blind (no pos.view_till_cash, password not entered):
                // the server says when the count is off, and only then is a
                // reason asked for.
                if (! this.tillCashShown) return this.closeNeedsReason;
                const counted = parseFloat(this.countedCash) || 0;
                return this.countedCash !== null && this.countedCash !== '' && Math.abs(counted - (Number(this.reconciliation?.expected_balance) || 0)) > 0.001;
            },

            get variance() {
                const counted = parseFloat(this.countedCash) || 0;
                return counted - (Number(this.reconciliation?.expected_balance) || 0);
            },

            get canOpenTill() {
                const amount = Number(this.openingBalance);
                if (this.previousClosingHidden && this.previousClosingBalance === null) return false;
                if (!Number.isFinite(amount) || amount < 0 || this.openingBalance === '') return false;
                if (! this.openingReasonValid) return false;
                if (this.approvalNeeded?.pos_till_management && !/^\d{4}$/.test(String(this.tillManagementApprovalPassword ?? ''))) return false;
                return true;
            },

            get closingReasonValid() {
                if (! this.hasVariance) return true;
                if (! this.closingReason) return false;
                if (this.closingReason === 'other' && ! (this.closingNote || '').trim()) return false;
                return true;
            },

            // A drawer that doesn't reconcile cannot be closed without
            // saying why — mirrors needsOpeningReason above, and the server
            // enforces the same rule regardless (PosSessionService::close()),
            // so this is what stops the round-trip rather than what
            // guarantees the rule.
            get canCloseTill() {
                // Counting is optional, blind or not, with or without the
                // password: a blank count closes on the system's expected
                // balance (Pos::closeSession()).
                if (this.approvalNeeded?.pos_till_management && !/^\d{4}$/.test(String(this.tillManagementApprovalPassword ?? ''))) return false;
                return this.closingReasonValid;
            },

            async closeSession() {
                // Checked again here, not only when the dialog opened: a sale
                // could have been rung up and kept while it was open.
                if (this.closeBlockedByOutbox()) return;

                this.submitting = true;
                this.errors = [];

                // Blank: the server closes on its own expected balance.
                const countedCash =
                    this.countedCash === null || this.countedCash === ''
                        ? null
                        : Number(this.countedCash);

                if (this.hasVariance && ! this.closingReason) {
                    this.submitting = false;
                    this.errors = ['Please select a reason for the cash variance.'];
                    return;
                }

                if (this.hasVariance && this.closingReason === 'other' && ! (this.closingNote || '').trim()) {
                    this.submitting = false;
                    this.errors = ['Please describe the reason for the cash variance.'];
                    return;
                }

                if (this.approvalNeeded?.pos_till_management && !/^\d{4}$/.test(String(this.tillManagementApprovalPassword ?? ''))) {
                    this.submitting = false;
                    this.errors = ['Enter the 4-digit Till management approval password.'];
                    return;
                }

                let result;

                try {
                    result = await $wire.closeSession(
                        countedCash,
                        this.hasVariance ? ((this.closingNote || '').trim() || null) : null,
                        this.hasVariance ? (this.closingReason || null) : null,
                        this.tillManagementApprovalPassword || null
                    );
                } catch (e) {
                    this.submitting = false;
                    this.tillNeedsConnection('close');
                    return;
                }

                this.submitting = false;

                if (! result?.ok) {
                    this.errors = result?.errors ?? ['Could not close the till.'];
                    // A blind count that does not match: ask for the reason.
                    // Normal-only/TA closes use a different server message
                    // because their expected figure is visible to the cashier.
                    const needsVarianceReason = this.errors.some((error) =>
                        /Choose a reason for the difference|does not match.*expected balance|does not match what the till expects|reason for the (overage|shortage)/i.test(String(error))
                    );
                    if (! this.tillCashShown && needsVarianceReason) {
                        this.closeNeedsReason = true;
                    }
                    return;
                }

                this.applyTillClosed(result);
            },

            async printTaReport() {
                // Check if approval is needed
                if (! this.approvalNeeded?.pos_cash_out) {
                    this.doPrintTaReport();
                    return;
                }

                // Ask for Administrator approval first
                this.dayReportApprovalOpen = true;
                this.dayReportApprovalCode = '';
                this.dayReportApprovalError = '';
                this.$nextTick(() => this.$refs.dayReportApprovalInput?.focus());
            },

            closeDayReportApproval() {
                this.dayReportApprovalOpen = false;
                this.dayReportApprovalCode = '';
                this.dayReportApprovalError = '';
            },

            async submitDayReportApproval() {
                if (this.dayReportApprovalBusy) return;

                const code = String(this.dayReportApprovalCode ?? '').trim();
                if (code === '') {
                    this.dayReportApprovalError = 'Enter a Till management or Administrator approval password.';
                    return;
                }

                this.dayReportApprovalBusy = true;
                this.dayReportApprovalError = '';

                try {
                    const result = await $wire.verifyDayReportApproval(code);
                    if (! result?.ok) {
                        this.dayReportApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.dayReportApprovalBusy = false;
                        return;
                    }

                    // Password verified - print the report
                    this.dayReportApprovalOpen = false;
                    this.dayReportApprovalCode = '';
                    this.dayReportApprovalError = '';
                    this.dayReportApprovalBusy = false;

                    this.doPrintTaReport();
                } catch (_) {
                    this.dayReportApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.dayReportApprovalBusy = false;
                }
            },

            async doPrintTaReport() {
                try {
                    const result = await $wire.printTaReport();
                    if (! result?.ok) {
                        alert(result?.errors?.join('\n') || 'Could not print TA report.');
                        return;
                    }

                    // Print the report HTML
                    const frame = document.createElement('iframe');
                    frame.style.cssText = 'position:fixed;left:-10000px;width:80mm;height:100mm';
                    document.body.appendChild(frame);
                    frame.contentDocument.open();
                    frame.contentDocument.write(result.html);
                    frame.contentDocument.close();
                    frame.contentWindow.focus();
                    frame.contentWindow.print();
                    setTimeout(() => frame.remove(), 1000);
                } catch (e) {
                    alert('Could not print TA report.');
                }
            },

            // The till is closed on the server, which has forgotten this
            // device's till: back to the Open Till dialog for the same till,
            // with the balance the response says carries forward, and the
            // Z-report ready to print (printing is the cashier's call, from
            // the modal's own button, never automatic). Used by closeSession()
            // and finishCashierClose().
            applyTillClosed(result) {
                this.activeSession = null;
                this.tillManagementApprovalPassword = '';
                this.tillCashRevealed = false;
                this.tillCashRevealError = '';
                this.closeTillOpen = false;
                this.reconciliation = null;

                // Keep the selected till so the Open Till dialog can use it.
                this.tillId = this.selectedTillId;

                // The response already carries exactly the figure
                // latestPreviousClosingBalance() would otherwise be asked
                // for over a second round-trip — see Pos::closedTillResponse().
                // Behind the Till management password it is held back
                // (previous_closing_hidden) until the next opening's password.
                this.previousClosingBalance = result.previous_closing_balance ?? null;
                this.previousClosingHidden = !! result.previous_closing_hidden;
                this.steadyCashFloat = !! result.steady_cash_float;

                // Reset the Open Till dialog back to its default, carried-forward state.
                this.overrideOpeningBalance = false;
                this.openingNote = '';
                this.openingReason = '';
                this.closingNote = '';
                this.closingReason = '';
                this.openingBalance = this.previousClosingBalance !== null
                    ? Number(this.previousClosingBalance)
                    : '';

                this.tillCloseReceiptHtml = result.receipt?.html ?? '';
                this.tillClosedOpen = !! result.receipt?.html;
            },

            closeTillClosedModal() {
                this.tillClosedOpen = false;
                this.tillCloseReceiptHtml = '';
            },

            printTillCloseReceipt() {
                this.printDocument(this.tillCloseReceiptHtml, 'thermal80');
            },

            openWithdraw() {
                // No prompt unless the business uses approval passwords, and never
                // for whoever manages them (ApprovalPasswords::asks()).
                if (! this.approvalNeeded?.pos_cash_out) {
                    this.openWithdrawForm();
                    return;
                }

                // Ask for Administrator approval first
                this.cashOutApprovalOpen = true;
                this.cashOutApprovalCode = '';
                this.cashOutApprovalError = '';
                this.$nextTick(() => this.$refs.cashOutApprovalInput?.focus());
            },

            closeCashOutApproval() {
                this.cashOutApprovalOpen = false;
                this.cashOutApprovalCode = '';
                this.cashOutApprovalError = '';
            },

            async submitCashOutApproval() {
                if (this.cashOutApprovalBusy) return;

                const code = String(this.cashOutApprovalCode ?? '').trim();
                if (code === '') {
                    this.cashOutApprovalError = 'Enter a Till management or Administrator password assigned to this till.';
                    return;
                }

                this.cashOutApprovalBusy = true;
                this.cashOutApprovalError = '';

                try {
                    const result = await $wire.verifyCashOutApproval(code);
                    if (! result?.ok) {
                        this.cashOutApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.cashOutApprovalBusy = false;
                        return;
                    }

                    // Password verified - open the cash withdrawal form
                    this.cashOutApprovalOpen = false;
                    this.cashOutApprovalCode = '';
                    this.cashOutApprovalError = '';
                    this.cashOutApprovalBusy = false;

                    this.openWithdrawForm();
                } catch (_) {
                    this.cashOutApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.cashOutApprovalBusy = false;
                }
            },

            openWithdrawForm() {
                this.withdrawOpen = true;
                this.errors = [];
                this.cmType = 'out';
                this.cmAmount = 0;
                this.cmReasonId = null;
                this.cmNote = '';
                this.reconciliation = null;
                this.loadReconciliation();
            },

            openStockWithdrawal() {
                // No prompt unless the business uses approval passwords, and never
                // for whoever manages them (ApprovalPasswords::asks()).
                if (! this.approvalNeeded?.pos_stock_withdrawal) {
                    window.location.href = '{{ \App\Filament\Resources\StockWithdrawalResource::getUrl("index") }}';
                    return;
                }

                // Ask for Administrator approval first
                this.stockWithdrawalApprovalOpen = true;
                this.stockWithdrawalApprovalCode = '';
                this.stockWithdrawalApprovalError = '';
                this.$nextTick(() => this.$refs.stockWithdrawalApprovalInput?.focus());
            },

            closeStockWithdrawalApproval() {
                this.stockWithdrawalApprovalOpen = false;
                this.stockWithdrawalApprovalCode = '';
                this.stockWithdrawalApprovalError = '';
            },

            async submitStockWithdrawalApproval() {
                if (this.stockWithdrawalApprovalBusy) return;

                const code = String(this.stockWithdrawalApprovalCode ?? '').trim();
                if (code === '') {
                    this.stockWithdrawalApprovalError = 'Enter a Till management or Administrator password assigned to this till.';
                    return;
                }

                this.stockWithdrawalApprovalBusy = true;
                this.stockWithdrawalApprovalError = '';

                try {
                    const result = await $wire.verifyStockWithdrawalApproval(code);
                    if (! result?.ok) {
                        this.stockWithdrawalApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.stockWithdrawalApprovalBusy = false;
                        return;
                    }

                    // Password verified - navigate to stock withdrawals
                    this.stockWithdrawalApprovalOpen = false;
                    this.stockWithdrawalApprovalCode = '';
                    this.stockWithdrawalApprovalError = '';
                    this.stockWithdrawalApprovalBusy = false;

                    window.location.href = '{{ \App\Filament\Resources\StockWithdrawalResource::getUrl("index") }}';
                } catch (_) {
                    this.stockWithdrawalApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.stockWithdrawalApprovalBusy = false;
                }
            },

            // Set when a blind count was refused for not matching (closeSession()).
            closeNeedsReason: false,

            get availableCash() {
                return Number(this.reconciliation?.expected_balance) || 0;
            },

            get cmExceedsAvailable() {
                // Without the drawer figure the server is the one to say so.
                if (! this.canSeeTillCash) return false;
                return this.cmType === 'out' && Number(this.cmAmount) > this.availableCash;
            },

            get noteRequired() {
                if (! this.cmReasonId) return false;
                const reason = (this.cashMovementReasons || []).find((r) => Number(r.id) === Number(this.cmReasonId));
                return reason?.requires_note ?? false;
            },

            get cmCanSubmit() {
                return Number(this.cmAmount) > 0
                    && (this.cmType === 'in' || !! this.cmReasonId)
                    && (! this.noteRequired || this.cmNote.trim().length > 0)
                    && ! this.cmExceedsAvailable;
            },

            async submitCashMovement() {
                this.errors = [];
                const result = await $wire.createCashMovement({
                    type: this.cmType,
                    amount: Number(this.cmAmount),
                    reason_id: this.cmReasonId || null,
                    note: this.cmNote.trim() || null,
                });
                if (! result?.ok) {
                    this.errors = result?.errors ?? ['Could not record the cash movement.'];
                    return;
                }
                this.withdrawOpen = false;

                // Prefer the balance the server already computed (one less round-trip);
                // fallback to full reconciliation when the server didn't return it.
                if (result?.expected_balance !== undefined && result.expected_balance !== null) {
                    const bal = Number(result.expected_balance);
                    if (this.activeSession) {
                        this.activeSession = { ...this.activeSession, expected_cash: bal };
                    }
                    if (this.reconciliation) {
                        this.reconciliation = { ...this.reconciliation, expected_balance: bal };
                    }
                } else {
                    const rec = await $wire.sessionReconciliation();
                    if (rec?.ok && rec.reconciliation) {
                        this.reconciliation = rec.reconciliation;
                        if (this.activeSession) {
                            this.activeSession = { ...this.activeSession, expected_cash: rec.reconciliation.expected_balance };
                        }
                    }
                }

                if (result?.receipt_html) {
                    this.cmReceiptHtml = result.receipt_html;
                    this.cmReceiptOpen = true;
                }
            },

            closeCmReceipt() {
                this.cmReceiptOpen = false;
                this.cmMovement = null;
                this.cmReceiptHtml = '';
            },

            printCmReceipt() {
                // Same isolated-document path as the sale receipt — a cash
                // movement slip is always the 80mm roll.
                this.printDocument(this.cmReceiptHtml, 'thermal80');
            },

            // ── Editing a completed sale's payment ──────────────────────

            // The sale the payment dialog works on: the one just completed,
            // whose invoice the server already holds. An instant sale still
            // on its way there has no invoice to re-tender yet.
            get payEditInvoiceId() {
                return this.lastReceipt?.invoice_id ?? null;
            },

            get payEditTendered() {
                return this.cents(this.payEditTenders.reduce((sum, t) => sum + (Number(t.amount) || 0), 0));
            },

            get payEditTotal() {
                return this.cents(Number(this.payEditSale?.net_total) || 0);
            },

            get payEditChange() {
                return this.cents(Math.max(0, this.payEditTendered - this.payEditTotal));
            },

            get payEditRemaining() {
                return this.cents(Math.max(0, this.payEditTotal - this.payEditTendered));
            },

            get payEditMethodNeedsReference() {
                return !! (this.payEditSale?.methods ?? []).find((m) => m.code === this.payEditMethod)?.requires_reference;
            },

            // The sale's branch's card machines (Pos::salePayment()).
            get payEditMachines() {
                return this.payEditSale?.card_machines ?? [];
            },

            // As at the till: the one picked, else the only one there is.
            get payEditChosenMachineId() {
                const ids = this.payEditMachines.map((m) => m.id);
                if (ids.includes(this.payEditCardMachineId)) return this.payEditCardMachineId;

                return ids.length === 1 ? ids[0] : null;
            },

            payEditMachineName(id) {
                return this.payEditMachines.find((m) => m.id === id)?.name ?? '';
            },

            // Why Save is not available yet, or '' when it is. Every rule here
            // is enforced again in Pos::updateSalePayment() — this is only so
            // the cashier is told before pressing it.
            get payEditBlocker() {
                if (! this.payEditTenders.length) return 'Add what the customer paid.';
                // The same rule the server applies: change comes out of the
                // drawer, so nothing but cash can be over the total.
                if (this.payEditTendered - this.payEditCash > this.payEditTotal + 0.001) {
                    return 'Only cash can be handed over above the sale total.';
                }
                if (this.payEditRemaining > 0.001 && ! this.payEditSale?.has_customer) {
                    return 'A walk-in sale has to be paid in full.';
                }
                if (this.payEditRemaining > 0.001 && ! this.creditSalesEnabled) {
                    return 'Credit sales are not allowed — the sale has to be paid in full.';
                }
                if (this.payEditMachines.length && this.payEditTenders.some((t) => t.method === 'card' && ! t.card_machine_id)) {
                    return 'Each card payment names its card machine — remove it and add it again with one.';
                }

                return '';
            },

            get payEditCash() {
                return this.cents(this.payEditTenders
                    .filter((t) => t.method === 'cash')
                    .reduce((sum, t) => sum + (Number(t.amount) || 0), 0));
            },

            async openPayEdit() {
                const id = this.payEditInvoiceId;

                if (! id) {
                    new FilamentNotification()
                        .title('Not on the server yet')
                        .body('The payment can be corrected once the sale reaches the server — a moment away.')
                        .warning()
                        .send();

                    return;
                }

                this.payEditOpen = true;
                this.payEditLoading = true;
                this.payEditError = '';
                this.payEditSale = null;
                this.payEditTenders = [];
                this.payEditAmount = '';
                this.payEditReference = '';
                this.payEditCardMachineId = this.pmCardMachineId;

                let result;
                try {
                    result = await $wire.salePayment(id);
                } catch (_) {
                    this.payEditLoading = false;
                    this.payEditError = 'Could not load the payment. Check the connection and try again.';

                    return;
                }

                this.payEditLoading = false;

                if (! result?.ok) {
                    this.payEditError = (result?.errors ?? ['This sale cannot be corrected.']).join('\n');

                    return;
                }

                this.payEditSale = result;
                this.payEditError = result.can_edit ? '' : (result.reason ?? '');
                // What it was paid with, ready to be changed: a cashier
                // usually corrects one figure, not the whole tender.
                this.payEditTenders = result.can_edit
                    ? (result.payments ?? []).map((p) => ({
                        method: p.method,
                        // The cash actually handed over, not the part of it
                        // the sale kept: that is the figure being corrected.
                        amount: p.method === 'cash' ? this.cents(Number(p.amount) + Number(result.change || 0)) : this.cents(Number(p.amount)),
                        reference: p.reference ?? null,
                        card_machine_id: p.card_machine_id ?? null,
                    }))
                    : [];
                this.payEditMethod = (result.methods ?? [])[0]?.code ?? 'cash';
            },

            closePayEdit() {
                this.payEditOpen = false;
                this.payEditError = '';
                this.payEditAmount = '';
                this.payEditReference = '';
            },

            payEditAdd() {
                const amount = parseFloat(this.payEditAmount);

                if (! (amount > 0)) {
                    this.payEditError = 'Enter the amount paid.';

                    return;
                }

                if (this.payEditMethodNeedsReference && ! String(this.payEditReference).trim()) {
                    this.payEditError = 'Enter the reference for this payment.';

                    return;
                }

                const machineId = this.payEditMethod === 'card' ? this.payEditChosenMachineId : null;
                if (this.payEditMethod === 'card' && this.payEditMachines.length && ! machineId) {
                    this.payEditError = 'Choose the card machine the card went through.';

                    return;
                }

                this.payEditError = '';
                this.payEditTenders.push({
                    method: this.payEditMethod,
                    amount: this.cents(amount),
                    reference: String(this.payEditReference).trim() || null,
                    card_machine_id: machineId,
                });
                this.payEditAmount = '';
                this.payEditReference = '';
            },

            payEditRemove(i) {
                this.payEditTenders.splice(i, 1);
                this.payEditError = '';
            },

            // Clears the tender list back to one cash line for the whole sale
            // — the usual correction, in one tap.
            payEditAllCash() {
                this.payEditError = '';
                this.payEditTenders = [{ method: 'cash', amount: this.payEditTotal, reference: null }];
            },

            async confirmPayEdit() {
                if (this.payEditBusy || this.payEditBlocker || ! this.payEditSale?.can_edit) return;

                this.payEditBusy = true;
                let result;
                try {
                    result = await $wire.updateSalePayment(this.payEditSale.invoice_id, {
                        payments: this.payEditTenders.map((t) => ({
                            method: t.method,
                            amount: Number(t.amount),
                            reference: t.reference,
                            card_machine_id: t.card_machine_id ?? null,
                        })),
                    });
                } catch (_) {
                    this.payEditBusy = false;
                    this.payEditError = 'Could not save the payment. Check the connection and try again.';

                    return;
                }

                this.payEditBusy = false;

                if (! result?.ok) {
                    this.payEditError = (result?.errors ?? ['Could not save the payment.']).join('\n');

                    return;
                }

                this.applyPayEdit(result);
                this.payEditOpen = false;

                new FilamentNotification()
                    .title('Payment updated')
                    .body(result.change > 0.001
                        ? 'Change to return: ' + this.money(result.change)
                        : (result.balance > 0.001 ? this.money(result.balance) + ' left on account.' : 'Paid in full.'))
                    .success()
                    .send();
            },

            // The sale is the same sale: only its payment, its receipt and
            // the drawer have moved. Everything here comes back with the
            // correction (PosSaleResponse), so nothing is re-fetched.
            applyPayEdit(result) {
                this.applyCorrectedReceipt(result.receipt);

                if (result.reconciliation) {
                    this.reconciliation = result.reconciliation;

                    if (this.activeSession) {
                        this.activeSession = {
                            ...this.activeSession,
                            expected_cash: result.reconciliation.expected_balance,
                        };
                    }
                }

                // Keyboard billing's last-sale panel keeps its own snapshot of
                // the money (the cart it was taken from is long gone).
                if (this.kbLastSale) {
                    this.kbLastSale = {
                        ...this.kbLastSale,
                        tendered: this.cents(result.tendered ?? 0),
                        change: this.cents(result.change ?? 0),
                        balance: this.cents(result.balance ?? 0),
                        methods: result.methods_label || this.kbLastSale.methods,
                    };
                }
            },

            // The receipt of a sale corrected after it was completed.
            applyCorrectedReceipt(receipt) {
                if (! receipt) return;

                this.lastReceipt = { ...(this.lastReceipt ?? {}), ...receipt };
                this.receiptPaper = 'thermal80';

                if (typeof receipt.html === 'string' && receipt.can_print) {
                    this.receiptLoading = false;
                    this.receiptHtml = receipt.html;
                    // The copy this till built still says what was corrected:
                    // going to A4 and back must not bring it back.
                    if (this.localReceiptHtml) this.localReceiptHtml = receipt.html;
                }
            },

            // ── Changing who made a completed sale ──────────────────────
            // The employees alone (Pos::updateSaleEmployees()): the sale, its
            // money and its stock stand. Same window as Edit payment.

            get empEditMatches() {
                const query = String(this.empEditQuery ?? '').trim().toLowerCase();
                // Someone on the sale who has since left is still listed, so
                // they can be taken off.
                const known = new Set(this.employees.map((e) => e.id));
                const all = [...(this.empEditSale?.employees ?? []).filter((e) => ! known.has(e.id)), ...this.employees];
                if (! query) return all;

                const exact = all.filter((e) => e.id.toLowerCase() === query);
                const rest = all.filter((e) => e.id.toLowerCase() !== query
                    && (e.id.toLowerCase().includes(query) || e.name.toLowerCase().includes(query)));

                return [...exact, ...rest];
            },

            get empEditChanged() {
                const was = (this.empEditSale?.employees ?? []).map((e) => e.id);

                return was.length !== this.empEditIds.length || was.some((id) => ! this.empEditIds.includes(id));
            },

            empEditName(id) {
                return (this.empEditSale?.employees ?? []).find((e) => e.id === id)?.name ?? this.employeeLabel(id);
            },

            async openEmpEdit() {
                const id = this.lastReceipt?.invoice_id;

                if (! id) {
                    new FilamentNotification()
                        .title('Not on the server yet')
                        .body('The employee can be changed once the sale reaches the server — a moment away.')
                        .warning()
                        .send();

                    return;
                }

                this.empEditOpen = true;
                this.empEditLoading = true;
                this.empEditError = '';
                this.empEditSale = null;
                this.empEditIds = [];
                this.empEditQuery = '';
                this.empEditIndex = -1;

                let result;
                try {
                    result = await $wire.saleEmployees(id);
                } catch (_) {
                    result = { ok: false, errors: ['Could not load the employees. Check the connection and try again.'] };
                }

                this.empEditLoading = false;
                if (! this.empEditOpen) return;

                if (! result?.ok) {
                    this.empEditError = (result?.errors ?? ['This sale cannot be corrected.']).join(' ');

                    return;
                }

                this.empEditSale = result;
                this.empEditIds = result.employees.map((e) => e.id);

                // Not under a finger: it would bring the keyboard up.
                if (! this.touchInput) {
                    this.$nextTick(() => setTimeout(() => document.querySelector('[data-emp-edit-search]')?.focus(), 0));
                }
            },

            closeEmpEdit() {
                if (this.empEditBusy) return;
                this.empEditOpen = false;
                this.empEditError = '';
            },

            empEditToggle(id) {
                if (this.empEditBusy) return;
                this.empEditError = '';
                this.empEditIds = this.empEditIds.includes(id)
                    ? this.empEditIds.filter((selected) => selected !== id)
                    : [...this.empEditIds, id];
                this.empEditQuery = '';
                this.empEditIndex = -1;
            },

            // ↑ ↓ choose, Enter selects or removes; Enter again, with nothing
            // highlighted, saves.
            empEditKeys(e) {
                const list = this.empEditMatches;

                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (! list.length) return;
                    this.empEditIndex = Math.max(0, Math.min(list.length - 1, this.empEditIndex + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => document.querySelector('[data-emp-edit-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;
                }

                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (e.repeat) return;
                    const employee = this.empEditIndex >= 0 ? list[Math.min(this.empEditIndex, list.length - 1)] : null;
                    if (employee) this.empEditToggle(employee.id);
                    else if (! String(this.empEditQuery).trim()) this.confirmEmpEdit();
                }
            },

            async confirmEmpEdit() {
                if (this.empEditBusy || ! this.empEditSale) return;
                if (! this.empEditChanged) return this.closeEmpEdit();

                const invoiceId = this.empEditSale.invoice_id;
                this.empEditBusy = true;
                this.empEditError = '';

                let result;
                try {
                    result = await $wire.updateSaleEmployees(invoiceId, [...this.empEditIds]);
                } catch (_) {
                    result = { ok: false, errors: ['Could not save the employees. Check the connection and try again.'] };
                }

                this.empEditBusy = false;

                if (! result?.ok) {
                    this.empEditError = (result?.errors ?? ['Could not save the employees.']).join(' ');

                    return;
                }

                const names = result.employees.map((e) => e.name).join(', ');

                if (Number(this.lastReceipt?.invoice_id) === Number(invoiceId)) {
                    this.applyCorrectedReceipt(result.receipt);
                    if (this.kbLastSale) this.kbLastSale = { ...this.kbLastSale, employees: names };
                }

                this.empEditOpen = false;

                new FilamentNotification()
                    .title('Employee updated')
                    .body(result.invoice_number + ': ' + (names || 'General'))
                    .success()
                    .send();
            },

            // ── Returns at the till ─────────────────────────────────────
            //
            // A customer coming back with goods is standing at the counter, so
            // the terminal takes the return rather than sending somebody to the
            // Returns screen. Every rule that matters lives on the server
            // (ReturnService, RefundOptions); this is the counter's half of it.

            @include('filament.pos.return-methods')

            @include('filament.pos.discount-limit-methods')
            @include('filament.pos.catalog-methods')

            @include('filament.pos.deal-methods')

            // Server quantities include unit conversions and concurrent sales.
            applyReturnStock(lines) {
                for (const line of lines) {
                    if (! line.product_id) continue;

                    const product = window.VellixCatalog.byId(this.products, line.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);

                    if (! product) continue;

                    product.quantity = Number(line.quantity) || 0;
                }
            },

            // ── Taking the sale just completed back ─────────────────────
            //
            // The whole sale, not just its money: the invoice is voided, its
            // stock restored and its lines put back in the bill to be re-rung
            // at whatever they should have been — a price, a quantity, an item
            // that should not have been there. Offered only while that sale is
            // still the one on the screen (the Sale Complete panel), never
            // chosen out of a list of the shift's sales afterwards: by then
            // the till has moved on, and so have its stock and its takings.
            //
            // payEdit is the smaller correction beside it — the money alone,
            // leaving the invoice standing.
            get canEditLastSale() {
                return !! this.allowAmend
                    && ! this.amending
                    && ! this.cart.length
                    && !! this.lastReceipt?.invoice_id;
            },

            async editLastSale() {
                if (this.amending) {
                    new FilamentNotification()
                        .title('Finish the current correction first')
                        .body('The original invoice was voided. Complete its corrected bill before starting another correction.')
                        .warning()
                        .send();

                    return false;
                }

                if (! this.lastReceipt?.invoice_id) {
                    new FilamentNotification()
                        .title('Not on the server yet')
                        .body('The sale can be taken back once it reaches the server — a moment away.')
                        .warning()
                        .send();

                    return false;
                }

                if (this.cart.length) {
                    new FilamentNotification()
                        .title('Finish this bill first')
                        .body('Taking the last sale back replaces the bill on screen.')
                        .warning()
                        .send();

                    return false;
                }

                this.amendLoading = true;
                let amended;
                try {
                    amended = await $wire.amendSale(this.lastReceipt.invoice_id);
                } catch (_) {
                    this.amendLoading = false;
                    new FilamentNotification()
                        .title('Could not take the sale back')
                        .body('Check the connection and try again.')
                        .danger()
                        .send();

                    return false;
                }

                this.amendLoading = false;

                if (! amended?.ok) {
                    new FilamentNotification()
                        .title('Could not take the sale back')
                        .body((amended?.errors ?? ['The sale could not be amended.']).join(' '))
                        .danger()
                        .send();

                    return false;
                }

                this.hydrateCart(amended.payload);
                if (this.draftKey && window.VellixDraft) {
                    this.queueDraftSave();
                    window.VellixDraft.flush();
                }

                // The voided sale is not a sale any more: nothing of it stays
                // on screen to print or correct.
                this.saleCompleteOpen = false;
                this.payEditOpen = false;
                this.lastReceipt = null;
                this.receiptHtml = '';
                this.kbLastSale = null;
                // The server now links the next checkout to the voided sale, so
                // that checkout has to reach it directly (see instantBlockers).
                this.amending = true;

                return true;
            },

            // Rehydrates the cart from a held sale / amended sale snapshot
            hydrateCart(payload) {
                const { header, items } = payload;
                this.customerId = header.customer_id ? String(header.customer_id) : '';
                this.discountType = header.discount_type ?? 'fixed';
                this.discountValue = Number(header.discount_value) || 0;
                // A held exchange comes back whole — or with the reason it can
                // no longer go through (Pos::resumeSale()).
                this.exchange = header.exchange ?? null;
                // A quotation sent to the POS (Pos::withQuotation()).
                this.quotation = header.quotation ?? null;
                // A sale taken back (Pos::amendSale()) keeps its employees.
                if (Array.isArray(header.employee_ids)) this.selectedEmployeeIds = [...header.employee_ids];
                this.cart = (items ?? []).map((item, index) => {
                    // Packaging is kept apart from `products`, and has deals too.
                    const product = window.VellixCatalog.byId(this.products, item.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, item.product_id) ?? null;
                    // A quotation's line arrives with no lot: it starts on the
                    // product's next lot to sell, if it has one in stock.
                    const quotedLot = item.quotation_item_id && ! item.stock_batch_id ? (product?.front_lot ?? null) : null;
                    const batchId = item.stock_batch_id ?? quotedLot?.id ?? null;
                    const selectedLot = product?.front_lot?.id === batchId ? product.front_lot : quotedLot;
                    return {
                        key: 'r' + index + '-' + Date.now(),
                        product_id: item.product_id,
                        quotation_item_id: item.quotation_item_id ?? null,
                        quoted_price: item.quotation_item_id ? Number(item.quoted_price) || 0 : null,
                        ...(quotedLot ? {
                            _lot_number: quotedLot.internal_batch_number,
                            _new_lot: !! quotedLot.is_new,
                            _lot_expiry: quotedLot.expiry_date ?? null,
                            _lot_avail: Number(quotedLot.available_quantity) || 0,
                        } : {}),
                        bundle_id: item.product_bundle_id,
                        is_unlisted: !! item.is_unlisted || !! item.gift_voucher_code,
                        gift_voucher_code: item.gift_voucher_code ?? null,
                        gift_voucher_terms: item.gift_voucher_terms ?? null,
                        unit_id: item.unit_id ?? null,
                        main_category_id: item.main_category_id ?? null,
                        sub_category_id: item.sub_category_id ?? null,
                        unlisted_item_code_id: item.unlisted_item_code_id ?? null,
                        unlisted_code: this.unlistedCodeText(item.unlisted_item_code_id) || null,
                        name: item.product_name,
                        code: product?.sku ?? null,
                        price: Number(item.unit_price) || 0,
                        price_override: !! item.price_override && this.canEditUnitPrice,
                        _base_price: Number(item.unit_price) || 0,
                        limit_price: item.limit_price ?? null,
                        max_discount: item.max_discount ?? null,
                        vat_rate: Number(item.vat_rate) || 0,
                        quantity: Number(item.quantity) || 0,
                        discount_type: item.discount_type ?? null,
                        discount_value: Number(item.discount_value) || 0,
                        // Still the Max. Cashier Discount it was rung up with.
                        _auto_discount: item.discount_type === 'fixed' && Number(item.max_discount) > 0
                            && Math.abs((Number(item.discount_value) || 0) - Number(item.max_discount)) < 0.005
                            ? Number(item.max_discount) : null,
                        batch_id: batchId,
                        cost_price: selectedLot?.cost_price ?? null,
                        serial_ids: item.serial_ids ?? [],
                        has_serials: !! (product?.has_serials ?? false),
                        // An unlisted line has no product to read a unit off,
                        // so its own saved unit is the only source.
                        base_unit: item.is_unlisted
                            ? (this.unitOptions.find((u) => String(u.id) === String(item.unit_id)) ?? null)
                            : (product?.base_unit ?? null),
                        is_batch_tracked: item.is_unlisted ? false : (product?.is_batch_tracked ?? true),
                        stock: Number(product?.quantity) || Number(item.quantity) || 0,
                        // Deals are re-evaluated from the live catalog on
                        // resume, so the display matches what InvoiceService
                        // will authoritatively charge on checkout.
                        deal: product?.deal ?? null,
                    };
                });
                this.cart.forEach((line) => this.preferDeal(line));
                this.loadCustomerContext();
            },

            async selectCustomer(id) {
                this.customerId = id ? String(id) : '';
                this.selectedCreditNotes = [];
                this.overpayAction = 'cash';
                this.appliedVoucher = null;
                this.voucherCode = '';
                this.voucherError = '';
                this.redeemPointsInput = '';
                this.loadCustomerContext();
            },

            async loadCustomerContext() {
                // Until the server answers for THIS customer, their credit and
                // points are unknown (see customerBalancesKnown).
                this.customerContextFor = null;

                if (! this.customerId) {
                    this.customerContextData = {};
                    return;
                }

                const id = String(this.customerId);

                // Offline, the customer can still be picked (the list is on the
                // page) and paid for in cash/card/bank/cheque; only their credit
                // and points stay unknown, so those cannot be spent.
                let data = null;
                try {
                    data = await $wire.customerContext(Number(id));
                } catch (e) {
                    // Never leave the previous customer's credit on screen.
                    if (String(this.customerId) === id) this.customerContextData = {};
                    return;
                }

                // Picked someone else meanwhile: this answer is not theirs.
                if (! data || String(this.customerId) !== id) return;

                this.customerContextData = data;
                this.customerContextFor = id;
            },

            openCheckout() {
                this.errors = [];
                // An exchange bill is only paid once the replacement covers the
                // goods coming back, or the rest is approved as cash back.
                if (this.exchangeShort) {
                    this.openExchangeCover();
                    return;
                }
                if (this.exchangeBlocker) {
                    this.errors = [this.exchangeBlocker];
                    return;
                }
                if (this.giftVoucherBlocker) {
                    this.errors = [this.giftVoucherBlocker];
                    return;
                }
                const unpriced = this.cart.find((line) => this.unlistedNeedsPrice(line));
                if (unpriced) {
                    this.errors = ['Enter the unit price of ' + unpriced.name + ' first.'];
                    return;
                }
                this.checkoutOpen = true;
                // 'cash' is the default tender, but a tenant may have toggled
                // it off — fall back to whatever's actually accepted.
                if (! this.paymentMethods.some((m) => m.code === this.activeMethod)) {
                    this.activeMethod = this.paymentMethods[0]?.code ?? this.activeMethod;
                }
                // Not under a finger: focusing a field from a tap brings the
                // device keyboard up over the sheet (and its keypad, if it has one).
                if (! this.touchInput) {
                    this.$nextTick(() => this.$refs.paymentAmountInput?.focus());
                }
            },

            // A payment cannot be added while the method still wants details.
            get paymentBlocked() {
                return !! this.missingRequiredCustomField
                    || this.missingRequiredMethodFields
                    || this.uploadingField !== null;
            },

            // The notes a customer is likely to hand over for what is still
            // owed: the next round 100, 500, 1,000 and 5,000 above it. Cash
            // only — a card is charged the exact amount.
            get quickTenders() {
                const due = this.cents(this.remaining);
                if (due <= 0 || this.activeMethod !== 'cash') return [];

                const amounts = [];
                for (const step of [100, 500, 1000, 5000]) {
                    const amount = Math.ceil(due / step) * step;
                    if (amount > due && ! amounts.includes(amount)) amounts.push(amount);
                }

                return amounts;
            },

            // One tap, one tender: the amount goes onto the sale as a payment
            // in the selected method, exactly as keying it in and pressing Add
            // would. A second tap finds nothing left owing and does nothing.
            tenderQuick(amount) {
                if (this.remaining <= 0 || this.paymentBlocked) return;

                this.pmAmount = this.cents(amount).toFixed(2);
                this.addPayment();
            },

            // The checkout sheet's own keypad, keying the amount tendered.
            pmKey(key) {
                const text = String(this.pmAmount ?? '');

                if (key === 'clear') {
                    this.pmAmount = '';
                } else if (key === 'back') {
                    this.pmAmount = text.slice(0, -1);
                } else {
                    this.pmAmount = this.padAppend(text, key, 2);
                }
            },

            toggleCreditNote(id, checked) {
                this.selectedCreditNotes = checked
                    ? [...this.selectedCreditNotes, id]
                    : this.selectedCreditNotes.filter((x) => x !== id);
            },

            checkVoucher() {
                if (! this.voucherCode.trim()) return Promise.resolve();
                if (this.sellsGiftVoucher) {
                    this.voucherError = 'A gift voucher is sold at its full value, so no voucher can be used on this bill.';
                    return Promise.resolve();
                }
                this.voucherChecking = true;
                this.voucherError = '';
                return $wire.previewVoucher(
                    this.voucherCode.trim(),
                    this.customerId ? Number(this.customerId) : null,
                    this.selectedBranchId,
                    this.netSubtotal + this.vatTotal,
                ).then((res) => {
                    this.voucherChecking = false;
                    if (res?.ok) {
                        // The rule rides along so the discount follows the cart (voucherDiscount).
                        this.appliedVoucher = { code: this.voucherCode.trim(), name: res.name, discount: Number(res.discount) || 0, rule: res.rule ?? null };
                    } else {
                        this.appliedVoucher = null;
                        this.voucherError = res?.message ?? 'Invalid voucher.';
                    }
                }).catch(() => {
                    this.voucherChecking = false;
                    this.voucherError = 'The voucher could not be checked — check the connection and try again.';
                });
            },

            // A voucher card scanned while the voucher box has the cursor: its
            // code goes in the box. True when it was taken; the caller applies it.
            scanIntoVoucher(code) {
                if (! document.activeElement?.closest?.('[data-pos-voucher]')) return false;
                if (! this.vouchersEnabled || ! this.canVoucher || this.appliedVoucher) return false;

                this.voucherCode = String(code ?? '').trim();

                return true;
            },

            clearVoucher() {
                this.appliedVoucher = null;
                this.voucherCode = '';
                this.voucherError = '';
            },

            // ── Issue a voucher on the spot ────────────────────────────────
            // Administrator approval first (unless this cashier needs none:
            // voucherIssueMode 'direct'), then pick a type, adjust its
            // defaults, and the new voucher is applied to this sale.
            get canIssueVoucher() {
                return this.vouchersEnabled && this.canVoucher && !! this.voucherIssueMode && this.voucherTypes.length > 0;
            },

            get voucherIssueType() {
                return this.voucherTypes.find((t) => String(t.id) === String(this.voucherIssueForm.voucher_type_id)) ?? null;
            },

            get voucherIssuePreview() {
                const type = this.voucherIssueType;
                const value = Number(this.voucherIssueForm.value) || 0;
                if (! type || value <= 0) return null;

                const total = this.netSubtotal + this.vatTotal;
                let off = type.is_balance_based
                    ? Math.min(value, total)
                    : (this.voucherIssueForm.discount_type === 'percentage' ? total * value / 100 : value);
                const cap = Number(this.voucherIssueForm.maximum_discount);
                if (! type.is_balance_based && this.voucherIssueForm.discount_type === 'percentage' && cap > 0) off = Math.min(off, cap);

                return Math.max(0, Math.min(off, total));
            },

            openVoucherIssue() {
                if (! this.canIssueVoucher) return;
                if (this.appliedVoucher) {
                    new FilamentNotification().title('Remove the applied voucher first: one voucher per sale.').warning().send();
                    return;
                }
                if (! this.cart.length) {
                    new FilamentNotification().title('Add the items first: a voucher comes off a bill.').warning().send();
                    return;
                }

                this.voucherIssueError = '';
                this.voucherIssueApprovalCode = '';
                this.voucherIssueBusy = false;
                this.voucherIssueApprovedBy = null;
                this.voucherIssuePickType(this.voucherTypes[0]?.id ?? '');
                this.voucherIssueStep = this.voucherIssueMode === 'password' ? 'approve' : 'form';
                this.voucherIssueOpen = true;
                this.$nextTick(() => (this.voucherIssueStep === 'approve'
                    ? this.$refs.voucherIssueApprovalInput
                    : this.$refs.voucherIssueValue)?.focus());
            },

            closeVoucherIssue() {
                this.voucherIssueOpen = false;
                this.voucherIssueApprovalCode = '';
                this.voucherIssueError = '';
                this.voucherIssueBusy = false;
            },

            // Fill the form from the type's defaults (Voucher Types master).
            voucherIssuePickType(id) {
                const type = this.voucherTypes.find((t) => String(t.id) === String(id)) ?? null;
                let validUntil = '';
                if (type?.validity_days) {
                    const d = new Date();
                    d.setDate(d.getDate() + Number(type.validity_days));
                    validUntil = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
                }

                this.voucherIssueForm = {
                    voucher_type_id: type ? String(type.id) : '',
                    discount_type: type?.discount_type ?? 'fixed',
                    value: type && Number(type.value) > 0 ? String(type.value) : '',
                    maximum_discount: type?.maximum_discount != null ? String(type.maximum_discount) : '',
                    minimum_purchase: type && Number(type.minimum_purchase) > 0 ? String(type.minimum_purchase) : '',
                    // A voucher issued for this sale is single-use unless the type says otherwise.
                    usage_limit: String(type?.usage_limit ?? 1),
                    valid_until: validUntil,
                    code: '',
                    notes: '',
                };
            },

            async submitVoucherIssueApproval() {
                if (this.voucherIssueBusy) return;

                const code = String(this.voucherIssueApprovalCode ?? '').trim();
                if (code === '') {
                    this.voucherIssueError = 'Enter the Administrator password.';
                    return;
                }

                this.voucherIssueBusy = true;
                this.voucherIssueError = '';

                try {
                    const result = await $wire.verifyVoucherIssueApproval(code);
                    this.voucherIssueBusy = false;
                    if (! result?.ok) {
                        this.voucherIssueError = (result?.errors ?? ['Invalid password.'])[0];
                        this.voucherIssueApprovalCode = '';
                        return;
                    }

                    this.voucherIssueApprovalCode = '';
                    this.voucherIssueApprovedBy = result.approver ?? null;
                    this.voucherIssueStep = 'form';
                    this.$nextTick(() => this.$refs.voucherIssueValue?.focus());
                } catch (_) {
                    this.voucherIssueBusy = false;
                    this.voucherIssueError = 'Could not verify the password. Check the connection and try again.';
                }
            },

            async submitVoucherIssue() {
                if (this.voucherIssueBusy) return;

                const f = this.voucherIssueForm;
                const type = this.voucherIssueType;
                if (! type) {
                    this.voucherIssueError = 'Choose a voucher type.';
                    return;
                }
                if (! (Number(f.value) > 0)) {
                    this.voucherIssueError = type.is_balance_based ? 'Enter the voucher value.' : 'Enter the discount.';
                    return;
                }

                const blankToNull = (v) => (v === '' || v === null || v === undefined ? null : v);
                this.voucherIssueBusy = true;
                this.voucherIssueError = '';

                try {
                    const res = await $wire.issueVoucher({
                        voucher_type_id: Number(f.voucher_type_id),
                        discount_type: type.is_balance_based ? null : f.discount_type,
                        value: Number(f.value),
                        maximum_discount: blankToNull(f.maximum_discount),
                        minimum_purchase: blankToNull(f.minimum_purchase),
                        usage_limit: blankToNull(f.usage_limit) === null ? null : Number(f.usage_limit),
                        valid_until: blankToNull(f.valid_until),
                        code: blankToNull(String(f.code ?? '').trim()),
                        notes: blankToNull(String(f.notes ?? '').trim()),
                    }, this.customerId ? Number(this.customerId) : null, this.netSubtotal + this.vatTotal);
                    this.voucherIssueBusy = false;

                    if (! res?.ok) {
                        if (res?.approval_required) {
                            this.voucherIssueStep = 'approve';
                            this.$nextTick(() => this.$refs.voucherIssueApprovalInput?.focus());
                        }
                        this.voucherIssueError = (res?.errors ?? ['The voucher could not be issued.']).join(' ');
                        return;
                    }

                    // Applied exactly as if its code had been typed in the voucher box.
                    this.appliedVoucher = { code: res.code, name: res.name, discount: Number(res.discount) || 0, rule: res.rule ?? null };
                    this.voucherCode = '';
                    this.voucherError = '';
                    this.closeVoucherIssue();

                    new FilamentNotification()
                        .title('Voucher ' + res.code + ' issued and applied.')
                        .body(this.money(this.voucherDiscount) + ' off this sale.')
                        .success()
                        .send();
                } catch (_) {
                    this.voucherIssueBusy = false;
                    this.voucherIssueError = 'The voucher could not be issued. Check the connection and try again.';
                }
            },

            uploadCustomFieldFile(field, file) {
                if (! file) return;
                this.uploadingField = field.key;
                $wire.upload('paymentAttachment', file, () => {
                    $wire.call('uploadPaymentAttachment').then((res) => {
                        this.uploadingField = null;
                        if (res?.ok) this.customFieldValues[field.key] = res.path;
                    });
                }, () => {
                    this.uploadingField = null;
                });
            },

            // The last 4 digits of whatever was typed or pasted: a full card
            // number is never kept on the till or sent to the server.
            cardDigits(value) {
                return String(value ?? '').replace(/\D/g, '').slice(-4);
            },

            addPayment() {
                const amount = this.enteredAmount;
                if (! amount || amount <= 0) return;
                if (this.activeMethod !== 'cash' && amount > this.remaining + 0.001) return;
                if (this.activeCustomMethod && this.missingRequiredCustomField) return;
                if (this.missingRequiredMethodFields) return;

                const payment = { method: this.activeMethod, amount: Math.round(amount * 100) / 100 };
                if (this.activeMethod === 'cheque') {
                    payment.cheque_number = this.pmChequeNumber;
                    payment.cheque_bank = this.pmChequeBank;
                    payment.cheque_branch = this.pmChequeBranch;
                    payment.cheque_date = this.pmChequeDate;
                }
                if (this.activeMethod === 'card' || this.activeMethod === 'bank_transfer' || this.activeMethodConfig?.requiresReference) {
                    payment.reference = this.pmReference;
                }
                if (this.activeMethod === 'card') {
                    payment.card_number = this.cardDigits(this.pmCardNumber);
                    if (this.chosenCardMachineId) payment.card_machine_id = this.chosenCardMachineId;
                }
                if (this.activeCustomMethod) {
                    payment.custom_fields = this.customFieldValues;
                }

                this.payments.push(payment);
                this.pmAmount = '';
                this.pmReference = '';
                this.pmCardNumber = '';
                this.pmChequeNumber = '';
                this.pmChequeBank = '';
                this.pmChequeBranch = '';
                this.pmChequeDate = '';
                this.customFieldValues = {};
            },

            /**
             * Port of the source checkout-sheet's buildSplits(): each split is
             * capped at what is still payable, so the payload never claims more
             * than the invoice balance. PaymentService::settleInvoice() rejects
             * splits that exceed the balance outright ("Splits exceed invoice
             * balance."), so a cashier tendering 150 on a 100 sale must post a
             * 100 split plus overpay_amount: 50 — never a 150 split.
             */
            buildSplits() {
                let budget = this.amountPayable;
                const out = [];
                for (const p of this.payments) {
                    if (budget <= 0.005) break;
                    const amount = Math.min(Number(p.amount) || 0, budget);
                    out.push({
                        method: p.method,
                        amount: Math.round(amount * 100) / 100,
                        reference: p.reference ?? null,
                        cheque_number: p.cheque_number ?? null,
                        cheque_bank: p.cheque_bank ?? null,
                        cheque_branch: p.cheque_branch ?? null,
                        cheque_date: p.cheque_date ?? null,
                        custom_fields: p.custom_fields ?? null,
                        // Only on a card tender, so other sales' payloads are unchanged.
                        ...(p.card_number ? { card_number: p.card_number } : {}),
                        ...(p.card_machine_id ? { card_machine_id: p.card_machine_id } : {}),
                    });
                    budget -= amount;
                }
                return out;
            },

            // The checkout payload, exactly as the server takes it — the same
            // object whether the sale waits for the server or is sent later.
            checkoutPayload(overpay) {
                return {
                    items: this.cartPayload(true),
                    payments: this.buildSplits(),
                    discount: this.invoiceDiscountAmount,
                    // Spent by the server only if the sale turns out to need it.
                    discount_code: this.discountApproval?.code ?? null,
                    customer_id: this.customerId ? Number(this.customerId) : null,
                    employee_ids: this.selectedEmployeeIds,
                    order_notes: this.orderNotes.trim() || null,
                    credit_note_ids: this.selectedCreditNotes,
                    is_ta_invoice: this.markAsTa,
                    voucher_codes: this.appliedVoucher ? [this.appliedVoucher.code] : [],
                    redeem_points: this.redeemPoints,
                    overpay_action: (overpay > 0.001 && this.selectedCustomer) ? this.overpayAction : null,
                    overpay_amount: overpay > 0.001 ? Number(overpay.toFixed(2)) : null,
                    // Only on an exchange bill, so every other sale's payload
                    // (and its sale id) is exactly what it always was.
                    ...(this.exchange ? { exchange: { ...this.exchangeRequest(), ...this.exchangeCashRequest() } } : {}),
                    // Likewise: the quotation this sale completes.
                    ...(this.quotation ? { quotation_id: this.quotation.id } : {}),
                };
            },

            // The staged exchange as the server takes it back (PosExchange::rules()),
            // with the return amount the cashier was shown.
            exchangeRequest() {
                const ex = this.exchange;
                if (! ex) return null;

                return {
                    invoice_id: ex.invoice_id,
                    invoice_number: ex.invoice_number ?? null,
                    lines: (ex.lines ?? []).map((line) => ({ invoice_item_id: line.invoice_item_id, quantity: line.quantity })),
                    reason_code: ex.reason_code ?? null,
                    note: ex.note ?? null,
                    add_back_to_stock: !! ex.add_back_to_stock,
                    in_return_box: !! ex.in_return_box,
                    stock_reason: ex.stock_reason ?? null,
                    request_key: ex.request_key ?? null,
                    amount: Number(ex.amount) || 0,
                };
            },

            // The id that makes a sale safe to send twice. The SAME cart keeps
            // the same id across retries (a timeout leaves it unknown whether
            // the server got the first try); a changed cart is a new sale.
            saleIdFor(payload) {
                const sig = JSON.stringify(payload);

                if (! this.saleAttempt || this.saleAttempt.sig !== sig) {
                    this.saleAttempt = { id: this.newSaleId(), sig };
                }

                return this.saleAttempt.id;
            },

            // A ULID (the server's sale-id format). The outbox mints them; this
            // covers a page where it did not load, which sells the ordinary
            // blocking way and still needs an id.
            newSaleId() {
                if (window.VellixOutbox) return window.VellixOutbox.ulid();

                const alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
                let t = Date.now();
                let id = '';

                for (let i = 0; i < 10; i++) { id = alphabet[t % 32] + id; t = Math.floor(t / 32); }
                for (const byte of crypto.getRandomValues(new Uint8Array(16))) id += alphabet[byte % 32];

                return id;
            },

            async completeSale() {
                if (this.submitting) return;

                // The replacement has to cover what the exchange gives back.
                if (this.exchangeShort) {
                    this.openExchangeCover();
                    return;
                }
                if (this.exchangeBlocker) {
                    this.errors = [this.exchangeBlocker];
                    if (this.keyboardMode) this.kbPayFail?.(this.exchangeBlocker);
                    return;
                }
                if (this.giftVoucherBlocker) {
                    this.errors = [this.giftVoucherBlocker];
                    if (this.keyboardMode) this.kbPayFail?.(this.giftVoucherBlocker);
                    return;
                }

                // A discount beyond the cashier's own limit (a held sale brought
                // back, a lot changed since) asks for its code before anything else.
                if (this.heldForApproval()) return;

                this.submitting = true;
                this.errors = [];
                this.instantFailure = null;

                // Storage that would not open when the page loaded gets another
                // chance now that a sale needs it.
                if (window.VellixOutbox && ! window.VellixOutbox.available()) {
                    await window.VellixOutbox.connect();
                }

                const overpay = this.tendered - this.amountPayable;

                // A sale the server has nothing to decide about completes on
                // the spot (see completeInstant). If this device cannot keep
                // it safely, it falls through to the ordinary path below,
                // which waits for the server.
                if (this.instantEligible && await this.completeInstant(overpay)) {
                    return;
                }

                // The cart is about to become a sale, so it stops being a
                // draft. If the page is refreshed while this request is in
                // flight — and the server accepts it — restoring the cart would
                // invite ringing the same sale twice, which costs far more than
                // re-ringing a lost cart. Only a definite refusal (below) puts
                // the draft back.
                this.clearDraft();

                const payload = this.checkoutPayload(overpay);
                let result;

                try {
                    result = await $wire.completeCheckout(payload, this.saleIdFor(payload), this.expectedInvoiceTotal);
                } catch (e) {
                    // No answer. The sale may or may not have reached the
                    // server — so the cart is kept, and trying again sends the
                    // SAME sale id: the server then answers with the sale it
                    // already made instead of making a second one.
                    this.submitting = false;
                    this.errors = [this.noAnswerMessage()];
                    if (this.draftKey) this.queueDraftSave();
                    return;
                }

                this.submitting = false;

                if (! result?.ok) {
                    this.errors = result?.errors ?? ['Checkout failed.'];
                    if (result?.reason === 'price_changed') this.errors = [this.takeServerPrices(result.prices) ?? this.errors[0] + ' Reload the page to get the current prices.'];
                    // Refused outright: nothing was sold, the cart is still an
                    // unfinished sale, and it is on screen — keep it safe again.
                    if (this.draftKey) this.queueDraftSave();

                    // The server wants a code this terminal did not know to ask
                    // for, or no longer takes the one it was given.
                    if (result?.reason === 'discount_limit' && result?.needs_code) {
                        this.discountApproval = null;
                        this.askApproval({ reasons: this.errors, apply: () => this.completeSale() });
                    }
                    // The cash back was not approved after all, or not for
                    // this amount any more: ask again, saying why.
                    if (result?.reason === 'exchange_cash_back') {
                        this.exchangeCashApproval = null;
                        this.openExchangeCover('cash', this.errors[0]);
                    }
                    if (result?.reason === 'price_change_approval') {
                        const line = this.cart.find((item) => item.price_override);
                        if (line) {
                            delete line.price_approval_password;
                            delete line._price_approval_for;
                            this.applyLinePrice(line, Number(line.price));
                        }
                    }
                    return;
                }

                this.saleAttempt = null;
                // The server used (and cleared) its "replaces a voided sale"
                // link with this checkout.
                this.amending = false;

                // The server doesn't echo back updated stock, and a full page
                // reload here would re-fetch the entire catalog after every
                // single sale — the biggest source of drag in a high-volume
                // till. The cart already knows exactly what left the shelf,
                // so deduct it locally instead.
                this.deductSoldStock();

                // The drawer badge and the receipt both come back with the
                // sale now (see Pos::completeCheckout), so the cashier waits
                // on one request instead of three back-to-back ones. Nothing
                // below awaits: the sale-complete modal opens on this frame.
                if (result.reconciliation) {
                    this.reconciliation = result.reconciliation;

                    if (this.activeSession) {
                        this.activeSession = {
                            ...this.activeSession,
                            expected_cash: result.reconciliation.expected_balance,
                        };
                    }
                }

                // Before resetCart(): the customer display's thank-you
                // screen reads totals that are about to be zeroed — and so
                // does keyboard billing's last-sale panel.
                this.captureDisplaySale(result, overpay);
                this.kbCaptureSale(overpay);
                const cashBack = this.exchangeCashBack;

                this.resetCart();
                this.checkoutOpen = false;
                this.lastReceipt = result.receipt ? { ...result.receipt, cash_back: cashBack } : null;
                this.receiptPaper = 'thermal80';
                this.saleCompleteOpen = true;

                // Pre-rendered with the sale. Only fall back to fetching it
                // if this sale somehow arrived without one (an older payload,
                // a print permission resolved the other way).
                if (this.lastReceipt?.can_print && typeof this.lastReceipt.html === 'string') {
                    this.receiptLoading = false;
                    this.receiptHtml = this.lastReceipt.html;
                } else {
                    this.loadReceipt();
                }
            },

            // ── Instant checkout ────────────────────────────────────────────
            // Every sale completes on this computer, on the frame the cashier
            // presses Complete Sale. It is committed to the outbox
            // (window.VellixOutbox: IndexedDB, flushed to disk before we say it
            // is kept), the receipt is built here and shown at once, and the
            // outbox sends the sale to the server in the background until the
            // server confirms it holds it. Nothing waits on the network — not
            // even when the network is up — so a slow line never slows a sale.
            //
            // The receipt carries this till's own number (T<till><yymm><nnnnn>);
            // the invoice number joins it when the server has the sale, and the
            // till number stays on the invoice, so either finds it.
            //
            // The server re-prices and re-checks everything when the sale
            // arrives (PosCheckoutService), including what only it can vouch
            // for: vouchers, credit notes, loyalty points and credit. Those are
            // usable here once the server has answered for them (the voucher
            // was checked, the customer's balances were fetched when they were
            // picked). A clash in between — the same voucher used at another
            // till in the same second — parks the sale for a manager with the
            // fixes for it; it is never dropped. Only an exchange / fix of an
            // earlier sale still posts while the cashier waits.

            // Why the device itself cannot keep sales right now ('' = it can).
            offlineSalesProblem() {
                const outbox = window.VellixOutbox;

                if (! outbox) {
                    return 'The offline sales store did not load on this page, so every sale needs the connection. Reload the page.';
                }

                return outbox.problem();
            },

            // The server's figures for the selected customer (credit notes,
            // credit, points) were fetched when they were picked.
            get customerBalancesKnown() {
                return !! this.customerId && this.customerContextFor === String(this.customerId);
            },

            // The sale leans on those figures: it leaves a balance on the
            // customer's account, spends credit notes or points, or keeps the
            // change as store credit.
            get usesCustomerBalances() {
                return !! this.selectedCustomer && (
                    this.remaining > 0.005
                    || this.selectedCreditNotes.length > 0 || this.creditNotesAmount > 0
                    || this.redeemPoints > 0
                    || (this.tendered - this.amountPayable > 0.001 && this.overpayAction !== 'cash')
                );
            },

            // The cart shrank below the voucher's minimum after it was checked.
            get voucherBelowMinimum() {
                const min = Number(this.appliedVoucher?.rule?.minimum) || 0;

                return !! this.appliedVoucher && min > 0 && (this.netSubtotal + this.vatTotal) + 0.0001 < min;
            },

            // Why this sale has to be posted while the cashier waits, one plain
            // sentence each. Empty = it completes instantly.
            get instantBlockers() {
                const outbox = window.VellixOutbox;
                const why = [];

                if (! outbox || ! outbox.available()) why.push(this.offlineSalesProblem());
                if (! this.activeSession) why.push('No till shift is open.');
                if (this.amending) why.push('It is an exchange / fix of an earlier sale, which has to be posted straight away.');
                if (this.exchange) why.push('It includes a returned-goods exchange, which the server books together with the sale.');
                if (this.quotation) why.push('It completes quotation ' + this.quotation.number + ', which the server marks invoiced with the sale.');
                if (this.cart.some((line) => line.price_override)) why.push('A unit price was changed and must be saved with checkout on the server.');
                if (this.approvalRequired) why.push('A discount beyond the cashier limit needs its authorization code confirmed by the server.');
                if (this.remaining > 0.005 && ! this.selectedCustomer) why.push('It is not fully paid: add the payment first.');
                if (this.usesCustomerBalances && ! this.customerBalancesKnown) why.push('It uses the customer\'s account, credit notes or points, and their balances could not be fetched when they were picked (no connection).');
                if (this.sellsGiftVoucher) why.push('It sells a gift voucher, which the server has to issue.');
                if (this.voucherBelowMinimum) why.push('The cart is now below the voucher\'s minimum purchase of ' + this.money(this.appliedVoucher.rule.minimum) + '.');

                return why;
            },

            get instantEligible() {
                return this.instantBlockers.length === 0;
            },

            // The sale could complete instantly if it were tendered differently.
            get serverOnlyTender() {
                return this.usesCustomerBalances && ! this.customerBalancesKnown;
            },

            // What the cashier is told when a sale had to wait for the server
            // and the server did not answer: exactly why it could not be
            // completed on the spot, so they know what to change.
            noAnswerMessage() {
                const offline = navigator.onLine === false;
                const why = this.instantFailure
                    ? ['This computer refused to save the sale (' + this.instantFailure + ').']
                    : this.instantBlockers;

                if (why.length) {
                    return (offline ? 'There is no internet connection' : 'The server did not answer')
                        + ', and this sale cannot be completed offline: ' + why.join(' ') + ' Your cart is kept. '
                        + (this.serverOnlyTender && ! this.instantFailure
                            ? 'To finish it now, take the full amount in cash, card, bank transfer or cheque instead, or wait for the connection.'
                            : 'Fix that and press Complete Sale again, or wait for the connection.');
                }

                return 'The server did not answer, so the sale may not have gone through. Your cart is kept: '
                    + 'check the connection and press Complete Sale again. It will not be charged twice.';
            },

            // What the server's invoice will come to: vouchers and points come
            // off the invoice total there (credit notes are a way of paying).
            get expectedInvoiceTotal() {
                return this.cents(Math.max(0, this.netTotal - this.voucherDiscount - this.loyaltyDiscount));
            },

            // What the receipt says is left owing (only a customer can owe).
            get expectedBalance() {
                return this.selectedCustomer ? this.cents(this.remaining) : 0;
            },

            // Everything the receipt and the pending-sales list need, frozen
            // BEFORE resetCart() zeroes the figures they read.
            receiptSnapshot(overpay) {
                const splits = this.buildSplits();
                const cashOverpay = overpay > 0.001 && (! this.selectedCustomer || this.overpayAction === 'cash');

                return {
                    business: this.receiptLetterhead,
                    lines: this.cart.map((line) => ({
                        name: line.name,
                        qty: Number(line.quantity) || 0,
                        unit_price: Number(line.price) || 0,
                        gross: this.lineGross(line),
                        discount: this.lineDiscount(line),
                        deal: this.lineDealDiscount(line),
                        deal_name: line.deal?.name ?? null,
                        net: this.lineNet(line),
                    })),
                    gross_subtotal: this.grossSubtotal,
                    line_discount_total: this.lineDiscountTotal,
                    deal_discount_total: this.dealDiscountTotal,
                    invoice_discount: this.invoiceDiscountAmount,
                    cart_rule_name: this.cartRule?.name ?? null,
                    cart_rule_discount: this.cartRuleDiscount,
                    vat_total: this.vatTotal,
                    net_total: this.netTotal,
                    voucher_code: this.appliedVoucher?.code ?? null,
                    voucher_discount: this.voucherDiscount,
                    loyalty_points: this.loyaltyRedemption.points,
                    loyalty_discount: this.loyaltyDiscount,
                    total: this.expectedInvoiceTotal,
                    credit_notes_amount: this.creditNotesAmount,
                    balance_due: this.expectedBalance,
                    payments: splits.map((p) => ({
                        method: p.method,
                        label: this.paymentMethods.find((m) => m.code === p.method)?.label ?? p.method,
                        amount: p.amount,
                        reference: [p.reference || p.cheque_number || null, p.card_number ? 'Card ****' + p.card_number : null].filter(Boolean).join(' · ') || null,
                    })),
                    paid: splits.reduce((sum, p) => sum + p.amount, 0),
                    tendered: this.tendered,
                    change: cashOverpay ? overpay : 0,
                    customer: this.selectedCustomer
                        ? { name: this.selectedCustomer.business_name, phone: this.selectedCustomer.phone ?? null }
                        : null,
                    employees: this.selectedEmployeeIds.map(id => {
                        const employee = this.employees.find(e => e.id === id);
                        return {
                            id: id,
                            name: employee?.name ?? id,
                        };
                    }),
                };
            },

            /**
             * Completes the sale on this frame: commit to the device, clear the
             * cart, show the receipt, send to the server in the background.
             *
             * Resolves true when the sale is safely kept (and so finished as
             * far as the cashier is concerned), false when it could not be —
             * the caller then sells the ordinary way and nothing was changed.
             */
            async completeInstant(overpay) {
                const outbox = window.VellixOutbox;
                const payload = this.checkoutPayload(overpay);

                // The cart stops being a draft the moment the sale is kept: if
                // the page died between the commit and the clear below, a
                // restored draft would invite ringing the same sale twice. The
                // snapshot is taken first, from the cart still in memory.
                const snapshot = this.receiptSnapshot(overpay);
                this.clearDraft();

                const entry = await outbox.enqueue({
                    uuid: this.saleIdFor(payload),
                    branch_id: this.selectedBranchId,
                    till_id: this.activeSession?.till_id ?? null,
                    till_name: this.activeSession?.till_name ?? null,
                    pos_session_id: this.activeSession?.id ?? null,
                    cashier: this.cashierName,
                    // The total and balance on the customer's receipt: the
                    // server refuses to book anything else without a manager.
                    expected_total: this.expectedInvoiceTotal,
                    payload: { ...payload, expected_balance: this.expectedBalance },
                    snapshot,
                });

                // Not safely on disk: nothing has changed, sell it the slow way.
                // The cart is still on screen and still an unfinished sale, so
                // it is put back in the draft store that was just cleared.
                if (! entry) {
                    this.instantFailure = outbox.storageError() || 'no reason given by the browser';
                    if (this.draftKey) this.queueDraftSave();

                    return false;
                }

                // It is kept. From here the sale is done, however the network behaves.
                this.saleAttempt = null;

                this.deductSoldStock();
                this.captureDisplaySale({ invoice_number: null, loyalty: null }, overpay);
                this.kbCaptureSale(overpay);
                this.resetCart();
                this.checkoutOpen = false;
                this.submitting = false;

                // The receipt is this till's own, built here: on screen and
                // printable on this frame. The invoice number joins it when the
                // server has the sale (onSaleResult); nothing waits for that.
                this.localReceiptHtml = outbox.renderReceipt(entry);
                this.lastReceipt = {
                    invoice_id: null,
                    invoice_number: null,
                    reference: entry.reference,
                    uuid: entry.uuid,
                    local: true,
                    sync: 'sending',
                    review: false,
                    is_ta_invoice: Boolean(payload.is_ta_invoice),
                    can_print: true,
                    paper: 'thermal80',
                };
                this.receiptPaper = 'thermal80';
                this.receiptHtml = this.localReceiptHtml;
                this.receiptLoading = false;
                this.saleCompleteOpen = true;

                outbox.send(entry.uuid).then((outcome) => {
                    if (outcome !== 'done' && this.lastReceipt?.uuid === entry.uuid && this.lastReceipt.sync === 'sending') {
                        this.lastReceipt = { ...this.lastReceipt, sync: 'waiting' };
                    }
                });

                return true;
            },

            // The line under "Sale Complete" saying where the sale has got to.
            saleSyncText() {
                const r = this.lastReceipt;
                if (! r?.local) return '';

                return {
                    sending: 'Saved · sending to the server…',
                    waiting: 'Saved on this computer · it will sync automatically',
                    synced: 'Invoice ' + (r.invoice_number || ''),
                    review: 'Saved · a manager will review it',
                }[r.sync] || '';
            },

            // The server has answered for a sale that was sent in the background.
            onSaleResult({ uuid, entry, response }) {
                // The drawer badge follows the server's figure whenever it gives one.
                if (response.reconciliation && entry.pos_session_id && entry.pos_session_id === this.activeSession?.id) {
                    this.reconciliation = response.reconciliation;
                    this.activeSession = {
                        ...this.activeSession,
                        expected_cash: response.reconciliation.expected_balance,
                    };
                }

                // Keyboard billing keeps the last sale on screen after the next
                // bill has started, so it follows the sync there too.
                const showing = (this.saleCompleteOpen || this.keyboardMode) && this.lastReceipt?.local
                    && this.lastReceipt.uuid === uuid;

                if (response.status === 'posted' || response.status === 'resolved') {
                    // The receipt in the customer's hand stays as printed; the
                    // invoice number is shown alongside, and the A4 invoice
                    // becomes available.
                    if (showing) {
                        this.lastReceipt = {
                            ...this.lastReceipt,
                            invoice_id: response.invoice_id ?? response.receipt?.invoice_id ?? null,
                            invoice_number: response.invoice_number ?? response.receipt?.invoice_number ?? null,
                            is_ta_invoice: response.receipt?.is_ta_invoice ?? this.lastReceipt.is_ta_invoice,
                            can_print: response.receipt?.can_print ?? true,
                            sync: 'synced',
                        };
                    }

                    return;
                }

                if (response.status === 'needs_review') {
                    // Parked for a manager. The customer has their goods and a
                    // receipt; the sale is safe on the server.
                    this.syncIssue = {
                        reference: entry.reference,
                        message: response.message || 'The server could not post this sale.',
                    };

                    if (showing) {
                        this.lastReceipt = { ...this.lastReceipt, review: true, sync: 'review' };
                    }
                }
            },

            trackOutbox() {
                const outbox = window.VellixOutbox;
                if (! outbox) {
                    this.offlineProblem = this.offlineSalesProblem();
                    return;
                }

                const refresh = () => {
                    this.outboxCount = outbox.count();
                    this.offlineProblem = this.offlineSalesProblem();
                };

                // Carry this till's receipt numbering on from what the server holds.
                outbox.seedSequence?.(this.receiptNumbers);

                window.addEventListener('vellix-outbox:changed', refresh);
                window.addEventListener('vellix-outbox:result', (event) => this.onSaleResult(event.detail));

                outbox.ready.then(refresh);
            },

            // Sales still on this device have not reached the server, so the
            // stock it just sent down does not reflect them yet. Show the
            // shelf as it will be, exactly as a finished sale would have.
            reapplyPendingStock() {
                for (const entry of window.VellixOutbox.entries()) {
                    if (entry.branch_id !== this.selectedBranchId) continue;

                    this.deductLines(entry.payload?.items ?? []);
                }
            },

            async loadReceipt() {
                const receipt = this.lastReceipt;
                const identity = receipt?.uuid || receipt?.invoice_id;
                const paper = this.receiptPaper;
                if (! this.lastReceipt?.can_print) {
                    this.receiptHtml = '';
                    return;
                }

                this.receiptLoading = true;
                this.receiptHtml = '';
                const result = await $wire.receiptDocument(receipt.invoice_id, paper);
                if (identity !== (this.lastReceipt?.uuid || this.lastReceipt?.invoice_id)
                    || paper !== this.receiptPaper) return;
                this.receiptLoading = false;
                this.receiptHtml = result?.ok ? result.html : '';
            },

            setReceiptPaper(paper) {
                if (this.receiptPaper === paper) return;
                this.receiptPaper = paper;

                // A sale completed here: its 80 mm receipt is the one this till
                // built (and the customer was handed); A4 is the server's invoice.
                if (paper === 'thermal80' && this.lastReceipt?.local && this.localReceiptHtml) {
                    this.receiptHtml = this.localReceiptHtml;
                    this.receiptLoading = false;
                    return;
                }

                this.loadReceipt();
            },

            /**
             * Prints one sheet as a document of its own.
             *
             * The receipt layouts (invoices.print.{a4,thermal80}) carry their
             * own scoped <style>, so a bare document holding just that HTML
             * prints exactly what the modal previews. Because the frame holds
             * nothing else, the sheet IS the print job — one copy, no trailing
             * blank pages, and nothing depending on how tall the POS screen
             * behind the modal happens to be.
             *
             * Printing out of the main document is what produced duplicates:
             * see the note on the receipt CSS above.
             */
            printDocument(html, paper) {
                if (!html) return;

                // The standard browser print: the receipt in a window of its
                // own and that window's print() — the ordinary print dialog,
                // with every printer the computer has (Microsoft Print to PDF
                // included). The hidden frame below is only the fallback for a
                // browser that blocks the window.
                if (this.printInWindow(html, paper)) return;

                const frame = document.createElement('iframe');

                frame.setAttribute('aria-hidden', 'true');

                /*
                * IMPORTANT:
                *
                * Do NOT use:
                *   width: 1px
                *   height: 1px
                *   opacity: 0
                *
                * Chrome can treat the iframe as having no printable layout.
                *
                * Keep the iframe rendered, but place it far outside the viewport.
                */
                const frameWidth = paper === 'thermal80' ? '80mm' : '210mm';

                frame.style.cssText = [
                    'position: fixed',
                    'left: -10000px',
                    'top: 0',
                    `width: ${frameWidth}`,
                    'height: 100vh',
                    'border: 0',
                    'visibility: visible',
                ].join(';');

                const page = paper === 'thermal80'
                    ? '@page { size: 80mm auto; margin: 0; }'
                    : '@page { size: A4 portrait; margin: 0; }';

                let started = false;

                const cleanup = () => {
                    if (frame.parentNode) {
                        frame.remove();
                    }
                };

                const start = () => {
                    if (started) return;
                    started = true;

                    const printWindow = frame.contentWindow;

                    if (!printWindow) {
                        cleanup();
                        return;
                    }

                    printWindow.focus();
                    printWindow.print();

                    printWindow.addEventListener(
                        'afterprint',
                        cleanup,
                        { once: true }
                    );

                    // Fallback for browsers that do not fire afterprint.
                    setTimeout(cleanup, 60000);
                };

                document.body.appendChild(frame);

                const doc = frame.contentDocument;

                if (!doc) {
                    cleanup();
                    return;
                }

                doc.open();

                doc.write(`
                    <!DOCTYPE html>
                    <html lang="en">
                    <head>
                        <meta charset="utf-8">
                        <meta name="viewport" content="width=device-width, initial-scale=1">

                        <base href="${document.baseURI}">

                        <style>
                            ${page}

                            html,
                            body {
                                margin: 0;
                                padding: 0;
                                background: #fff;
                            }

                            html {
                                width: 100%;
                            }

                            body {
                                width: 100%;
                            }

                            @media print {
                                html,
                                body {
                                    margin: 0 !important;
                                    padding: 0 !important;
                                    background: #fff !important;
                                }
                            }
                        </style>
                    </head>

                    <body>
                        ${html}
                    </body>
                    </html>
                `);

                doc.close();

                /*
                * document.write() + document.close() does not always produce a
                * reliable load event in every browser, especially for dynamically
                * generated HTML.
                *
                * Give the browser time to:
                *   - parse the receipt
                *   - apply the receipt CSS
                *   - load the logo
                *   - calculate the final receipt height
                */
                const waitForImages = Array.from(
                    doc.images || []
                );

                Promise.all(
                    waitForImages.map((image) => {
                        if (image.complete) {
                            return Promise.resolve();
                        }

                        return new Promise((resolve) => {
                            image.addEventListener('load', resolve, { once: true });
                            image.addEventListener('error', resolve, { once: true });
                        });
                    })
                ).then(() => {
                    setTimeout(start, 100);
                });

                /*
                * Absolute fallback.
                */
                setTimeout(start, 2000);
            },

            // Opens `html` in a small window of its own and prints it there with
            // the browser's ordinary print dialog. False when the browser
            // refused to open the window (the caller falls back).
            printInWindow(html, paper) {
                const wide = paper !== 'thermal80';
                let win = null;
                try {
                    win = window.open('', 'vellix-pos-print', wide ? 'width=900,height=1000' : 'width=420,height=760');
                } catch (e) {
                    win = null;
                }
                if (! win || win.closed || ! win.document) return false;

                const doc = win.document;
                doc.open();
                doc.write('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Print</title>'
                    + '<base href="' + document.baseURI + '">'
                    + '<style>@page { margin: 0; } html, body { margin: 0; padding: 0; background: #fff; }'
                    + (wide ? '' : ' body { width: 80mm; }') + '</style></head><body>' + html + '</body></html>');
                doc.close();

                let printed = false;
                const go = () => {
                    if (printed || win.closed) return;
                    printed = true;
                    // Closed once the dialog is done (printed, saved as PDF or
                    // cancelled); the till window gets the keyboard back.
                    win.addEventListener('afterprint', () => {
                        try { win.close(); } catch (e) {}
                        window.focus();
                    }, { once: true });
                    win.focus();
                    win.print();
                };

                // After the logo and barcode images have loaded, so the sheet is complete.
                const images = Array.from(doc.images || []);
                Promise.all(images.map((image) => image.complete ? Promise.resolve() : new Promise((done) => {
                    image.addEventListener('load', done, { once: true });
                    image.addEventListener('error', done, { once: true });
                }))).then(() => setTimeout(go, 150));
                setTimeout(go, 2500);

                return true;
            },

            printReceipt() {
                // One press, one print: a double click or a held Enter inside
                // the guard is the same request.
                if (! this.claimPrint()) return;
                this.printDocument(this.receiptHtml, this.receiptPaper);
            },

            // True when a print may go now (and holds off the next for a moment).
            claimPrint(ms = 2500) {
                const now = Date.now();
                if (now < this.printBusyUntil) return false;
                this.printBusyUntil = now + ms;

                return true;
            },

            /**
             * Scales the receipt sheet to fit the modal — same technique as the
             * Master Control live preview (invoice-preview.blade.php's fit()):
             * `transform: scale()` shrinks it visually without reflowing the
             * document, so what's previewed here still matches what prints.
             * offsetWidth/offsetHeight are unaffected by a transform, so this
             * measures the sheet's true (unscaled) size on every call.
             */
            fitReceipt() {
                const stage = this.$refs.receiptStage;
                const doc = this.$refs.receiptDoc;
                if (! stage || ! doc) return;

                const pad = 32;
                const natural = doc.offsetWidth;
                const avail = stage.clientWidth - pad;
                if (natural <= 0 || avail <= 0) return;

                const scale = Math.max(0.2, Math.min(1, avail / natural));
                const height = Math.round(doc.offsetHeight * scale + pad);
                const offset = Math.round(Math.max(0, (avail - natural * scale) / 2));

                if (this.receiptScale === scale && this.receiptStageHeight === height && this.receiptOffset === offset) return;

                this.receiptScale = scale;
                this.receiptStageHeight = height;
                this.receiptOffset = offset;
            },

            deductSoldStock() {
                this.deductLines(this.cart);
            },

            // Takes `lines` (cart lines, or the items of a payload that has
            // not reached the server yet) off the catalogue's stock.
            deductLines(lines) {
                for (const line of lines) {
                    if (! line.product_id) continue;
                    // Indexed, not scanned: this runs the instant a sale
                    // lands, once per line, over the whole catalogue.
                    const product = window.VellixCatalog.byId(this.products, line.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);
                    if (! product) continue;
                    if (line.price_override && product.front_lot
                        && (product.is_batch_tracked === false || product.front_lot.id === line.batch_id)) {
                        product.front_lot.sale_price = Number(line.price);
                        if (product.is_batch_tracked === false || Number(product.lot_count) <= 1) {
                            product.price_min = Number(line.price);
                            product.price_max = Number(line.price);
                        }
                    }
                    product.quantity = this.allowNegativeStock
                        ? Number(product.quantity) - Number(line.quantity)
                        : Math.max(0, Number(product.quantity) - Number(line.quantity));
                    this.deductSoldLot(product, line);
                }
            },

            // The card's cached front lot is what addProduct()'s no-round-trip
            // path sells from, so it has to age with the shelf exactly as the
            // product's own quantity does. Without this, a second sale of the
            // same single-lot product would still be capped against the lot's
            // page-load quantity — the cashier could ring up units that are no
            // longer there and only find out when checkout rejects the sale.
            //
            // Emptying the front lot clears it rather than guessing at the next
            // one: `front_lot` is the only lot the payload carries, so a null
            // here is what pushes the next click back onto the authoritative
            // server lookup instead of onto a lot we cannot name.
            deductSoldLot(product, line) {
                const lot = product.front_lot;
                if (! lot || lot.id !== line.batch_id) {
                    // Any other lot has no quantity cached here, but the line
                    // knows the stock it was picked with: taking all of it
                    // leaves one fewer lot on the shelf. That keeps lot_count
                    // honest — a count of 1 is what lets the next scan skip the
                    // lot question, so it must not still say 2 for a lot that
                    // has just been sold out.
                    if (line.batch_id
                        && product.is_batch_tracked !== false
                        && line._lot_avail !== undefined
                        && Number(line.quantity) >= Number(line._lot_avail) - 0.0001) {
                        product.lot_count = Math.max(0, Number(product.lot_count) - 1);
                    }
                    return;
                }
                if (product.is_batch_tracked === false) {
                    // Keep the cached unified card usable for the rest of the
                    // session. The server allocates this quantity across the
                    // physical lots, so no individual lot can describe it.
                    lot.available_quantity = this.allowNegativeStock
                        ? Number(product.quantity)
                        : Math.max(0, Number(product.quantity));
                    return;
                }
                lot.available_quantity = this.allowNegativeStock
                    ? Number(lot.available_quantity) - Number(line.quantity)
                    : Math.max(0, Number(lot.available_quantity) - Number(line.quantity));
                if (this.allowNegativeStock) return;
                if (lot.available_quantity > 0) return;
                product.lot_count = Math.max(0, Number(product.lot_count) - 1);
                product.list_cost = lot.cost_price ?? null;
                product.front_lot = null;
            },

            closeSaleComplete() {
                // The sale itself is untouched by closing this: if it has not
                // reached the server yet it is in the outbox and keeps sending.
                this.localReceiptHtml = '';
                this.saleCompleteOpen = false;
                this.lastReceipt = null;
                this.receiptHtml = '';
                this.displayDone = null;
            },

            applyTaStatusBalance(result) {
                if (result.expected_cash !== null && result.expected_cash !== undefined
                    && Number(result.pos_session_id) === Number(this.activeSession?.id)) {
                    this.activeSession = { ...this.activeSession, expected_cash: result.expected_cash };
                }
            },

            async touchSetSaleTaStatus(isTaInvoice) {
                const invoiceId = Number(this.lastReceipt?.invoice_id);
                if (! invoiceId || this.taStatusSaving) return;

                this.taStatusSaving = true;
                try {
                    const result = await $wire.setSaleTaStatus(invoiceId, Boolean(isTaInvoice));
                    if (! result?.ok) {
                        this.lastReceipt = { ...this.lastReceipt, is_ta_invoice: ! Boolean(isTaInvoice) };
                        alert(result?.errors?.[0] ?? 'Could not update this bill.');
                        return;
                    }

                    this.applyTaStatusBalance(result);
                    if (Number(this.lastReceipt?.invoice_id) === invoiceId) {
                        this.lastReceipt = { ...this.lastReceipt, is_ta_invoice: Boolean(result.is_ta_invoice) };
                    }
                } catch (error) {
                    this.lastReceipt = { ...this.lastReceipt, is_ta_invoice: ! Boolean(isTaInvoice) };
                    console.error('Could not update the TA invoice status.', error);
                } finally {
                    this.taStatusSaving = false;
                }
            },

            // ── The last bill (F2) and reprinting a bill (F3) ───────────────

            // F2: the last bill this till rang up, back on the screen it was
            // completed on — to read again, print, correct its payment or take
            // back. Not a held bill (F5): that one was never paid. Only over an
            // empty bill, since the sale screen and a bill in progress cannot
            // share the till. Kept in memory since the sale, else asked of the
            // server (after a reload, or once the touch screen closed it).
            async recallLastBill() {
                const busy = () => {
                    const last = this.lastReceipt;
                    const reference = last ? (last.local ? last.reference : (last.invoice_number || last.reference)) : '';

                    return {
                        ok: false,
                        message: (reference ? 'Last bill ' + reference + '. ' : '')
                            + 'Hold (F4) or clear (F6) this bill first: the last bill opens over an empty one.',
                    };
                };
                if (this.cart.length) return busy();

                if (! this.lastReceipt) {
                    let result;
                    try {
                        result = await $wire.recentBills(null, 1);
                    } catch (e) {
                        return { ok: false, message: 'The last bill could not be loaded — check the connection.' };
                    }
                    if (! result?.ok) return { ok: false, message: result?.message || 'The last bill could not be loaded.' };

                    const bill = result.bills?.[0];
                    if (! bill) return { ok: false, message: 'No bills on this shift yet.' };
                    // Something went on the bill while it was being fetched.
                    if (this.cart.length) return busy();

                    this.lastReceipt = { invoice_id: bill.id, invoice_number: bill.invoice_number, can_print: bill.can_print, paper: 'thermal80' };
                    this.kbLastSale = {
                        total: bill.total, tendered: bill.tendered, change: bill.change,
                        balance: bill.balance, items: bill.items, customer: bill.customer, methods: '',
                    };
                    this.receiptPaper = 'thermal80';
                    this.loadReceipt();
                }

                this.lastReceipt = { ...this.lastReceipt, recalled: true };
                this.checkoutOpen = false;
                this.saleCompleteOpen = true;

                return { ok: true };
            },

            async touchRecallLastBill() {
                const result = await this.recallLastBill();
                if (! result.ok) new FilamentNotification().title(result.message).warning().send();
            },

            // F3: a bill to print again — this shift's, newest first, or one
            // found by its number (typed, or its receipt scanned).
            openReprint() {
                this.reprintOpen = true;
                this.reprintSearch = '';
                this.reprintIndex = 0;
                this.reprintError = '';
                this.reprintBills = [];
                this.loadReprintBills();
                this.$nextTick(() => this.$refs.reprintSearch?.focus({ preventScroll: true }));
            },

            closeReprint() {
                this.reprintOpen = false;
                this.reprintRequest++;
                this.reprintLoading = false;
                if (this.keyboardMode) this.kbRefocus();
            },

            async loadReprintBills() {
                const request = ++this.reprintRequest;
                const search = String(this.reprintSearch ?? '').trim();
                this.reprintLoading = true;
                this.reprintError = '';
                try {
                    const result = await $wire.recentBills(search || null, 30);
                    if (request !== this.reprintRequest) return;
                    if (! result?.ok) {
                        this.reprintBills = [];
                        this.reprintError = result?.message || 'The bills could not be loaded.';
                        return;
                    }
                    this.reprintBills = result.bills ?? [];
                    // An exact number — a scanned receipt, which carries the invoice
                    // or bill number as digits only — goes straight to its bill.
                    const code = search.toLowerCase();
                    const exact = this.reprintBills.findIndex((bill) => (bill.codes ?? [bill.invoice_number])
                        .some((value) => String(value ?? '').toLowerCase() === code));
                    this.reprintIndex = exact >= 0 ? exact : 0;
                } catch (e) {
                    if (request === this.reprintRequest) this.reprintError = 'The bills could not be loaded — check the connection.';
                } finally {
                    if (request === this.reprintRequest) this.reprintLoading = false;
                }
            },

            reprintScan(code) {
                this.reprintSearch = String(code ?? '').trim();
                this.loadReprintBills();
            },

            async reprintBill(bill, paper = 'thermal80') {
                if (! bill || this.reprintPrinting) return;
                if (! bill.can_print) {
                    this.reprintError = 'You do not have permission to print invoices.';
                    return;
                }

                this.reprintPrinting = true;
                this.reprintError = '';
                try {
                    const doc = await $wire.receiptDocument(bill.id, paper);
                    if (! doc?.ok) {
                        this.reprintError = 'Bill ' + bill.invoice_number + ' could not be printed.';
                        return;
                    }
                    this.printDocument(doc.html, paper);
                    this.closeReprint();
                } catch (e) {
                    this.reprintError = 'Bill ' + bill.invoice_number + ' could not be loaded for printing — check the connection.';
                } finally {
                    this.reprintPrinting = false;
                }
            },

            // The dialog's own keys, from its search box: ↑ ↓ choose, Enter
            // prints the receipt, Shift+Enter the A4 invoice, Esc or F3 closes.
            reprintKeys(e) {
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    const last = this.reprintBills.length - 1;
                    this.reprintIndex = Math.max(0, Math.min(last, this.reprintIndex + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => this.$root.querySelector('[data-reprint-index="' + this.reprintIndex + '"]')?.scrollIntoView({ block: 'nearest' }));
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if (! e.repeat && ! this.reprintLoading) this.reprintBill(this.reprintBills[this.reprintIndex], e.shiftKey ? 'a4' : 'thermal80');
                } else if (e.key === 'Escape' || e.key === 'F3') {
                    e.preventDefault();
                    this.closeReprint();
                }
            },

            reprintDetail(bill) {
                const at = bill.at ? new Date(bill.at) : null;
                const when = at && ! Number.isNaN(at.getTime())
                    ? at.toLocaleString('en-LK', bill.this_shift
                        ? { hour: '2-digit', minute: '2-digit' }
                        : { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
                    : '';

                return [when, bill.items + (bill.items === 1 ? ' item' : ' items'), bill.customer, bill.this_shift ? null : 'earlier shift']
                    .filter(Boolean)
                    .join(' · ');
            },

            // ── Refund With Exchange ─────────────────────────────────────
            // The return panel confirmed an exchange: the server has checked
            // and valued it (PosExchange::quote()), nothing is booked yet. It
            // goes on this bill — at the top of the screen, off the total —
            // and the cashier carries on scanning the replacement.
            stageExchange(exchange) {
                const replaced = !! this.exchange;
                this.exchange = exchange;
                this.retBusy = false;
                this.closeReturn();

                const text = 'Exchange added: ' + this.money(exchange.amount) + ' comes off the bill'
                    + (replaced ? ' (it replaces the earlier exchange)' : '')
                    + '. Scan the replacement items.';

                if (this.keyboardMode) {
                    this.kbGoEntry?.();
                    this.kbFlash?.('success', text);
                } else {
                    new FilamentNotification().title('Exchange added').body(text).success().send();
                }
            },

            removeExchange() {
                if (! this.exchange) return;
                const from = this.exchange.invoice_number;
                this.exchange = null;
                const text = 'Exchange against ' + from + ' removed — nothing was returned.';

                if (this.keyboardMode) this.kbFlash?.('info', text);
                else new FilamentNotification().title('Exchange removed').body(text).send();

                this.focusSearchBar();
            },

            // "2 × Shirt, 1 × Socks": what is coming back, in one line.
            exchangeSummary(exchange = this.exchange) {
                return (exchange?.lines ?? [])
                    .map((line) => this.formatQty(line.quantity) + ' × ' + line.name)
                    .join(', ');
            },

            // Back to the product search bar, in whichever layout is up —
            // payment keeps the keyboard if it is open.
            focusSearchBar() {
                if (this.keyboardMode) {
                    this.kbRefocus?.();
                    return;
                }

                this.$nextTick(() => {
                    if (this.touchInput) return;
                    (this.checkoutOpen ? this.$refs.paymentAmountInput : this.$refs.searchInput)?.focus();
                });
            },

            // ── F1: employees who made the sale ─────────────────────────
            // A search over code and name with the cursor in it; ↑ ↓ choose,
            // Enter (either one) selects and goes back to where the cashier
            // was. Employees are on the sale for commission (Master Control →
            // POS), so the picker exists only while that is switched on.
            openEmployeePicker() {
                if (! this.employeeCommissionEnabled) {
                    const text = 'Employee selection is switched off for this business (Master Control → POS → Employee commission).';
                    if (this.keyboardMode) this.kbFlash?.('info', text);
                    else new FilamentNotification().title(text).warning().send();

                    return false;
                }

                if (! (this.employees ?? []).length) {
                    const text = 'There are no active employees to choose from.';
                    if (this.keyboardMode) this.kbFlash?.('warn', text);
                    else new FilamentNotification().title(text).warning().send();

                    return false;
                }

                this.empPickerQuery = '';
                this.empPickerIndex = 0;
                this.empPickerOpen = true;
                this.$nextTick(() => setTimeout(() => this.$root.querySelector('[data-emp-search]')?.focus(), 0));

                return true;
            },

            closeEmployeePicker() {
                if (! this.empPickerOpen) return;
                this.empPickerOpen = false;
                this.focusSearchBar();
            },

            // Code first: a typed or scanned employee code that matches one
            // exactly comes top, then codes and names that contain it.
            get empPickerMatches() {
                const query = String(this.empPickerQuery ?? '').trim().toLowerCase();
                const all = this.employees ?? [];
                if (! query) return all.slice(0, 50);

                const exact = all.filter((e) => String(e.id).toLowerCase() === query);
                const rest = all.filter((e) => String(e.id).toLowerCase() !== query
                    && (String(e.id).toLowerCase().includes(query) || String(e.name ?? '').toLowerCase().includes(query)));

                return [...exact, ...rest].slice(0, 50);
            },

            empPickerKeys(e) {
                const list = this.empPickerMatches;

                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (! list.length) return;
                    this.empPickerIndex = Math.max(0, Math.min(list.length - 1, this.empPickerIndex + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => this.$root.querySelector('[data-emp-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;
                }

                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (e.repeat) return;
                    const employee = list[Math.min(this.empPickerIndex, list.length - 1)];
                    if (employee) this.empPickerPick(employee);
                    return;
                }

                if (e.key === 'Escape') {
                    e.preventDefault();
                    this.closeEmployeePicker();
                    return;
                }

                if (e.key === 'Tab') e.preventDefault();
            },

            // Selects the employee (or takes them off, when already on the
            // sale), closes, and says which.
            empPickerPick(employee) {
                const removing = this.selectedEmployeeIds.includes(employee.id);
                this.toggleEmployeeSelection(employee.id);
                this.empPickerOpen = false;

                const text = (removing ? 'Removed ' : 'Added ') + employee.name + ' (' + employee.id + ')'
                    + (removing ? ' from' : ' to') + ' this sale.';
                if (this.keyboardMode) this.kbFlash?.(removing ? 'info' : 'success', text);
                else new FilamentNotification().title(text).success().send();

                this.focusSearchBar();
            },

            resetCart() {
                // Save cancelled cart before clearing
                if (this.cart.length > 0 && this.activeSession) {
                    this.saveCancelledCart();
                }

                this.cart = [];
                // A staged exchange belongs to the bill: it goes with it (a
                // completed sale booked it; a held bill keeps it; a cleared
                // bill means the customer took their goods back).
                this.exchange = null;
                this.exchangeCashApproval = null;
                // So does a quotation (it stays "Sent to POS" until a sale
                // completes it; it can be sent again from Quotations).
                this.quotation = null;
                this.payments = [];
                this.markAsTa = Boolean(this.canMarkAsTa);
                this.discountType = 'fixed';
                this.discountValue = 0;
                this.discountApproval = null;
                this.closeApproval();
                this.orderNotes = '';
                this.selectedEmployeeIds = [];
                this.customerId = null;
                this.customerContextData = {};
                this.customerContextFor = null;
                this.selectedCreditNotes = [];
                this.voucherCode = '';
                this.appliedVoucher = null;
                this.redeemPointsInput = '';
                this.overpayAction = 'cash';
                // A "we could not find that number" from the last shopper must
                // not still be on the outward screen for the next one.
                this.displayLookup = null;
            },

            saveCancelledCart() {
                const total = this.netTotal;
                const itemCount = this.cart.length;

                fetch('{{ route('pos.cancelled-cart') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                    },
                    body: JSON.stringify({
                        cart_items: this.cart,
                        total_amount: total,
                        item_count: itemCount,
                        pos_session_id: this.activeSession.id,
                        till_id: this.selectedTill?.id,
                    }),
                }).catch(err => console.error('Failed to save cancelled cart:', err));
            },

            async hold() {
                // Prevent holding an empty cart or sending multiple requests.
                if (this.cart.length === 0 || this.holding) {
                    return;
                }

                // A gift voucher is sold there and then: a held bill could not
                // keep it from being sold at another till meanwhile.
                if (this.sellsGiftVoucher) {
                    this.errors = ['A bill selling a gift voucher cannot be held. Take payment, or take the voucher off.'];
                    new FilamentNotification().title(this.errors[0]).warning().send();
                    return;
                }

                // Lock immediately, before the Livewire request starts.
                this.holding = true;

                try {
                    const result = await $wire.holdSale({
                        items: this.cartPayload(),
                        customer_id: this.customerId ? Number(this.customerId) : null,
                        discount_type: this.discountType,
                        discount_value: this.discountValue || 0,
                        // The exchange is held with the bill and comes back with it.
                        ...(this.exchange ? { exchange: this.exchangeRequest() } : {}),
                        // So does the quotation, with its quoted prices.
                        ...(this.quotation ? { quotation_id: this.quotation.id } : {}),
                    });

                    if (! result?.ok) {
                        this.errors = result?.errors ?? ['Could not hold the sale.'];
                        return;
                    }

                    this.resetCart();

                    if (result.held_sale) {
                        this.heldSales = [
                            result.held_sale,
                            ...this.heldSales.filter(
                                sale => sale.id !== result.held_sale.id
                            ),
                        ];
                    }
                } finally {
                    // Unlock after the request has completely finished.
                    this.holding = false;
                }
            },

            resumeRequest(sale) {
                if (this.cart.length === 0) {
                    this.resume(sale);
                } else {
                    this.confirmResumeId = sale.id;
                }
            },

            async resume(sale) {
                if (! sale) return;
                const result = await $wire.resumeSale(sale.id);
                if (! result?.ok) return;

                this.hydrateCart(result.payload);
                this.heldSales = this.heldSales.filter((s) => s.id !== sale.id);
                this.heldOpen = false;
            },
        }));
    </script>
    @endscript
    <livewire:quick-customer-create context="pos" key="quick-customer-create-pos" />
    <livewire:quick-customer-create context="pos-checkout" key="quick-customer-create-pos-checkout" />
</x-filament-panels::page>
