            openReturn() {
                if (! this.canTakeReturns) {
                    new FilamentNotification()
                        .title('Not allowed')
                        .body('You do not have permission to take returns.')
                        .warning()
                        .send();

                    return;
                }

                // No prompt unless the business uses approval passwords, and never
                // for whoever manages them (ApprovalPasswords::asks()).
                if (! this.approvalNeeded?.pos_return) {
                    this.openReturnPanel();
                    return;
                }

                // Ask for Return approval before opening returns
                this.returnApprovalOpen = true;
                this.returnApprovalCode = '';
                this.returnApprovalError = '';
                this.$nextTick(() => this.$refs.returnApprovalInput?.focus());
            },

            closeReturnApproval() {
                this.returnApprovalOpen = false;
                this.returnApprovalCode = '';
                this.returnApprovalError = '';
            },

            async submitReturnApproval() {
                if (this.returnApprovalBusy) return;

                const code = String(this.returnApprovalCode ?? '').trim();
                if (code === '') {
                    this.returnApprovalError = 'Enter the Return approval password.';
                    return;
                }

                this.returnApprovalBusy = true;
                this.returnApprovalError = '';

                try {
                    const result = await $wire.verifyReturnApproval(code);
                    if (! result?.ok) {
                        this.returnApprovalError = (result?.errors ?? ['Invalid password.'])[0];
                        this.returnApprovalBusy = false;
                        return;
                    }

                    // Password verified - open the return panel
                    this.returnApprovalOpen = false;
                    this.returnApprovalCode = '';
                    this.returnApprovalError = '';
                    this.returnApprovalBusy = false;

                    this.openReturnPanel();
                } catch (_) {
                    this.returnApprovalError = 'Could not verify the password. Check the connection and try again.';
                    this.returnApprovalBusy = false;
                }
            },

            openReturnPanel() {
                this.retOpen = true;
                this.kbReturnDone = null;
                this.retConfirmOpen = false;
                this.retError = '';
                this.retDone = null;
                this.retSale = null;
                this.retQty = {};
                this.retCustomerQuery = '';
                this.retCode = '';
                // Always on the receipt box, waiting for a scan: the sale to
                // take back is the one on the receipt the customer brings, not
                // whichever bill happens to be on the screen.
                this.retSwitchBasis('invoice');
            },

            // The return slip, printed the way every receipt is: its own
            // window and the browser's print dialog (the page prints itself
            // on load, and closes once the dialog is done — ?popup).
            retPrint(paper = 'thermal80') {
                const url = (this.retDone ?? this.kbReturnDone)?.print_url?.[paper];
                if (! url) return;

                const wide = paper !== 'thermal80';
                const popup = url + (url.includes('?') ? '&' : '?') + 'popup=1';
                let win = null;
                try {
                    win = window.open(popup, 'vellix-pos-print', wide ? 'width=900,height=1000' : 'width=420,height=760');
                } catch (e) {
                    win = null;
                }
                if (! win) window.open(url, '_blank', 'noopener');

                if (typeof this.kbAfterPrint === 'function') this.kbAfterPrint();
            },

            // Where the panel's controls are looked up. Alpine resolves $root
            // from the element a handler ran on, so a method run from a
            // control an x-if has just taken away (the receipt box, once its
            // sale is found) has none: the document stands in. There is only
            // ever one return panel on a page.
            retScope() {
                return this.$root ?? document;
            },

            closeReturn() {
                if (this.retBusy) return;
                this.retOpen = false;
                this.retLookupVersion++;
                this.retSearchVersion++;
                this.retProductVersion++;
                this.retConfirmOpen = false;
                this.retError = '';
                this.retCustomerQuery = '';
                // Back to scanning: the till's product search bar takes the
                // keyboard (the Returns menu's page has none).
                if (typeof this.focusSearchBar === 'function') this.focusSearchBar();
            },

            // ── Keys inside the panel ─────────────────────────────────────
            // Enter (either one) walks the form in order, so a return can be
            // taken without the mouse: quantities → reason → note → add back to
            // stock → why not (when unticked) → how the value goes back →
            // confirm. ↑ ↓ step between the quantities; ↑ ↓ ◂ ▸ change the
            // refund choice. Space ticks the stock box as in any form.
            retFieldOrder() {
                const fields = ['return-reason', 'return-note', 'return-addback', 'return-stock-reason', 'return-method'];

                return fields
                    .map((name) => this.retScope().querySelector('[data-kb="' + name + '"]'))
                    .filter((el) => el && el.getClientRects().length > 0 && ! el.disabled);
            },

            retNextField(event) {
                const fields = this.retFieldOrder();
                const at = fields.indexOf(event.target);
                const next = at >= 0 ? fields[at + 1] : fields[0];

                if (next) {
                    (next.matches('[data-kb="return-method"]') ? this.retMethodButton() ?? next : next).focus();
                } else {
                    this.openReturnConfirm();
                }
            },

            retFieldKeys(event) {
                if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || event.isComposing) return;
                event.preventDefault();
                if (event.repeat) return;
                this.retNextField(event);
            },

            // The refund choice the keyboard is on: the selected one.
            retMethodButton() {
                return this.retScope().querySelector('[data-kb="return-method"] [data-ret-method="' + this.retMethod + '"]')
                    ?? this.retScope().querySelector('[data-kb="return-method"] [data-ret-method]');
            },

            retMethodKeys(event) {
                const list = this.retMethods.map((method) => method.code);
                if (! list.length) return;

                if (['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp'].includes(event.key)) {
                    event.preventDefault();
                    const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : -1;
                    const at = Math.max(0, list.indexOf(this.retMethod));
                    this.retMethod = list[(at + step + list.length) % list.length];
                    this.$nextTick(() => this.retMethodButton()?.focus());
                    return;
                }

                if (event.key === 'Enter' && ! event.ctrlKey && ! event.metaKey && ! event.altKey) {
                    event.preventDefault();
                    if (event.repeat) return;
                    const code = event.target?.closest?.('[data-ret-method]')?.dataset.retMethod;
                    if (code) this.retMethod = code;
                    this.openReturnConfirm();
                }
            },

            retQuantityKeys(event) {
                if (event.key === 'Enter') {
                    if (event.ctrlKey || event.metaKey || event.altKey) return;
                    event.preventDefault();
                    if (! event.repeat) this.retNextQuantity(event);
                    return;
                }

                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    const inputs = [...this.retScope().querySelectorAll('[data-kb="return-quantity"]:not(:disabled)')];
                    const to = inputs[inputs.indexOf(event.target) + (event.key === 'ArrowDown' ? 1 : -1)];
                    to?.focus();
                    to?.select?.();
                }
            },

            // Back to the code box, keeping the panel open: one customer can
            // bring two receipts.
            retBack() {
                if (this.retBusy) return;
                this.retSale = null;
                this.retConfirmOpen = false;
                this.retQty = {};
                this.retCode = '';
                this.retError = '';
                this.retCustomerQuery = '';
                this.retLookupVersion++;
                this.retLoading = false;
                this.retFocusLookup();
            },

            retFocusLookup() {
                this.$nextTick(() => this.retScope().querySelector(
                    this.retBasis === 'invoice' ? '[data-kb="return-code"]' : '[data-kb="return-search"]'
                )?.focus());
            },

            retDialogKeys(event) {
                if (this.retConfirmOpen) return;
                if (event.altKey && ['1', '2', '3'].includes(event.key)) {
                    event.preventDefault();
                    event.stopPropagation();
                    this.retSwitchBasis({1: 'invoice', 2: 'product', 3: 'customer'}[event.key]);
                }
                if (event.ctrlKey && event.key === 'Enter') {
                    event.preventDefault();
                    event.stopPropagation();
                    this.openReturnConfirm();
                }
            },

            retNextQuantity(event) {
                const inputs = [...this.retScope().querySelectorAll('[data-kb="return-quantity"]:not(:disabled)')];
                const next = inputs[inputs.indexOf(event.target) + 1];
                if (next) {
                    next.focus();
                    next.select?.();
                    return;
                }
                (this.retFieldOrder()[0] ?? null)?.focus();
            },

            retSwitchBasis(basis) {
                if (this.retBusy) return;
                this.retBasis = basis;
                this.retLookupVersion++;
                this.retSearchVersion++;
                this.retProductVersion++;
                this.retLoading = false;
                this.retSale = null;
                this.retDone = null;
                this.retQty = {};
                this.retConfirmOpen = false;
                this.retError = '';
                this.retCode = '';
                this.retLookupQuery = '';
                this.retLookupCustomerId = null;
                this.retProductId = null;
                this.retProductMatches = [];
                this.retRemoteCustomers = null;
                this.retCustomerSearchLoading = false;
                this.retCustomerSearchDone = false;
                this.retFrom = '';
                this.retUntil = '';
                this.retInvoices = [];
                this.retInvoiceId = '';
                this.retSearchDone = false;
                this.retMatchIndex = 0;
                this.retFocusLookup();
            },

            get retLookupMatches() {
                if (this.retBasis === 'product') return this.retProductMatches;
                const query = this.retLookupQuery.trim().toLowerCase();
                if (! query || this.retLookupCustomerId) return [];
                if (this.retRemoteCustomers !== null) return this.retRemoteCustomers;
                return (this.customers ?? []).filter((customer) =>
                    `${customer.business_name} ${customer.phone ?? ''} ${customer.id}`.toLowerCase().includes(query)
                ).slice(0, 12);
            },

            retLookupInput() {
                this.retLookupCustomerId = null;
                this.retProductId = null;
                this.retMatchIndex = 0;
                this.retInvoices = [];
                this.retInvoiceId = '';
                this.retSearchDone = false;
                this.retError = '';
                this.retSearchVersion++;
                this.retLookupVersion++;
                this.retLoading = false;
                this.retProductVersion++;
                this.retProductMatches = [];
                this.retRemoteCustomers = null;
                this.retCustomerSearchLoading = false;
                this.retCustomerSearchDone = false;
            },

            async retLookupChanged() {
                if (this.retSale || this.retProductId || this.retLookupCustomerId) return;
                const version = ++this.retProductVersion;
                const query = this.retLookupQuery.trim();
                if (! query) return;
                const isCustomerSearch = this.retBasis === 'customer';
                if (isCustomerSearch) {
                    this.retCustomerSearchLoading = true;
                    this.retCustomerSearchDone = false;
                }
                try {
                    const matches = ! isCustomerSearch
                        ? await $wire.returnProducts(query)
                        : await $wire.returnCustomers(query);
                    if (version !== this.retProductVersion || ! this.retOpen) return;
                    if (isCustomerSearch) {
                        this.retRemoteCustomers = matches;
                        this.retCustomerSearchLoading = false;
                        this.retCustomerSearchDone = true;
                    } else {
                        this.retProductMatches = matches;
                    }
                } catch (_) {
                    if (version === this.retProductVersion) {
                        this.retCustomerSearchLoading = false;
                        this.retCustomerSearchDone = isCustomerSearch;
                        this.retError = 'Could not search. Try again.';
                    }
                }
            },

            retLookupKeys(event) {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    const count = this.retLookupMatches.length;
                    if (count) this.retMatchIndex = (this.retMatchIndex + (event.key === 'ArrowDown' ? 1 : -1) + count) % count;
                } else if (event.key === 'Enter') {
                    event.preventDefault();
                    const match = this.retLookupMatches[this.retMatchIndex];
                    if (match) this.retPickLookup(match);
                    else if (this.retBasis === 'product') this.retOnScan(this.retLookupQuery);
                    else this.retSearchInvoices();
                }
            },

            retPickLookup(match) {
                this.retProductVersion++;
                if (this.retBasis === 'product') this.retProductId = match.id;
                else this.retLookupCustomerId = match.id;
                this.retLookupQuery = match.business_name ?? match.name;
                this.retProductMatches = [];
                return this.retSearchInvoices();
            },

            async retSearchInvoices(focusResults = true) {
                const version = ++this.retSearchVersion;
                this.retInvoices = [];
                this.retInvoiceId = '';
                this.retSearchDone = false;
                this.retError = '';
                if (! (this.retBasis === 'product' ? this.retProductId : this.retLookupCustomerId)) return;
                this.retLoading = true;
                try {
                    const result = await $wire.returnSearch({
                        basis: this.retBasis,
                        product_id: this.retProductId,
                        customer_id: this.retLookupCustomerId,
                        from: this.retFrom || null,
                        until: this.retUntil || null,
                    });
                    if (version !== this.retSearchVersion || ! this.retOpen) return;
                    this.retLoading = false;
                    if (! result?.ok) {
                        this.retError = (result?.errors ?? ['Could not find invoices.']).join(' ');
                        return;
                    }
                    this.retSearchDone = true;
                    this.retInvoices = result.invoices;
                    this.retInvoiceId = String(this.retInvoices[0]?.id ?? '');
                    if (focusResults && this.retInvoices.length === 1) await this.retChooseInvoice();
                    else if (focusResults && this.retInvoices.length) this.$nextTick(() => this.retScope().querySelector('[data-kb="return-invoices"]')?.focus());
                } catch (_) {
                    if (version !== this.retSearchVersion) return;
                    this.retLoading = false;
                    this.retError = 'Could not find invoices. Check the connection and try again.';
                }
            },

            retChooseInvoice() {
                const invoice = this.retInvoices.find((row) => String(row.id) === String(this.retInvoiceId));
                if (! invoice) return;
                this.retCode = invoice.code;
                return this.returnLookup();
            },

            async returnLookup() {
                if (this.retBusy) return;
                const code = String(this.retCode ?? '').trim();

                if (code === '') {
                    this.retError = 'Scan the receipt or type the invoice number.';

                    return;
                }

                this.retLoading = true;
                this.retError = '';
                const version = ++this.retLookupVersion;

                let result;
                try {
                    result = await $wire.returnLookup(code);
                } catch (_) {
                    if (version !== this.retLookupVersion) return;
                    this.retLoading = false;
                    this.retError = 'Could not look the sale up. Check the connection and try again.';

                    return;
                }

                if (version !== this.retLookupVersion || ! this.retOpen) return;
                this.retLoading = false;

                if (! result?.ok) {
                    this.retError = (result?.errors ?? ['That sale could not be found.']).join(' ');

                    return;
                }

                this.applyReturnSale(result);
            },

            // A scan while the panel is open is the receipt being presented —
            // wherever the cursor happens to be (see the scan handlers).
            async retOnScan(code) {
                if (this.retBusy) return;
                code = String(code ?? '').trim();
                if (this.retBasis === 'product' && ! this.retSale && ! this.retDone) {
                    this.retLookupQuery = code;
                    this.retLookupInput();
                    const search = this.retLookupChanged();
                    const version = this.retProductVersion;
                    await search;
                    if (version !== this.retProductVersion || ! this.retOpen || this.retBasis !== 'product') return;
                    const exact = this.retProductMatches.find((product) => product.scan_code === code || product.barcode === code || product.sku === code);
                    if (exact) await this.retPickLookup(exact);
                    else if (! this.retError) this.retError = 'No sold product matches this code. Check the code or search by name.';
                    return;
                }
                this.retSwitchBasis('invoice');
                this.retCode = code;

                if (this.retDone) {
                    this.retDone = null;
                    this.retSale = null;
                    this.retQty = {};
                }

                this.retConfirmOpen = false;
                return this.returnLookup();
            },

            applyReturnSale(result) {
                this.retRequestKey = null;
                this.retSale = result.sale;
                this.retReasons = result.reasons ?? this.retReasons;
                this.retDone = null;
                this.retError = '';
                this.retReason = this.retReason || this.retReasons[0]?.code || '';
                this.retAddBack = true;
                this.retNote = '';
                this.retStockReason = '';
                this.$nextTick(() => {
                    const first = this.retScope().querySelector('[data-kb="return-quantity"]:not(:disabled)');
                    first?.focus();
                    first?.select?.();
                });

                // Start every line at what is still returnable on it — what was
                // bought on this invoice less what earlier returns already took
                // back. The cashier can cut any line down from there.
                const next = {};
                for (const line of this.retSale?.lines ?? []) {
                    if (Number(line.returnable) > 0) next[line.invoice_item_id] = String(line.returnable);
                }
                this.retQty = next;

                // At the till every return opens on Refund With Exchange (the
                // shop's default). Elsewhere: the refund the sale can actually
                // take — cash where it is accepted, and never a credit note the
                // server would refuse (a walk-in sale, or notes switched off).
                const offered = (this.retSale.refunds ?? []).map((r) => r.code);
                if (this.retExchangeEnabled) {
                    this.retMethod = 'exchange';
                } else if (! offered.includes(this.retMethod)) {
                    this.retMethod = offered.includes('cash') ? 'cash' : (offered[0] ?? '');
                }
            },

            // The ways the value can go back, in the order they are offered:
            // the exchange first at the till, then the sale's own refunds.
            get retMethods() {
                const refunds = this.retSale?.refunds ?? [];

                return this.retExchangeEnabled
                    ? [{ code: 'exchange', name: 'Refund with exchange', is_exchange: true }, ...refunds]
                    : refunds;
            },

            get retIsExchange() {
                return this.retExchangeEnabled && this.retMethod === 'exchange';
            },

            // What returning `quantity` of a line is worth: that share of what
            // the line was actually paid — every discount off, VAT in — as
            // ReturnableSale::lineAmount() works it out on the server.
            retLineAmount(line, quantity) {
                const sold = Number(line.quantity) || 0;
                if (sold <= 0 || ! (quantity > 0)) return 0;
                const paid = line.paid_total !== undefined && line.paid_total !== null
                    ? Number(line.paid_total) || 0
                    : sold * (Number(line.unit_price) || 0);

                return this.cents(paid * quantity / sold);
            },

            get canTakeReturns() {
                return !! this.canCreateReturns;
            },

            retLineQty(line) {
                const raw = String(this.retQty[line.invoice_item_id] ?? '').trim();
                const qty = Number(raw);

                if (raw === '' || ! Number.isFinite(qty) || qty <= 0) return 0;

                return Math.min(qty, Number(line.returnable) || 0);
            },

            retLineTotal(line) {
                return this.retLineAmount(line, this.retLineQty(line));
            },

            retSetQty(line, value) {
                const raw = String(value ?? '').replace(/[^\d.]/g, '');
                this.retQty = { ...this.retQty, [line.invoice_item_id]: raw };
                this.retError = '';
            },

            retAll() {
                const next = {};
                for (const line of this.retSale?.lines ?? []) {
                    if (Number(line.returnable) > 0) next[line.invoice_item_id] = String(line.returnable);
                }
                this.retQty = next;
                this.retError = '';
            },

            retClear() {
                this.retQty = {};
                this.retError = '';
            },

            get retLinesToReturn() {
                return (this.retSale?.lines ?? [])
                    .map((line) => ({ line, quantity: this.retLineQty(line) }))
                    .filter((entry) => entry.quantity > 0);
            },

            get retTotal() {
                return this.cents(this.retLinesToReturn
                    .reduce((sum, entry) => sum + this.retLineAmount(entry.line, entry.quantity), 0));
            },

            // What can actually go back: the sale only ever refunds what it
            // collected, less what earlier returns already gave back. The
            // server caps it the same way — this is so the till says the
            // number before the customer is promised it.
            get retRefund() {
                return this.cents(Math.min(this.retTotal, Number(this.retSale?.refundable) || 0));
            },

            get retMethodLabel() {
                const name = this.retMethods.find((method) => method.code === this.retMethod)?.name ?? this.retMethod;
                const machine = this.retMethod === 'card' && this.chosenCardMachineId ? this.cardMachineName(this.chosenCardMachineId) : '';

                return machine ? name + ' · ' + machine : name;
            },

            get retReasonRow() {
                return (this.retReasons ?? []).find((reason) => reason.code === this.retReason) ?? null;
            },

            get retReasonNeedsNote() {
                return !! this.retReasonRow?.requires_note;
            },

            get retReasonIsDamage() {
                return !! this.retReasonRow?.triggers_damage;
            },

            get retCustomerMatches() {
                const q = String(this.retCustomerQuery ?? '').trim().toLowerCase();
                if (q === '') return [];

                return (this.customers || [])
                    .filter((c) => (String(c.business_name ?? '') + ' ' + String(c.phone ?? '') + ' ' + String(c.nic ?? ''))
                        .toLowerCase().includes(q))
                    .slice(0, 8);
            },

            get retBlocker() {
                if (! this.retSale) return '';
                if (! this.retLinesToReturn.length) return 'Say how much of each line is coming back.';
                if (! this.retMethod) return 'Choose how the money goes back.';
                if (this.retMethod === 'card' && this.cardMachines.length && ! this.chosenCardMachineId) {
                    return 'Choose the card machine the refund goes back through.';
                }
                if (this.retReasonNeedsNote && String(this.retNote ?? '').trim() === '') {
                    return 'This reason needs a note saying what it is.';
                }
                if (! this.retReason) return 'Choose why the goods are coming back.';
                if (! this.retReasonIsDamage && ! this.retAddBack && ! this.retStockReason.trim()) {
                    return 'Explain why the goods are not being added back to stock.';
                }

                return '';
            },

            // Naming a walk-in sale. The server writes the name onto the sale
            // itself, so it comes back with a fresh set of refund choices —
            // the credit note among them.
            async retNameCustomer(customerId) {
                if (! this.retSale) return;

                this.retLoading = true;
                this.retError = '';

                let result;
                try {
                    result = await $wire.nameSaleCustomer(this.retSale.invoice_id, Number(customerId));
                } catch (_) {
                    this.retLoading = false;
                    this.retError = 'Could not name the customer. Check the connection and try again.';

                    return;
                }

                this.retLoading = false;

                if (! result?.ok) {
                    this.retError = (result?.errors ?? ['Could not name the customer.']).join(' ');

                    return;
                }

                // Keep what has been typed in: only the sale's own details and
                // its refund choices have changed.
                const quantities = this.retQty;
                const reason = this.retReason;
                const note = this.retNote;
                const addBack = this.retAddBack;
                const stockReason = this.retStockReason;
                const method = this.retMethod;
                this.applyReturnSale(result);
                if (this.retMethods.some((option) => option.code === method)) this.retMethod = method;
                this.retQty = quantities;
                this.retReason = reason;
                this.retNote = note;
                this.retAddBack = addBack;
                this.retStockReason = stockReason;
                this.retCustomerQuery = '';
            },

            // Hand the "Refund" button over to a separate confirmation:
            // the money only goes back when the cashier confirms in the
            // confirm modal.
            openReturnConfirm() {
                if (this.retBusy || ! this.retSale) return;
                if (this.retBlocker) {
                    this.retError = this.retBlocker;
                    return;
                }
                this.retError = '';
                this.retConfirmOpen = true;
                // The confirm button has the keyboard: Enter confirms, Esc goes back.
                this.$nextTick(() => setTimeout(() => this.retScope().querySelector('[data-kb="return-confirm"]')?.focus(), 0));
            },

            // Esc / Cancel in the confirmation: back to the refund choice.
            closeReturnConfirm() {
                this.retConfirmOpen = false;
                this.$nextTick(() => this.retMethodButton()?.focus());
            },

            // Done with a refund: the panel closes and the bill's search bar
            // takes the keyboard again.
            retFinish() {
                this.closeReturn();
            },

            get retNoReturnable() {
                const lines = this.retSale?.lines ?? [];
                return lines.length > 0 && lines.every((line) => (Number(line.returnable) || 0) <= 0);
            },

            // The staged exchange, as checkout and Hold send it back to the
            // server (PosExchange::rules()).
            retExchangeRequest() {
                return {
                    request_key: this.retRequestKey ??= (globalThis.crypto?.randomUUID?.() ?? `exchange-${Date.now()}-${Math.random().toString(16).slice(2)}`),
                    invoice_id: this.retSale.invoice_id,
                    lines: this.retLinesToReturn.map((entry) => ({
                        invoice_item_id: entry.line.invoice_item_id,
                        quantity: entry.quantity,
                    })),
                    reason_code: this.retReason || null,
                    note: String(this.retNote ?? '').trim() || null,
                    add_back_to_stock: ! this.retReasonIsDamage && !! this.retAddBack,
                    in_return_box: ! this.retReasonIsDamage && ! this.retAddBack,
                    stock_reason: ! this.retReasonIsDamage && ! this.retAddBack ? this.retStockReason.trim() : null,
                };
            },

            // Refund With Exchange: nothing is booked here. The server checks
            // and values the return (quoteExchange), and the till puts it on
            // the bill (stageExchange()); paying the bill books both together.
            async confirmExchange() {
                this.retBusy = true;
                this.retError = '';

                let result;
                try {
                    result = await $wire.quoteExchange(this.retExchangeRequest());
                } catch (_) {
                    this.retBusy = false;
                    this.retError = 'Could not check the exchange. Check the connection and try again.';

                    return;
                }

                this.retBusy = false;

                if (! result?.ok) {
                    this.retError = (result?.errors ?? ['Could not take the exchange.']).join(' ');

                    return;
                }

                this.retRequestKey = null;
                this.retConfirmOpen = false;
                this.stageExchange(result.exchange);
            },

            async confirmReturn() {
                if (this.retBusy || ! this.retSale) return;
                if (this.retBlocker) {
                    this.retError = this.retBlocker;
                    return;
                }

                if (this.retIsExchange) return this.confirmExchange();

                this.retBusy = true;
                this.retError = '';

                let result;
                try {
                    result = await $wire.createReturn({
                        request_key: this.retRequestKey ??= (globalThis.crypto?.randomUUID?.() ?? `return-${Date.now()}-${Math.random().toString(16).slice(2)}`),
                        invoice_id: this.retSale.invoice_id,
                        lines: this.retLinesToReturn.map((entry) => ({
                            invoice_item_id: entry.line.invoice_item_id,
                            quantity: entry.quantity,
                        })),
                        refund_method: this.retMethod,
                        // A card refund goes back through a card machine (CardMachineService).
                        card_machine_id: this.retMethod === 'card' ? this.chosenCardMachineId : null,
                        reason_code: this.retReason || null,
                        note: String(this.retNote ?? '').trim() || null,
                        add_back_to_stock: ! this.retReasonIsDamage && !! this.retAddBack,
                        in_return_box: ! this.retReasonIsDamage && ! this.retAddBack,
                        stock_reason: ! this.retAddBack ? this.retStockReason.trim() : null,
                    });
                } catch (_) {
                    this.retBusy = false;
                    this.retError = 'Could not take the return. Check the connection and try again.';

                    return;
                }

                this.retBusy = false;

                if (! result?.ok) {
                    this.retError = (result?.errors ?? ['Could not take the return.']).join(' ');

                    return;
                }

                this.retDone = result;
                this.retRequestKey = null;
                this.retQty = {};
                this.retConfirmOpen = false;
                // What the sale has left to give back, for a second return off
                // the same receipt.
                this.retSale = result.sale ?? this.retSale;

                // A cash refund has just left this drawer.
                if (result.reconciliation) {
                    this.reconciliation = result.reconciliation;

                    if (this.activeSession) {
                        this.activeSession = {
                            ...this.activeSession,
                            expected_cash: result.reconciliation.expected_balance,
                        };
                    }
                }

                this.applyReturnStock(result.stock_quantities ?? []);

                // Keyboard billing: the dialog is finished with, and the
                // right-hand panel shows the return like a finished sale.
                // Elsewhere Enter (or Esc) on the done screen closes it and
                // goes back to scanning.
                if (this.keyboardMode && typeof this.kbShowReturnDone === 'function') this.kbShowReturnDone(result);
                else this.$nextTick(() => this.retScope().querySelector('[data-kb="return-done"]')?.focus());

                new FilamentNotification()
                    .title('Return ' + result.return_number)
                    .body(this.money(result.refund_amount) + ' refunded by ' + result.refund_method
                        + (result.credit_note ? ' · ' + result.credit_note : ''))
                    .success()
                    .send();
            },
