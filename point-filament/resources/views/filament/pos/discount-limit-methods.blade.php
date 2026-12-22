            // ── Discount limits ─────────────────────────────────────────────
            // A cashier may take a price down to the Cashier Discount Limit of
            // the goods (each lot's `limit_price`). Going further asks for a
            // discount authorization code, which the server checks there and
            // then — against the code, and against the Minimum Selling Price,
            // which this terminal is never told. Checkout checks everything
            // again and spends the code with the sale, so what is worked out
            // here only decides when to ask.
            //
            // The same rules as App\Services\Pos\DiscountLimitCheck; members of
            // the POS terminal component.
            approvalOpen: false,
            approvalCode: '',
            priceChangeApprovalOpen: false,
            priceChangeApprovalCode: '',
            priceChangeApprovalError: '',
            priceChangeApprovalBusy: false,
            priceChangeApprovalLine: null,
            priceChangeApprovalPrice: null,
            priceChangeApprovalIntent: 'apply_line',
            approvalError: '',
            approvalBusy: false,
            approvalReasons: [],
            approvalTrial: null,
            approvalApply: null,
            // The code accepted for this sale, kept in memory only: never in a
            // draft, a held sale or the outbox.
            discountApproval: null,

            // The lowest price a cashier may give on `line` alone; null when it
            // is not restricted (or is a bundle or an unlisted item). A quoted
            // line's price was approved with its quotation, so it is restricted
            // only once the cashier discounts it further (DiscountLimitCheck).
            lineLimit(line) {
                const limit = line.limit_price;
                if (! this.discountLimitsEnabled || line.bundle_id || line.is_unlisted) return null;
                if (line.quotation_item_id && this.lineDiscount(line) <= 0.0001) return null;
                return limit === null || limit === undefined || limit === '' ? null : Number(limit);
            },

            // Whether selling the line this way — as it is, or with `changes`
            // to its discount or price — goes below that. Only what the cashier
            // chose counts: a deal that is already lower asks for nothing.
            lineBelowLimit(line, changes = {}) {
                const limit = this.lineLimit({ ...line, ...changes });
                if (limit === null) return false;

                const trial = { ...line, ...changes };
                const listed = Number(line._base_price ?? line.price) || 0;
                const reduced = this.lineDiscount(trial) > 0.0001 || (Number(trial.price) || 0) < listed - 0.005;

                return reduced && this.lineNet(trial) + 0.01 < this.cents(limit * (Number(trial.quantity) || 0));
            },

            // What the governed goods on the bill have left to give, and how
            // much of the bill they are. `changes` as above, for one line.
            billRoom(lineKey = null, changes = {}) {
                let bill = 0, governed = 0, room = 0;

                for (const line of this.cart) {
                    const trial = line.key === lineKey ? { ...line, ...changes } : line;
                    const net = this.lineNet(trial);
                    bill += net;

                    const limit = this.lineLimit(line);
                    if (limit === null) continue;

                    governed += net;
                    room += Math.max(0, net - this.cents(limit * (Number(trial.quantity) || 0)));
                }

                return { bill, governed, room };
            },

            invoiceBeyondLimit(type = this.discountType, value = this.discountValue) {
                const { bill, governed, room } = this.billRoom();
                const discount = this.cents(this.lineDiscountAmount(this.netSubtotal, type, Number(value) || 0));
                if (discount <= 0.0001 || governed <= 0 || bill <= 0) return false;

                return this.cents(discount * Math.min(1, governed / bill)) > room + 0.01;
            },

            // The most a cashier may take off the bill on their own.
            get invoiceDiscountRoom() {
                const { bill, governed, room } = this.billRoom();
                return governed <= 0 || bill <= 0 ? null : Math.floor(room * bill / governed * 100) / 100;
            },

            lineLimitReason(line, changes = {}) {
                const trial = { ...line, ...changes };
                const each = this.lineNet(trial) / (Number(trial.quantity) || 1);
                return '“' + line.name + '” at ' + this.money(each) + ' — cashier limit ' + this.money(this.lineLimit(line));
            },

            invoiceLimitReason(type = this.discountType, value = this.discountValue) {
                const discount = this.cents(this.lineDiscountAmount(this.netSubtotal, type, Number(value) || 0));
                return 'Bill discount of ' + this.money(discount) + ' — cashiers may give ' + this.money(this.invoiceDiscountRoom ?? 0);
            },

            // Everything on the sale that takes a code, one line each.
            get approvalNeeds() {
                const needs = this.cart.filter((line) => this.lineBelowLimit(line)).map((line) => this.lineLimitReason(line));
                if (this.invoiceBeyondLimit()) needs.push(this.invoiceLimitReason());
                return needs;
            },

            get approvalRequired() {
                return this.approvalNeeds.length > 0;
            },

            // Under a discount control: what may be given without a code.
            discountLimitText(line) {
                const limit = this.lineLimit(line);
                if (limit === null) return '';

                const quantity = Number(line.quantity) || 1;
                const room = this.cents(Math.max(0, (Number(line.price) || 0) - this.lineDealDiscount(line) / quantity - limit));

                return room > 0
                    ? 'Up to ' + this.money(room) + ' off each without a password (not below ' + this.money(limit) + ').'
                    : 'Any further discount on this item needs an approval password or an authorization code.';
            },

            get invoiceLimitText() {
                const room = this.invoiceDiscountRoom;
                if (room === null) return '';
                return room > 0
                    ? 'Up to ' + this.money(room) + ' off the bill without a password.'
                    : 'Any discount on this bill needs an approval password or an authorization code.';
            },

            // ── The Max. Cashier Discount ───────────────────────────────────
            // Taken off as the item is rung up: the lot's `max_discount`, a
            // fixed amount off each unit that the server already keeps inside
            // the room down to the lot's limit (App\Services\CashierMaxDiscount).
            // The cashier may give less on their own; more is below the limit
            // and asks for an approval password or a code. Not on top of a
            // deal: the deal is the business's discount on it then.

            // The discount a new line starts with, from its lot.
            autoDiscount(product, lot) {
                const amount = this.cents(Number(lot?.max_discount) || 0);
                if (! this.discountLimitsEnabled || amount <= 0 || product?.deal) {
                    return { discount_type: null, discount_value: 0, _auto_discount: null };
                }
                return { discount_type: 'fixed', discount_value: amount, _auto_discount: amount };
            },

            // Whether the line still has the discount it was rung up with.
            hasAutoDiscount(line) {
                const auto = Number(line._auto_discount) || 0;
                return auto > 0 && line.discount_type === 'fixed' && Math.abs((Number(line.discount_value) || 0) - auto) < 0.005;
            },

            // Moving the line to another lot takes that lot's discount, unless
            // the cashier has changed it.
            followAutoDiscount(line, product, lot) {
                if (this.hasAutoDiscount(line)) Object.assign(line, this.autoDiscount(product, lot));
            },

            // A price changed by hand keeps the discount the line was rung up
            // with inside the room down to the limit, so lowering the price
            // does not, by itself, ask for a password.
            autoDiscountAt(line, price) {
                if (! this.hasAutoDiscount(line)) return {};
                const limit = this.lineLimit(line);
                const auto = Number(line._auto_discount);
                const amount = limit === null ? auto : Math.max(0, Math.min(auto, this.cents(price - limit)));
                return amount > 0
                    ? { discount_type: 'fixed', discount_value: amount, _auto_discount: amount }
                    : { discount_type: null, discount_value: 0, _auto_discount: null };
            },

            // ── Giving a discount ───────────────────────────────────────────
            // Each returns true when it was given at once, false when it waits
            // for a password or code (or is refused): nothing changes until then.

            applyLineDiscount(line, type, value) {
                const changes = { discount_type: type, discount_value: value };
                return this.withApproval(
                    this.lineBelowLimit(line, changes) ? this.lineLimitReason(line, changes) : null,
                    { lineKey: line.key, changes },
                    () => Object.assign(line, changes),
                );
            },

            applyLinePrice(line, price) {
                const override = Math.abs(price - Number(line._base_price ?? line.price)) >= 0.005;
                const changing = Math.abs(price - Number(line.price)) >= 0.005;
                if (override && changing && this.approvalNeeded?.pos_price_change && ! line._price_change_approved) {
                    this.beginPriceChangeApproval(line, price, 'apply_line');
                    return false;
                }

                const changes = {
                    price,
                    price_override: override,
                    // A new price replaces the quoted one: the line sells as any
                    // other price edit does (PosCheckoutService::quotedPrices()).
                    ...(override && line.quotation_item_id ? { quotation_item_id: null, quoted_price: null } : {}),
                    ...this.autoDiscountAt(line, price),
                };
                return this.withApproval(
                    this.lineBelowLimit(line, changes) ? this.lineLimitReason(line, changes) : null,
                    { lineKey: line.key, changes },
                    () => {
                        Object.assign(line, changes);
                        delete line._price_change_approved;
                    },
                );
            },

            beginPriceChangeApproval(line, price, intent = 'apply_line') {
                this.priceChangeApprovalLine = line;
                this.priceChangeApprovalPrice = price;
                this.priceChangeApprovalIntent = intent;
                this.priceChangeApprovalCode = '';
                this.priceChangeApprovalError = '';
                this.priceChangeApprovalOpen = true;
                this.$nextTick(() => this.$refs.priceChangeApprovalInput?.focus());
            },

            async submitPriceChangeApproval() {
                if (this.priceChangeApprovalBusy) return;
                const code = String(this.priceChangeApprovalCode ?? '').replace(/\D/g, '');
                if (code.length !== 4) {
                    this.priceChangeApprovalError = 'Enter the 4-digit Price Change approval password.';
                    return;
                }

                this.priceChangeApprovalBusy = true;
                try {
                    const result = await $wire.verifyPosPriceChangeApproval(code);
                    if (! this.priceChangeApprovalOpen) return;
                    if (! result?.ok) {
                        this.priceChangeApprovalError = (result?.errors ?? ['Invalid Price Change approval password.'])[0];
                        return;
                    }
                } catch (error) {
                    this.priceChangeApprovalError = 'Could not verify the password. Check the connection and try again.';
                    return;
                } finally {
                    this.priceChangeApprovalBusy = false;
                }

                const line = this.priceChangeApprovalLine;
                const price = this.priceChangeApprovalPrice;
                if (! line || ! Number.isFinite(Number(price))) {
                    this.closePriceChangeApproval();
                    return;
                }

                line.price_approval_password = code;
                line._price_change_approved = true;
                const intent = this.priceChangeApprovalIntent;
                this.closePriceChangeApproval(false);
                if (intent === 'open_dialog') {
                    this.openPriceChangeEditor(line, Number(price));
                } else {
                    this.applyLinePrice(line, Number(price));
                }
            },

            closePriceChangeApproval(clearPending = true) {
                this.priceChangeApprovalOpen = false;
                this.priceChangeApprovalBusy = false;
                this.priceChangeApprovalCode = '';
                this.priceChangeApprovalError = '';
                if (clearPending) {
                    if (this.priceChangeApprovalLine) delete this.priceChangeApprovalLine._price_change_approved;
                    this.priceChangeApprovalLine = null;
                    this.priceChangeApprovalPrice = null;
                }
            },

            applyInvoiceDiscount(type, value) {
                return this.withApproval(
                    this.invoiceBeyondLimit(type, value) ? this.invoiceLimitReason(type, value) : null,
                    { discountType: type, discountValue: value },
                    () => { this.discountType = type; this.discountValue = value; },
                );
            },

            withApproval(reason, trial, apply) {
                if (! reason) {
                    apply();
                    return true;
                }

                this.askApproval({ reasons: [reason], trial, apply });
                return false;
            },

            // ── Asking for the code ─────────────────────────────────────────

            // `trial` is the change being asked for, still not made; `apply`
            // makes it once the code has been accepted. Every change that goes
            // past the limit asks again — a password given once for one
            // discount never lets the next one through by itself, because the
            // person who gave it may no longer be at the till. The last code
            // accepted still goes with the sale (checkout re-checks the whole
            // bill against it).
            askApproval({ reasons = [], trial = null, apply = null } = {}) {
                this.approvalReasons = reasons;
                this.approvalTrial = trial;
                this.approvalApply = apply;
                this.approvalError = '';
                this.approvalCode = '';

                this.showApproval();
            },

            showApproval() {
                this.approvalOpen = true;
                // Not under a finger: that brings the device keyboard up over
                // the terminal's own keypad.
                if (! this.touchInput) this.$nextTick(() => this.$refs.approvalCodeInput?.focus());
            },

            closeApproval() {
                this.approvalOpen = false;
                this.approvalTrial = null;
                this.approvalApply = null;
                this.approvalCode = '';
                this.approvalError = '';
                this.approvalReasons = [];
            },

            // The sale as it would be, for the server to judge the code by.
            approvalPayload() {
                const trial = this.approvalTrial ?? {};
                const items = this.cartPayload();
                const index = trial.lineKey ? this.cart.findIndex((line) => line.key === trial.lineKey) : -1;
                let net = this.netSubtotal;

                if (index >= 0) {
                    const line = this.cart[index];
                    items[index] = { ...items[index], ...trial.changes };
                    net += this.lineNet({ ...line, ...trial.changes }) - this.lineNet(line);
                }

                const type = trial.discountType ?? this.discountType;
                const value = Number(trial.discountValue ?? this.discountValue) || 0;

                return {
                    items,
                    discount: this.cents(this.lineDiscountAmount(net, type, value)),
                    customer_id: this.customerId ? Number(this.customerId) : null,
                };
            },

            async submitApproval(held = null) {
                if (this.approvalBusy) return;

                const code = String(held ?? this.approvalCode ?? '').replace(/\D/g, '');
                if (! code) {
                    this.approvalError = 'Enter the password or code.';
                    return;
                }

                this.approvalBusy = true;
                this.approvalError = '';

                let result;
                try {
                    result = await $wire.authorizeDiscount(code, this.approvalPayload());
                } catch (e) {
                    result = { ok: false, message: navigator.onLine === false
                        ? 'There is no internet connection, and a code can only be checked online.'
                        : 'The server did not answer. Check the connection and try again.' };
                }

                this.approvalBusy = false;

                if (! result?.ok) {
                    this.approvalError = result?.message ?? 'That code was not accepted.';
                    this.approvalCode = '';
                    if (! this.approvalOpen) this.showApproval();
                    return;
                }

                // No hint: it turned out to need no code, so none is held.
                if (result.hint) this.discountApproval = { code, hint: result.hint, approver: result.approver ?? null };

                const apply = this.approvalApply;
                this.closeApproval();
                apply?.();
            },

            // The sale was about to be rung up: true when it has to wait for a
            // code first (and has asked for it). An exchange / fix may still be
            // covered by the code of the sale it replaces, which only the server
            // knows: it is asked first, and says so when it is not.
            heldForApproval() {
                if (! this.approvalRequired || this.discountApproval || this.amending) return false;

                this.askApproval({ reasons: this.approvalNeeds, apply: () => this.completeSale() });
                return true;
            },
