/* Stock-transfer line editor: fast search/scan and one row per product. */
(() => {
    if (window.VellixStockTransferEditor) return;
    const key = value => String(value ?? '').trim().toLowerCase();

    window.VellixStockTransferEditor = config => ({
        ...config,
        search: '', results: [], highlighted: 0, pickerOpen: false, searching: false,
        lookupError: '', scanNotice: '', catalogueRows: [], meta: {}, catalogueId: null,
        scanQueue: Promise.resolve(),

        init() {
            this.items ||= {};
            this.catalogueId = this.uid();
            this.loadCatalogue();
            this.hydrateProducts();
            this.$watch('items', () => this.hydrateProducts());
            this.$watch(`$wire.${this.fromBranchPath}`, () => {
                this.meta = {};
                this.loadCatalogue();
                this.hydrateProducts();
            });
            this.unregisterScan = window.VellixScan?.register(this.$root, code => {
                this.onScan(code);
                return true;
            }) ?? null;
        },
        destroy() { this.unregisterScan?.(); },
        uid() { return window.crypto?.randomUUID?.() || `trf-${Date.now()}-${Math.random()}`; },
        rows() { return Object.entries(this.items || {}).map(([rowKey, line]) => ({ key: rowKey, line })); },
        addLine(line) { const rowKey = this.uid(); this.items = { ...this.items, [rowKey]: line }; return rowKey; },
        removeLine(rowKey) { const items = { ...this.items }; delete items[rowKey]; this.items = items; },
        product(line) { return this.meta[line.product_id] || {}; },
        qty(value) { return Number(value || 0).toLocaleString('en-LK', { maximumFractionDigits: 4 }); },
        fromBranchId() { return Number(this.$wire.$get(this.fromBranchPath)) || null; },
        isInwardExternal() {
            const direction = this.$wire.$get(this.fromBranchPath.replace(/from_branch_id$/, 'direction'));
            const type = this.$wire.$get(this.fromBranchPath.replace(/from_branch_id$/, 'transfer_type'));
            return direction === 'inward' && type === 'external';
        },
        isInwardExternalPath() { return this.isInwardExternal(); },

        async loadCatalogue() {
            this.searching = true;
            try {
                this.catalogueRows = await this.$wire.stockTransferCatalogue(this.isInwardExternal() ? null : this.fromBranchId());
            } catch {
                this.lookupError = 'The product list could not be loaded. Reload the page.';
            } finally {
                this.searching = false;
                if (this.pickerOpen) this.searchProducts();
            }
        },
        rank(list) {
            const query = key(this.search);
            if (!query) return list;
            return list.filter(product => [product.name, product.sku, product.barcode].some(value => key(value).includes(query)))
                .sort((a, b) => {
                    const score = product => key(product.barcode) === query ? 0 : key(product.sku) === query ? 1
                        : key(product.name) === query ? 2 : key(product.name).startsWith(query) ? 3 : 4;
                    return score(a) - score(b);
                });
        },
        async hydrateProducts() {
            const ids = [...new Set(this.rows().map(row => Number(row.line.product_id)).filter(Boolean))];
            if (!ids.length) return;
            try {
                for (const product of await this.$wire.stockTransferProducts(ids, this.isInwardExternal() ? null : this.fromBranchId())) {
                    this.meta[product.id] = product;
                }
            } catch { /* The row stays visible and server validation remains authoritative. */ }
        },
        async addProduct(id, step = 1) {
            this.lookupError = ''; this.scanNotice = '';
            if (!this.fromBranchId() && !this.isInwardExternal()) { this.lookupError = 'Choose the source branch first.'; return; }
            let product;
            try {
                [product] = await this.$wire.stockTransferProducts([Number(id)], this.isInwardExternal() ? null : this.fromBranchId());
            } catch {
                this.lookupError = 'The product could not be loaded. Check the connection and try again.';
                return;
            }
            if (!product) return;

            const existing = this.rows().find(row => Number(row.line.product_id) === Number(product.id));
            if (existing) {
                existing.line.quantity = (Number(existing.line.quantity) || 0) + step;
                this.items = { ...this.items };
                this.scanNotice = `${product.name}: quantity ${this.qty(existing.line.quantity)}.`;
            } else {
                const line = {
                    product_id: product.id,
                    stock_batch_id: product.serial_tracked ? null : (product.lots[0]?.id || null),
                    serial_ids: [],
                    quantity: step,
                };
                const rowKey = this.addLine(line);
                this.meta[product.id] = product;
                this.scanNotice = `${product.name} added.`;
                this.$nextTick(() => this.$root.querySelector(`[data-quantity-for="${rowKey}"]`)?.focus());
            }
            this.search = ''; this.pickerOpen = false;
        },
        findCode(code) {
            const query = key(code);
            if (!query) return null;
            for (const product of this.catalogueRows) {
                if ([product.barcode, product.sku].some(value => key(value) === query)) return product;
                if ((product.codes || []).some(value => key(value.code) === query)) {
                    const pack = product.codes.find(value => key(value.code) === query);
                    return { ...product, factor: Number(pack.factor) || 1 };
                }
            }
            return null;
        },
        onScan(code) {
            this.scanQueue = this.scanQueue.then(() => this.receiveScan(code)).catch(() => {});
            return this.scanQueue;
        },
        async receiveScan(code) {
            const match = this.findCode(code);
            if (match) return this.addProduct(match.id, match.factor || 1);
            try {
                const result = await this.$wire.stockTransferScan(String(code).trim(), this.isInwardExternal() ? null : this.fromBranchId());
                if (!result?.ok) { this.lookupError = result?.message || `No product has the barcode or code "${code}".`; return; }
                await this.addProduct(result.product_id, Number(result.quantity) > 0 ? Number(result.quantity) : 1);
            } catch {
                this.lookupError = `"${code}" could not be looked up. Check the connection and scan it again.`;
            }
        },
        searchProducts() {
            this.pickerOpen = true; this.lookupError = '';
            this.results = this.rank(this.catalogueRows).slice(0, 50);
            this.highlighted = 0;
        },
        async chooseHighlighted() {
            const typed = this.search.trim();
            const exact = typed ? this.findCode(typed) : null;
            if (exact) { await this.onScan(typed); return; }
            if (!this.results.length) this.searchProducts();
            const product = this.results[this.highlighted];
            if (product) await this.addProduct(product.id);
            else if (typed) await this.onScan(typed);
        },
    });
})();
