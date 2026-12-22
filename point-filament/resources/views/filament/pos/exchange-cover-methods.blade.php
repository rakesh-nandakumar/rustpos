            // ── Covering an exchange ─────────────────────────────────────
            // The replacement should come to at least what the returned goods
            // are worth. While it does not, the till says how much more has to
            // be bought, and paying the bill opens filament.pos.exchange-cover:
            // add more items (the default), or give the rest back in cash,
            // which needs approval (ApprovalPasswords::POS_EXCHANGE_CASH_BACK).
            // The server checks the amount and the password again at checkout.
            exchangeCoverOpen: false,
            exchangeCoverStep: 'items',
            exchangeCashCode: '',
            exchangeCashBusy: false,
            exchangeCashError: '',
            // The cash back approved: { key, amount, code, approver }. `key` is
            // the exchange it was given for. Never saved with the draft or a
            // held bill, so a bill that comes back asks again.
            exchangeCashApproval: null,

            // What still has to be bought to use up the return amount.
            get exchangeUncovered() {
                return this.exchange ? this.cents(Math.max(0, this.exchangeCredit - this.expectedInvoiceTotal)) : 0;
            },

            // The cash that goes back to the customer with this bill. An
            // approval stands for its amount or less: buying more is fine,
            // taking items off asks again.
            get exchangeCashBack() {
                const approval = this.exchangeCashApproval;
                if (! approval || ! this.cart.length || ! this.exchange || approval.key !== this.exchange.request_key) return 0;

                return this.exchangeUncovered <= approval.amount + 0.001 ? this.exchangeUncovered : 0;
            },

            // The replacement falls short and nobody has approved the cash.
            get exchangeShort() {
                return this.cart.length > 0 && this.exchangeUncovered > 0.001 && this.exchangeCashBack <= 0;
            },

            // How much of the return amount the bill uses up, for the bar.
            get exchangeCoveredPercent() {
                return this.exchangeCredit > 0
                    ? Math.min(100, Math.floor(100 * this.expectedInvoiceTotal / this.exchangeCredit))
                    : 0;
            },

            // The last line of an exchange bill's totals.
            get exchangeDueLabel() {
                if (this.exchangeCashBack > 0) return 'Cash to give back';

                return this.exchangeUncovered > 0.001 ? 'Still to buy' : 'Payable';
            },

            get exchangeDueAmount() {
                return this.exchangeUncovered > 0.001 ? this.exchangeUncovered : Math.max(0, this.expectedInvoiceTotal - this.exchangeCredit);
            },

            // Which way the money goes: 'out' when the customer still has to
            // buy, or the cashier has to hand cash back; 'in' when the
            // customer pays the excess; 'even' when nothing changes hands.
            get exchangeDueFlow() {
                if (this.exchangeUncovered > 0.001) return 'out';

                return this.exchangeDueAmount > 0.001 ? 'in' : 'even';
            },

            // The amount, signed: red and minus for out, green and plus for in.
            get exchangeDueText() {
                const sign = { out: '-', in: '+', even: '' }[this.exchangeDueFlow];

                return sign + this.money(this.exchangeDueAmount);
            },

            get exchangeDueClass() {
                return {
                    out: 'text-red-700 dark:text-red-400',
                    in: 'text-green-700 dark:text-green-400',
                    even: 'text-gray-700 dark:text-gray-200',
                }[this.exchangeDueFlow];
            },

            openExchangeCover(step = 'items', error = '') {
                this.exchangeCoverStep = step;
                this.exchangeCashCode = '';
                this.exchangeCashBusy = false;
                this.exchangeCashError = error;
                this.exchangeCoverOpen = true;
                if (step === 'cash') this.focusExchangeCash();
            },

            closeExchangeCover() {
                this.exchangeCoverOpen = false;
                this.exchangeCashCode = '';
                this.exchangeCashError = '';
            },

            // The default way out: back to the bill for more items.
            exchangeAddItems() {
                this.closeExchangeCover();
                this.checkoutOpen = false;
                if (this.keyboardMode) this.kbGoEntry?.();
                else this.focusSearchBar();
            },

            exchangeChooseCash() {
                this.exchangeCoverStep = 'cash';
                this.exchangeCashError = '';
                this.focusExchangeCash();
            },

            focusExchangeCash() {
                // Not under a finger: that brings the device keyboard up over
                // the terminal's own keypad.
                if (! this.touchInput) this.$nextTick(() => this.$refs.exchangeCashInput?.focus());
            },

            async approveExchangeCash() {
                if (this.exchangeCashBusy) return;

                const amount = this.exchangeUncovered;
                const key = this.exchange?.request_key;
                const code = String(this.exchangeCashCode ?? '').replace(/\D/g, '');
                let approver = null;

                if (this.approvalNeeded?.pos_exchange_cash_back) {
                    if (code.length !== 4) {
                        this.exchangeCashError = 'Enter the 4-digit approval password.';
                        return;
                    }

                    this.exchangeCashBusy = true;
                    this.exchangeCashError = '';

                    try {
                        const result = await $wire.verifyExchangeCashBack(code);
                        // Closed while the server was answering: not approved.
                        if (! this.exchangeCoverOpen) return;
                        if (! result?.ok) {
                            this.exchangeCashError = (result?.errors ?? ['That password was not accepted.'])[0];
                            this.exchangeCashCode = '';
                            return;
                        }
                        approver = result.approver ?? null;
                    } catch (_) {
                        this.exchangeCashError = 'Could not check the password. Check the connection and try again.';
                        return;
                    } finally {
                        this.exchangeCashBusy = false;
                        // The box was off while it checked, so it lost the cursor.
                        if (this.exchangeCashError) this.focusExchangeCash();
                    }
                }

                this.exchangeCashApproval = { key, amount, code: code || null, approver };
                this.closeExchangeCover();

                // On to payment, which has nothing to take and the cash to give.
                if (this.checkoutOpen) return;
                if (this.keyboardMode) this.kbOpenPay?.();
                else this.openCheckout();
            },

            // What checkout is told about it, beside the exchange itself.
            exchangeCashRequest() {
                return this.exchangeCashBack > 0
                    ? { cash_back: this.exchangeCashBack, cash_back_password: this.exchangeCashApproval.code }
                    : {};
            },
