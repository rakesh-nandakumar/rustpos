/* Quotation line editor: one quick search / scan box, as on the POS and GRN
 * screens. PHP (QuotationService::save()) stays authoritative on save. */
(() => {
    if (window.VellixQuotationEditor) return;
    const key = value => String(value ?? '').trim().toLowerCase();
    const indexCatalogue = list => {
        window.VellixCatalog?.index(list);
        const byBarcode = new Map(), bySku = new Map(), byUnit = new Map();
        for (const product of list) {
            if (key(product.barcode) && !byBarcode.has(key(product.barcode))) byBarcode.set(key(product.barcode), product);
            if (key(product.sku) && !bySku.has(key(product.sku))) bySku.set(key(product.sku), product);
            for (const unit of product.codes || []) if (key(unit.code) && !byUnit.has(key(unit.code))) byUnit.set(key(unit.code), { product, factor: Number(unit.factor) || 1, unit: unit.unit || null });
        }
        return { list, byBarcode, bySku, byUnit };
    };
    // Same ranking as the POS: exact barcode, exact SKU, exact name, code prefix, name prefix, then substrings.
    const rankCatalogue = (list, q) => {
        if (window.VellixCatalog) return window.VellixCatalog.filter(list, { q });
        const query = key(q);
        if (!query) return list;
        const score = p => key(p.barcode) === query ? 0 : key(p.sku) === query ? 1 : key(p.name) === query ? 2
            : (key(p.barcode).startsWith(query) || key(p.sku).startsWith(query)) ? 3 : key(p.name).startsWith(query) ? 4
            : (key(p.barcode).includes(query) || key(p.sku).includes(query)) ? 5 : 6;
        return list.filter(p => [p.name, p.sku, p.barcode].some(v => key(v).includes(query))).sort((a, b) => score(a) - score(b));
    };
    const RESULT_LIMIT = 50;
    const round = (value, places) => Math.round(Number(value) * 10 ** places) / 10 ** places;
    const catalogues = new Map();

    window.VellixQuotationEditor = config => ({
        ...config,
        search: '', results: [], highlighted: 0, pickerOpen: false, searching: false,
        lookupError: '', scanNotice: '', meta: {}, sequence: 0, catalogueId: null,
        scanQueue: Promise.resolve(),
        init() {
            this.items ||= {};
            this.catalogueId = this.uid();
            this.loadCatalogue();
            this.hydrateProducts();
            this.$watch('items', () => this.hydrateProducts());
            // A new branch: its stock and prices, for the products already on the quotation.
            this.$watch(`$wire.${this.branchPath}`, () => { this.meta = {}; this.hydrateProducts(); });
            // A scan anywhere on the form adds the product: the page-wide listener
            // (filament.partials.scan-capture-script) hands it here.
            this.unregisterScan = window.VellixScan?.register(this.$root, code => { this.onScan(code); return true; }) ?? null;
        },
        destroy() { this.unregisterScan?.(); catalogues.delete(this.catalogueId); },

        // ── Rows ─────────────────────────────────────────────────────────
        rows() { return Object.entries(this.items || {}).map(([rowKey, line]) => ({ key: rowKey, line })); },
        uid() { return window.crypto?.randomUUID?.() || `qt-${Date.now()}-${++this.sequence}`; },
        addLine(line) { const rowKey = this.uid(); this.items = { ...this.items, [rowKey]: line }; return rowKey; },
        removeLine(rowKey) { const items = { ...this.items }; delete items[rowKey]; this.items = items; },
        addUnlisted() {
            if (!this.unlistedEnabled) return;
            const rowKey = this.addLine({ id: null, is_unlisted: true, product_id: null, product_name: '', unit_id: null, quantity: 1, unit_price: '' });
            this.$nextTick(() => this.$root.querySelector(`[data-name-for="${rowKey}"]`)?.focus());
        },
        isUnlisted(line) { return line.is_unlisted === true || line.is_unlisted === 1 || line.is_unlisted === '1' || line.is_unlisted === 'true'; },
        product(line) { return this.meta[line.product_id] || {}; },
        productName(line) { return this.product(line).name || line.product_name || 'Loading product…'; },
        lineTotal(line) { return round((Number(line.quantity) || 0) * (Number(line.unit_price) || 0), 2); },
        subtotal() { return round(this.rows().reduce((sum, row) => sum + this.lineTotal(row.line), 0), 2); },
        money(value) { return `${this.currency} ${Number(value || 0).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
        qty(value) { return Number(value || 0).toLocaleString('en-LK', { maximumFractionDigits: 4 }); },
        branchId() { return Number(this.$wire.$get(this.branchPath)) || null; },
        stockNote(line) {
            const product = this.product(line);
            if (this.isUnlisted(line) || product.stock === undefined) return '';
            const stock = Number(product.stock) || 0;
            if (stock <= 0) return 'Out of stock — the POS sale will take it below zero';
            return stock + 0.00001 < (Number(line.quantity) || 0) ? `Only ${this.qty(stock)} in stock — the rest will go below zero` : '';
        },

        // ── Products ─────────────────────────────────────────────────────
        catalogue() { return catalogues.get(this.catalogueId) || null; },
        async loadCatalogue() {
            this.searching = true;
            try {
                const products = await this.$wire.quotationCatalogue();
                catalogues.set(this.catalogueId, indexCatalogue(products || []));
                this.searching = false;
                if (this.pickerOpen) this.searchProducts();
            } catch {
                this.searching = false;
                this.lookupError = 'The product list could not be loaded. Reload the page.';
            }
        },
        // Names, stock and prices for the products on the quotation, as at its branch.
        async hydrateProducts() {
            const missing = [...new Set(this.rows().map(row => Number(row.line.product_id)).filter(id => id && !this.meta[id]))];
            if (!missing.length) return;
            try {
                for (const product of await this.$wire.quotationProducts(missing, this.branchId())) this.meta[product.id] = product;
            } catch { /* the names stay as saved; prices are checked on save */ }
        },
        async details(id) {
            try {
                const [product] = await this.$wire.quotationProducts([Number(id)], this.branchId());
                if (product) this.meta[product.id] = product;
                return product || null;
            } catch { this.lookupError = 'The product could not be loaded. Check the connection and try again.'; return null; }
        },
        // Adds the product, or one more of it (`step` for a carton's barcode).
        async addProduct(id, step = 1, unit = null) {
            this.lookupError = ''; this.scanNotice = '';
            if (!this.branchId()) { this.lookupError = 'Choose the branch first: prices and stock are the branch\'s.'; return; }
            const product = await this.details(id);
            if (!product) return;
            if (!product.is_active) { this.lookupError = `${product.name} is switched off and cannot be quoted.`; return; }
            const pack = unit ? ` (a ${unit} of ${this.qty(step)})` : '';
            const existing = this.rows().find(row => !this.isUnlisted(row.line) && Number(row.line.product_id) === Number(product.id));
            if (existing) {
                existing.line.quantity = round((Number(existing.line.quantity) || 0) + step, 4);
                this.items = { ...this.items };
                this.scanNotice = `${product.name}: ${this.qty(existing.line.quantity)} on row ${this.rows().findIndex(row => row.key === existing.key) + 1}${pack}.`;
            } else {
                const rowKey = this.addLine({ id: null, is_unlisted: false, product_id: product.id, product_name: null, unit_id: null, quantity: step, unit_price: product.price ?? '' });
                this.scanNotice = product.price === null
                    ? `${product.name} has no price on file at this branch: enter the quoted price.`
                    : `${product.name} added${pack}.`;
                if (product.price === null) this.$nextTick(() => this.$root.querySelector(`[data-price-for="${rowKey}"]`)?.focus());
            }
            this.search = ''; this.pickerOpen = false;
        },
        // The product with exactly this code: its barcode, else its SKU, else a carton's barcode.
        findCode(code) {
            const store = this.catalogue();
            const q = key(code);
            if (!store || !q) return null;
            const product = store.byBarcode.get(q) || store.bySku.get(q);
            return product ? { product, factor: 1, unit: null } : store.byUnit.get(q) || null;
        },
        onScan(code) {
            this.scanQueue = this.scanQueue.then(() => this.receiveScan(code)).catch(() => {});
            return this.scanQueue;
        },
        async receiveScan(code) {
            this.lookupError = ''; this.scanNotice = '';
            const match = this.findCode(code);
            if (match) return this.addProduct(match.product.id, match.factor, match.unit);
            let result;
            try { result = await this.$wire.quotationScan(String(code).trim()); } catch { this.lookupError = `"${code}" could not be looked up. Check the connection and scan it again.`; return; }
            if (!result?.ok) { this.lookupError = result?.message || `No product has the barcode or code "${code}".`; return; }
            return this.addProduct(result.product_id, Number(result.quantity) > 0 ? Number(result.quantity) : 1, result.unit);
        },
        searchProducts() {
            this.pickerOpen = true; this.lookupError = '';
            const store = this.catalogue();
            if (!store) { this.searching = true; this.results = []; return; }
            this.searching = false;
            const results = [];
            for (const product of rankCatalogue(store.list, this.search)) {
                results.push(product);
                if (results.length >= RESULT_LIMIT) break;
            }
            this.results = results; this.highlighted = 0;
        },
        // Enter: a typed or scanned code is the product with exactly that code,
        // as at the till; otherwise the highlighted suggestion.
        async chooseHighlighted() {
            const typed = this.search.trim();
            if (typed && this.findCode(typed)) { await this.onScan(typed); return; }
            if (!this.results.length && typed) this.searchProducts();
            const product = this.results[this.highlighted];
            if (product) await this.addProduct(product.id);
            else if (typed) await this.onScan(typed);
        },
    });
})();
