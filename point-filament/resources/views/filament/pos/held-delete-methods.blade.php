            // ── Deleting a held sale ─────────────────────────────────────
            // Throwing a held bill away for good takes an Administrator's
            // approval password where the business uses them
            // (ApprovalPasswords::POS_HELD_SALE_DELETE). The server checks it
            // again in discardHeldSale(); this only asks. The password is
            // never kept: it goes with the one request.
            heldDeleteOpen: false,
            heldDeleteSale: null,
            heldDeleteCode: '',
            heldDeleteBusy: false,
            heldDeleteError: '',

            // Everything that deletes a held sale comes through here: straight
            // away where no password is asked for, else the password dialog.
            async discard(sale) {
                if (! sale) return false;

                if (this.approvalNeeded?.pos_held_sale_delete) {
                    this.openHeldDelete(sale);
                    return false;
                }

                const result = await $wire.discardHeldSale(sale.id);
                if (! result?.ok) return false;

                this.heldSales = this.heldSales.filter((s) => s.id !== sale.id);

                return true;
            },

            openHeldDelete(sale) {
                this.heldDeleteSale = sale;
                this.heldDeleteCode = '';
                this.heldDeleteBusy = false;
                this.heldDeleteError = '';
                this.heldDeleteOpen = true;
                this.focusHeldDelete();
            },

            closeHeldDelete() {
                this.heldDeleteOpen = false;
                this.heldDeleteSale = null;
                this.heldDeleteCode = '';
                this.heldDeleteError = '';
            },

            focusHeldDelete() {
                // Not under a finger: that brings the device keyboard up over
                // the terminal's own keypad.
                if (! this.touchInput) this.$nextTick(() => this.$refs.heldDeleteInput?.focus());
            },

            async submitHeldDelete() {
                if (this.heldDeleteBusy) return;

                const sale = this.heldDeleteSale;
                const code = String(this.heldDeleteCode ?? '').replace(/\D/g, '');
                if (! sale) return;

                if (code.length !== 4) {
                    this.heldDeleteError = 'Enter the 4-digit Administrator password.';
                    return;
                }

                this.heldDeleteBusy = true;
                this.heldDeleteError = '';

                try {
                    const result = await $wire.discardHeldSale(sale.id, code);
                    // Closed while the server was answering: nothing to show.
                    if (! this.heldDeleteOpen) return;

                    if (! result?.ok) {
                        this.heldDeleteError = (result?.errors ?? ['That password was not accepted.'])[0];
                        this.heldDeleteCode = '';
                        return;
                    }

                    this.heldSales = this.heldSales.filter((s) => s.id !== sale.id);
                    this.kbHeldIndex = Math.max(0, Math.min(this.kbHeldIndex, this.heldSales.length - 1));
                    this.closeHeldDelete();
                } catch (_) {
                    this.heldDeleteError = 'Could not check the password. Check the connection and try again.';
                } finally {
                    this.heldDeleteBusy = false;
                    // The box was off while it checked, so it lost the cursor.
                    if (this.heldDeleteOpen && this.heldDeleteError) this.focusHeldDelete();
                }
            },

