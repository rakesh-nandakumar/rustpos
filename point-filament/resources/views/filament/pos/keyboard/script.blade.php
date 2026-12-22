{{--
    Keyboard billing mode — the behaviour half (the markup is in
    filament.pos.keyboard.terminal and filament.pos.keyboard.overlays).

    Included INSIDE the POS page's @script block, ahead of
    Alpine.data('posTerminal'), so it shares that block's `$wire`. It is not a
    second component: withPosKeyboard() folds these members into posTerminal
    itself, so the keyboard layout reads and writes the very same cart,
    totals, customer and checkout state the touch layout does, and every
    sale still goes through completeSale() → completeInstant() /
    completeCheckout(). Nothing about pricing, stock, permissions or posting
    is reimplemented here — only how the cashier drives it.

    Members are merged by property descriptor, not spread: a spread would
    evaluate every getter once, at definition time, and freeze the answer.

    The rules the keyboard follows, in the order they bite:
      - The bill is a spreadsheet with an entry row under its last line. The
        entry row's item cell (data-kb="search") is where items are scanned
        or typed; it carries data-scan-ignore, so a scanner types straight
        into it and its Enter is ours. Anything typed on a cell that does not
        take typing is routed there, so scanning never needs a click first.
      - Arrows move the cursor cell to cell. A cell that opens on arrival
        does so the moment the cursor lands on it: quantity, discount and
        total with their value selected, so typing replaces it, and the lot
        cell with its picker up when it has a lot to choose. Moving off saves
        what was typed. The unit price is the one cell that stays shut — it
        needs Enter twice.
      - An item that goes on the bill takes the cursor with it: onto its lot
        while there is one to choose, else onto its quantity. The item in hand
        is finished before the next one is started, and the entry row — the
        next item — is one Enter past the end of the line.
      - Enter is the right arrow with a purpose: it moves on to the next cell
        of the line there is something to fill in (the lot while there is one
        to choose, quantity, discount, total — never the protected price), and
        past the last of them back to the entry row, ready for the next item.
        On the entry row with nothing typed it steps back into the last item.
        So a whole line is entered on Enter alone, and the arrows are the way
        back.
      - The lot is only ever asked about when the till cannot settle it on the
        cashier's behalf: batch tracking on, two or more lots with stock, and
        the standing to pick between them (kbLotToChoose()). One unified pool,
        a single sellable lot, or a till held to the front of the sell order —
        the lot is already decided, and nothing stops there.
      - In the entry row, with nothing typed, keys are commands: + and −
        step the last item's quantity, Delete removes it, Space pays. With
        text in it, they edit the text — so no shortcut ever eats part of a
        code or a product name being typed.
      - Fields that take a number (the open cell, the entry row's quantity,
        the amount received, the bill discount) are NOT data-scan-ignore: a
        scan landing in one is caught by the page-wide scan capture, which
        puts the field back as it was and hands the code to kbOnScan(). A
        barcode can never become a quantity, a price or a discount.
      - Nothing here ever calls stopPropagation(): the scan capture listens
        on the same key events.
--}}
// ── Keyboard billing mode ──────────────────────────────────────────────

// Kept out of Alpine's reactive proxy on purpose: these are written from
// inside effects and hot key handlers, where a reactive write would re-run
// the very effect doing the writing.
let kbPrevQty = null;               // line key → quantity at the last cart pass
let kbFocusSignature = '';          // what had the keyboard on the last pass
let kbBurst = { text: '', last: 0, prefix: '', pause: 0 }; // the current fast run of keys
let kbLastPrintableAt = 0;
let kbPrevPrintableAt = 0;
let kbSearchTimer = null;
// Scans that arrived while the lot picker was up, in order (kbOnScan()).
let kbScanQueue = [];
let kbDraining = false;
let kbLotDigitTimer = null;
// Left by a lot picked with the keyboard: the cursor carries on to the
// quantity of the line the lot went to, once the cart has caught up.
let kbLotAdvance = null;
// Left by an unlisted item opened on a name typed in the entry row: once
// that item is on the bill, the name comes out of the box (kbOpenUnlisted()).
let kbUnlistedSeed = null;
// A bare modifier held, and whether it is still a tap: see kbTrackTap().
let kbTap = null;
let kbNoticeTimer = null;
// Numbers each code submitted from the entry row. A code the catalogue on
// this page does not know waits on the server; by the time it answers, the
// cashier may have scanned the next item, and an old answer must not put its
// code back in the box over the new one.
let kbSubmitSeq = 0;
let kbAudio = null;

// The page-wide scan capture's own threshold: nobody types this fast.
const KB_SCAN_GAP_MS = 35;
// Text typed by hand before a scan is only read as such ("3" = three of the
// scanned item) after a pause a person actually takes before reaching for
// the scanner. A shorter gap is a scanner stuttering mid-code, and the two
// halves are one code.
const KB_HAND_PAUSE_MS = 250;
// "2", "0.75", ".5", "2." — what a cashier types for a quantity or a total.
const KB_NUMBER = /^(\d+(\.\d*)?|\.\d+)$/;
// The same, at most two decimals: an amount of money handed over.
const KB_MONEY = /^(\d+(\.\d{0,2})?|\.\d{1,2})$/;
const KB_FIELDS = ['item', 'lot', 'qty', 'price', 'discount', 'total'];
// The cells that open for typing the moment the cursor lands on them. The
// price is deliberately not one: it takes Enter twice (kbPriceEnter()).
const KB_TYPED = ['qty', 'discount', 'total'];
// Where Enter can stop on its way along a line: the cells that open by
// themselves on arrival, the lot picker included — though the lot only
// counts while there is a lot to choose (kbIsStop()). The price is left out
// on purpose: walking onto a protected cell would only arm it. So is the
// total: after the discount, Enter goes on to the next line (the shop's
// row-by-row entry: quantity → discount → next item); ▸ still reaches it.
const KB_ENTER_STOPS = ['lot', 'qty', 'discount'];
const KB_PRICE_ARM_MS = 1500;
// Longer than a tap, shorter than holding a modifier down to type with it.
const KB_TAP_MS = 600;
// Past these, what was typed is a barcode that landed in the wrong cell.
const KB_MAX_QTY = 99999;
const KB_MAX_TOTAL = 10000000;
const KB_FIELD_LABELS = { item: 'Item', lot: 'Lot', qty: 'Qty', price: 'Price', discount: 'Discount', total: 'Total' };
// The unlisted item dialog: where Enter goes from a box ('choice' is any of
// its dropdowns). A box not listed adds the line.
const KB_UNLISTED_ENTER = { name: 'quantity', choice: 'quantity', quantity: 'unit_price' };

