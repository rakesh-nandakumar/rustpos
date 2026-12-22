<script>
    function returnDocument($wire, config) {
        return {
            @include('filament.pos.return-state')
            canCreateReturns: true,
            // The till's approval prompts are the till's: this page is the
            // Returns module itself, gated by isms_returns.create, so openReturn()
            // opens the return straight away (the page has no approval dialog).
            approvalNeeded: {},
            keyboardMode: true,
            walkinOnly: config.walkinOnly,
            customers: [],
            saleCompleteOpen: false,
            lastReceipt: null,
            activeSession: null,
            reconciliation: null,
            init() {
                this.openReturn();
                this.$watch('$wire.returnBranchId', () => this.retSwitchBasis('invoice'));
                this.$watch('retCustomerQuery', async (query) => {
                    if (!String(query || '').trim()) { this.customers = []; return; }
                    try {
                        const customers = await $wire.returnNamingCustomers(query);
                        if (this.retCustomerQuery === query) this.customers = customers;
                    } catch (_) { this.retError = 'Customer search failed. Please try again.'; }
                });
            },
            cents(value) { return Math.round((Number(value) || 0) * 100) / 100; },
            money(value) { return 'Rs. ' + (Number(value) || 0).toFixed(2); },
            formatQty(value) { return Number(value || 0).toLocaleString('en-LK', { maximumFractionDigits: 4 }); },
            applyReturnStock() {},
            @include('filament.pos.return-methods')
            closeReturn() {
                if (!this.retBusy) window.location.assign(config.indexUrl);
            },
        };
    }
</script>