function kbIsTextEntry(el) {
    if (! el || ! el.tagName) return false;
    if (el.isContentEditable) return true;
    if (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') return true;
    if (el.tagName !== 'INPUT') return false;

    return ! ['button', 'checkbox', 'radio', 'submit', 'reset', 'file', 'range', 'color', 'image']
        .includes(String(el.type || 'text').toLowerCase());
}

// Something Enter / Space already activates by itself.
function kbIsControl(el) {
    return !! el?.closest?.('button, a[href], summary, [role="button"], input[type="checkbox"], input[type="radio"], input[type="file"]');
}

function kbIsVisible(el) {
    return !! el && el.getClientRects().length > 0;
}

function posKeyboard() {
    return {
        keyboardMode: false,
        kbFields: KB_FIELDS,
        kbFieldLabels: KB_FIELD_LABELS,

        // The grid cursor: a bill line's key (null = the entry row) and a
        // column. kbEdit is the typing cell open under it.
        kbLineKey: null,
        kbField: 'item',
        kbEdit: null,
        kbEditValue: '',
        kbEditSeedValue: '',
        // The line the quick keys act on from the entry row: the last one
        // scanned or changed.
        kbLastLineKey: null,
        // The entry row's quantity cell: how many of the next item.
        kbEntryQty: '',
        // First Enter on a price cell, waiting for the second.
        kbPriceArmed: null,

        // The product search list hanging off the entry row.
        kbResultList: [],
        kbAllResults: [],
        kbResultOffset: 0,
        kbResultsStyle: '',
        kbResultsQuery: '',
        kbResultIndex: -1,

        // "3" typed, then a scan: the scanned line gets 3.
        kbMultiplier: null,

        kbNotice: null,
        kbUndo: [],
        kbBusy: false,

        // This till's own preferences (localStorage).
        kbAutoPrint: false,
        kbSound: true,

        kbHelpOpen: false,
        kbCustomerOpen: false,
        kbCustomerQuery: '',
        kbCustomerIndex: 0,
        kbHeldOpen: false,
        kbHeldIndex: 0,
        kbHeldArmed: null,
        kbDiscountOpen: false,
        kbDiscountText: '',
        kbSerialLineKey: null,
        kbSerialQuery: '',
        kbSerialIndex: 0,
        kbLotId: null,
        // The machine highlighted in the payment panel's card machine list.
        kbMachineId: null,
        kbMachineOpen: false,
        kbQuickCustomerOpen: false,
        // The unlisted item dialog's box that has the keyboard (its
        // data-unlisted-field, 'choice' for a dropdown), for its key hints.
        kbUnlistedField: null,

        kbPayOpenedAt: 0,
        kbPayError: '',
        kbLastSale: null,
        // The return just taken, on the right-hand panel until the next item
        // (kbShowReturnDone()).
        kbReturnDone: null,

        // Numpad Enter on an empty search bar, once: the next one pays
        // (kbKeypadPay()). Any other key puts it down again.
        kbPayArmed: false,

        // "Sale Completed Successfully — print the invoice?" (kbAfterSale()).
        kbPrintPromptOpen: false,
        kbPrintPromptBusy: false,

        // ── Setup ────────────────────────────────────────────────────────

        kbReadFlag(key, fallback = false) {
            try {
                const stored = localStorage.getItem(key);

                return stored === null ? fallback : stored === '1';
            } catch (e) {
                return fallback;
            }
        },

        kbWriteFlag(key, on) {
            try {
                localStorage.setItem(key, on ? '1' : '0');
            } catch (e) {}
        },

        // The layout this till opens in. Master Control sets the tenant's
        // default; a till where the cashier switched keeps its own choice —
        // but only until the default is next changed, so a change in Master
        // Control brings every till to it. The choice is stored with the
        // default it was made against: the layout and when it was last set.
        // A choice saved before there was a default was made against
        // 'touch', never changed ('touch@').
        get kbDefaultStamp() {
            return (this.defaultLayout === 'keyboard' ? 'keyboard' : 'touch') + '@' + (this.defaultLayoutChangedAt ?? '');
        },

        kbStartingMode() {
            const byDefault = this.defaultLayout === 'keyboard';

            try {
                const chosen = localStorage.getItem('pos.keyboardMode');
                if (chosen === null) return byDefault;

                const madeAgainst = localStorage.getItem('pos.keyboardModeDefault') ?? 'touch@';
                if (madeAgainst !== this.kbDefaultStamp) {
                    localStorage.removeItem('pos.keyboardMode');
                    localStorage.removeItem('pos.keyboardModeDefault');

                    return byDefault;
                }

                return chosen === '1';
            } catch (e) {
                return byDefault;
            }
        },

        kbRememberMode() {
            this.kbWriteFlag('pos.keyboardMode', this.keyboardMode);
            try {
                localStorage.setItem('pos.keyboardModeDefault', this.kbDefaultStamp);
            } catch (e) {}
        },

        kbInit() {
            this.keyboardMode = this.kbStartingMode();
            this.kbAutoPrint = this.kbReadFlag('pos.kbAutoPrint');
            this.kbSound = this.kbReadFlag('pos.kbSound', true);

            // Follow the cart. Whichever line just appeared or changed
            // quantity is the one the cashier is dealing with — a scan, a lot
            // picked, a label, a resumed bill — so the cursor goes to it
            // without any add path having to know this mode exists. The
            // effect only diffs; acting on the diff happens off the tracking
            // context, so nothing it does can feed back into it.
            Alpine.effect(() => {
                const now = new Map();
                for (const line of this.cart) now.set(line.key, Number(line.quantity) || 0);

                const prev = kbPrevQty;
                kbPrevQty = now;
                // A cart put back after a reload is not one just rung up.
                if (this.catalogReady === false) return;

                let touched = null;
                let before = 0;
                let after = 0;

                if (prev !== null) {
                    for (const [key, qty] of now) {
                        const was = prev.get(key);
                        if (was === undefined || was !== qty) {
                            touched = key;
                            before = was ?? 0;
                            after = qty;
                        }
                    }
                }

                const prevKeys = prev ? [...prev.keys()] : [];
                queueMicrotask(() => this.kbOnCartChanged(touched, before, after, prevKeys));
            });

            // Give the keyboard to whatever just came up — and back to the
            // cell under the cursor when it goes away — so the cashier never reaches for
            // the mouse to "click into" anything.
            Alpine.effect(() => {
                const signature = this.kbFocusTarget;
                if (signature === kbFocusSignature) return;

                kbFocusSignature = signature;
                queueMicrotask(() => this.kbRefocus());
            });

            this.$watch('saleCompleteOpen', (open) => {
                if (open) this.kbReturnDone = null;
                if (open && this.keyboardMode) this.kbAfterSale();
            });

            // Lot picker dismissed without a pick: a pending "3 ×" belonged
            // to that product, not to whatever is scanned next. A pick changes
            // the cart first, and that is applied before this runs.
            this.$watch('lotPickerOpen', (open) => {
                if (open) {
                    this.kbLotId = null;
                    this.kbSyncLotCursor();
                } else {
                    clearTimeout(kbLotDigitTimer);
                    // After the cart effect, so a pick that created a line
                    // has that line on the bill by the time the cursor
                    // carries on to it.
                    setTimeout(() => {
                        this.kbMultiplier = null;
                        const advance = kbLotAdvance;
                        kbLotAdvance = null;
                        if (advance && ! kbScanQueue.length) this.kbAfterLotPick(advance.key);
                        this.kbDrainScans();
                    }, 0);
                }
            });
            // An unlisted item made from the name in the entry row: saved,
            // the name has gone on the bill and leaves the box; cancelled, it
            // stays there to correct or to search with.
            this.$watch('unlistedOpen', (open) => {
                if (open || ! kbUnlistedSeed) return;

                const seed = kbUnlistedSeed;
                kbUnlistedSeed = null;
                if (this.unlistedCount() > seed.count && String(this.search ?? '').trim() === seed.text) this.kbClearSearch();
            });
            this.$watch('lotPickerGroups', () => this.kbSyncLotCursor());
            // Lots arrived for an item a later scan is already waiting on.
            this.$watch('lotPickerLoading', (loading) => {
                if (! loading && kbScanQueue.length) this.kbSettleLotPicker();
            });

            window.addEventListener('resize', () => {
                if (this.kbResultsVisible) this.kbPlaceResults();
            });

            // The quick-create customer form is its own Livewire component;
            // these are the events it already raises.
            window.addEventListener('open-quick-customer', () => { this.kbQuickCustomerOpen = true; });
            window.addEventListener('quick-customer-closed', () => { this.kbQuickCustomerOpen = false; });
            window.addEventListener('quick-customer-saved', () => { this.kbQuickCustomerOpen = false; });

            // Back from the print dialog, another window or the customer
            // display: if nothing has the focus, the cursor's cell takes it.
            window.addEventListener('focus', () => this.kbReclaimFocus());

            // The release is what makes a Shift tap (kbOnKeyup); a window that
            // loses the focus mid-press never sees one, so the gesture is
            // abandoned rather than left half-held.
            window.addEventListener('keyup', (e) => this.kbOnKeyup(e));
            window.addEventListener('blur', () => { kbTap = null; });
        },

        // ── Mode ─────────────────────────────────────────────────────────

        kbIsModeToggle(e) {
            return e.ctrlKey && e.altKey && ! e.metaKey && e.code === 'KeyK'
                && ! (e.getModifierState && e.getModifierState('AltGraph'));
        },

        toggleKeyboardMode() {
            // What belongs to one layout is put away; the sale itself (cart,
            // customer, payments, an open checkout) carries straight across.
            this.kbCloseOverlays();
            this.heldOpen = false;
            this.kbEdit = null;
            this.kbClearSearch();
            this.kbNotice = null;

            this.keyboardMode = ! this.keyboardMode;
            this.kbRememberMode();

            if (this.keyboardMode) {
                this.kbLineKey = null;
                this.kbField = 'item';
                this.kbLastLineKey = this.cart.length ? this.cart[this.cart.length - 1].key : null;
                if (this.checkoutOpen) this.kbPayOpenedAt = performance.now();
                this.kbRefocus();
            }
        },

        kbToggleAutoPrint() {
            this.kbAutoPrint = ! this.kbAutoPrint;
            this.kbWriteFlag('pos.kbAutoPrint', this.kbAutoPrint);
            this.kbFlash('info', this.kbAutoPrint
                ? 'Receipts will print automatically after each sale.'
                : 'Automatic receipt printing is off — Ctrl+P prints the last receipt.');
        },

        kbToggleSound() {
            this.kbSound = ! this.kbSound;
            this.kbWriteFlag('pos.kbSound', this.kbSound);
            this.kbFlash('info', this.kbSound ? 'Error beep on.' : 'Error beep off.');
        },

        kbCloseOverlays() {
            this.kbHelpOpen = false;
            this.kbCustomerOpen = false;
            this.kbHeldOpen = false;
            this.kbHeldArmed = null;
            this.kbDiscountOpen = false;
            this.kbSerialLineKey = null;
        },

        // ── Focus ────────────────────────────────────────────────────────

        // Shared dialogs the keyboard mode does not drive itself: they keep
        // their own buttons and fields, Tab and Enter work in them as in any
        // form, and Escape closes them.
        get kbSharedDialogOpen() {
            return !! this.branchRequired
                || (! this.activeSession && !! this.selectedTillId)
                || this.closeTillOpen || this.tillClosedOpen
                || this.withdrawOpen || this.cmReceiptOpen
                || this.unlistedOpen || this.giftOpen || this.heldOpen
                || this.payEditOpen || this.retOpen || this.reprintOpen || this.empPickerOpen || this.empEditOpen
                || this.exchangeCoverOpen || this.heldDeleteOpen || this.approvalOpen || this.priceChangeApprovalOpen || this.returnApprovalOpen || this.quickProductApprovalOpen || this.cashOutApprovalOpen || this.stockWithdrawalApprovalOpen || this.voucherIssueOpen
                || this.quickBatchOpen
                || this.confirmResumeId !== null || this.confirmDiscardId !== null;
        },

        // Which element should have the keyboard right now, as one string.
        get kbFocusTarget() {
            if (! this.keyboardMode) return 'off';
            if (this.kbQuickCustomerOpen) return 'quick-customer';
            if (this.kbSharedDialogOpen) {
                return 'dialog:' + [
                    this.branchRequired, this.activeSession ? 1 : 0, this.closeTillOpen, this.tillClosedOpen,
                    this.withdrawOpen, this.cmReceiptOpen, this.unlistedOpen, this.giftOpen ? this.giftStep : 0,
                    this.payEditOpen, this.retOpen, this.approvalOpen, this.priceChangeApprovalOpen, this.reprintOpen, this.empPickerOpen, this.empEditOpen,
                    this.voucherIssueOpen ? this.voucherIssueStep : 0,
                    this.exchangeCoverOpen ? this.exchangeCoverStep : 0,
                    this.heldDeleteOpen, this.quickBatchOpen,
                ].join(',');
            }
            if (this.kbPrintPromptOpen) return 'print-prompt';
            if (this.kbHelpOpen) return 'help';
            if (this.lotPickerOpen) return 'lot';
            if (this.kbCustomerOpen) return 'customer';
            if (this.kbHeldOpen) return 'held';
            if (this.kbDiscountOpen) return 'discount';
            if (this.kbSerialLineKey !== null) return 'serial';
            if (this.checkoutOpen) return 'pay';
            if (this.kbLineKey === null) return 'entry:' + this.kbField;

            return 'cell:' + this.kbLineKey + ':' + this.kbField + ':' + (this.kbEdit ? 'edit' : 'view');
        },

        // $root is resolved from the element a handler ran on: one run from a
        // control that has just gone (the return panel's Close, which closes
        // the panel it sits in) has none, and the document stands in.
        kbQuery(selector) {
            return (this.$root ?? document).querySelector(selector);
        },

        kbRefocus() {
            if (! this.keyboardMode) return;

            this.$nextTick(() => {
                const target = this.kbFocusTarget;
                let el = null;

                if (target === 'quick-customer') return;
                if (target.startsWith('dialog:')) {
                    // Filament's buttons disable themselves while any request
                    // is in flight, so a dialog that loads (Exchange / Fix)
                    // may have nothing to focus yet — or lose the focus from
                    // a button the moment the request starts. Hold the
                    // keyboard in the dialog, not in the bill behind it, and
                    // keep handing it on until something in there has it.
                    el = this.kbDialogFocusable() ?? this.kbHoldDialogFocus();
                    this.kbRetryDialogFocus(target, 20);
                }
                else if (target === 'print-prompt') el = this.kbQuery('[data-kb="print-prompt"]');
                else if (target === 'help') el = this.kbQuery('[data-kb-panel="help"]');
                else if (target === 'lot') el = this.$refs.lotPanel;
                else if (target === 'customer') el = this.kbQuery('[data-kb="customer"]');
                else if (target === 'held') el = this.kbQuery('[data-kb-panel="held"]');
                else if (target === 'discount') el = this.kbQuery('[data-kb="discount"]');
                else if (target === 'serial') el = this.kbQuery('[data-kb="serial"]');
                else if (target === 'pay') el = this.kbQuery('[data-kb="amount"]');
                else if (target === 'entry:qty') el = this.kbQuery('[data-kb="entry-qty"]');
                else if (target.startsWith('cell:') && target.endsWith(':edit')) el = this.kbQuery('[data-kb="cell"]');
                else if (target.startsWith('cell:')) {
                    const cell = this.kbLineKey + ':' + this.kbField;
                    el = [...this.$root.querySelectorAll('[data-kb-cell]')].find((td) => td.dataset.kbCell === cell) ?? null;
                }
                else el = this.kbQuery('[data-kb="search"]');

                if (! el || document.activeElement === el) return;

                el.focus({ preventScroll: true });
                if (target.endsWith(':edit') || target === 'entry:qty' || target === 'discount') el.select?.();
            });
        },

        // The field a shared dialog should open on: what it marks autofocus,
        // else its first field, else its primary button, else its first
        // button. Shared dialogs are tagged data-kb-dialog.
        kbOpenDialog() {
            return [...this.$root.querySelectorAll('[data-kb-dialog]')].filter(kbIsVisible).pop() ?? null;
        },

        kbDialogFocusable() {
            const dialog = this.kbOpenDialog();
            if (! dialog) return null;

            const visible = (selector) => [...dialog.querySelectorAll(selector)].find((el) => kbIsVisible(el) && ! el.disabled);

            return visible('[autofocus]')
                ?? visible('input:not([type="hidden"]), select, textarea')
                ?? visible('[data-kb-primary]')
                ?? visible('button');
        },

        // Moves into a still-loading dialog's first control once it has one,
        // unless the cashier has already gone somewhere in it themselves.
        kbRetryDialogFocus(signature, triesLeft) {
            setTimeout(() => {
                if (this.kbFocusTarget !== signature) return;

                const dialog = this.kbOpenDialog();
                if (! dialog) return;

                // The cashier is already somewhere in the dialog: leave them be.
                const active = document.activeElement;
                const adrift = ! active || active === document.body || active === dialog
                    || ! dialog.contains(active);
                if (! adrift) return;

                (this.kbDialogFocusable() ?? this.kbHoldDialogFocus())?.focus({ preventScroll: true });

                if (triesLeft > 1) this.kbRetryDialogFocus(signature, triesLeft - 1);
            }, 250);
        },

        // Puts the focus on the open dialog itself, for want of a control.
        kbHoldDialogFocus() {
            const dialog = this.kbOpenDialog();
            if (! dialog) return null;

            dialog.setAttribute('tabindex', '-1');
            dialog.style.outline = 'none';

            return dialog;
        },

        // Called when the window gets focus back (print dialog, another
        // window): only steps in when nothing on the page holds the focus.
        kbReclaimFocus() {
            if (! this.keyboardMode) return;

            const active = document.activeElement;
            if (! active || active === document.body || active.tagName === 'IFRAME') this.kbRefocus();
        },

        kbAfterPrint() {
            for (const ms of [400, 1500, 3000]) setTimeout(() => this.kbReclaimFocus(), ms);
        },

        kbFocusAmount() {
            this.$nextTick(() => {
                const el = this.kbQuery('[data-kb="amount"]');
                el?.focus({ preventScroll: true });
                el?.select?.();
            });
        },

        kbFocusSearchFromAnywhere() {
            if (! this.kbGoEntry()) return;
            this.checkoutOpen = false;
            this.$nextTick(() => {
                const el = this.kbQuery('[data-kb="search"]');
                el?.focus({ preventScroll: true });
                el?.select?.();
            });
        },

        // F1: start billing. The sale just completed (or recalled) goes, and
        // the cursor is in the entry row, ready for the first item.
        kbStartBilling() {
            this.kbReturnDone = null;
            if (this.saleCompleteOpen && ! this.cart.length) this.kbDismissSale();
            this.kbFocusSearchFromAnywhere();
        },

        // F1 itself: the employees on the sale, the search already under the
        // cursor (openEmployeePicker(), filament.pos.employee-picker). Where
        // employees are not chosen on sales it still starts billing.
        kbF1() {
            if (! this.kbCommitCell()) return;
            if (this.openEmployeePicker()) return;
            this.kbStartBilling();
        },

        // Numpad Enter on an empty search bar: the first press asks, the
        // second opens payment — so the Enter that finishes typing a code
        // can never run straight on into payment. Works after any number of
        // items; any other key (or a change to the bill) puts it down again.
        kbKeypadPay() {
            // The Enter a scanner sends lands with the keys of its code.
            if (performance.now() - kbLastPrintableAt < 150) return;

            if (! this.cart.length) {
                this.kbPayArmed = false;
                this.kbFlash('info', this.exchange ? 'Scan the replacement items first.' : 'The bill is empty — scan an item first.');
                return;
            }

            if (this.exchangeShort) {
                this.kbOpenPay();
                return;
            }

            if (! this.kbPayArmed) {
                this.kbPayArmed = true;
                this.kbFlash('info', 'Press Enter on the number pad again to pay ' + this.money(Math.max(0, this.netTotal - this.exchangeCredit)) + '.');
                return;
            }

            this.kbPayArmed = false;
            this.kbOpenPay();
        },

        // F2: the last bill this till rang up, back on the screen (recallLastBill()).
        async kbRecallLastBill() {
            if (! this.kbCommitCell()) return;

            const result = await this.recallLastBill();
            if (! result.ok) {
                this.kbFlash('info', result.message);
                return;
            }

            this.kbGoEntry();
            this.kbFlash('info', 'Last bill ' + this.kbSaleReference() + ': Shift prints it, F10 edits its payment'
                + (this.canEditLastSale ? ', Tab takes it back' : '') + '. Esc or a scan moves on.');
        },

        // Alt+V: the voucher box, opening the payment panel first from the
        // bill. Typed or scanned, Enter applies it (kbApplyVoucher()).
        kbOpenVoucher() {
            if (! this.vouchersEnabled || ! this.canVoucher) {
                this.kbFlash('warn', this.vouchersEnabled ? 'You do not have permission to apply vouchers.' : 'Vouchers are switched off for this business.');
                return;
            }
            if (this.appliedVoucher) {
                this.kbFlash('info', 'Voucher ' + this.appliedVoucher.code + ' is already on this bill. Remove it to use another.');
                return;
            }
            if (! this.checkoutOpen) {
                if (! this.cart.length) {
                    this.kbFlash('info', 'Add the items first: a voucher comes off a bill.');
                    return;
                }
                if (! this.kbCommitCell()) return;
                this.kbOpenPay();
                if (! this.checkoutOpen) return;
            }

            // After the payment panel has put the cursor in its amount box.
            this.$nextTick(() => setTimeout(() => {
                const el = this.kbQuery('[data-kb="pay-voucher"]');
                el?.focus({ preventScroll: false });
                el?.select?.();
            }, 0));
        },

        // Alt+Shift+V: issue a new voucher (Administrator approval) and apply
        // it, opening the payment panel first from the bill.
        kbIssueVoucher() {
            if (! this.canIssueVoucher) {
                this.kbFlash('warn', 'Vouchers cannot be issued at this till.');
                return;
            }
            if (this.appliedVoucher) {
                this.kbFlash('info', 'Voucher ' + this.appliedVoucher.code + ' is already on this bill. Remove it to issue another.');
                return;
            }
            if (! this.cart.length) {
                this.kbFlash('info', 'Add the items first: a voucher comes off a bill.');
                return;
            }
            if (! this.checkoutOpen) {
                if (! this.kbCommitCell()) return;
                this.kbOpenPay();
                if (! this.checkoutOpen) return;
            }
            this.openVoucherIssue();
        },

        async kbApplyVoucher() {
            if (this.voucherChecking) return;
            await this.checkVoucher();

            if (this.appliedVoucher) {
                this.kbFlash('success', 'Voucher ' + this.appliedVoucher.code + ' applied: ' + this.money(this.voucherDiscount) + ' off. Space pays the rest.');
                this.kbFocusAmount();
            }
        },

        // F3: reprint a bill (openReprint()), from anywhere on the bill or in payment.
        kbOpenReprint() {
            if (! this.kbCommitCell()) return;

            this.openReprint();
        },

        // ── Tapping Shift ────────────────────────────────────────────────
        //
        // Reprinting happens after half the sales a shift rings up, and it had
        // a chord. A bare modifier can carry it instead — but only on the
        // RELEASE: the press itself means nothing, since every capital letter
        // and every symbol on the number row starts with Shift. So a tap
        // counts only when nothing else was pressed while Shift was held and
        // it was let go promptly. Shift alone prints the 80 mm receipt; with
        // Alt held, the A4 invoice.

        kbTrackTap(e) {
            const key = e.key;

            if (key === 'Shift') {
                if (! kbTap) kbTap = { at: performance.now(), alt: e.altKey, dirty: false };
                else if (e.altKey) kbTap.alt = true;

                return;
            }

            if (! kbTap) return;

            // Alt is the other half of the gesture; anything else means the
            // modifier was being used to type, not tapped on its own.
            if (key === 'Alt' || key === 'AltGraph') kbTap.alt = true;
            else kbTap.dirty = true;
        },

        kbOnKeyup(e) {
            if (e.key !== 'Shift') return;

            const tap = kbTap;
            kbTap = null;

            if (! this.keyboardMode || ! tap || tap.dirty) return;
            if (performance.now() - tap.at > KB_TAP_MS) return;
            // Not from inside a dialog this mode does not drive: there Shift
            // and Shift+Tab are how the form itself is walked.
            if (this.kbQuickCustomerOpen || this.kbSharedDialogOpen) return;

            // The after-sale prompt is up: Shift answers it, once.
            if (this.kbPrintPromptOpen && ! tap.alt) {
                this.kbPrintPromptPrint();
                return;
            }
            if (this.kbPrintPromptOpen) this.kbClosePrintPrompt();

            // A return just taken is on the panel: its slip, the way Shift
            // prints the receipt of a finished sale.
            if (this.kbReturnDone) {
                this.retPrint(tap.alt ? 'a4' : 'thermal80');
                return;
            }

            if (tap.alt) this.kbPrintInvoiceA4();
            else this.kbPrintReceipt();
        },

        // ── Notices ──────────────────────────────────────────────────────

        kbFlash(tone, text) {
            this.kbNotice = { tone, text };
            clearTimeout(kbNoticeTimer);
            kbNoticeTimer = setTimeout(() => { this.kbNotice = null; }, tone === 'error' ? 6000 : 4000);

            if (tone === 'error') this.kbBeep();
        },

        get kbNoticeClass() {
            return {
                error: 'text-red-600 dark:text-red-400',
                warn: 'text-amber-600 dark:text-amber-400',
                success: 'text-green-700 dark:text-green-400',
                info: 'text-gray-600 dark:text-gray-300',
            }[this.kbNotice?.tone] ?? 'text-gray-600 dark:text-gray-300';
        },

        // A short low tone when a scan fails: the cashier is looking at the
        // goods, not the screen.
        kbBeep() {
            if (! this.kbSound) return;

            try {
                kbAudio ??= new (window.AudioContext || window.webkitAudioContext)();
                const osc = kbAudio.createOscillator();
                const gain = kbAudio.createGain();
                osc.type = 'square';
                osc.frequency.value = 220;
                gain.gain.value = 0.04;
                osc.connect(gain);
                gain.connect(kbAudio.destination);
                osc.start();
                osc.stop(kbAudio.currentTime + 0.18);
            } catch (e) {}
        },

        // ── The grid cursor ──────────────────────────────────────────────
        //
        // The bill is a spreadsheet. The cursor sits on one cell: a bill
        // line's (kbLineKey + kbField), or the entry row's (kbLineKey null,
        // kbField 'item' or 'qty') — the empty row under the last line where
        // the next item is scanned or typed. Arriving on a cell that takes a
        // typed value opens it straight away with its value selected, so
        // typing replaces it; moving off it saves it; and arriving on a lot
        // cell with a lot to choose brings its picker up. No key starts or
        // ends an edit — Enter only moves the cursor on (kbEnterNext()). The
        // unit price is the exception twice over: it stays shut, and Enter
        // twice opens it.

        get kbOnEntry() {
            return this.kbLineKey === null;
        },

        get kbIndex() {
            return this.cart.findIndex((line) => line.key === this.kbLineKey);
        },

        get kbLine() {
            const i = this.kbIndex;

            return i >= 0 ? this.cart[i] : null;
        },

        // The line the quick keys (+ − * % Delete) act on: the one under the
        // cursor, or — from the entry row — the one just scanned.
        get kbTargetLine() {
            if (this.kbLine) return this.kbLine;

            return this.cart.find((line) => line.key === this.kbLastLineKey)
                ?? this.cart[this.cart.length - 1]
                ?? null;
        },

        get kbCostTarget() {
            if (this.kbResultsVisible) {
                const result = this.kbResultList[this.kbResultIndex];

                if (result?.type !== 'product') return null;

                const product = result.product;

                return {
                    product_id: product.id,
                    name: product.name,
                    cost_price: (product.front_lot ? product.front_lot.cost_price : product.list_cost) ?? null,
                    limit_price: product.front_lot?.limit_price ?? null,
                };
            }

            return this.kbTargetLine;
        },

        // The catalogue product behind whatever the cost strip is showing.
        kbStripProduct(target) {
            if (! target?.product_id) return null;

            return window.VellixCatalog.byId(this.products, target.product_id)
                ?? window.VellixCatalog.byId(this.packagingProducts, target.product_id);
        },

        // Everything the branch holds of the product, every batch added up
        // (the same figure as "in stock" in the search list).
        kbStockLabel(target) {
            const product = this.kbStripProduct(target);
            if (! product) return '';

            const qty = Number(product.quantity) || 0;

            return qty > 0
                ? this.formatQtyWithUnit(qty, product.base_unit)
                : (this.allowNegativeStock ? 'Negative stock allowed' : 'Out of stock');
        },

        kbStockEmpty(target) {
            const product = this.kbStripProduct(target);

            return !! product && ! (Number(product.quantity) > 0);
        },

        // The lowest price the till lets the item go for without approval;
        // empty when none is set for the batch in question.
        kbLastPriceLabel(target) {
            const price = target?.limit_price;

            return price === null || price === undefined || price === '' || ! Number.isFinite(Number(price))
                ? ''
                : this.money(Number(price));
        },

        kbCostLabel(line) {
            let cost = line?.cost_price;

            if (cost === undefined) {
                const product = window.VellixCatalog.byId(this.products, line?.product_id)
                    ?? window.VellixCatalog.byId(this.packagingProducts, line?.product_id);
                const lot = product?.front_lot;

                if (product?.is_batch_tracked !== false && lot?.id !== line?.batch_id) {
                    return 'Unavailable';
                }

                cost = lot?.cost_price ?? null;
            }

            return cost === null || cost === '' || ! Number.isFinite(Number(cost))
                ? (this.costTrackingMode === 'disabled' ? 'Tracking off' : 'Not recorded')
                : this.money(Number(cost));
        },

        kbIsTypedCell(line, field) {
            // An unlisted line's name and price are typed straight in too: its
            // name is the cashier's to write, and its price is not a list
            // price to protect.
            const typed = KB_TYPED.includes(field)
                || ((field === 'item' || field === 'price') && this.kbIsUnlistedLine(line));

            return typed && this.kbCanEdit(line, field);
        },

        kbOnCartChanged(touched, before, after, prevKeys) {
            if (this.cart.length === 0) {
                this.kbLastLineKey = null;
                if (this.kbLineKey !== null) {
                    this.kbEdit = null;
                    this.kbLineKey = null;
                    this.kbField = 'item';
                }
                return;
            }

            if (touched) {
                // The bill changed between the two Numpad Enters: ask again.
                this.kbPayArmed = false;
                this.kbReturnDone = null;

                // The first item of the next bill puts the last sale away.
                if (this.keyboardMode && this.saleCompleteOpen && prevKeys.length === 0) this.kbDismissSale();

                this.kbLastLineKey = touched;
                if (this.kbMultiplier && after > before) this.kbApplyMultiplier(touched, before, after);
                this.kbScrollToLine(touched);
            }

            // The line under the cursor went away (its quantity hit zero,
            // say): the line that moved up into its place, or the entry row.
            if (this.kbLineKey !== null && ! this.cart.some((line) => line.key === this.kbLineKey)) {
                const at = prevKeys.indexOf(this.kbLineKey);
                const next = at >= 0 ? (this.cart[at] ?? null) : null;
                this.kbEdit = null;
                if (next) this.kbGo(next.key, this.kbField, false);
                else this.kbGoEntry();
            }

            if (! this.cart.some((line) => line.key === this.kbLastLineKey)) {
                this.kbLastLineKey = this.cart[this.cart.length - 1]?.key ?? null;
            }

            this.kbSyncEditSeed();
        },

        kbScrollToLine(key) {
            if (! this.keyboardMode || ! key) return;

            this.$nextTick(() => {
                const row = [...this.$root.querySelectorAll('[data-kb-line]')].find((el) => el.dataset.kbLine === key);
                row?.scrollIntoView({ block: 'nearest' });
            });
        },

        // Puts the cursor on a cell. Whatever was typed in the cell being
        // left is saved first; when it cannot be (not a number, say) the
        // cursor stays put so it can be corrected. False in that case.
        //
        // byHand is false when it is this file putting the cursor somewhere
        // after a line went away, rather than the cashier moving it: a cell
        // that opens on arrival then stays shut, so a line removed under the
        // cursor can never throw up a lot picker nobody asked for.
        kbGo(key, field, byHand = true) {
            if (! this.kbCommitCell()) return false;

            this.kbPriceArmed = null;

            if (key !== null && ! this.cart.some((line) => line.key === key)) key = null;

            if (key === null) {
                this.kbEdit = null;
                this.kbLineKey = null;
                this.kbField = field === 'qty' ? 'qty' : 'item';

                return true;
            }

            this.kbLineKey = key;
            this.kbField = field;
            this.kbOpenCell(byHand);
            this.kbScrollToLine(key);

            return true;
        },

        kbGoEntry() {
            return this.kbGo(null, 'item');
        },

        kbGoTargetLine(field) {
            const line = this.kbTargetLine;
            if (line) this.kbGo(line.key, field);
            else this.kbFlash('info', 'Scan an item first.');
        },

        // The cell under the cursor takes typing if it can: its value goes
        // in selected, so the first key replaces it. The lot cell opens the
        // same way — its picker comes up on arrival — so choosing a lot
        // needs no key of its own either, on the lines that have one to
        // choose. Where the lot is settled the cell stays shut: Enter on it
        // still opens the picker, the way the touch layout's "Change lot"
        // does, but nothing asks unprompted.
        kbOpenCell(byHand = true) {
            const line = this.kbLine;

            if (line && this.kbIsTypedCell(line, this.kbField)) {
                this.kbEditSeedValue = this.kbEditSeed(line, this.kbField);
                this.kbEditValue = this.kbEditSeedValue;
                this.kbEdit = { key: line.key, field: this.kbField };

                return;
            }

            this.kbEdit = null;

            if (byHand && line && this.kbField === 'lot' && this.kbLotToChoose(line)) this.kbOpenLot(line);
        },

        // The picker for a line's lot, unless it is already up: arriving on
        // a cell that is already open is no reason to fetch its lots again.
        // False when it did not open at all (a product the page no longer
        // carries), so the cursor is not left waiting on a modal.
        kbOpenLot(line) {
            if (this.lotPickerOpen) return true;

            this.openLotPicker(line.product_id, line);

            return this.lotPickerOpen;
        },

        // Is there a lot to choose on this line, or is it already settled?
        // The modal is for a decision the till cannot make for the cashier,
        // and the touch layout asks on exactly these terms (addProduct()):
        // batch tracking off is one unified pool and no lot question at all,
        // one sellable lot answers itself, and a till without free lot
        // selection may only ever take the lot at the front of the sell
        // order — FEFO where stock expires, FIFO where it does not.
        kbLotToChoose(line) {
            if (! this.kbCanEdit(line, 'lot')) return false;
            // No lot on the line yet: that one has to be asked, whatever the
            // catalogue says is left. A product never received here has
            // nothing to ask: the sale opens its lot (hasLot()).
            if (! this.hasLot(line)) return true;
            if (! this.canOverrideBatch) return false;

            // Packaging products sell from their own strip, so a line of one
            // is not in `products`. lot_count is kept honest as lots sell
            // out (deductSoldLot()), which is what lets a count of 1 skip
            // the question here as it does on a scan.
            const product = window.VellixCatalog.byId(this.products, line.product_id)
                ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);

            return Number(product?.lot_count) > 1;
        },

        // A cell Enter stops at on its way along a line: one that opens by
        // itself and has something to settle.
        kbIsStop(line, field) {
            // An unlisted line walks name → quantity → price → discount, the
            // price included: it is what the line is still missing.
            if ((field === 'item' || field === 'price') && this.kbIsUnlistedLine(line)) return true;
            if (! KB_ENTER_STOPS.includes(field)) return false;

            return field === 'lot' ? this.kbLotToChoose(line) : this.kbCanEdit(line, field);
        },

        // Where Enter goes next along this line: the following cell that
        // opens by itself and has something to fill in. Null at the end of
        // the line; a null field asks for the first one.
        kbNextStop(line, field) {
            const from = field === null ? -1 : KB_FIELDS.indexOf(field);

            for (let i = from + 1; i < KB_FIELDS.length; i++) {
                if (this.kbIsStop(line, KB_FIELDS[i])) return KB_FIELDS[i];
            }

            return null;
        },

        // Enter anywhere on a line: on to its next cell — and, the line
        // filled in, back to the entry row for the next item.
        kbEnterNext() {
            const line = this.kbLine;
            if (! line) return this.kbGoEntry();

            // An unlisted line from a code with no price yet goes no further
            // than its price cell until it has one (0 typed on purpose is a
            // giveaway, and counts).
            if (this.unlistedNeedsPrice(line) && KB_FIELDS.indexOf(this.kbField) >= KB_FIELDS.indexOf('price')) {
                if (! this.kbCommitCell()) return false;
                if (this.unlistedNeedsPrice(line)) {
                    if (this.kbField !== 'price') this.kbGo(line.key, 'price');
                    this.kbFlash('warn', 'Type the unit price of “' + line.name + '” (0 gives it away).');
                    return false;
                }
            }

            const next = this.kbNextStop(line, this.kbField);

            return next ? this.kbGo(line.key, next) : this.kbGoEntry();
        },

        // The quantities the bill holds right now, by line. Taken before an
        // add, so the line it lands on can be named once it has landed.
        kbCartSnapshot() {
            return new Map(this.cart.map((line) => [line.key, Number(line.quantity) || 0]));
        },

        // The line an add put the item on: the one that appeared, or the one
        // whose quantity grew. The cart effect works this out too, but a
        // microtask later than the cursor needs it. Null when nothing went on
        // at all — nothing matched, out of stock, or a lot still to choose.
        kbTouchedBy(before) {
            for (const line of this.cart) {
                const was = before.get(line.key);
                if (was === undefined || (Number(line.quantity) || 0) !== was) return line;
            }

            return null;
        },

        // Onto the item that just went on: its lot while there is one to
        // choose, else its quantity — what it still needs before the next
        // item. Enter then walks the line (quantity → discount → total) and,
        // past its last cell, back to the search bar for the next item.
        // Scanning on from here is unaffected: the page-wide capture puts a
        // cell back as it was and hands the code to kbOnScan().
        kbStepInto(line) {
            if (! line || ! this.keyboardMode) return false;
            // A lot being chosen takes the cursor on itself once it is picked
            // (kbAfterLotPick()); scans still queued behind one come first.
            if (this.lotPickerOpen || kbScanQueue.length) return false;

            return this.kbGo(line.key, this.kbNextStop(line, null) ?? 'qty');
        },

        // Enter on the entry row with nothing typed: back into the last item,
        // on the first cell it has to fill in.
        kbEnterLine() {
            const line = this.kbTargetLine;
            if (! line) {
                this.kbFlash('info', 'Scan an item first.');
                return;
            }

            this.kbGo(line.key, this.kbNextStop(line, null) ?? 'qty');
        },

        kbMoveRow(delta) {
            const n = this.cart.length;

            if (this.kbOnEntry) {
                // Up from the entry row lands on the last line's quantity —
                // the cell a cashier goes back to most.
                if (delta > 0 || ! n) return;
                this.kbGo(this.cart[Math.max(0, n + delta)].key, 'qty');

                return;
            }

            const i = this.kbIndex + delta;
            if (i >= n) {
                this.kbGoEntry();
                return;
            }

            this.kbGo(this.cart[Math.max(0, i)].key, this.kbField);
        },

        kbMoveField(delta) {
            if (this.kbOnEntry) {
                this.kbGo(null, delta > 0 ? 'qty' : 'item');
                return;
            }

            const i = KB_FIELDS.indexOf(this.kbField) + delta;
            if (i < 0 || i >= KB_FIELDS.length) return;

            this.kbGo(this.kbLineKey, KB_FIELDS[i]);
        },

        // A cell clicked with the mouse is just where the cursor goes.
        kbClickCell(line, field) {
            if (this.kbLineKey === line.key && this.kbField === field) return;
            this.kbGo(line.key, field);
        },

        // Double-click: what Enter (or, for a price, Enter twice) does there.
        kbDoubleClickCell(line, field) {
            // An unlisted line's name: its unit and categories, in the dialog.
            if (field === 'item' && this.kbIsUnlistedLine(line)) {
                if (this.kbGo(line.key, field)) this.kbOpenUnlistedDetails(line);
                return;
            }
            if (! this.kbGo(line.key, field)) return;
            if (field === 'price') this.kbOpenPriceEditor(line);
            else if (! this.kbEdit) this.kbCellEnter(line, field);
        },

        // The entry row's inputs got the focus some other way (a click).
        kbOnEntryFocus(field) {
            if (this.kbOnEntry && this.kbField === field) return;
            this.kbGo(null, field);
        },

        kbCellClass(line, field) {
            if (line.key !== this.kbLineKey || this.kbField !== field) return '';
            if (this.kbIsEditing(line, field)) return 'bg-white dark:bg-gray-900';
            if (field === 'price' && this.kbPriceArmed?.key === line.key) {
                return 'ring-2 ring-inset ring-amber-500 bg-amber-50 dark:bg-amber-500/10';
            }

            return this.kbCanEdit(line, field)
                ? 'ring-2 ring-inset ring-primary-500'
                : 'ring-1 ring-inset ring-gray-300 dark:ring-white/20';
        },

        // The small picture beside a line's name: its product's (or combo's)
        // image, read from the catalogue rather than the line, so a line put
        // back from a held sale or a saved draft has it too. Null when there
        // is none — an unlisted item never has one — and the Item cell is
        // the name alone, as it always was.
        kbLineImage(line) {
            if (line.is_unlisted) return null;
            if (line.bundle_id) {
                return (this.bundles || []).find((b) => b.id === line.bundle_id)?.image_url || null;
            }

            const product = window.VellixCatalog.byId(this.products, line.product_id)
                ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);

            return product?.image_url || null;
        },

        // ── What each field of a line allows ─────────────────────────────

        kbCanEdit(line, field) {
            if (! line) return false;

            switch (field) {
                case 'item':
                    // A gift voucher line: Enter opens its details again.
                    if (line.gift_voucher_code) return true;

                    return !! line.is_unlisted || this.requiresSerial(line)
                        || (!! line.product_id && line.is_batch_tracked !== false);
                case 'lot':
                    return !! line.product_id && ! line.is_unlisted && line.is_batch_tracked !== false;
                case 'qty':
                    return ! line.gift_voucher_code;
                case 'price':
                    // No list price behind an unlisted line: anyone types it.
                    if (this.kbIsUnlistedLine(line)) return true;

                    return !! this.canEditUnitPrice && !! line.product_id && ! line.is_unlisted
                        && (line.is_batch_tracked === false || this.hasLot(line));
                case 'discount':
                    if (this.kbIsUnlistedLine(line)) return true;

                    return !! this.canLineDiscount && ! line.bundle_id && ! line.gift_voucher_code;
                case 'total':
                    return ! line.bundle_id && ! line.gift_voucher_code && Number(line.price) > 0;
            }

            return false;
        },

        // Why a cell will not open. The Item and Lot cells have none: there
        // is nothing to say about a cell Enter simply moves on from.
        kbLockReason(line, field) {
            if (line?.gift_voucher_code && field !== 'item' && field !== 'lot') {
                return 'Change a gift voucher from its Item cell (Enter) — Delete removes it.';
            }
            if (field === 'price') {
                if (! this.canEditUnitPrice) return 'You do not have permission to change prices.';
                if (line.bundle_id) return 'A combo sells at its set price.';

                return 'Choose the lot first — the lot sets the price.';
            }
            if (field === 'discount') {
                if (! this.canLineDiscount) return 'You do not have permission to discount lines.';

                return 'A combo cannot be discounted line by line.';
            }
            if (field === 'total') {
                if (line.bundle_id) return 'A combo total follows its quantity.';

                return 'This line has no price to work a total out from.';
            }

            return '';
        },

        // ── Typing in a cell ─────────────────────────────────────────────

        kbIsEditing(line, field) {
            return !! this.kbEdit && this.kbEdit.key === line.key && this.kbEdit.field === field;
        },

        kbEditSeed(line, field) {
            switch (field) {
                case 'item':
                    return String(line.name ?? '');
                case 'qty': {
                    const n = Number(line.quantity) || 0;

                    return String(Math.round(n * 10000) / 10000);
                }
                case 'price':
                    // Still to be typed: an empty box, not a "0.00" that
                    // reads as a price.
                    if (this.unlistedNeedsPrice(line)) return '';

                    return (Number(line.price) || 0).toFixed(2);
                case 'discount': {
                    const value = Number(line.discount_value) || 0;
                    if (! line.discount_type || value <= 0) return '';

                    return line.discount_type === 'percentage' ? value + '%' : String(value);
                }
                case 'total':
                    return this.lineNet(line).toFixed(2);
            }

            return '';
        },

        kbEditPlaceholder(field) {
            return {
                item: 'Item name',
                qty: 'Qty',
                price: '0.00',
                discount: '10% or 25',
                total: '0.00',
            }[field] ?? '';
        },

        get kbCellDirty() {
            return !! this.kbEdit && String(this.kbEditValue ?? '').trim() !== String(this.kbEditSeedValue ?? '').trim();
        },

        // Saves what was typed in the open cell. True when there is nothing
        // (more) to save; false when it is not usable — the cell stays open
        // on it, and the notice says why.
        kbCommitCell() {
            const edit = this.kbEdit;
            if (! edit || ! this.kbCellDirty) return true;

            const line = this.cart.find((l) => l.key === edit.key);
            if (! line) {
                this.kbEdit = null;
                return true;
            }

            const ok = this.kbApplyField(line, edit.field, String(this.kbEditValue ?? '').trim());

            // Saved: the cell now shows what the line really holds (a capped
            // quantity, a total rounded to the cent).
            if (ok && this.kbEdit === edit && this.cart.includes(line)) {
                this.kbEditSeedValue = this.kbEditSeed(line, edit.field);
                this.kbEditValue = this.kbEditSeedValue;
            }

            return ok;
        },

        kbRevertCell() {
            this.kbEditValue = this.kbEditSeedValue;
            this.$nextTick(() => this.kbQuery('[data-kb="cell"]')?.select());
        },

        // The line changed under an open cell that has not been typed in (a
        // + key, a scan of the same item): show its new value, still
        // selected so the next key replaces it.
        kbSyncEditSeed() {
            const edit = this.kbEdit;
            if (! edit || this.kbCellDirty) return;

            const line = this.cart.find((l) => l.key === edit.key);
            if (! line) return;

            const fresh = this.kbEditSeed(line, edit.field);
            if (fresh === this.kbEditSeedValue) return;

            this.kbEditSeedValue = fresh;
            this.kbEditValue = fresh;
            this.$nextTick(() => {
                const el = this.kbQuery('[data-kb="cell"]');
                if (el && el === document.activeElement) el.select();
            });
        },

        // Focus left the cell for something outside the bill (another
        // window, the page around the terminal): keep what was typed, the
        // way the touch layout's fields save on change, without moving.
        kbBlurEdit(key, field) {
            if (this.kbEdit && this.kbEdit.key === key && this.kbEdit.field === field) {
                if (! this.kbCommitCell()) this.kbRevertCell();
            }
        },

        // Enter on a cell that is not typed into: what it opens, if it
        // opens anything, and otherwise what Enter does everywhere else on
        // the line — on to the next cell.
        kbCellEnter(line, field) {
            if (field === 'item') this.kbItemAction(line);
            else if (field === 'lot') {
                if (! this.kbCanEdit(line, 'lot') || ! this.kbOpenLot(line)) this.kbEnterNext();
            } else if (field === 'price') this.kbPriceEnter(line);
            else this.kbFlash('warn', this.kbLockReason(line, field));
        },

        // The price is the one cell that does not open on arrival: Enter
        // arms it, a second Enter (within a moment) opens it.
        kbPriceEnter(line) {
            if (! this.kbCanEdit(line, 'price')) {
                this.kbFlash('warn', this.kbLockReason(line, 'price'));
                return;
            }

            const now = performance.now();
            if (this.kbPriceArmed?.key === line.key && now - this.kbPriceArmed.at < KB_PRICE_ARM_MS) {
                this.kbOpenPriceEditor(line);
                return;
            }

            this.kbPriceArmed = { key: line.key, at: now };
            this.kbFlash('warn', 'Prices are protected — press Enter again to change the price of “' + line.name + '”.');
        },

        kbOpenPriceEditor(line) {
            if (! this.kbCanEdit(line, 'price')) {
                this.kbFlash('warn', this.kbLockReason(line, 'price'));
                return;
            }

            this.kbPriceArmed = null;
            this.kbEditSeedValue = this.kbEditSeed(line, 'price');
            this.kbEditValue = this.kbEditSeedValue;
            this.kbEdit = { key: line.key, field: 'price' };
        },

        kbApplyField(line, field, raw) {
            // Emptied: the line stays as it was. (An empty discount is the
            // one exception — that is how a discount is taken off.)
            if (raw === '' && field !== 'discount') return true;

            switch (field) {
                case 'item': return this.kbApplyName(line, raw);
                case 'qty': return this.kbApplyQty(line, raw);
                case 'price': return this.kbIsUnlistedLine(line) ? this.kbApplyUnlistedPrice(line, raw) : this.kbApplyPrice(line, raw);
                case 'discount': return this.kbApplyLineDiscount(line, raw);
                case 'total': return this.kbApplyTotal(line, raw);
            }

            return true;
        },

        kbApplyQty(line, raw) {
            const qty = Number(raw);
            if (! KB_NUMBER.test(raw) || ! Number.isFinite(qty)) {
                this.kbFlash('error', 'Quantity must be a number, like 2 or 0.75.');
                return false;
            }

            // A barcode that landed here by mistake must not become 4.7
            // trillion units.
            if (qty > KB_MAX_QTY) {
                this.kbFlash('error', '“' + raw + '” looks like a barcode, not a quantity.');
                return false;
            }

            if (qty === 0) {
                this.kbRemoveLine(line);
                return true;
            }

            if (this.isSerialTracked(line) && ! Number.isInteger(qty)) {
                this.kbFlash('error', 'Items with serial numbers sell in whole units.');
                return false;
            }

            this.kbSetQtyReporting(line, qty);

            return true;
        },

        // setQty() caps a quantity at the stock behind the line without a
        // word; at a keyboard till the cashier is told.
        kbSetQtyReporting(line, qty) {
            const wanted = Math.round(qty * 10000) / 10000;
            this.setQty(line, wanted);

            if (Number(line.quantity) + 1e-9 < wanted) {
                this.kbFlash('warn', 'Only ' + this.formatQty(line.quantity) + ' of “' + line.name + '” available — quantity capped.');
            }
        },

        kbApplyPrice(line, raw) {
            const price = Number(raw);
            if (! /^\d+(\.\d{1,2})?$/.test(raw) || ! Number.isFinite(price) || price < 0.01 || price > 99999999.99) {
                this.kbFlash('error', 'Enter a unit price above zero with at most two decimals.');
                return false;
            }

            // The touch layout's own setter, so a keyboard price edit is the
            // identical price_override the server already validates.
            this.setUnitPrice(line, { value: raw });

            return true;
        },

        // An unlisted line's name, as it prints on the bill.
        kbApplyName(line, raw) {
            if (! this.kbIsUnlistedLine(line)) return true;

            const name = raw.replace(/\s+/g, ' ').trim();
            if (name.length > 255) {
                this.kbFlash('error', 'That name is too long — keep it under 255 characters.');
                return false;
            }

            line.name = name;

            return true;
        },

        // An unlisted line's price: set as typed, with no price-change
        // dialog and no approval — there is no list price behind it. 0 is
        // allowed, on purpose: a giveaway still belongs on the bill.
        kbApplyUnlistedPrice(line, raw) {
            const price = Number(raw);
            if (! /^(\d+(\.\d{1,2})?|\.\d{1,2})$/.test(raw) || ! Number.isFinite(price) || price > 99999999.99) {
                this.kbFlash('error', 'Type the unit price as an amount, like 250 or 99.50.');
                return false;
            }

            if (price >= KB_MAX_TOTAL) {
                this.kbFlash('error', '“' + raw + '” looks like a barcode, not a price.');
                return false;
            }

            line.price = Math.round(price * 100) / 100;
            line.needs_price = false;
            // The "type the price" warning is answered.
            if (/^Type the unit price/.test(this.kbNotice?.text ?? '')) this.kbNotice = null;

            return true;
        },

        // "10%" is a percentage; a plain number is that much off EACH unit —
        // the same two kinds the touch layout's discount popover offers.
        kbParseDiscount(raw) {
            const text = String(raw ?? '').trim();
            if (text === '' || /^0*\.?0*%?$/.test(text)) return null;

            const percentage = text.endsWith('%');
            const number = text.replace(/%$/, '').trim();
            const value = Number(number);

            if (! /^\d*\.?\d+$/.test(number) || ! Number.isFinite(value) || value < 0) return false;
            if (percentage && value > 100) return false;

            return { type: percentage ? 'percentage' : 'fixed', value };
        },

        kbApplyLineDiscount(line, raw) {
            const unlisted = this.kbIsUnlistedLine(line);
            if ((! this.canLineDiscount && ! unlisted) || line.bundle_id) return true;

            const parsed = this.kbParseDiscount(raw);
            if (parsed === false) {
                this.kbFlash('error', 'Type a discount like 10% or 25 (off each unit), up to 100%.');
                return false;
            }

            if (parsed && parsed.type === 'fixed' && parsed.value > Number(line.price)) {
                this.kbFlash('error', 'A discount of ' + this.money(parsed.value) + ' a unit is more than the unit price.');
                return false;
            }

            if (! parsed) {
                line.discount_type = null;
                line.discount_value = 0;
                return true;
            }

            // An unlisted line's discount is the cashier's to give, as in its
            // dialog: no limit to wait on, no code to ask for.
            if (unlisted) {
                line.discount_type = parsed.type;
                line.discount_value = parsed.value;
                return true;
            }

            // Beyond the cashier's own limit it waits for a code: the cell is
            // done with either way, and shows the discount once it is given.
            this.applyLineDiscount(line, parsed.type, parsed.value);

            return true;
        },

        // A line total typed in sets the quantity it takes to reach it — the
        // touch layout's amount box does the same ("Rs. 250 of rice"). Here
        // the total is what the line nets, after its own discount and deal:
        // both scale with the quantity, so one unit's net settles it.
        kbApplyTotal(line, raw) {
            const target = Number(raw);
            if (! KB_NUMBER.test(raw) || ! Number.isFinite(target)) {
                this.kbFlash('error', 'Type the line total as an amount, like 250 or 99.50.');
                return false;
            }

            if (target >= KB_MAX_TOTAL) {
                this.kbFlash('error', '“' + raw + '” looks like a barcode, not a line total.');
                return false;
            }

            if (target === 0) {
                this.kbRemoveLine(line);
                return true;
            }

            const price = Number(line.price) || 0;
            const value = Number(line.discount_value) || 0;
            let unitDiscount = 0;
            if (line.discount_type && value > 0) {
                unitDiscount = line.discount_type === 'percentage' ? price * (value / 100) : value;
            }
            unitDiscount = Math.min(Math.max(unitDiscount, 0), price);

            let unitDeal = 0;
            const dealValue = Number(line.deal?.discount_value) || 0;
            if (line.deal && dealValue > 0) {
                unitDeal = line.deal.discount_type === 'percentage' ? price * (dealValue / 100) : dealValue;
            }
            unitDeal = Math.min(Math.max(unitDeal, 0), price - unitDiscount);

            const unitNet = price - unitDiscount - unitDeal;
            if (unitNet <= 0) {
                this.kbFlash('error', 'This line is fully discounted, so a total cannot set its quantity.');
                return false;
            }

            const qty = target / unitNet;
            if (this.isSerialTracked(line) && Math.abs(qty - Math.round(qty)) > 1e-6) {
                this.kbFlash('error', 'Items with serial numbers sell in whole units — that total is not a whole number of them.');
                return false;
            }

            this.kbSetQtyReporting(line, qty);

            return true;
        },

        // Enter on the Item cell: whatever this line needs doing to it.
        kbItemAction(line) {
            if (line.gift_voucher_code) this.editGiftVoucher(line);
            // Its name opens for typing again (shut by its details dialog);
            // Ctrl+Enter there is the dialog.
            else if (line.is_unlisted) this.kbOpenCell();
            else if (this.requiresSerial(line)) this.kbOpenSerials(line);
            // Nothing of its own to open: the lot is one cell on, and it
            // opens itself as soon as the cursor gets there.
            else this.kbEnterNext();
        },

        // ── Quick keys ───────────────────────────────────────────────────

        kbBump(direction) {
            const line = this.kbTargetLine;
            if (! line) {
                this.kbFlash('info', 'Scan an item first.');
                return;
            }

            const step = line.bundle_id ? 1 : this.stepFor(line);
            const next = Math.round(((Number(line.quantity) || 0) + direction * step) * 10000) / 10000;

            if (next <= 0) {
                this.kbRemoveLine(line);
                return;
            }

            const before = Number(line.quantity) || 0;
            this.setQty(line, next);

            if (direction > 0 && (Number(line.quantity) || 0) <= before) {
                this.kbFlash('warn', 'No more “' + line.name + '” available — ' + this.formatQty(line.stock) + ' in stock.');
            }
        },

        // "3" then *: the last item's quantity becomes 3.
        kbApplyQtyOperator(text) {
            const line = this.kbTargetLine;
            this.kbClearSearch();

            if (! line) {
                this.kbFlash('info', 'Scan an item first, then type its quantity and press *.');
                return;
            }

            this.kbApplyQty(line, String(text).trim());
        },

        // "10" then %: 10% off the last item.
        kbApplyDiscountOperator(text) {
            const line = this.kbTargetLine;
            this.kbClearSearch();

            if (! line) return;
            if (! this.kbCanEdit(line, 'discount')) {
                this.kbFlash('warn', this.kbLockReason(line, 'discount'));
                return;
            }

            if (this.kbApplyLineDiscount(line, String(text).trim() + '%')
                && line.discount_type === 'percentage' && Number(line.discount_value) === Number(text)) {
                this.kbFlash('success', String(text).trim() + '% off “' + line.name + '”.');
            }
        },

        kbApplyMultiplier(key, before, after) {
            const times = this.kbMultiplier;
            this.kbMultiplier = null;

            const line = this.cart.find((l) => l.key === key);
            if (! line || ! (times > 0)) return;

            this.kbSetQtyReporting(line, before + (after - before) * times);
        },

        // The entry row's quantity cell, read once for the item it goes with
        // and emptied. Null for "1" (or nothing).
        kbTakeEntryQty() {
            const raw = String(this.kbEntryQty ?? '').trim();
            this.kbEntryQty = '';
            if (raw === '') return null;

            const qty = Number(raw);
            if (! KB_NUMBER.test(raw) || ! (qty > 0) || qty > KB_MAX_QTY) {
                this.kbFlash('error', 'The quantity “' + raw + '” is not usable, so the item goes on as 1.');
                return null;
            }

            return qty === 1 ? null : qty;
        },

        get kbMultiplierHint() {
            if (this.kbMultiplier) return '× ' + this.kbMultiplier + ' — applies to the next item added. Esc cancels.';

            const preset = String(this.kbEntryQty ?? '').trim();
            if (preset !== '' && preset !== '1') return 'The next item goes on × ' + preset + '.';

            const text = String(this.search ?? '').trim();
            if (! /^\d{1,3}(\.\d{1,3})?$/.test(text) || ! (Number(text) > 0)) return '';

            return 'Scan an item to add ' + text + ' of it · * sets the last item to ' + text
                + (this.canLineDiscount ? ' · % takes ' + text + '% off it' : '')
                + ' · Enter looks up code ' + text + '.';
        },

        // ── Removing, undoing, cancelling ────────────────────────────────

        kbPushUndo(entry) {
            this.kbUndo = [...this.kbUndo.slice(-19), entry];
        },

        kbRemoveSelected() {
            const line = this.kbTargetLine;
            if (! line) {
                this.kbFlash('info', 'Nothing on the bill to remove.');
                return;
            }

            this.kbRemoveLine(line);
        },

        // No "are you sure?": Ctrl+Z puts the line straight back.
        kbRemoveLine(line) {
            const index = this.cart.findIndex((l) => l.key === line.key);
            if (index < 0) return;

            this.kbPushUndo({ type: 'line', line, index });

            const underCursor = this.kbLineKey === line.key;
            if (this.kbEdit?.key === line.key) this.kbEdit = null;

            this.removeItem(line);

            // Like deleting a spreadsheet row: the cursor stays in its
            // column on the line that moved up, or drops to the entry row.
            if (underCursor) {
                const next = this.cart[index] ?? null;
                if (next) this.kbGo(next.key, this.kbField, false);
                else this.kbGoEntry();
            }

            this.kbFlash('info', 'Removed “' + line.name + '”. Ctrl+Z puts it back.');
        },

        kbCancelBill() {
            if (! this.cart.length && ! this.exchange) {
                this.kbFlash('info', 'The bill is already empty.');
                return;
            }

            this.kbPushUndo({
                type: 'bill',
                cart: [...this.cart],
                customerId: this.customerId,
                discountType: this.discountType,
                discountValue: this.discountValue,
                orderNotes: this.orderNotes,
                exchange: this.exchange,
            });

            this.kbEdit = null;
            this.kbLineKey = null;
            this.kbField = 'item';
            this.checkoutOpen = false;
            this.resetCart();
            this.kbFlash('info', 'Bill cleared. Ctrl+Z brings it back.');
        },

        kbUndoLast() {
            const entry = this.kbUndo[this.kbUndo.length - 1];
            if (! entry) {
                this.kbFlash('info', 'Nothing to undo.');
                return;
            }

            if (entry.type === 'bill' && (this.cart.length || this.exchange)) {
                this.kbFlash('warn', 'Finish or cancel this bill before bringing the cancelled one back.');
                return;
            }

            this.kbUndo = this.kbUndo.slice(0, -1);

            if (entry.type === 'line') {
                if (this.cart.some((l) => l.key === entry.line.key)) return;

                const cart = [...this.cart];
                cart.splice(Math.min(entry.index, cart.length), 0, entry.line);
                this.cart = cart;
                this.kbLastLineKey = entry.line.key;
                this.kbFlash('success', '“' + entry.line.name + '” is back on the bill.');

                return;
            }

            this.cart = entry.cart;
            this.customerId = entry.customerId;
            this.discountType = entry.discountType;
            this.discountValue = entry.discountValue;
            this.orderNotes = entry.orderNotes;
            this.exchange = entry.exchange ?? null;
            this.loadCustomerContext();
            this.kbFlash('success', 'The cancelled bill is back.');
        },

        // ── The entry row's item cell (scan / code / name) ───────────────

        // A scanner sends its whole code faster than anyone types. Tracking
        // runs of keys that close together tells a scan apart from typing,
        // even when it lands after something the cashier typed by hand.
        kbTrackKey(key) {
            const now = performance.now();
            kbPrevPrintableAt = kbLastPrintableAt;
            kbLastPrintableAt = now;

            if (now - kbBurst.last > KB_SCAN_GAP_MS) {
                kbBurst = { text: '', last: now, prefix: String(this.search ?? ''), pause: now - kbBurst.last };
            }

            kbBurst.text += key;
            kbBurst.last = now;
        },

        kbOnSearchInput() {
            this.kbResultIndex = -1;
            clearTimeout(kbSearchTimer);

            if (! String(this.search ?? '').trim()) {
                this.kbResultsQuery = '';
                this.kbResultList = [];
                return;
            }

            // Settles before searching, so a scan typing into the box does
            // not flash a list of half-matches on its way through.
            kbSearchTimer = setTimeout(() => this.kbRefreshResults(), 140);
        },

        kbRefreshResults() {
            clearTimeout(kbSearchTimer);
            const q = String(this.search ?? '').trim();
            this.kbResultsQuery = q;
            this.kbAllResults = q ? this.kbSearch(q.toLowerCase()) : [];
            this.kbResultOffset = 0;
            this.kbResultList = this.kbAllResults.slice(0, 7);

            // A name search starts on its best match, so Enter adds it. A
            // code does not — digits must match a code exactly (kbResolve()).
            this.kbResultIndex = /[^\d.\s]/.test(q) && this.kbResultList.length ? 0 : -1;
            // An unlisted item code ("*1") is not a name search either: Enter
            // opens its builder (kbResolve()), not the first product whose
            // name or SKU happens to contain it. ↓ still picks one on purpose.
            if (this.kbIsUnlistedCode(q)) this.kbResultIndex = -1;

            if (this.kbResultList.length) this.kbPlaceResults();
        },

        // The list hangs off the entry row, wherever that is on screen —
        // below it, or above it when the row is down at the bottom.
        kbPlaceResults() {
            this.$nextTick(() => {
                const el = this.kbQuery('[data-kb="search"]');
                if (! el) return;

                const r = el.getBoundingClientRect();
                const width = Math.max(r.width, 440);
                const left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8));
                const below = window.innerHeight - r.bottom - 12;
                const above = r.top - 12;

                this.kbResultsStyle = below >= 260 || below >= above
                    ? 'left:' + left + 'px;top:' + (r.bottom + 4) + 'px;width:' + width + 'px;max-height:' + Math.max(160, below) + 'px'
                    : 'left:' + left + 'px;bottom:' + (window.innerHeight - r.top + 4) + 'px;width:' + width + 'px;max-height:' + Math.max(160, above) + 'px';
            });
        },

        kbClearSearch() {
            clearTimeout(kbSearchTimer);
            this.search = '';
            this.kbResultsQuery = '';
            this.kbResultList = [];
            this.kbAllResults = [];
            this.kbResultOffset = 0;
            this.kbResultIndex = -1;
        },

        // Puts a set of matches back in front of the cashier, the text that
        // found them still in the box and the best of them under the cursor.
        kbShowResults(q, matches) {
            this.search = q;
            this.kbResultsQuery = q;
            this.kbAllResults = matches;
            this.kbResultOffset = 0;
            this.kbResultList = matches.slice(0, 7);
            this.kbResultIndex = 0;
            this.kbPlaceResults();
        },

        get kbResultsVisible() {
            return this.kbResultList.length > 0 && String(this.search ?? '').trim() !== '';
        },

        // Products, packaging/add-ons and combos, best match first — the
        // touch grid's own ranking (VellixCatalog), over everything sellable.
        kbSearch(q) {
            const opts = { q, barcodeOnly: this.barcodeOnly };
            const results = [
                ...window.VellixCatalog.filter(this.products, opts).map((p) => ({ type: 'product', id: 'p' + p.id, product: p })),
                ...window.VellixCatalog.filter(this.packagingProducts, opts).map((p) => ({ type: 'product', id: 'k' + p.id, product: p })),
            ];

            if (! this.barcodeOnly) {
                for (const bundle of this.bundles || []) {
                    if ((String(bundle.name ?? '') + ' ' + String(bundle.sku ?? '')).toLowerCase().includes(q)) {
                        results.push({ type: 'bundle', id: 'b' + bundle.id, bundle });
                    }
                }
            }

            // What can actually be sold, first. A product with nothing left
            // is still worth listing — a name that matches only that should
            // say "out of stock" rather than "nothing matches" — but it can
            // never come before something sellable, and it is never what
            // Enter lands on while anything else matches. The sort is stable,
            // so the catalogue's own ranking holds within each half.
            return results.sort((a, b) => this.kbResultOutOfStock(a) - this.kbResultOutOfStock(b));
        },

        // 1 for a product with nothing left at this branch, 0 otherwise. A
        // combo carries no stock figure of its own.
        kbResultOutOfStock(r) {
            return r.type === 'product' && ! this.allowNegativeStock && ! (Number(r.product.quantity) > 0) ? 1 : 0;
        },

        kbMoveResult(delta) {
            const stale = this.kbResultsQuery !== String(this.search ?? '').trim();
            if (stale) this.kbRefreshResults();

            const n = this.kbAllResults.length;
            if (! n) return;

            // The list has only just appeared, already on its first match.
            if (stale && this.kbResultIndex >= 0) return;

            this.kbResultIndex = this.kbResultIndex < 0
                ? (delta > 0 ? 0 : n - 1)
                : Math.max(0, Math.min(n - 1, this.kbResultIndex + delta));
            if (this.kbResultIndex < this.kbResultOffset || this.kbResultIndex >= this.kbResultOffset + 7) {
                this.kbResultOffset = Math.max(0, Math.min(n - 7, this.kbResultIndex - (delta > 0 ? 6 : 0)));
                this.kbResultList = this.kbAllResults.slice(this.kbResultOffset, this.kbResultOffset + 7);
            }
            this.$nextTick(() => {
                const list = this.kbQuery('[data-kb="results-list"]');
                const selected = list?.querySelector(`[data-kb-result-index="${this.kbResultIndex}"]`);
                selected?.scrollIntoView({ block: 'nearest' });
            });
        },

        kbResultName(r) {
            return r.type === 'bundle' ? r.bundle.name : r.product.name;
        },

        kbResultCode(r) {
            if (r.type === 'bundle') return 'Combo' + (r.bundle.sku ? ' · ' + r.bundle.sku : '');

            const p = r.product;

            return [p.barcode, p.sku].filter(Boolean).filter((v, i, all) => all.indexOf(v) === i).join(' · ') || '—';
        },

        kbResultPrice(r) {
            return r.type === 'bundle' ? this.money(r.bundle.sale_price) : this.priceLabel(r.product);
        },

        kbResultStock(r) {
            if (r.type === 'bundle') return '';

            const qty = Number(r.product.quantity) || 0;

            if (qty > 0) return this.formatQtyWithUnit(qty, r.product.base_unit) + ' in stock';

            return this.allowNegativeStock ? 'Negative stock allowed' : 'Out of stock';
        },

        async kbClickResult(i) {
            const r = this.kbResultList[i];
            const multiplier = this.kbTakeEntryQty();
            const before = this.kbCartSnapshot();
            this.kbClearSearch();
            if (r) {
                this.kbMultiplier = multiplier;
                await this.kbAddResult(r);
                this.kbStepInto(this.kbTouchedBy(before));
            }
            this.kbRefocus();
        },

        // Something typed while the entry row's item cell did not have the
        // focus: it goes there, and the cursor with it.
        kbTypeIntoSearch(char) {
            const el = this.kbQuery('[data-kb="search"]');
            if (! el) return;

            if (! this.kbOnEntry || this.kbField !== 'item') this.kbGoEntry();

            el.focus({ preventScroll: true });
            const value = String(el.value ?? '') + char;
            el.value = value;
            try { el.setSelectionRange(value.length, value.length); } catch (e) {}
            el.dispatchEvent(new Event('input', { bubbles: true }));
        },

        // Enter in the entry row (its item cell, or its quantity cell).
        kbSubmitFromKeyboard() {
            const el = this.kbQuery('[data-kb="search"]');
            const value = String(el?.value ?? this.search ?? '');
            const burst = kbBurst;
            kbBurst = { text: '', last: 0, prefix: '', pause: 0 };

            let code = value.trim();
            let multiplier = null;
            let keep = '';
            let scanned = false;

            const scanEnded = burst.text.length >= 4 && performance.now() - burst.last < 120
                && value === burst.prefix + burst.text;

            if (scanEnded && burst.prefix !== '' && burst.pause >= KB_HAND_PAUSE_MS) {
                // A scan that came in on top of something typed by hand. The
                // scan is the code; a small number in front of it is how many
                // ("3", "3*", "3x"); anything else is left in the box.
                scanned = true;
                code = burst.text.trim();
                const prefix = burst.prefix.trim();
                const times = prefix.match(/^(\d{1,3}(?:\.\d{1,3})?)\s*[x*×]?$/i);

                if (times && Number(times[1]) > 0) multiplier = Number(times[1]);
                else keep = burst.prefix;
            } else if (scanEnded) {
                // A scan on its own — or one that stuttered part-way through,
                // which is still the whole box.
                scanned = true;
            }

            // The entry row's own quantity cell, when it was filled in.
            const preset = code ? this.kbTakeEntryQty() : null;
            if (preset) multiplier = preset;

            this.kbSubmit(code, { multiplier, keep, scanned });
        },

        async kbSubmit(code, { multiplier = null, keep = '', scanned = false } = {}) {
            if (this.waitsForCatalog?.(() => this.kbSubmit(code, { multiplier, keep, scanned }))) return this.kbClearSearch();
            const q = String(code ?? '').trim();

            // A row picked from the list with the arrows wins over the text.
            const picked = ! scanned && this.kbResultIndex >= 0 ? this.kbResultList[this.kbResultIndex] : null;

            this.kbClearSearch();
            if (keep) this.search = keep;

            // What the bill held before, so the line this put the item on can
            // be told from all the others afterwards (kbTouchedBy()).
            const before = this.kbCartSnapshot();

            if (picked) {
                this.kbMultiplier = multiplier;
                const outcome = await this.kbAddResult(picked);
                if (outcome !== 'added') this.kbMultiplier = null;
                this.kbStepInto(this.kbTouchedBy(before));

                return;
            }

            if (! q) return;

            const seq = ++kbSubmitSeq;
            this.kbMultiplier = multiplier;

            const outcome = await this.kbResolve(q, seq, scanned);
            if (outcome !== 'added' && seq === kbSubmitSeq) this.kbMultiplier = null;
            this.kbStepInto(this.kbTouchedBy(before));
        },

        // A code (or name) to a cart line. In order: one of our own printed
        // labels, an exact barcode/SKU (products, packaging, combos), a typed
        // name that leaves exactly one candidate, then the server's indexed
        // barcode lookup — the touch layout's scan path, plus the two things
        // a till without a product grid needs: saying when nothing matched,
        // and offering the choice when a typed search matched several.
        //
        // A scanned code, or digits typed by hand, is a CODE: it adds only on
        // an exact match. Taking the one product whose barcode merely
        // contains it would sell the wrong item for a mistyped PLU or a
        // misread label, so those come back as "nothing matches".
        async kbResolve(q, seq = kbSubmitSeq, scanned = false) {
            const lower = q.toLowerCase();
            const typedName = ! scanned && /[^\d.\s]/.test(q);

            if (await this.scanPrintedLabel(q)) return 'handled';

            // An unlisted item code ("*1"): straight onto the bill as a line of
            // its own, filled in from the code, with the cursor on its name —
            // Enter then walks name → quantity → price → discount in the grid,
            // no dialog. A quantity typed first ("3*", the entry row's
            // quantity cell) applies as it does to any item. A lone "*" is
            // still the plain unlisted item dialog.
            const unlistedCode = this.unlistedEnabled ? this.findUnlistedCode(q) : null;
            if (unlistedCode) return this.kbAddUnlistedCode(unlistedCode);
            if (this.openUnlistedCode(q, this.kbMultiplier)) return 'handled';

            const product = window.VellixCatalog.exact(this.products, lower, this.barcodeOnly)
                ?? window.VellixCatalog.exact(this.packagingProducts, lower, this.barcodeOnly);
            if (product) return this.kbAddProduct(product);

            const bundle = this.barcodeOnly
                ? null
                : (this.bundles || []).find((b) => b.sku && String(b.sku).toLowerCase() === lower);
            if (bundle) {
                this.addBundle(bundle);
                return 'added';
            }

            const matches = scanned ? [] : this.kbSearch(lower);

            // The one product a typed name leaves goes straight on — unless
            // there is nothing on the shelf to sell. That one stays in front
            // of the cashier, saying so: "nothing matches" would be a lie
            // about a product that plainly exists, and a bare error flash
            // leaves nothing on screen to read it against.
            if (typedName && matches.length === 1) {
                if (! this.kbResultOutOfStock(matches[0])) return this.kbAddResult(matches[0]);

                this.kbShowResults(q, matches);
                this.kbFlash('warn', '“' + this.kbResultName(matches[0]) + '” is out of stock at this branch.' + this.knownPriceText(matches[0].product));

                return 'choose';
            }

            const remote = await this.lookupBarcode(q);
            if (remote) return this.kbAddProduct(remote);

            // Overtaken while the server was asked: say what happened to this
            // code, but leave the box to whatever the cashier is doing now.
            const boxIsOurs = seq === kbSubmitSeq && String(this.search ?? '') === '';

            if (matches.length > 0 && ! boxIsOurs) {
                this.kbFlash('info', matches.length + ' product' + (matches.length === 1 ? '' : 's') + ' match “' + q + '” — type it again to choose.');

                return 'choose';
            }

            if (matches.length > 0) {
                this.kbShowResults(q, matches);
                this.kbFlash(typedName ? 'info' : 'warn', (typedName
                    ? matches.length + ' products match “' + q + '”'
                    : 'No product has the code “' + q + '” — ' + matches.length + ' contain' + (matches.length === 1 ? 's' : '') + ' it')
                    + '. Pick one with ↑ ↓ and press Enter.');

                return 'choose';
            }

            // Left in the box, selected: the next scan simply replaces it.
            if (boxIsOurs) {
                this.search = q;
                this.$nextTick(() => this.kbQuery('[data-kb="search"]')?.select());
            }
            this.kbFlash('error', typedName && this.unlistedEnabled
                ? 'Nothing matches “' + q + '”. Insert sells it as an unlisted item.'
                : 'Nothing matches “' + q + '”. Check the code and scan again.');

            return 'missing';
        },

        async kbAddResult(r) {
            if (r.type === 'bundle') {
                this.addBundle(r.bundle);
                return 'added';
            }

            return this.kbAddProduct(r.product);
        },

        async kbAddProduct(product) {
            if (Number(product.quantity) <= 0 && ! this.allowNegativeStock) {
                this.kbFlash('error', '“' + product.name + '” is out of stock at this branch.' + this.knownPriceText(product));
                return 'missing';
            }

            await this.addProduct(product);

            return 'added';
        },

        // ── Scans that did not come through the entry row ────────────────

        // The page-wide scan capture caught a scan typed into some other
        // field (or into nothing): that field is already put back as it
        // was; this decides what the code means here.
        kbOnScan(code) {
            // The next customer's first item while "Print the invoice?" is
            // still up: no receipt, and the scan starts the next bill.
            if (this.kbPrintPromptOpen) this.kbClosePrintPrompt();

            // Scanning on while a lot is being chosen takes the highlighted
            // lot for the item waiting there, then carries on with this one —
            // a run of multi-lot items needs no key between scans.
            if (this.lotPickerOpen) {
                kbScanQueue.push(code);
                this.kbSettleLotPicker();
                return;
            }

            // The return panel is open: a scan is the receipt being presented.
            if (this.retOpen) {
                this.retOnScan(code);
                return;
            }

            // Reprinting (F3): a scanned receipt finds its bill.
            if (this.reprintOpen) {
                this.reprintScan(code);
                return;
            }

            // Selling a gift voucher (Alt+G): the scan is its number, and
            // the amount comes next.
            if (this.giftOpen) {
                if (this.giftStep === 'code') {
                    this.giftCode = code;
                    this.lookupGiftVoucher();
                }
                return;
            }

            // "Still to buy": the next scan is the next item.
            if (this.exchangeCoverOpen && this.exchangeCoverStep === 'items') this.exchangeAddItems();

            if (this.kbQuickCustomerOpen || this.kbSharedDialogOpen
                || this.kbHeldOpen || this.kbDiscountOpen || this.kbHelpOpen) {
                this.kbFlash('error', 'Close what is open first (Esc), then scan again.');
                return;
            }

            // A voucher card scanned into the voucher box (Alt+V).
            if (this.checkoutOpen && this.scanIntoVoucher(code)) {
                this.kbApplyVoucher();
                return;
            }

            if (this.checkoutOpen) {
                this.kbFlash('error', 'Payment in progress — confirm it (Space) or go back to the bill (Esc) before scanning. To scan a voucher, press Alt+V first.');
                return;
            }

            if (this.kbCustomerOpen) {
                this.kbCustomerQuery = code;
                this.kbOnCustomerInput();
                return;
            }

            if (this.kbSerialLineKey !== null) {
                this.kbSerialQuery = code;
                this.kbSerialEnter();
                return;
            }

            // From wherever the cursor is: what was typed in the cell is kept
            // (or put back when it is not usable), the entry row's quantity
            // goes with this item, and the cursor returns to the entry row.
            const preset = this.kbTakeEntryQty();
            if (! this.kbCommitCell()) this.kbRevertCell();
            this.kbEdit = null;
            this.kbPriceArmed = null;
            this.kbLineKey = null;
            this.kbField = 'item';

            this.kbSubmit(code, { scanned: true, multiplier: preset });
        },

        // Takes the highlighted lot for the item in the lot picker, so the
        // scans queued behind it can go on. Waits if the lots are loading.
        kbSettleLotPicker() {
            if (! this.lotPickerOpen) {
                this.kbDrainScans();
                return;
            }

            if (this.lotPickerLoading) return; // lotPickerLoading's watcher calls back

            this.kbSyncLotCursor();
            const choice = this.kbLotChoices.find((c) => c.lot.id === this.kbLotId);
            if (choice) this.pickLot(choice.group, choice.lot);
            else this.closeLotPicker(); // nothing to pick from (no stock, no connection)
        },

        kbDrainScans() {
            if (kbDraining || this.lotPickerOpen || ! kbScanQueue.length) return;

            const code = kbScanQueue.shift();
            kbDraining = true;
            Promise.resolve(this.kbSubmit(code, { scanned: true }))
                .finally(() => {
                    kbDraining = false;
                    this.kbDrainScans();
                });
        },

        // ── The key dispatcher ───────────────────────────────────────────

        kbOnKeydown(e) {
            if (e.isComposing || e.defaultPrevented) return;

            const key = e.key;
            const target = e.target instanceof Element ? e.target : null;
            const kind = target?.closest('[data-kb]')?.getAttribute('data-kb') ?? null;
            const plain = ! e.ctrlKey && ! e.altKey && ! e.metaKey;
            const printable = plain && key.length === 1;

            if (printable) this.kbTrackKey(key);
            this.kbTrackTap(e);

            // Only a second Numpad Enter in a row opens payment.
            if (this.kbPayArmed && e.code !== 'NumpadEnter' && ! ['Shift', 'Control', 'Alt', 'Meta', 'AltGraph'].includes(key)) {
                this.kbPayArmed = false;
            }

            if (this.kbIsModeToggle(e)) {
                e.preventDefault();
                this.toggleKeyboardMode();
                return;
            }

            // Another component has the keyboard (the quick-create customer
            // form, the pending-sales list, Filament's own search…).
            if (this.kbQuickCustomerOpen) return;
            if (target && target !== document.body && ! this.$root.contains(target)) return;

            // The protected price editor is part of keyboard billing. Digits
            // go straight into the new-price field and the arrows choose one
            // of its three destinations.
            if (this.priceChangeOpen) return this.kbPriceChangeKeys(e, plain);

            if (this.kbSharedDialogOpen) {
                if (key === 'Escape') this.kbEscapeShared();
                return;
            }

            // "Print the invoice?" after a sale has the keyboard until answered.
            if (this.kbPrintPromptOpen) return this.kbPrintPromptKeys(e, printable);

            // Shift+F1: every key. (F1 alone: employees — kbGlobalKeys().)
            if (key === 'F1' && e.shiftKey && ! e.ctrlKey && ! e.altKey && ! e.metaKey) {
                e.preventDefault();
                this.kbHelpOpen = ! this.kbHelpOpen;
                return;
            }

            if (this.kbHelpOpen) {
                if (key === 'Escape' || key === 'Enter' || key === 'F1') {
                    e.preventDefault();
                    this.kbHelpOpen = false;
                }
                return;
            }

            if (this.lotPickerOpen) return this.kbLotKeys(e, printable);
            if (this.kbCustomerOpen) return this.kbCustomerKeys(e);
            if (this.kbHeldOpen) return this.kbHeldKeys(e, printable);
            if (this.kbDiscountOpen) return this.kbDiscountKeys(e);
            if (this.kbSerialLineKey !== null) return this.kbSerialKeys(e);
            if (this.checkoutOpen) return this.kbPayKeys(e, kind, plain, printable);

            // Tab takes the sale on the screen back (kbEditSale()). Only
            // while it IS on the screen — everywhere else Tab is the grid's
            // own "next cell", and in a dialog it walks the form.
            if (key === 'Tab' && plain && this.saleCompleteOpen && ! this.cart.length) {
                e.preventDefault();
                if (! e.repeat) this.kbEditSale();
                return;
            }

            return this.kbGridKeys(e, kind, plain, printable);
        },

        kbPriceChangeKeys(e, plain) {
            const key = e.key;

            if (key === 'Escape') {
                e.preventDefault();
                this.closePriceChange();
                return;
            }

            if (plain && (key === 'ArrowDown' || key === 'ArrowUp')) {
                e.preventDefault();
                const modes = ['current', 'select', 'new'];
                const index = modes.indexOf(this.priceChangeMode);
                this.priceChangeMode = modes[(index + (key === 'ArrowDown' ? 1 : modes.length - 1)) % modes.length];
                return;
            }

            if (plain && /^[0-9]$/.test(key)) {
                e.preventDefault();
                const current = String(this.priceChangeNewPrice ?? '');
                const value = this.priceChangeKeyboardTyping ? current + key : key;
                this.priceChangeNewPrice = value;
                this.priceChangeKeyboardTyping = true;
                return;
            }

            if (plain && (key === '.' || key === ',')) {
                e.preventDefault();
                const current = this.priceChangeKeyboardTyping ? String(this.priceChangeNewPrice ?? '') : '0';
                if (! current.includes('.')) this.priceChangeNewPrice = current + '.';
                this.priceChangeKeyboardTyping = true;
                return;
            }

            if (plain && key === 'Backspace') {
                e.preventDefault();
                const value = this.priceChangeKeyboardTyping ? String(this.priceChangeNewPrice ?? '') : '';
                this.priceChangeNewPrice = value.slice(0, -1);
                this.priceChangeKeyboardTyping = true;
                return;
            }

            if (plain && key === 'Enter') {
                e.preventDefault();
                this.applyPriceChange();
            }
        },

        // Keys that mean the same thing on the bill, in the payment panel and
        // in any cell. True when the key was one of them.
        kbGlobalKeys(e) {
            const key = e.key;
            const ctrl = (e.ctrlKey || e.metaKey) && ! e.altKey;

            if (! e.ctrlKey && ! e.metaKey && ! e.altKey) {
                // F1-F6 are the shop's own: start billing, the last bill,
                // reprint a bill, hold, held bills, clear the bill.
                switch (key) {
                    case 'F1': e.preventDefault(); if (! e.repeat) this.kbF1(); return true;
                    case 'F2': e.preventDefault(); if (! e.repeat) this.kbRecallLastBill(); return true;
                    case 'F3': e.preventDefault(); if (! e.repeat) this.kbOpenReprint(); return true;
                    case 'F4': e.preventDefault(); if (! e.repeat) this.kbHold(); return true;
                    case 'F5': e.preventDefault(); this.kbOpenHeld(); return true;
                    // Undoable: Ctrl+Z brings the bill back (kbCancelBill()).
                    case 'F6': e.preventDefault(); if (! e.repeat) this.kbCancelBill(); return true;
                    case 'F7': e.preventDefault(); if (! e.repeat) this.kbPrintInvoiceA4(); return true;
                    case 'F8': e.preventDefault(); if (! e.repeat) (this.checkoutOpen ? this.kbConfirmPay() : this.kbOpenPay()); return true;
                    case 'F9': e.preventDefault(); this.kbOpenDiscount(); return true;
                    case 'F10': e.preventDefault(); if (! e.repeat) this.kbEditPayment(); return true;
                    case 'Insert': e.preventDefault(); this.kbOpenUnlisted(); return true;
                }
            }

            // The receipt of the sale just completed: Shift on its own, or
            // Ctrl+P for the hands that already know it. F3 reprints any bill.
            if (ctrl && ! e.shiftKey && (key === 'p' || key === 'P')) {
                e.preventDefault();
                if (! e.repeat) {
                    if (this.kbReturnDone) this.retPrint();
                    else this.kbPrintReceipt();
                }
                return true;
            }

            if (ctrl && key === 'Delete') {
                e.preventDefault();
                if (! e.repeat) this.kbCancelBill();
                return true;
            }

            if (ctrl && ! e.shiftKey && (key === 'i' || key === 'I')) {
                e.preventDefault();
                this.kbOpenUnlisted();
                return true;
            }

            // Alt+V: the voucher box on the payment panel (kbOpenVoucher()).
            // Alt+Shift+V: issue a new voucher (kbIssueVoucher()).
            if (e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 'v' || key === 'V')) {
                e.preventDefault();
                if (! e.repeat) (e.shiftKey ? this.kbIssueVoucher() : this.kbOpenVoucher());
                return true;
            }

            // Alt+G: sell a gift voucher (kbOpenGiftVoucher()).
            if (e.altKey && ! e.ctrlKey && ! e.metaKey && ! e.shiftKey && (key === 'g' || key === 'G')) {
                e.preventDefault();
                if (! e.repeat) this.kbOpenGiftVoucher();
                return true;
            }

            // Alt+C: the customer. Off F3, which reprints a bill now.
            if (e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 'c' || key === 'C')) {
                e.preventDefault();
                this.kbOpenCustomer();
                return true;
            }

            // Alt+R: a customer at the counter with goods to bring back. Not a
            // function key, because every one of those is already spoken for,
            // and not a bare letter, because the entry row is where codes and
            // names are typed.
            if (e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 'r' || key === 'R')) {
                e.preventDefault();
                if (! e.repeat) this.kbOpenReturn();
                return true;
            }

            return false;
        },

        // The bill grid: the entry row's two cells, a line's typing cell, or
        // a line's other cells.
        kbGridKeys(e, kind, plain, printable) {
            const key = e.key;
            const target = e.target instanceof Element ? e.target : null;

            if (this.saleCompleteOpen && this.canMarkAsTa && e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 't' || key === 'T')) {
                e.preventDefault();
                if (! e.repeat) {
                    this.kbSetSaleTaStatus(! Boolean(this.lastReceipt?.is_ta_invoice ?? this.markAsTa));
                }
                return;
            }

            // Alt+E: who made the sale on the screen (kbEditEmployees()).
            if (this.saleCompleteOpen && this.employeeCommissionEnabled && e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 'e' || key === 'E')) {
                e.preventDefault();
                if (! e.repeat) this.kbEditEmployees();
                return;
            }

            // Function keys and Ctrl shortcuts save the open cell first.
            if (/^F\d{1,2}$/.test(key) || key === 'Insert'
                || (e.altKey && ['r', 'R', 'c', 'C', 'v', 'V', 'g', 'G'].includes(key))
                || ((e.ctrlKey || e.metaKey) && ['p', 'P', 'Delete', 'i', 'I'].includes(key))) {
                if (! this.kbCommitCell()) {
                    e.preventDefault();
                    return;
                }
                if (this.kbGlobalKeys(e)) return;
            }

            // Keys follow the cursor, not whichever element happens to hold
            // the focus at that instant: when the two agree, the element
            // handles its own key (its typing, its caret)...
            const expected = this.kbOnEntry
                ? (this.kbField === 'qty' ? 'entry-qty' : 'search')
                : (this.kbEdit ? 'cell' : 'grid-cell');
            const inStep = kind === expected && (this.kbOnEntry
                || target?.closest('[data-kb-cell]')?.dataset.kbCell === this.kbLineKey + ':' + this.kbField);

            const keypadEnter = plain && e.code === 'NumpadEnter';
            const pendingSearch = kind === 'search'
                && (String(target?.value ?? '').trim() !== '' || String(this.search ?? '').trim() !== '');

            // Numpad Enter is the till's Enter: in a cell it moves on, with a
            // code typed it adds the item — and on the empty search bar,
            // pressed twice, it opens payment (kbKeypadPay()).
            if (keypadEnter && ! pendingSearch && this.kbOnEntry && this.kbField === 'item'
                && (kind === 'search' || (! kbIsTextEntry(target) && ! kbIsControl(target)))) {
                e.preventDefault();
                if (! e.repeat) this.kbKeypadPay();
                return;
            }

            if (inStep) {
                if (kind === 'search') return this.kbEntryKeys(e, plain, printable);
                if (kind === 'entry-qty') return this.kbEntryQtyKeys(e, plain, printable);
                if (kind === 'cell') return this.kbCellKeys(e, plain, printable);

                return this.kbViewCellKeys(e, plain, printable);
            }

            // The focus is not in the grid at all (a button in the side panel
            // reached with Tab, a field that is not ours).
            if (! ['search', 'entry-qty', 'cell', 'grid-cell'].includes(kind)) {
                if (kbIsTextEntry(target)) return; // someone else's field
                if (kbIsControl(target)) {
                    if (key === 'Enter' || key === ' ') return; // the button's own
                    if (printable) {
                        e.preventDefault();
                        this.kbTypeIntoSearch(key);
                    }
                    return;
                }
            }

            // ...when they disagree, it is because a key came in the instant
            // between the cursor moving and the focus catching up (or nothing
            // has the focus at all). The key is meant for the cell under the
            // cursor: handle it as if it had landed there, and put the focus
            // back with the cursor.
            this.kbRefocus();

            if (this.kbOnEntry && this.kbField === 'qty') {
                if (printable && /[\d.]/.test(key)) {
                    e.preventDefault();
                    this.kbEntryQty = String(this.kbEntryQty ?? '') + key;
                    return;
                }

                return this.kbEntryQtyKeys(e, plain, printable);
            }

            if (this.kbOnEntry) {
                this.kbEntryKeys(e, plain, printable);
                // Not a command (+ − * % Space…): it is typing, and typing
                // goes in the item cell — the first key of a scan included.
                if (printable && key !== ' ' && ! e.defaultPrevented) {
                    e.preventDefault();
                    this.kbTypeIntoSearch(key);
                }
                return;
            }

            if (this.kbEdit) {
                // A digit typed before the open cell had the focus starts its
                // new value, as it would have in the cell itself — any
                // character, in a name.
                if (printable && (this.kbEdit.field === 'item' || /[\d.%]/.test(key))) {
                    e.preventDefault();
                    this.kbEditValue = (this.kbCellDirty ? String(this.kbEditValue ?? '') : '') + key;
                    this.$nextTick(() => {
                        const el = this.kbQuery('[data-kb="cell"]');
                        try { el?.setSelectionRange(el.value.length, el.value.length); } catch (err) {}
                    });
                    return;
                }

                return this.kbCellKeys(e, plain, printable);
            }

            return this.kbViewCellKeys(e, plain, printable);
        },

        // The entry row's item cell — where items are scanned or typed.
        kbEntryKeys(e, plain, printable) {
            const key = e.key;
            const el = e.target;
            const text = String(this.search ?? '');
            const empty = text.trim() === '';
            const numeric = /^\d+(\.\d+)?$/.test(text.trim());

            if (plain && (key === '+' || key === '-') && empty) {
                e.preventDefault();
                this.kbBump(key === '+' ? 1 : -1);
                return;
            }

            // With unlisted item codes set up ("*1", "*2"), a "*" in an empty
            // entry row is the start of one, so it is typed like any other
            // key. Without codes it jumps to the last line's quantity, as
            // before; "3*" sets that quantity either way.
            if (plain && key === '*' && empty && this.unlistedEnabled && (this.unlistedCodes || []).length) return;

            if (plain && key === '*' && (empty || numeric)) {
                e.preventDefault();
                if (numeric) this.kbApplyQtyOperator(text);
                else this.kbGoTargetLine('qty');
                return;
            }

            if (plain && key === '%' && numeric) {
                e.preventDefault();
                this.kbApplyDiscountOperator(text);
                return;
            }

            if (plain && key === ' ' && empty) {
                e.preventDefault();
                if (! e.repeat) this.kbOpenPay();
                return;
            }

            switch (key) {
                case 'Enter':
                    if (! plain) return;
                    e.preventDefault();
                    if (e.repeat) return;
                    // x-model may not have caught the last key of a code yet,
                    // so the box itself has the last word on "nothing typed".
                    if (! empty || String(el?.value ?? '').trim() !== '') {
                        this.kbSubmitFromKeyboard();
                        return;
                    }
                    // Nothing typed: Enter carries on into the item just
                    // added, the same way it moves along a line. The Enter a
                    // scanner sends after its code is not that — it lands in
                    // the same instant as the keys of the code itself.
                    if (performance.now() - kbLastPrintableAt < 150) return;
                    this.kbEnterLine();
                    return;

                case 'ArrowDown':
                case 'ArrowUp':
                    if (! plain) return;
                    e.preventDefault();
                    if (! empty) this.kbMoveResult(key === 'ArrowDown' ? 1 : -1);
                    else if (key === 'ArrowUp') this.kbMoveRow(-1);
                    return;

                case 'ArrowRight':
                    // Through the text first; at its end, on to the quantity.
                    if (! plain || (el && el.selectionEnd < String(el.value ?? '').length)) return;
                    e.preventDefault();
                    this.kbMoveField(1);
                    return;

                case 'Tab':
                    e.preventDefault();
                    if (! e.shiftKey) this.kbMoveField(1);
                    return;

                case 'PageUp':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(-10);
                    return;

                case 'Home':
                    if (! empty || ! plain || ! this.cart.length) return;
                    e.preventDefault();
                    this.kbGo(this.cart[0].key, 'qty');
                    return;

                case 'Delete':
                    if (! empty || ! plain) return;
                    e.preventDefault();
                    this.kbRemoveSelected();
                    return;

                case 'Escape':
                    e.preventDefault();
                    this.kbEscapeBill();
                    return;

                case 'z':
                case 'Z':
                    if ((e.ctrlKey || e.metaKey) && ! e.shiftKey && ! e.altKey && empty) {
                        e.preventDefault();
                        this.kbUndoLast();
                    }
                    return;
            }
        },

        // The entry row's quantity cell: how many of the next item.
        kbEntryQtyKeys(e, plain, printable) {
            const key = e.key;
            const searchEmpty = String(this.search ?? '').trim() === '';

            switch (key) {
                case 'Enter':
                    if (! plain) return;
                    e.preventDefault();
                    if (e.repeat) return;
                    if (! searchEmpty) {
                        this.kbGo(null, 'item');
                        this.kbSubmitFromKeyboard();
                    } else {
                        this.kbGo(null, 'item');
                    }
                    return;

                case 'ArrowLeft':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveField(-1);
                    return;

                case 'Tab':
                    e.preventDefault();
                    if (e.shiftKey) this.kbMoveField(-1);
                    return;

                case 'ArrowRight':
                    if (plain) e.preventDefault();
                    return;

                case 'ArrowUp':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(-1);
                    return;

                case 'ArrowDown':
                    if (plain) e.preventDefault();
                    return;

                case 'Escape':
                    e.preventDefault();
                    this.kbEntryQty = '';
                    this.kbGo(null, 'item');
                    return;
            }

            if (plain && key === ' ') {
                e.preventDefault();
                if (! e.repeat && searchEmpty) this.kbOpenPay();
                return;
            }

            // A letter is the start of a name: that belongs in the item cell.
            if (printable && ! /[\d.]/.test(key)) {
                e.preventDefault();
                this.kbTypeIntoSearch(key);
            }
        },

        // A line's typing cell (quantity, discount, total — or the price,
        // once opened with Enter twice). Typing replaces its value; arrows
        // and Tab save it and move cell to cell; Enter saves it and goes on
        // to the next cell of the line there is something to fill in.
        kbCellKeys(e, plain, printable) {
            const key = e.key;
            const el = e.target;
            const edit = this.kbEdit;
            if (! edit) return;

            const untouched = ! this.kbCellDirty;
            const allSelected = !! el && el.selectionStart === 0 && el.selectionEnd === String(el.value ?? '').length;
            // An unlisted line's name: a text box like any other — letters,
            // spaces and Delete are typing, and ◂ ▸ move through the text
            // before they move to the next cell.
            const naming = edit.field === 'item';
            const length = String(el?.value ?? '').length;

            if (naming && (e.ctrlKey || e.metaKey) && ! e.altKey && key === 'Enter') {
                e.preventDefault();
                const line = this.cart.find((l) => l.key === edit.key);
                if (line && ! e.repeat) this.kbOpenUnlistedDetails(line);
                return;
            }

            switch (key) {
                case 'ArrowUp':
                case 'ArrowDown':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(key === 'ArrowDown' ? 1 : -1);
                    return;

                case 'ArrowLeft':
                case 'ArrowRight':
                    if (! plain) return;
                    if (naming && el) {
                        const collapsed = el.selectionStart === el.selectionEnd;
                        if (key === 'ArrowLeft' && (! collapsed || el.selectionStart > 0)) return;
                        if (key === 'ArrowRight' && (! collapsed || el.selectionEnd < length)) return;
                    }
                    e.preventDefault();
                    this.kbMoveField(key === 'ArrowRight' ? 1 : -1);
                    return;

                case 'Tab':
                    e.preventDefault();
                    this.kbMoveField(e.shiftKey ? -1 : 1);
                    return;

                case 'PageUp':
                case 'PageDown':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(key === 'PageDown' ? 10 : -10);
                    return;

                case 'Enter':
                    if (! plain) return;
                    e.preventDefault();
                    // Saved, and on to the next cell to fill in — the entry
                    // row once this line is done.
                    if (! e.repeat) this.kbEnterNext();
                    return;

                case 'Escape':
                    e.preventDefault();
                    if (! untouched) this.kbRevertCell();
                    else if (edit.field === 'price' && ! this.kbIsUnlistedLine(this.kbLine)) this.kbEdit = null;
                    else this.kbGoEntry();
                    return;

                case 'Delete':
                    // On a cell just arrived at (its value still selected),
                    // Delete removes the line, as everywhere else on the bill.
                    // In a name it is only typing.
                    if (untouched && allSelected && plain && ! naming) {
                        e.preventDefault();
                        this.kbRemoveSelected();
                    }
                    return;
            }

            // Ctrl+Z on a cell nobody has typed in is the bill's undo (a line
            // removed a moment ago); once typing has started it is the
            // field's own.
            if ((e.ctrlKey || e.metaKey) && ! e.shiftKey && (key === 'z' || key === 'Z') && untouched) {
                e.preventDefault();
                this.kbUndoLast();
                return;
            }

            if (plain && (key === '+' || key === '-') && edit.field === 'qty' && untouched) {
                e.preventDefault();
                this.kbBump(key === '+' ? 1 : -1);
                return;
            }

            // Everything else typed in a name is the name.
            if (naming) return;

            if (plain && key === ' ') {
                e.preventDefault();
                if (! e.repeat && this.kbCommitCell()) this.kbOpenPay();
                return;
            }

            // A letter on a cell nobody has typed in yet is the start of the
            // next item's name.
            if (printable && /[a-z]/i.test(key) && untouched) {
                e.preventDefault();
                this.kbTypeIntoSearch(key);
            }
        },

        // A line's other cells (item, lot, the price until it is opened).
        kbViewCellKeys(e, plain, printable) {
            const key = e.key;
            const line = this.kbLine;

            if (! line) {
                e.preventDefault();
                this.kbGoEntry();
                return;
            }

            switch (key) {
                case 'ArrowUp':
                case 'ArrowDown':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(key === 'ArrowDown' ? 1 : -1);
                    return;

                case 'ArrowLeft':
                case 'ArrowRight':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveField(key === 'ArrowRight' ? 1 : -1);
                    return;

                case 'Tab':
                    e.preventDefault();
                    this.kbMoveField(e.shiftKey ? -1 : 1);
                    return;

                case 'PageUp':
                case 'PageDown':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbMoveRow(key === 'PageDown' ? 10 : -10);
                    return;

                case 'Enter':
                    if (! plain) return;
                    e.preventDefault();
                    if (! e.repeat) this.kbCellEnter(line, this.kbField);
                    return;

                case 'Delete':
                    if (! plain) return;
                    e.preventDefault();
                    this.kbRemoveSelected();
                    return;

                case 'Escape':
                    e.preventDefault();
                    if (this.kbPriceArmed) this.kbPriceArmed = null;
                    else this.kbGoEntry();
                    return;
            }

            if ((e.ctrlKey || e.metaKey) && ! e.shiftKey && (key === 'z' || key === 'Z')) {
                e.preventDefault();
                this.kbUndoLast();
                return;
            }

            if (plain && (key === '+' || key === '-')) {
                e.preventDefault();
                this.kbBump(key === '+' ? 1 : -1);
                return;
            }

            if (plain && key === ' ') {
                e.preventDefault();
                if (! e.repeat) this.kbOpenPay();
                return;
            }

            if (printable) {
                e.preventDefault();
                // Digits on a price that has not been opened are a mistake
                // waiting to happen — say how to change it instead.
                if (this.kbField === 'price' && /[\d.]/.test(key)) {
                    this.kbFlash('warn', 'Prices are protected — press Enter twice to change it.');
                    return;
                }
                // Anything else typed here is the start of the next item.
                this.kbTypeIntoSearch(key);
            }
        },

        // Escape in the entry row: one step back each press.
        kbEscapeBill() {
            if (String(this.search ?? '') !== '') {
                this.kbClearSearch();
            } else if (String(this.kbEntryQty ?? '') !== '') {
                this.kbEntryQty = '';
            } else if (this.kbMultiplier) {
                this.kbMultiplier = null;
            } else if (this.kbReturnDone) {
                this.kbReturnDone = null;
            } else if (this.saleCompleteOpen) {
                this.kbDismissSale();
                this.kbRefocus();
            } else if (this.errors.length) {
                this.errors = [];
            } else {
                this.kbNotice = null;
            }
        },

        // Same closes the touch layout's Escape does, plus the two receipt
        // previews (a keyboard user has no other quick way out of them).
        kbEscapeShared() {
            // The new batch asked for by the price dialog: cancelling it cancels the price change.
            if (this.quickBatchOpen) {
                this.closeQuickBatch();
                return;
            }
            if (this.unlistedOpen) return; // closes itself (its own window-level Escape)
            if (this.giftOpen) return; // the same
            // Its search box closes it on its own Escape (reprintKeys()).
            if (this.reprintOpen) return;
            // F1's employee search: back to where the cashier was.
            if (this.empPickerOpen) {
                this.closeEmployeePicker();
                return;
            }
            if (this.empEditOpen) {
                this.closeEmpEdit();
                return;
            }
            // "Issue voucher" opens over the payment panel.
            if (this.voucherIssueOpen) {
                this.closeVoucherIssue();
                return;
            }
            // Over the held sales list.
            if (this.heldDeleteOpen) {
                this.closeHeldDelete();
                return;
            }
            // It opens over the bill or the payment panel.
            if (this.exchangeCoverOpen) {
                this.closeExchangeCover();
                return;
            }
            // It opens over whatever asked for it, payment included.
            if (this.approvalOpen) {
                this.closeApproval();
                return;
            }
            // Innermost first: the return panel opens over everything else.
            if (this.retOpen) {
                if (this.retConfirmOpen) {
                    this.closeReturnConfirm();
                    return;
                }
                this.closeReturn();
                return;
            }
            // Then the payment editor, which opens over the finished sale.
            if (this.payEditOpen) {
                this.closePayEdit();
                return;
            }
            if (this.tillClosedOpen) this.closeTillClosedModal();
            if (this.cmReceiptOpen) this.closeCmReceipt();
            this.closeTillOpen = false;
            this.withdrawOpen = false;
            this.heldOpen = false;
            this.confirmResumeId = null;
            this.confirmDiscardId = null;
        },

        // ── Payment ──────────────────────────────────────────────────────

        kbOpenPay() {
            if (! this.canCheckout) {
                this.kbFlash('warn', 'You do not have permission to take payment.');
                return;
            }

            if (! this.cart.length) {
                this.kbFlash('info', 'The bill is empty — scan an item first.');
                return;
            }

            if (! this.kbCommitCell()) return;

            // The server would refuse the sale anyway; send the cashier
            // straight to the line that needs its serials.
            const unserialled = this.cart.find((line) => this.requiresSerial(line) && line.serial_ids.length !== line.quantity);
            if (unserialled) {
                this.kbGo(unserialled.key, 'item');
                this.kbFlash('warn', 'Select the serial numbers for “' + unserialled.name + '” first — Enter opens them.');
                return;
            }

            if (this.giftVoucherBlocker) {
                this.kbFlash('warn', this.giftVoucherBlocker);
                this.kbBeep();
                return;
            }

            // An unlisted line from a code that was never given its price.
            const unpriced = this.cart.find((line) => this.unlistedNeedsPrice(line));
            if (unpriced) {
                this.kbGo(unpriced.key, 'price');
                this.kbFlash('warn', 'Type the unit price of “' + unpriced.name + '” first (0 gives it away).');
                this.kbBeep();
                return;
            }

            // An exchange bill is paid only once the replacement covers the
            // goods coming back, or the rest is approved as cash back.
            if (this.exchangeShort) {
                this.openExchangeCover();
                this.kbBeep();
                return;
            }
            if (this.exchangeBlocker) {
                this.kbFlash('warn', this.exchangeBlocker);
                this.kbBeep();
                return;
            }

            this.errors = [];
            this.kbPayError = '';
            this.kbPayArmed = false;
            this.kbMachineOpen = false;
            // Cash is blank when the tenant requires confirmation; otherwise
            // fill the exact balance, which the cashier can still change.
            this.pmAmount = '';
            // Every payment opens on cash. A tenant that has switched cash
            // off opens on whatever it does accept (openCheckout()).
            if (this.paymentMethods.some((m) => m.code === 'cash')) {
                if (this.activeMethod !== 'cash') this.customFieldValues = {};
                this.activeMethod = 'cash';
            } else if (! this.paymentMethods.some((m) => m.code === this.activeMethod)) {
                this.activeMethod = this.paymentMethods[0]?.code ?? this.activeMethod;
            }
            // Card / transfer, or exact cash when confirmation is off: filled in.
            if (this.kbIsPrefilled(this.activeMethod)) this.pmAmount = this.remaining > 0.005 ? this.remaining.toFixed(2) : '';
            this.kbPayOpenedAt = performance.now();
            this.checkoutOpen = true;

            // A business without cash opens on card: ask for its machine
            // straight away, once the amount box has had its turn.
            if (this.activeMethod === 'card' && this.cardMachines.length) {
                this.$nextTick(() => setTimeout(() => {
                    if (this.kbFocusTarget === 'pay') this.kbQuery('[data-kb="pay-machine"]')?.focus({ preventScroll: true });
                }, 0));
            }
        },

        kbClosePay() {
            this.checkoutOpen = false;
            this.kbPayError = '';
        },

        // A card or a bank transfer is paid exactly, as is cash when the
        // tenant turns off confirmation. Those amounts come filled in with
        // what is owed. A card starts at its card machine, once the branch has
        // any: machine → reference → card number → amount (Enter takes it). A
        // transfer starts at its reference. Leaving one puts back a blank box,
        // so cash is never assumed.
        kbSetMethod(code, { focus = true } = {}) {
            if (this.activeMethod === code) return;

            const prefilled = this.kbIsPrefilled(this.activeMethod)
                && String(this.pmAmount ?? '') === this.remaining.toFixed(2);

            this.activeMethod = code;
            this.kbMachineOpen = false;
            this.customFieldValues = {};
            this.kbPayError = '';

            if (this.kbIsPrefilled(code)) {
                this.pmAmount = this.remaining > 0.005 ? this.remaining.toFixed(2) : '';
                // On the machine list, or a blank reference, ◂ ▸ keep
                // changing the method.
                if (focus) this.kbFocusPayField(code === 'card' && this.cardMachines.length ? 'pay-machine' : 'pay-ref');
            } else if (prefilled) {
                this.pmAmount = '';
            }
        },

        kbIsPrefilled(code) {
            return code === 'card' || code === 'bank_transfer'
                || (code === 'cash' && ! this.cashReceivedConfirmationRequired);
        },

        kbFocusPayField(kind) {
            this.$nextTick(() => {
                const el = this.kbQuery('[data-kb="' + kind + '"]');
                if (! el) return this.kbFocusAmount();
                el.focus({ preventScroll: true });
                el.select?.();
            });
        },

        kbCycleMethod(delta) {
            const list = this.paymentMethods;
            if (! list.length) return;

            const i = list.findIndex((m) => m.code === this.activeMethod);
            this.kbSetMethod(list[(Math.max(i, 0) + delta + list.length) % list.length].code);
        },

        // ◂ ▸ step through the methods, as they sit in a row on the panel.
        // Leaving a card / transfer box for a method without one goes back to
        // the amount box (the box it was in is gone). Shift+arrow still selects.
        kbMethodArrow(e, plain) {
            if (! plain || e.shiftKey || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return false;

            e.preventDefault();
            const fromAmount = e.target instanceof Element && e.target.matches('[data-kb="amount"]');
            this.kbCycleMethod(e.key === 'ArrowRight' ? 1 : -1);
            if (! fromAmount && ! this.kbIsPrefilled(this.activeMethod)) this.kbFocusAmount();

            return true;
        },

        // The card machine list (filament.pos.keyboard.payment) is open for
        // as long as it has the keyboard, so a card payment always asks. It
        // opens on the machine already chosen: Enter keeps it.
        kbMachineFocus() {
            this.kbMachineOpen = true;
            this.kbMachineId = this.chosenCardMachineId ?? this.cardMachines[0]?.id ?? null;
            this.kbShowMachine();
        },

        kbMoveMachine(delta) {
            const list = this.cardMachines;
            const i = list.findIndex((m) => m.id === this.kbMachineId);
            this.kbMachineId = list[Math.max(0, Math.min(list.length - 1, i + delta))]?.id ?? null;
            this.kbShowMachine();
        },

        kbShowMachine() {
            this.$nextTick(() => this.kbQuery('[data-kb-machine-active="true"]')?.scrollIntoView?.({ block: 'nearest' }));
        },

        // Picked: on to the reference if it is still blank, else the amount.
        kbTakeMachine(id) {
            if (id === null) return;

            this.chooseCardMachine(id);
            this.kbPayError = '';
            if (! String(this.pmReference ?? '').trim()) this.kbFocusPayField('pay-ref');
            else this.kbFocusAmount();
        },

        kbPayFail(message) {
            this.kbPayError = message;
            this.kbBeep();

            return false;
        },

        // Can this method take this amount now? Says why not, and puts the
        // cursor on the detail it is missing.
        kbTenderReady(amount) {
            const label = this.methodLabel(this.activeMethod);

            if (this.activeMethod !== 'cash' && amount > this.remaining + 0.001) {
                return this.kbPayFail(label + ' cannot be more than the ' + this.money(this.remaining) + ' still owed — only cash gives change.');
            }

            if (this.uploadingField !== null) {
                return this.kbPayFail('Wait for the attachment to finish uploading.');
            }

            if (this.missingRequiredMethodFields || this.missingRequiredCustomField) {
                this.$nextTick(() => {
                    const missing = [...this.$root.querySelectorAll('[data-kb-required]')]
                        .find((el) => kbIsVisible(el) && ! String(el.value ?? '').trim());
                    missing?.focus();
                });

                return this.kbPayFail(label + ' needs its details first — fill in the marked fields, then press Enter.');
            }

            return true;
        },

        // Space / Enter in the amount box. An amount is what was handed over.
        // With confirmation on, cash has to be typed — the cash actually
        // received, never assumed — so a blank box refuses it. A tender that
        // covers the bill completes the sale; one that does not is kept as
        // part of a split, and the box waits for the rest. `leaveBalance`
        // (Ctrl+Enter) completes with the rest left on the customer's account.
        async kbConfirmPay(leaveBalance = false) {
            if (this.submitting || this.kbBusy) return;

            // A Space that bounced or was pressed twice in a blink must not
            // open the panel and confirm the sale in one go.
            if (performance.now() - this.kbPayOpenedAt < 200) return;

            this.kbPayError = '';
            const typed = String(this.pmAmount ?? '').trim();

            if (typed !== '') {
                const amount = Number(typed);
                if (! KB_MONEY.test(typed) || ! (amount > 0)) {
                    this.kbFocusAmount();
                    return this.kbPayFail(this.activeMethod === 'cash'
                        ? 'Type the cash received, like 5000 or 1250.50.'
                        : 'Type the amount received, like 5000 or 1250.50 — or leave it blank for the exact amount.');
                }
                if (! this.kbTenderReady(amount)) return;
                this.addPayment();
            } else if (this.remaining > 0.005 && ! leaveBalance) {
                // The grey balance in the box is only to read: the amount
                // actually paid has to be in it, whatever the method.
                this.kbFocusAmount();
                return this.kbPayFail('Type the amount received (' + this.money(this.remaining) + ' is owed), then press Space or Enter.');
            }

            if (this.remaining > 0.005 && ! leaveBalance) {
                if (this.activeMethod === 'cash' && ! this.cashReceivedConfirmationRequired) {
                    this.pmAmount = this.remaining.toFixed(2);
                }
                this.kbFocusAmount();
                return;
            }

            // Credit sales switched off, or this customer's credit rules (see
            // creditBlocker in pos.blade.php).
            if (this.creditBlocker) {
                this.kbFocusAmount();
                return this.kbPayFail(this.creditBlocker);
            }

            if (this.remaining > 0.005 && ! this.selectedCustomer) {
                return this.kbPayFail(this.walkinOnly
                    ? 'This business does not sell on account — take the full ' + this.money(this.amountPayable) + '.'
                    : 'Select a customer (Alt+C) to leave a balance on their account.');
            }

            if (this.requiresCustomer && ! this.selectedCustomer) {
                return this.kbPayFail('Select a customer (Alt+C) to apply credit.');
            }

            if (! this.meetsLoyaltyMinimum) {
                return this.kbPayFail('At least ' + this.loyaltyProgram?.minimum_points_to_redeem + ' points are needed to redeem.');
            }

            if (! this.canComplete) return;

            await this.completeSale();

            // Still open: the sale was refused or got no answer; the reason
            // is in `errors`, and the amount box is ready for another go.
            if (this.checkoutOpen && ! this.approvalOpen && ! this.exchangeCoverOpen) this.kbFocusAmount();
        },

        // The payment panel has the keyboard.
        kbPayKeys(e, kind, plain, printable) {
            const key = e.key;
            const inAmount = kind === 'amount';
            const target = e.target instanceof Element ? e.target : null;

            if (key === 'Escape') {
                e.preventDefault();
                if (! inAmount && target && target !== document.body) this.kbFocusAmount();
                else this.kbClosePay();
                return;
            }

            if (plain && key === 'F8') {
                e.preventDefault();
                if (! e.repeat) this.kbConfirmPay();
                return;
            }

            // F1: employees, chosen mid-payment too — the amount box takes the
            // keyboard back afterwards. Without employee selection, back to the bill.
            if (plain && key === 'F1' && ! e.shiftKey) {
                e.preventDefault();
                if (! e.repeat && ! this.openEmployeePicker()) this.kbClosePay();
                return;
            }

            if (plain && (key === 'F4' || key === 'F5')) this.kbClosePay();

            // reference or note boxes, leave the shortcut alone so Alt+T can be typed there.
            if (e.altKey && ! e.ctrlKey && ! e.metaKey && (key === 't' || key === 'T') && (inAmount || ! kbIsTextEntry(target))) {
                e.preventDefault();
                if (this.canMarkAsTa) {
                    this.markAsTa = !this.markAsTa;
                }
                return;
            }

            if (this.kbGlobalKeys(e)) return;

            if (key === 'Enter' && (e.ctrlKey || e.metaKey) && ! e.altKey) {
                e.preventDefault();
                if (! e.repeat) this.kbConfirmPay(true);
                return;
            }

            if (inAmount) {
                if (plain && (key === ' ' || key === 'Enter')) {
                    e.preventDefault();
                    if (! e.repeat) this.kbConfirmPay();
                    return;
                }

                if (this.kbMethodArrow(e, plain)) return;

                if (plain && key === 'Backspace' && String(this.pmAmount ?? '') === '' && this.payments.length) {
                    e.preventDefault();
                    const removed = this.payments.pop();
                    this.kbFlash('info', 'Removed the ' + this.methodLabel(removed.method) + ' tender of ' + this.money(removed.amount) + '.');
                    return;
                }

                return;
            }

            // The card machine list: ↑ ↓ move, Enter (or Space) picks and
            // goes on, Tab picks and tabs on; ◂ ▸ change the method.
            if (kind === 'pay-machine') {
                if (this.kbMethodArrow(e, plain)) return;

                if (plain && (key === 'ArrowUp' || key === 'ArrowDown')) {
                    e.preventDefault();
                    this.kbMoveMachine(key === 'ArrowDown' ? 1 : -1);
                    return;
                }

                if (plain && (key === 'Enter' || key === ' ')) {
                    e.preventDefault();
                    // A bounce of the Space that opened the panel is not a pick.
                    if (e.repeat || performance.now() - this.kbPayOpenedAt < 200) return;
                    this.kbTakeMachine(this.kbMachineId);
                    return;
                }

                if (key === 'Tab' && this.kbMachineId !== null) this.chooseCardMachine(this.kbMachineId);
                return;
            }

            // Card / bank transfer details: Enter walks reference → card
            // number → the (filled-in) amount. While the box is blank, ◂ ▸
            // still change the method; once typed in, they move the cursor.
            if (kind === 'pay-ref' || kind === 'pay-card') {
                if (plain && key === 'Enter') {
                    e.preventDefault();
                    if (e.repeat) return;
                    if (kind === 'pay-ref' && ! String(this.pmReference ?? '').trim()) {
                        this.kbPayFail('The reference / transaction ID is required.');
                        return;
                    }
                    if (kind === 'pay-ref' && this.activeMethod === 'card') this.kbFocusPayField('pay-card');
                    else this.kbFocusAmount();
                    return;
                }

                if (String(target?.value ?? '') === '') this.kbMethodArrow(e, plain);
                return;
            }

            if (kind === 'pay-field') {
                if (plain && key === 'Enter') {
                    e.preventDefault();
                    if (! e.repeat) this.kbConfirmPay();
                }
                return;
            }

            // The focus is not in a field (it fell out of the panel): Space
            // and Enter still confirm, and digits go to the amount box.
            if (! kbIsTextEntry(target) && ! kbIsControl(target)) {
                if (plain && (key === ' ' || key === 'Enter')) {
                    e.preventDefault();
                    if (! e.repeat) this.kbConfirmPay();
                    return;
                }

                if (printable && /[\d.]/.test(key)) {
                    e.preventDefault();
                    this.pmAmount = String(this.pmAmount ?? '') + key;
                    this.$nextTick(() => {
                        const el = this.kbQuery('[data-kb="amount"]');
                        el?.focus({ preventScroll: true });
                        try { el?.setSelectionRange(el.value.length, el.value.length); } catch (err) {}
                    });
                }
            }
        },

        get kbChangeDue() {
            return Math.max(this.overpaid, this.cashChange);
        },

        // ── After the sale ───────────────────────────────────────────────

        // Called by both checkout paths just before resetCart(), while the
        // figures the last-sale panel shows still exist.
        kbCaptureSale(overpay) {
            if (! this.keyboardMode) return;

            const cashOverpay = overpay > 0.001 && (! this.selectedCustomer || this.overpayAction === 'cash');

            this.kbLastSale = {
                total: this.amountPayable,
                tendered: this.tendered,
                change: cashOverpay ? this.cents(overpay) : 0,
                // What the replacement did not cover, given back in cash.
                cashBack: this.exchangeCashBack,
                balance: this.selectedCustomer ? this.cents(this.remaining) : 0,
                items: this.cartCount,
                customer: this.selectedCustomer?.business_name ?? null,
                employees: this.selectedEmployeeNames,
                methods: [...new Set(this.payments.map((p) => this.methodLabel(p.method)))].join(' + '),
                // An exchange sale: the goods that came back paid this much.
                exchange: this.exchange ? { invoice_number: this.exchange.invoice_number, amount: this.exchangeCredit } : null,
            };
        },

        // The sale is done: the bill clears, the last sale stays on screen
        // (change due, receipt) until the next item is scanned, and the
        // entry row is ready for it. First, though, the till asks whether to
        // print (kbPrintPrompt…) — unless this till prints every receipt
        // anyway (kbAutoPrint), or the cashier may not print.
        kbAfterSale() {
            this.kbUndo = [];
            this.kbEdit = null;
            this.kbMultiplier = null;
            this.kbLineKey = null;
            this.kbField = 'item';
            this.kbLastLineKey = null;
            this.kbEntryQty = '';
            this.kbPayError = '';
            this.kbPayArmed = false;
            this.kbClearSearch();

            if (this.kbAutoPrint) this.kbPrintWhenReady();
            else if (this.lastReceipt?.can_print && ! this.lastReceipt?.recalled) this.kbOpenPrintPrompt();

            this.kbRefocus();
        },

        // ── "Print the invoice?" ─────────────────────────────────────────
        // Right after a sale: Enter (either one) prints the receipt, Esc
        // closes without printing. The sale is finished either way — this
        // only decides about paper. A scan, or typing the next code, also
        // answers "no" and carries on with the next bill.

        kbOpenPrintPrompt() {
            this.kbPrintPromptBusy = false;
            this.kbPrintPromptOpen = true;
        },

        kbClosePrintPrompt() {
            if (! this.kbPrintPromptOpen) return;
            this.kbPrintPromptOpen = false;
            this.kbRefocus();
        },

        // Prints once: the prompt closes on the first press, and anything
        // pressed while it closes is the same request (claimPrint()).
        kbPrintPromptPrint() {
            if (! this.kbPrintPromptOpen || this.kbPrintPromptBusy) return;
            this.kbPrintPromptBusy = true;

            // Printed there and then, from this very keypress, when the
            // receipt is ready (it comes with the sale); else as soon as it is.
            if (this.claimPrint()) {
                if (this.receiptHtml && ! this.receiptLoading) {
                    this.printDocument(this.receiptHtml, this.receiptPaper);
                    this.kbAfterPrint();
                } else {
                    this.kbPrintWhenReady();
                }
            }

            this.kbPrintPromptOpen = false;
            this.kbPrintPromptBusy = false;
            this.kbRefocus();
        },

        kbPrintPromptKeys(e, printable) {
            const key = e.key;

            // ◂ ▸ ▴ ▾ switch between its two buttons; Enter presses the one
            // the keyboard is on (Print Invoice, unless it was moved to Close).
            if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(key)) {
                e.preventDefault();
                const close = this.kbQuery('[data-kb="print-close"]');
                const print = this.kbQuery('[data-kb="print-prompt"]');
                (document.activeElement === print ? close : print)?.focus({ preventScroll: true });
                return;
            }

            if (key === 'Enter') {
                e.preventDefault();
                if (e.repeat) return;
                if (document.activeElement === this.kbQuery('[data-kb="print-close"]')) this.kbClosePrintPrompt();
                else this.kbPrintPromptPrint();
                return;
            }

            if (key === 'Escape') {
                e.preventDefault();
                this.kbClosePrintPrompt();
                return;
            }

            // Typing the next code: no receipt, straight on to the next bill.
            if (printable && key !== ' ') {
                e.preventDefault();
                this.kbClosePrintPrompt();
                this.kbTypeIntoSearch(key);
                return;
            }

            // Shift is how a receipt is printed elsewhere: it is let through
            // (kbOnKeyup() prints through this prompt). Tab walks its two buttons.
            if (key === 'Shift' || key === 'Tab') return;

            e.preventDefault();
        },

        // A return taken: its dialog closes and the right-hand panel shows it
        // in the finished sale's place, with the keyboard back on the bill.
        kbShowReturnDone(result) {
            if (this.saleCompleteOpen) this.kbDismissSale();
            this.closeReturn();
            this.retDone = null;
            this.kbReturnDone = result;
        },

        kbDismissSale() {
            // Not closeSaleComplete(): the receipt stays around for Ctrl+P.
            this.saleCompleteOpen = false;
            this.displayDone = null;
        },

        kbSaleReference() {
            const r = this.lastReceipt;
            if (! r) return '';

            return r.local ? r.reference : (r.invoice_number || r.reference || '');
        },

        async kbSetSaleTaStatus(isTaInvoice) {
            const receipt = this.lastReceipt;
            const invoiceId = Number(receipt?.invoice_id);

            if (! Number.isInteger(invoiceId) || invoiceId < 1) {
                this.kbFlash('info', 'This bill can be marked once it syncs to the server.');
                return;
            }

            if (this.taStatusSaving) return;

            const previous = Boolean(receipt?.is_ta_invoice);
            this.taStatusSaving = true;

            try {
                const result = await $wire.setSaleTaStatus(invoiceId, Boolean(isTaInvoice));
                const stillShowingSale = Number(this.lastReceipt?.invoice_id) === invoiceId;

                if (! result?.ok) {
                    if (stillShowingSale) {
                        this.lastReceipt = { ...receipt, is_ta_invoice: previous };
                    }
                    this.kbFlash('error', result?.errors?.[0] ?? 'Could not update this bill.');
                    return;
                }

                const saved = Boolean(result.is_ta_invoice);
                this.applyTaStatusBalance(result);
                if (! stillShowingSale) {
                    this.kbFlash('success', saved
                        ? 'The previous bill was added to Archived Invoices.'
                        : 'The previous bill was removed from Archived Invoices.');
                    return;
                }

                this.lastReceipt = { ...this.lastReceipt, is_ta_invoice: saved };
                this.kbFlash('success', saved
                    ? 'This bill was added to Archived Invoices.'
                    : 'This bill was removed from Archived Invoices.');
            } catch (error) {
                if (Number(this.lastReceipt?.invoice_id) === invoiceId) {
                    this.lastReceipt = { ...receipt, is_ta_invoice: previous };
                }
                console.error('Could not update the TA invoice status.', error);
                this.kbFlash('error', 'Could not update this bill. Check the connection and try again.');
            } finally {
                this.taStatusSaving = false;
            }
        },

        kbPrintWhenReady() {
            const receipt = this.lastReceipt;
            if (! receipt?.can_print) return;
            const identity = receipt.uuid || receipt.invoice_id;
            const paper = this.receiptPaper;
            const html = ! this.receiptLoading ? this.receiptHtml : '';
            let tries = 0;
            const attempt = () => {
                if (html) {
                    this.printDocument(html, paper);
                    this.kbAfterPrint();
                    return;
                }
                if (identity !== (this.lastReceipt?.uuid || this.lastReceipt?.invoice_id)
                    || paper !== this.receiptPaper || ! this.lastReceipt?.can_print) return;
                if (this.receiptHtml && ! this.receiptLoading) {
                    this.printDocument(this.receiptHtml, paper);
                    this.kbAfterPrint();
                    return;
                }
                if (++tries < 40) setTimeout(attempt, 150);
            };

            setTimeout(attempt, 50);
        },

        kbPrintReceipt() {
            if (! this.lastReceipt) {
                this.kbFlash('info', 'No sale to print yet.');
                return;
            }

            if (! this.lastReceipt.can_print) {
                this.kbFlash('warn', 'You do not have permission to print invoices.');
                return;
            }

            if (this.receiptLoading || ! this.receiptHtml) {
                this.kbFlash('info', 'The receipt is still loading — try again in a moment.');
                return;
            }

            this.printDocument(this.receiptHtml, this.receiptPaper);
            this.kbAfterPrint();
        },

        // Alt+R: the return panel (the shared one — see
        // filament.pos.return-panel). Keyboard billing hands it the keyboard
        // the way it hands over every dialog it does not drive itself: Tab and
        // Enter work in it as in any form, and Escape closes it.
        kbOpenReturn() {
            if (! this.canCreateReturns) {
                this.kbFlash('warn', 'You do not have permission to take returns.');
                return;
            }

            if (! this.kbCommitCell()) return;

            this.openReturn();
        },

        // Tab: the whole sale back in the bill to be re-rung — a price that
        // was wrong, a quantity, an item that should not have been on it. The
        // invoice is voided and its stock restored (editLastSale()), so this
        // is offered only while that sale is still the one on the screen.
        async kbEditSale() {
            if (! this.canEditLastSale) {
                if (! this.lastReceipt?.invoice_id) {
                    this.kbFlash('info', 'The sale can be taken back once it reaches the server — a moment away.');
                } else if (this.amending) {
                    this.kbFlash('warn', 'Finish this corrected bill before taking another sale back.');
                } else if (this.cart.length) {
                    this.kbFlash('warn', 'Finish this bill first — taking the last sale back replaces it.');
                } else {
                    this.kbFlash('info', 'Correcting a sale is switched off for this business.');
                }

                return;
            }

            if (await this.editLastSale()) {
                this.kbGoEntry();
                this.kbFlash('warn', 'The sale is voided and back in the bill. Change it and take payment again.');
            }
        },

        // F10: what the last sale was paid with. The sale is finished and
        // stays finished — this is the money, which can be wrong when nothing
        // else about the sale is (openPayEdit()).
        kbEditPayment() {
            if (! this.lastReceipt) {
                this.kbFlash('info', 'No sale to correct yet.');
                return;
            }

            if (! this.payEditInvoiceId) {
                this.kbFlash('info', 'The payment can be corrected once the sale reaches the server — a moment away.');
                return;
            }

            if (! this.kbCommitCell()) return;

            this.openPayEdit();
        },

        // Alt+E: who made the last sale. The sale itself stands (openEmpEdit()).
        kbEditEmployees() {
            if (! this.lastReceipt?.invoice_id) {
                this.kbFlash('info', 'The employee can be changed once the sale reaches the server — a moment away.');
                return;
            }

            if (! this.kbCommitCell()) return;

            this.openEmpEdit();
        },

        async kbPrintInvoiceA4() {
            const id = this.lastReceipt?.invoice_id;
            if (! id) {
                this.kbFlash('info', 'The A4 invoice is ready once the sale reaches the server.');
                return;
            }

            try {
                const doc = await $wire.receiptDocument(id, 'a4');
                if (doc?.ok) {
                    this.printDocument(doc.html, 'a4');
                    this.kbAfterPrint();
                }
            } catch (e) {
                this.kbFlash('error', 'Could not load the A4 invoice — check the connection.');
            }
        },

        // ── Hold / held bills ────────────────────────────────────────────

        async kbHold() {
            if (! this.cart.length) {
                this.kbFlash('info', 'Nothing to hold — the bill is empty.');
                return;
            }

            if (! this.kbCommitCell()) return;
            this.checkoutOpen = false;

            await this.hold();

            if (this.cart.length === 0) {
                this.kbUndo = [];
                const reference = this.heldSales[0]?.reference;
                this.kbFlash('success', 'Bill held' + (reference ? ' as ' + reference : '') + '. F5 brings it back.');
            } else if (this.errors.length) {
                this.kbFlash('error', this.errors[0]);
            }
        },

        kbOpenHeld() {
            if (! this.kbCommitCell()) return;

            this.checkoutOpen = false;
            this.kbHeldIndex = 0;
            this.kbHeldArmed = null;
            this.kbHeldOpen = true;
        },

        kbHeldKeys(e, printable) {
            const key = e.key;
            const list = this.heldSales;
            const sale = list[Math.min(this.kbHeldIndex, list.length - 1)] ?? null;

            switch (key) {
                case 'Escape':
                    e.preventDefault();
                    if (this.kbHeldArmed !== null) this.kbHeldArmed = null;
                    else this.kbHeldOpen = false;
                    return;

                case 'F5':
                    e.preventDefault();
                    this.kbHeldOpen = false;
                    return;

                case 'ArrowDown':
                case 'ArrowUp':
                    e.preventDefault();
                    if (! list.length) return;
                    this.kbHeldArmed = null;
                    this.kbHeldIndex = Math.max(0, Math.min(list.length - 1, this.kbHeldIndex + (key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => this.kbQuery('[data-kb-held-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;

                case 'Enter':
                    e.preventDefault();
                    // A scan ends in Enter too; one arriving right on the
                    // heels of fast keys is not a decision to resume.
                    if (e.repeat || performance.now() - kbLastPrintableAt < 150) return;
                    if (sale) this.kbResumeHeld(sale);
                    return;

                case 'Delete':
                    e.preventDefault();
                    if (! sale) return;
                    if (this.kbHeldArmed === sale.id) {
                        this.kbHeldArmed = null;
                        this.kbDiscardHeld(sale);
                    } else {
                        this.kbHeldArmed = sale.id;
                    }
                    return;
            }

            if (printable) e.preventDefault();
        },

        // Resuming with a bill already on the screen parks that bill first,
        // so swapping between customers never throws one away.
        async kbResumeHeld(sale) {
            if (this.kbBusy) return;
            this.kbBusy = true;

            try {
                if (this.cart.length) {
                    await this.hold();
                    if (this.cart.length) {
                        this.kbFlash('error', this.errors[0] ?? 'The current bill could not be held, so the other one was not opened.');
                        return;
                    }
                }

                await this.resume(sale);
                this.kbUndo = [];
                this.kbHeldOpen = false;

                if (this.cart.length) this.kbFlash('success', 'Resumed ' + sale.reference + '.');
                else this.kbFlash('error', 'Could not open ' + sale.reference + '.');
            } catch (e) {
                this.kbFlash('error', 'Could not open ' + sale.reference + ' — check the connection.');
            } finally {
                this.kbBusy = false;
            }
        },

        async kbDiscardHeld(sale) {
            await this.discard(sale);
            this.kbHeldIndex = Math.max(0, Math.min(this.kbHeldIndex, this.heldSales.length - 1));
        },

        // ── Customer ─────────────────────────────────────────────────────

        kbOpenCustomer() {
            if (this.walkinOnly) {
                this.kbFlash('info', 'This business sells to walk-in customers only.');
                return;
            }

            if (! this.kbCommitCell()) return;

            this.kbCustomerQuery = '';
            this.kbCustomerIndex = 0;
            this.kbCustomerOpen = true;
        },

        // Walk-in first, then name / phone matches, then "new customer".
        get kbCustomerOptions() {
            const q = this.kbCustomerQuery.trim().toLowerCase();
            const digits = q.replace(/\D/g, '');

            const matches = (this.customers || []).filter((c) => ! q
                || String(c.business_name ?? '').toLowerCase().includes(q)
                || (digits.length >= 3 && String(c.phone ?? '').replace(/\D/g, '').includes(digits)));

            return [
                { type: 'walkin', id: 'walkin' },
                ...matches.slice(0, 50).map((c) => ({ type: 'customer', id: 'c' + c.id, customer: c })),
                { type: 'new', id: 'new' },
            ];
        },

        get kbCustomerMatchCount() {
            return this.kbCustomerOptions.length - 2;
        },

        kbOnCustomerInput() {
            // A search lands on its first match, or on "new customer" when
            // there is none — never quietly on walk-in.
            this.kbCustomerIndex = this.kbCustomerQuery.trim()
                ? (this.kbCustomerMatchCount > 0 ? 1 : this.kbCustomerOptions.length - 1)
                : 0;
        },

        kbCustomerKeys(e) {
            const options = this.kbCustomerOptions;

            if (e.altKey && ! e.ctrlKey && ! e.metaKey && (e.key === 'c' || e.key === 'C')) {
                e.preventDefault();
                this.kbCustomerOpen = false;
                return;
            }

            switch (e.key) {
                case 'Escape':
                    e.preventDefault();
                    this.kbCustomerOpen = false;
                    return;

                case 'ArrowDown':
                case 'ArrowUp':
                    e.preventDefault();
                    this.kbCustomerIndex = Math.max(0, Math.min(options.length - 1, this.kbCustomerIndex + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => this.kbQuery('[data-kb-customer-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;

                case 'Enter':
                    e.preventDefault();
                    if (! e.repeat) this.kbPickCustomer(options[Math.min(this.kbCustomerIndex, options.length - 1)]);
                    return;
            }
        },

        kbPickCustomer(option) {
            if (! option) return;

            this.kbCustomerOpen = false;

            if (option.type === 'new') {
                this.$dispatch('open-quick-customer');
                return;
            }

            this.selectCustomer(option.type === 'walkin' ? '' : option.customer.id);
            this.kbFlash('success', option.type === 'walkin' ? 'Walk-in customer.' : 'Customer: ' + option.customer.business_name + '.');
        },

        // ── Bill discount ────────────────────────────────────────────────

        kbOpenDiscount() {
            if (! this.canCartDiscount) {
                this.kbFlash('warn', 'You do not have permission to discount the bill.');
                return;
            }

            if (! this.cart.length) {
                this.kbFlash('info', 'Scan an item first.');
                return;
            }

            if (! this.kbCommitCell()) return;

            const value = Number(this.discountValue) || 0;
            this.kbDiscountText = value > 0 ? (this.discountType === 'percentage' ? value + '%' : String(value)) : '';
            this.kbDiscountOpen = true;
        },

        get kbDiscountPreview() {
            const parsed = this.kbParseDiscount(this.kbDiscountText);
            if (! parsed) return 0;

            return this.cents(this.lineDiscountAmount(this.netSubtotal, parsed.type, parsed.value));
        },

        kbDiscountKeys(e) {
            if (e.key === 'Escape' || e.key === 'F9') {
                e.preventDefault();
                this.kbDiscountOpen = false;
                return;
            }

            if (e.key === 'Enter') {
                e.preventDefault();
                if (! e.repeat) this.kbApplyBillDiscount();
            }
        },

        // Same two kinds as the touch layout's invoice discount: a % of the
        // bill, or a fixed amount off the whole bill.
        kbApplyBillDiscount() {
            const parsed = this.kbParseDiscount(this.kbDiscountText);
            if (parsed === false) {
                this.kbFlash('error', 'Type a discount like 5% or 250, up to 100%.');
                return;
            }

            this.kbDiscountOpen = false;

            if (parsed === null) {
                this.discountType = 'fixed';
                this.discountValue = 0;
            } else if (! this.applyInvoiceDiscount(parsed.type, parsed.value)) {
                return; // waits for a code
            }

            this.kbFlash('success', parsed
                ? 'Bill discount: ' + (parsed.type === 'percentage' ? parsed.value + '%' : this.money(parsed.value)) + '.'
                : 'Bill discount removed.');
        },

        // ── Serial numbers ───────────────────────────────────────────────

        kbOpenSerials(line) {
            this.kbSerialLineKey = line.key;
            this.kbSerialQuery = '';
            this.kbSerialIndex = 0;
            this.serialsFor(line); // starts the lookup if this product has none cached
        },

        get kbSerialLine() {
            return this.kbSerialLineKey === null ? null : (this.cart.find((l) => l.key === this.kbSerialLineKey) ?? null);
        },

        get kbSerialOptions() {
            const line = this.kbSerialLine;
            if (! line) return [];

            const q = this.kbSerialQuery.trim().toLowerCase();

            return this.serialsFor(line).filter((s) => ! q || String(s.serial_number).toLowerCase().includes(q));
        },

        kbSerialsNeeded(line) {
            return Math.max(1, Math.round(Number(line?.quantity) || 0));
        },

        kbToggleSerial(id) {
            const line = this.kbSerialLine;
            if (! line) return;

            if (line.serial_ids.includes(id)) {
                this.setLineSerials(line, line.serial_ids.filter((x) => x !== id));
                return;
            }

            const need = this.kbSerialsNeeded(line);
            if (line.serial_ids.length >= need) {
                this.kbFlash('warn', 'This line takes ' + need + ' serial number' + (need === 1 ? '' : 's') + ' — clear one first.');
                return;
            }

            this.setLineSerials(line, [...line.serial_ids, id]);
        },

        // Enter (or a scanned serial): the typed serial if it is an exact
        // match, otherwise the highlighted one.
        kbSerialEnter() {
            const q = this.kbSerialQuery.trim().toLowerCase();
            const line = this.kbSerialLine;
            if (! line) return;

            const exact = q ? this.serialsFor(line).find((s) => String(s.serial_number).toLowerCase() === q) : null;
            const options = this.kbSerialOptions;
            const pick = exact ?? options[Math.min(this.kbSerialIndex, options.length - 1)];

            if (pick) {
                this.kbToggleSerial(pick.id);
                this.kbSerialQuery = '';
                this.kbSerialIndex = 0;
            } else if (q) {
                this.kbFlash('error', 'No available serial matches “' + this.kbSerialQuery.trim() + '”.');
            }
        },

        kbSerialKeys(e) {
            const options = this.kbSerialOptions;

            switch (e.key) {
                case 'Escape':
                    e.preventDefault();
                    this.kbSerialLineKey = null;
                    return;

                case 'ArrowDown':
                case 'ArrowUp':
                    e.preventDefault();
                    this.kbSerialIndex = Math.max(0, Math.min(options.length - 1, this.kbSerialIndex + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.$nextTick(() => this.kbQuery('[data-kb-serial-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;

                case 'Enter':
                    e.preventDefault();
                    if (! e.repeat) this.kbSerialEnter();
                    return;
            }
        },

        // ── Lot picker (the shared modal) ────────────────────────────────

        get kbLotChoices() {
            return (this.lotPickerGroups || []).flatMap((group) => (group.lots || [])
                .filter((lot) => this.canOverrideBatch || lot.is_fefo_front)
                .map((lot) => ({ group, lot })));
        },

        // Start on the lot marked "next to sell", so Enter is the usual pick.
        kbSyncLotCursor() {
            const choices = this.kbLotChoices;
            if (choices.some((c) => c.lot.id === this.kbLotId)) return;

            this.kbLotId = (choices.find((c) => c.lot.is_next) ?? choices[0])?.lot.id ?? null;
        },

        kbLotKeys(e, printable) {
            const choices = this.kbLotChoices;
            const at = choices.findIndex((c) => c.lot.id === this.kbLotId);

            switch (e.key) {
                case 'Escape':
                    e.preventDefault();
                    this.kbMultiplier = null;
                    this.closeLotPicker();
                    return;

                case 'ArrowLeft': {
                    // The way back out of a picker that came up by itself
                    // when the cursor landed on the lot cell: one key back to
                    // the item, as the arrows go back anywhere else.
                    e.preventDefault();
                    const onLotCell = this.kbLineKey !== null && this.kbField === 'lot';
                    this.kbMultiplier = null;
                    this.closeLotPicker();
                    if (onLotCell) this.kbMoveField(-1);
                    return;
                }

                case 'ArrowDown':
                case 'ArrowUp': {
                    e.preventDefault();
                    if (! choices.length) return;
                    const next = Math.max(0, Math.min(choices.length - 1, (at < 0 ? 0 : at) + (e.key === 'ArrowDown' ? 1 : -1)));
                    this.kbLotId = choices[next].lot.id;
                    this.$nextTick(() => this.$refs.lotPanel?.querySelector('[data-kb-lot-active]')?.scrollIntoView({ block: 'nearest' }));
                    return;
                }

                case 'Enter':
                case ' ':
                    e.preventDefault();
                    // See kbHeldKeys(): the Enter that ends a scan is not a pick.
                    if (e.repeat || performance.now() - kbLastPrintableAt < 150 && e.key === 'Enter') return;
                    if (at >= 0) this.kbPickLot(choices[at].group, choices[at].lot);
                    return;
            }

            // L: show / hide the legacy batches (minus-stock workspaces).
            if (printable && (e.key === 'l' || e.key === 'L')) {
                e.preventDefault();
                clearTimeout(kbLotDigitTimer);
                if (! e.repeat && performance.now() - kbPrevPrintableAt >= KB_SCAN_GAP_MS) this.toggleLotLegacy();
                return;
            }

            // 1–9: that lot, straight away. A scan's digits come in a burst,
            // so a digit is only acted on once nothing has followed it.
            if (printable && /^[1-9]$/.test(e.key)) {
                e.preventDefault();
                clearTimeout(kbLotDigitTimer);
                if (performance.now() - kbPrevPrintableAt < KB_SCAN_GAP_MS) return;

                const choice = choices[Number(e.key) - 1];
                if (choice) {
                    kbLotDigitTimer = setTimeout(() => {
                        if (this.lotPickerOpen) this.kbPickLot(choice.group, choice.lot);
                    }, 60);
                }
                return;
            }

            if (printable) {
                e.preventDefault();
                clearTimeout(kbLotDigitTimer);
            }
        },

        // A lot taken with the keyboard: the pick is itself the Enter that
        // moves on, so the cursor carries on to the quantity of the line the
        // lot went to. The cart changes first, so the line is picked up from
        // the other side (kbAfterLotPick(), off the picker closing).
        kbPickLot(group, lot) {
            kbLotAdvance = { key: this.lotPickerTargetLine?.key ?? null };
            this.pickLot(group, lot);
        },

        // Switching a line to a lot already on the sale folds the two lines
        // into one, so the line picked for may be gone: the line the cart
        // effect saw change is then the one to carry on to.
        kbAfterLotPick(key) {
            if (! this.keyboardMode) return;

            const line = this.cart.find((l) => l.key === key)
                ?? this.cart.find((l) => l.key === this.kbLastLineKey);

            if (line) this.kbGo(line.key, 'qty');
            else this.kbGoEntry();
        },

        // The number key that picks this lot (1–9), or ''.
        kbLotChoiceNumber(lot) {
            const i = this.kbLotChoices.findIndex((c) => c.lot.id === lot.id);

            return i >= 0 && i < 9 ? String(i + 1) : '';
        },

        // ── Gift voucher ─────────────────────────────────────────────────

        // Alt+G: sell a blank gift voucher card. Number (scan or type),
        // Enter, the amount paid for it, Enter; Esc cancels.
        kbOpenGiftVoucher() {
            if (! this.giftVouchersEnabled) {
                this.kbFlash('info', 'Gift vouchers are not sold here: vouchers are off, or there is no active gift voucher type.');
                return;
            }
            if (this.cart.some((line) => ! line.gift_voucher_code)) {
                this.kbFlash('warn', 'A gift voucher is sold on a bill of its own. Finish or hold (F4) this bill first.');
                this.kbBeep();
                return;
            }
            if (! this.kbCommitCell()) return;

            this.kbClearSearch();
            this.openGiftVoucher();
        },

        // ── Unlisted item ────────────────────────────────────────────────

        kbOpenUnlisted() {
            if (! this.unlistedEnabled) {
                this.kbFlash('info', 'Unlisted items are switched off for this business.');
                return;
            }

            if (! this.kbCommitCell()) return;

            // A name typed in the entry row is what the cashier is trying to
            // sell, so it names the item. A code (digits only) names nothing:
            // the default name stays.
            const typed = this.kbOnEntry ? String(this.search ?? '').trim() : '';

            this.checkoutOpen = false;
            this.openUnlisted();

            kbUnlistedSeed = null;
            if (/[^\d.\s]/.test(typed)) {
                this.unlisted.name = typed;
                kbUnlistedSeed = { text: typed, count: this.unlistedCount() };
            }
        },

        // Keys in the unlisted item dialog (the shared one in pos.blade.php).
        // Enter walks Name → Quantity → Unit price and adds from there on, so
        // an Enter meant as "next" never puts a free "Other 1" on the bill;
        // Ctrl+Enter adds from anywhere. ↑ ↓ step through the boxes, Tab
        // stays inside the dialog. Dropdowns and buttons keep their own keys,
        // but for Enter on a dropdown, which moves on to the quantity.
        kbUnlistedKeys(e) {
            const key = e.key;
            const target = e.target instanceof Element ? e.target : null;
            const field = target?.dataset.unlistedField
                ?? (target?.tagName === 'SELECT' ? 'choice' : null);
            const plain = ! e.ctrlKey && ! e.altKey && ! e.metaKey;

            if (key === 'Tab' && plain) {
                this.kbKeepTabIn(e, e.currentTarget);
                return;
            }

            if (key === 'Enter' && (e.ctrlKey || e.metaKey) && ! e.altKey) {
                e.preventDefault();
                if (! e.repeat) this.kbSaveUnlisted();
                return;
            }

            if (! plain || ! field) return;

            if (key === 'Enter' && ! e.shiftKey) {
                e.preventDefault();
                if (e.repeat) return;

                // No price or net typed yet: a zero price is allowed (a
                // giveaway), but only on purpose — Ctrl+Enter — not from an
                // Enter pressed once too often.
                const next = this.kbUnlistedNext(field);
                if (next) this.kbFocusUnlisted(next);
                else this.kbSaveUnlisted();
                return;
            }

            if ((key === 'ArrowDown' || key === 'ArrowUp') && field !== 'choice') {
                e.preventDefault();

                const boxes = [...e.currentTarget.querySelectorAll('[data-unlisted-field]')].filter(kbIsVisible);
                const to = boxes[boxes.indexOf(target) + (key === 'ArrowDown' ? 1 : -1)];
                if (to) this.kbFocusUnlisted(to.dataset.unlistedField);
            }
        },

        // Where Enter goes from `field`, or null to add the line. A plain
        // unlisted item: Name → Quantity → Unit price, adding from there once
        // priced. One opened from a code: Name → Quantity → Unit price →
        // Discount, then adds (unlistedCodeNext()).
        kbUnlistedNext(field) {
            if (this.unlisted.code_id) return this.unlistedCodeNext(field);

            return KB_UNLISTED_ENTER[field] ?? (this.kbUnlistedPriced ? null : 'unit_price');
        },

        // An unlisted item code to a line of its own on the bill. Every ring-up
        // is its own line — the name and price differ sale to sale — so a
        // second "*1" never adds to the first. kbSubmit() then puts the
        // cursor on its first cell (kbStepInto()): the name.
        kbAddUnlistedCode(code) {
            if (! this.unlistedEnabled) return 'none';

            this.cart.push(this.unlistedLineFromCode(code));

            return 'added';
        },

        // An unlisted line that is not a gift voucher: its name, price and
        // discount are typed straight into the grid, by anyone — there is no
        // list price to protect (PosCheckoutService::discountErrorsFor()).
        kbIsUnlistedLine(line) {
            return !! line?.is_unlisted && ! line.gift_voucher_code;
        },

        // Its details beyond the four typed cells (unit, categories): the
        // unlisted item dialog, on request — Ctrl+Enter on the name, or a
        // double-click.
        kbOpenUnlistedDetails(line) {
            if (! this.kbCommitCell()) return;

            this.kbEdit = null;
            this.editUnlisted(line);
        },

        // Whether the entry row's text is an unlisted item code (or a lone "*").
        kbIsUnlistedCode(text) {
            if (! this.unlistedEnabled) return false;
            const typed = String(text ?? '').trim();

            return typed === '*' || !! this.findUnlistedCode(typed);
        },

        // Adds the line, or — not sellable yet — puts the cursor on what is
        // missing, which the dialog already names under its buttons.
        kbSaveUnlisted() {
            if (this.unlistedIsValid) {
                this.saveUnlisted();
                return;
            }

            const u = this.unlisted;
            this.kbFocusUnlisted(String(u.name ?? '').trim() === '' ? 'name'
                : (Number(u.quantity) > 0 ? (Number(u.unit_price) < 0 ? 'unit_price' : 'discount') : 'quantity'));
        },

        kbFocusUnlisted(field) {
            const el = this.kbQuery('[data-unlisted-field="' + field + '"]');
            if (! el || ! kbIsVisible(el)) return;

            el.focus();
            el.select?.();
        },

        kbUnlistedFocusIn(e) {
            const el = e.target instanceof Element ? e.target : null;
            this.kbUnlistedField = el?.dataset.unlistedField ?? (el?.tagName === 'SELECT' ? 'choice' : null);
        },

        // Tab and Shift+Tab go round the controls of `container` instead of
        // leaving it for the bill behind.
        kbKeepTabIn(e, container) {
            const stops = [...container.querySelectorAll('input, select, textarea, button, [tabindex]')]
                .filter((el) => el.tabIndex >= 0 && ! el.disabled && kbIsVisible(el));
            if (! stops.length) return;

            const at = stops.indexOf(document.activeElement);
            const wrap = e.shiftKey ? at <= 0 : at === -1 || at === stops.length - 1;
            if (! wrap) return;

            e.preventDefault();
            (e.shiftKey ? stops[stops.length - 1] : stops[0]).focus();
        },

        // The cashier has typed a price or a net amount. Not "the box is
        // filled": a quantity typed on its own already works a net of 0.00
        // out into the box.
        get kbUnlistedPriced() {
            return this.unlistedTouched.includes('unit_price') || this.unlistedTouched.includes('net');
        },

        get kbUnlistedHints() {
            const add = this.editingUnlisted ? 'Save' : 'Add to cart';
            const field = this.kbUnlistedField;
            const next = field === null ? null : this.kbUnlistedNext(field);
            const enter = field === null ? null
                : (next === null ? add
                    : (next === 'unit_price' && field !== 'quantity' ? 'Needs a price (Ctrl+Enter adds it free)' : 'Next box'));

            return [
                ...(enter ? [['Enter', enter]] : []),
                ['Ctrl+Enter', (this.editingUnlisted ? 'Save' : 'Add') + ' from any box'],
                ['↑↓', 'Move between boxes'], ['Tab', 'Unit & categories'], ['Esc', 'Cancel'],
            ];
        },

        // ── Key hints for the strip under the bill ───────────────────────

        kbItemEnterLabel(line) {
            if (line?.gift_voucher_code) return 'Voucher details';
            if (line?.is_unlisted) return 'Edit the name';
            if (line && this.requiresSerial(line)) return 'Serials';

            return 'Next cell';
        },

        get kbHints() {
            if (this.kbPrintPromptOpen) {
                return [['Enter', 'Print the invoice'], ['Esc', 'Close without printing'], ['Scan', 'Next bill']];
            }

            if (this.checkoutOpen) {
                return [
                    ...(this.kbIsPrefilled(this.activeMethod)
                        ? (this.activeMethod === 'card' && this.cardMachines.length
                            ? [['↑↓', 'Card machine'], ['Enter / Tab', 'Select, then reference → card no.']]
                            : [['Enter', 'Reference → card no. → amount']])
                        : [['0–9', 'Amount received']]),
                    ['Space / Num Enter', 'Confirm'], ['◂ ▸', 'Method'], ['Bksp', 'Remove tender'],
                    ...(this.employeeCommissionEnabled ? [['F1', 'Employees']] : []),
                    ['Ctrl+Enter', 'Leave balance'], ...(this.canMarkAsTa ? [['Alt+T', this.markAsTa ? 'Make normal invoice' : 'Make TA invoice']] : []), ...(this.vouchersEnabled && this.canVoucher && ! this.appliedVoucher ? [['Alt+V', 'Voucher']] : []),
                    ['Alt+C', 'Customer'], ['Esc', 'Back to bill'],
                ];
            }

            if (this.kbResultsVisible) {
                return [['↑↓', 'Choose'], ['Enter', 'Add'], ['Esc', 'Clear']];
            }

            if (this.kbEdit?.field === 'item') {
                return [
                    ['Type', 'Item name'], ['Enter', 'Save & next cell'], ['↑↓', 'Save & move'],
                    ['Ctrl+Enter', 'Unit & categories'], ['Esc', 'Undo'],
                ];
            }

            if (this.kbEdit) {
                return [
                    ['0–9', 'Type to change'], ['↑↓ ◂ ▸', 'Save & move'], ['Enter', 'Save & next cell'],
                    ['Esc', 'Undo'], ['Del', 'Remove line'], ['Space', 'Pay'],
                ];
            }

            if (this.kbLineKey !== null) {
                const enter = this.kbField === 'price'
                    ? 'Enter Enter: change price'
                    : (this.kbField === 'lot' ? 'Change lot' : this.kbItemEnterLabel(this.kbLine));

                return [
                    ['↑↓ ◂ ▸', 'Move'], ['Enter', enter], ['+ −', 'Qty'],
                    ['Del', 'Remove line'], ['Esc', 'Back to scanning'], ['Space', 'Pay'],
                ];
            }

            if (this.kbField === 'qty') {
                return [['0–9', 'How many of the next item'], ['Enter', 'Add'], ['◂', 'Item'], ['↑', 'Edit lines']];
            }

            if (this.kbReturnDone) {
                return [
                    ['Scan', 'Carry on billing'], ['Shift', 'Return receipt'], ['Alt+Shift', 'A4'],
                    ['Alt+R', 'Another return'], ['Esc', 'Dismiss'],
                ];
            }

            // The sale just completed is still on the screen: the keys that
            // reach back into it are the ones worth showing.
            if (this.saleCompleteOpen && ! this.cart.length) {
                return [
                    ['Scan', 'Start the next bill'], ['Shift', 'Receipt'], ['Alt+Shift', 'A4'],
                    ...(this.canMarkAsTa ? [['Alt+T', Boolean(this.lastReceipt?.is_ta_invoice) ? 'Make normal invoice' : 'Make TA invoice']] : []),
                    ['F10', 'Edit payment'], ...(this.employeeCommissionEnabled ? [['Alt+E', 'Edit employee']] : []), ['Tab', 'Edit sale'], ['F3', 'Reprint'], ['Esc', 'Dismiss'],
                ];
            }

            // Not in the catalogue yet: the one way onto the bill without a
            // product, so it is in reach wherever the next item is entered.
            const unlisted = [
                ...(this.unlistedEnabled ? [['Ins', 'Unlisted']] : []),
                ...(this.giftVouchersEnabled ? [['Alt+G', 'Gift voucher']] : []),
            ];

            const employees = this.employeeCommissionEnabled ? [['F1', 'Employees']] : [];

            // Nothing typed, with an item on the bill: Enter steps into it.
            if (String(this.search ?? '').trim() === '' && this.cart.length) {
                return [
                    ['Scan', 'Add item'], ['Num Enter ×2', this.kbPayArmed ? 'Again to pay' : 'Pay'], ['Space', 'Pay'],
                    ['Enter', 'Fill in the last item'], ['↑', 'Edit lines'], ['3*', 'Last item qty 3'],
                    ['+ −', 'Last item qty'], ...employees, ['Alt+C', 'Customer'], ['Alt+R', 'Return'], ['F4', 'Hold'], ['F6', 'Clear'], ['F9', 'Bill disc.'],
                    ...unlisted, ['Shift+F1', 'All keys'],
                ];
            }

            return [
                ['Scan / Enter', 'Add item'], ['↑', 'Edit lines'], ['▸', 'Qty'], ['+ −', 'Last item qty'],
                ['Space · Num Enter ×2', 'Pay'], ...employees, ['Alt+C', 'Customer'], ['Alt+R', 'Return'], ['F2', 'Last bill'], ['F3', 'Reprint'], ['F5', 'Held'], ['F9', 'Bill disc.'],
                ...unlisted, ['Shift+F1', 'All keys'],
            ];
        },
    };
}

function withPosKeyboard(component) {
    return Object.defineProperties(component, Object.getOwnPropertyDescriptors(posKeyboard()));
}
