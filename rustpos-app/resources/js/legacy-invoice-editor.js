/* Legacy invoice desk: the products of a paper invoice from before the system,
 * keyed in the way the POS keyboard bill and the GRN are (one entry box that
 * scans or searches, a row per product, Enter along the row), with the line
 * discounts, the bill's discounts and what was already settled beside them.
 *
 * Every sum is done here as it is typed (calculate() is the same arithmetic as
 * App\Support\Invoice\LegacyInvoiceTotals, and tests/JavaScript/
 * legacy-invoice-editor.test.mjs holds the two together); PHP stays
 * authoritative when the invoice is saved. */
(() => {
    if (window.VellixLegacyInvoiceEditor) return;

    const values = value => Object.values(value || {});
    const key = value => String(value ?? '').trim().toLowerCase();
    const blank = value => value === null || value === undefined || String(value).trim() === '';
    const numeric = value => !blank(value) && Number.isFinite(Number(value));
    const amountOf = value => (numeric(value) && Number(value) > 0 ? Number(value) : 0);
    const shift = (value, places) => {
        const [coefficient, exponent = 0] = String(value).split('e');
        return Number(`${coefficient}e${Number(exponent) + places}`);
    };
    // Discard binary multiplication noise before applying decimal half-up, as PHP round() does.
    const round = (value, places = 2) => shift(Math.round(shift(Number(Number(value).toPrecision(15)), places)), -places);
    const quantityText = value => Number(value || 0).toLocaleString('en-LK', { maximumFractionDigits: 4 });
    const visible = el => !!el && !el.disabled && el.getClientRects().length > 0;
    const TYPES = ['fixed', 'percentage'];
    const RESULT_LIMIT = 50;

    // ── The sums ─────────────────────────────────────────────────────────
    // A line's discount is a percentage of quantity × price, or an amount off
    // EACH unit; never more than the line.
    const lineDiscount = (gross, quantity, type, value) => {
        if (!TYPES.includes(type) || value <= 0 || gross <= 0) return 0;
        const discount = type === 'percentage' ? gross * (value / 100) : value * quantity;
        return round(Math.min(Math.max(discount, 0), gross));
    };
    // Bill discounts come off what the lines leave, in the order given: a
    // percentage is a share of what is still left, an amount is taken as it is.
    // With no lines the entered total stands alone.
    const calculate = (lines, billDiscounts = [], lumpTotal = 0) => {
        const rows = [];
        let subtotal = 0, lineDiscountTotal = 0, afterLines = 0;
        for (const line of lines) {
            const quantity = amountOf(line.quantity);
            const gross = round(quantity * amountOf(line.unit_price));
            const type = TYPES.includes(line.discount_type) ? line.discount_type : (amountOf(line.discount_value) > 0 ? 'fixed' : null);
            const value = amountOf(line.discount_value);
            const discount = lineDiscount(gross, quantity, type, value);
            rows.push({
                gross_total: gross, discount_type: discount > 0 ? type : null, discount_value: discount > 0 ? round(value) : 0,
                discount_amount: discount, line_total: round(gross - discount),
            });
            subtotal += gross; lineDiscountTotal += discount; afterLines += gross - discount;
        }
        if (!rows.length) subtotal = afterLines = round(amountOf(lumpTotal));
        subtotal = round(subtotal);
        lineDiscountTotal = round(lineDiscountTotal);
        let remaining = round(afterLines), billTotal = 0;
        const bill = [];
        billDiscounts.forEach((discount, index) => {
            const type = TYPES.includes(discount.type) ? discount.type : null;
            const value = amountOf(discount.value);
            if (!type || value <= 0) return; // a row left empty
            let amount = type === 'percentage' ? round(remaining * value / 100) : round(value);
            amount = round(Math.min(amount, remaining));
            remaining = round(remaining - amount);
            billTotal += amount;
            bill.push({ index, label: String(discount.label || '').trim(), type, value: round(value), amount });
        });
        billTotal = round(billTotal);
        return {
            lines: rows, subtotal, line_discount_total: lineDiscountTotal, bill_discounts: bill, bill_discount_total: billTotal,
            discount: round(lineDiscountTotal + billTotal), net_total: Math.max(0, round(subtotal - lineDiscountTotal - billTotal)),
        };
    };

    // ── The product list, searched in the browser as at the POS and GRN ──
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
    // Exact barcode, exact SKU, exact name, code prefix, name prefix, then substrings.
    const rankCatalogue = (list, q) => {
        if (window.VellixCatalog) return window.VellixCatalog.filter(list, { q });
        const query = key(q);
        if (!query) return list;
        const score = p => key(p.barcode) === query ? 0 : key(p.sku) === query ? 1 : key(p.name) === query ? 2
            : (key(p.barcode).startsWith(query) || key(p.sku).startsWith(query)) ? 3 : key(p.name).startsWith(query) ? 4
            : (key(p.barcode).includes(query) || key(p.sku).includes(query)) ? 5 : 6;
        return list.filter(p => [p.name, p.sku, p.barcode].some(v => key(v).includes(query))).sort((a, b) => score(a) - score(b));
    };
    const catalogues = new Map();

    window.VellixLegacyInvoiceEditor = config => ({
        // items, billDiscounts, total, settled (entangled), branchPath, currency, canDiscount
        ...config,
        search: '', results: [], highlighted: 0, pickerOpen: false, searching: false, resultsStyle: '',
        lookupError: '', scanNotice: '', meta: {}, sequence: 0, catalogueId: null, scanQueue: Promise.resolve(),
        pendingQty: null, removedRows: [], activeKey: null, activeField: null, lastRowKey: null, cellStart: null,

        init() {
            this.items ||= {};
            if (!Array.isArray(this.billDiscounts)) this.billDiscounts = values(this.billDiscounts);
            this.catalogueId = this.uid();
            this.loadCatalogue();
            this.hydrateProducts();
            this.$watch('items', () => this.hydrateProducts());
            // A scan anywhere on the page adds the product: the page-wide listener
            // (filament.partials.scan-capture-script) hands it here.
            this.unregisterScan = window.VellixScan?.register(this.$root, code => { this.onScan(code); return true; }) ?? null;
        },
        destroy() { this.unregisterScan?.(); catalogues.delete(this.catalogueId); },
        uid() { return window.crypto?.randomUUID?.() || `li-${Date.now()}-${++this.sequence}`; },

        // ── Rows ─────────────────────────────────────────────────────────
        rows() { return Object.entries(this.items || {}).map(([rowKey, line]) => ({ key: rowKey, line })); },
        addLine(line) { const rowKey = this.uid(); this.items = { ...this.items, [rowKey]: line }; return rowKey; },
        removeRow(rowKey, field = 'quantity') {
            const rows = this.rows();
            const index = rows.findIndex(row => row.key === rowKey);
            if (index < 0) return;
            this.removedRows.push({ ...rows[index].line });
            const items = { ...this.items };
            delete items[rowKey];
            this.items = items;
            this.lookupError = '';
            this.scanNotice = `${this.productName(rows[index].line)} removed. Ctrl+Z brings it back.`;
            const next = rows[index + 1] ?? rows[index - 1];
            if (next) this.kbFocusCell(next.key, field); else this.kbFocusSearch();
        },
        undoRemove() {
            const line = this.removedRows.pop();
            if (!line) return;
            const rowKey = this.addLine(line);
            this.scanNotice = `${this.productName(line)} is back.`;
            this.kbFocusCell(rowKey, 'quantity');
        },
        calc() { return calculate(this.rows().map(row => row.line), this.canDiscount ? this.billList() : [], this.total); },
        billList() { return Array.isArray(this.billDiscounts) ? this.billDiscounts : values(this.billDiscounts); },
        units() { return this.rows().reduce((sum, row) => sum + amountOf(row.line.quantity), 0); },
        money(value) { return `${this.currency} ${Number(value || 0).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
        num(value) { return Number(value || 0).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        qty(value) { return quantityText(value); },
        // A box that takes an amount: digits and one point, nothing else; Enter goes on to the entry box.
        amountKeys(event) {
            const ctrl = event.ctrlKey || event.metaKey;
            if (event.key === 'Enter' && !ctrl && !event.altKey) { event.preventDefault(); if (!event.repeat) this.kbFocusSearch(); return; }
            if (event.key === 'Escape') { event.preventDefault(); this.kbFocusSearch(); return; }
            if (event.key.length !== 1 || ctrl || event.altKey) return;
            if (!/[\d.]/.test(event.key) || (event.key === '.' && String(event.target.value).includes('.') && event.target.selectionStart === event.target.selectionEnd)) event.preventDefault();
        },
        branchId() { return Number(this.$wire.$get(this.branchPath)) || null; },
        // What a line comes to, worked out on its own (the same sum calc() does for the whole bill).
        linePart(line) { return calculate([line]).lines[0]; },
        // The nicest short form of a discount, for the row's foot: "10%" or "20.00 each".
        discountCaption(line) {
            const part = this.linePart(line);
            if (!part.discount_amount) return '';
            return (part.discount_type === 'percentage' ? `${quantityText(part.discount_value)}%` : `${quantityText(part.discount_value)} each`) + ` = −${this.money(part.discount_amount)}`;
        },
        // The Rs./% switch beside a line's discount, and beside a bill discount's.
        toggleLineType(line) { line.discount_type = line.discount_type === 'percentage' ? 'fixed' : 'percentage'; },
        toggleBillType(discount) { discount.type = discount.type === 'percentage' ? 'fixed' : 'percentage'; },
        // A number typed into a discount that has no kind yet is an amount off each unit.
        discountTyped(line) { if (!line.discount_type && !blank(line.discount_value)) line.discount_type = 'fixed'; },
        blankPrice(line) { return blank(line.unit_price); },
        // Why a row cannot be saved as it stands; empty when it can.
        rowIssue(line) {
            if (!(amountOf(line.quantity) > 0)) return 'Enter the quantity.';
            if (blank(line.unit_price)) return 'Enter the price from the paper invoice.';
            if (!numeric(line.unit_price) || Number(line.unit_price) < 0) return 'The price must be zero or more.';
            const value = amountOf(line.discount_value);
            if (line.discount_type === 'percentage' && value > 100) return 'A discount cannot be more than 100%.';
            if (line.discount_type !== 'percentage' && value > amountOf(line.unit_price) + 0.0001) return 'The discount off each unit is more than the price.';
            return '';
        },
        billIssue(index) {
            const discount = this.billList()[index];
            if (!discount || amountOf(discount.value) <= 0) return '';
            if (discount.type === 'percentage' && amountOf(discount.value) > 100) return 'A discount cannot be more than 100%.';
            const applied = this.calc().bill_discounts.find(entry => entry.index === index);
            if (applied && discount.type !== 'percentage' && amountOf(discount.value) > applied.amount + 0.001) return `Only ${this.money(applied.amount)} is left to take off.`;
            return '';
        },
        billAmount(index) { return this.calc().bill_discounts.find(entry => entry.index === index)?.amount ?? 0; },
        problems() {
            const rowProblems = this.rows().filter(row => this.rowIssue(row.line)).length;
            const billProblems = this.canDiscount ? this.billList().filter((_, index) => this.billIssue(index)).length : 0;
            const settled = amountOf(this.settled) > this.calc().net_total + 0.001 ? 1 : 0;
            return rowProblems + billProblems + settled;
        },
        balance() { return Math.max(0, round(this.calc().net_total - amountOf(this.settled))); },
        settledIssue() { return amountOf(this.settled) > this.calc().net_total + 0.001 ? `More than the invoice comes to (${this.money(this.calc().net_total)}).` : ''; },

        // ── Products ─────────────────────────────────────────────────────
        product(line) { return this.meta[line.product_id] || {}; },
        productName(line) { return this.product(line).name || line.product_name || 'Loading product…'; },
        catalogue() { return catalogues.get(this.catalogueId) || null; },
        async loadCatalogue() {
            this.searching = true;
            try {
                const products = await this.$wire.legacyCatalogue();
                catalogues.set(this.catalogueId, indexCatalogue(products || []));
                this.searching = false;
                if (this.pickerOpen) this.searchProducts();
            } catch {
                this.searching = false;
                this.lookupError = 'The product list could not be loaded. Reload the page.';
            }
        },
        // Names, units and the branch's current price, for the products on the invoice.
        async hydrateProducts() {
            const missing = [...new Set(this.rows().map(row => Number(row.line.product_id)).filter(id => id && !this.meta[id]))];
            if (!missing.length) return;
            const branch = this.branchId();
            try {
                for (const product of await this.$wire.legacyProducts(missing, branch)) this.meta[product.id] = { ...product, branch };
            } catch { /* the names stay as loading; the server checks every row on save */ }
        },
        // One round trip the first time a product goes on the invoice; after that its price is already here.
        async details(id) {
            const branch = this.branchId();
            const known = this.meta[id];
            if (known && known.branch === branch) return known;
            try {
                const [product] = await this.$wire.legacyProducts([Number(id)], branch);
                if (product) this.meta[product.id] = { ...product, branch };
                return product ? this.meta[product.id] : null;
            } catch { this.lookupError = 'The product could not be loaded. Check the connection and try again.'; return null; }
        },
        // Adds the product, or one more of it (`step` is a carton's size). A new
        // row takes the cursor into its quantity, or its price when none is known.
        async addProduct(id, step = 1, unit = null, quiet = false) {
            this.lookupError = ''; this.scanNotice = '';
            const product = await this.details(id);
            if (!product) return;
            if (!product.is_active) { this.lookupError = `${product.name} is switched off and cannot be put on an invoice.`; return; }
            const count = round(step * (this.pendingQty ?? 1), 4);
            this.pendingQty = null;
            const pack = unit ? ` (a ${unit} of ${quantityText(step)})` : '';
            const existing = this.rows().find(row => Number(row.line.product_id) === Number(product.id));
            // Whoever picked the product already emptied the entry box. If the next code is being typed by now, leave the cursor there.
            const typingNext = this.search.trim() !== '';
            if (existing) {
                existing.line.quantity = round((Number(existing.line.quantity) || 0) + count, 4);
                this.items = { ...this.items };
                this.lastRowKey = existing.key;
                this.scanNotice = `${product.name}: ${quantityText(existing.line.quantity)} on row ${this.rows().findIndex(row => row.key === existing.key) + 1}${pack}.`;
                if (!quiet && !typingNext) this.kbFocusSearch();
                return;
            }
            const rowKey = this.addLine({ product_id: product.id, quantity: count, unit_price: product.price ?? '', discount_type: null, discount_value: '' });
            this.lastRowKey = rowKey;
            this.scanNotice = product.price === null || product.price === undefined
                ? `${product.name} added${pack}: enter the price from the paper invoice.`
                : `${product.name} added${pack}.`;
            if (!quiet && !typingNext) this.kbFocusCell(rowKey, product.price === null || product.price === undefined ? 'unit_price' : 'quantity');
        },
        // A product picked from the list or the keyboard: the box empties at once, and picks are
        // handled one after another, in the order they were made.
        pick(id, step = 1, unit = null) {
            this.search = ''; this.pickerOpen = false;
            return this.enqueue(() => this.addProduct(id, step, unit));
        },
        enqueue(task) {
            this.scanQueue = this.scanQueue.then(task).catch(() => {});
            return this.scanQueue;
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
            return this.enqueue(() => this.receiveScan(code));
        },
        async receiveScan(code) {
            this.lookupError = ''; this.scanNotice = '';
            const match = this.findCode(code);
            if (match) return this.addProduct(match.product.id, match.factor, match.unit);
            let result;
            try { result = await this.$wire.legacyScan(String(code).trim()); } catch { this.lookupError = `"${code}" could not be looked up. Check the connection and scan it again.`; return; }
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
            this.placeResults();
        },
        // The suggestions open above or below the entry box, wherever there is room.
        placeResults() {
            const box = this.$refs.entryBox;
            if (!box) return;
            const rect = box.getBoundingClientRect();
            const below = window.innerHeight - rect.bottom;
            const above = below < 240 && rect.top > below;
            const room = Math.max(160, Math.min(320, (above ? rect.top : below) - 12));
            const width = Math.min(Math.max(rect.width, 320), 640);
            const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
            this.resultsStyle = (above ? `bottom: ${window.innerHeight - rect.top + 4}px;` : `top: ${rect.bottom + 4}px;`)
                + ` left: ${left}px; width: ${width}px; max-height: ${room}px;`;
        },
        // Enter in the entry box: a typed or scanned code is the product with exactly
        // that code, as at the till; otherwise the highlighted suggestion.
        async chooseHighlighted() {
            const typed = this.search.trim();
            if (!typed) return;
            if (this.findCode(typed)) { this.search = ''; this.pickerOpen = false; await this.onScan(typed); return; }
            if (!this.results.length) this.searchProducts();
            const product = this.results[this.highlighted];
            // A code nobody has stays in the box, so a slip of the finger can be put right.
            if (product) await this.pick(product.id);
            else await this.onScan(typed);
        },
        idleText() {
            const count = this.rows().length;
            if (this.pendingQty !== null) return '';
            return count ? `${count} ${count === 1 ? 'line' : 'lines'} on this invoice.` : 'Ready — scan the first item, or type its name or code.';
        },

        // ── The keyboard ─────────────────────────────────────────────────
        cellOrder() { return this.canDiscount ? ['quantity', 'unit_price', 'discount'] : ['quantity', 'unit_price']; },
        kbRow(rowKey) { return this.$root.querySelector(`[data-kb-row="${CSS.escape(String(rowKey))}"]`); },
        kbCell(rowKey, field) { return this.kbRow(rowKey)?.querySelector(`[data-kb-field="${field}"]`) || null; },
        kbFocus(find, tries = 6) {
            const focusNow = el => {
                el.focus();
                try { el.select?.(); } catch { /* not a text field */ }
                el.scrollIntoView?.({ block: 'nearest' });
            };
            const attempt = left => {
                const el = find();
                if (visible(el)) focusNow(el);
                else if (left > 0) requestAnimationFrame(() => attempt(left - 1));
            };
            // A box that is already on the page takes the cursor at once, so what is typed
            // straight after the key lands in it; one still being drawn (a new row) is waited for.
            const ready = find();
            if (visible(ready)) focusNow(ready);
            else this.$nextTick(() => attempt(tries));
        },
        kbFocusCell(rowKey, field) { this.kbFocus(() => this.kbCell(rowKey, field)); },
        kbFocusSearch() { this.kbFocus(() => this.$refs.productSearch); },
        kbLastKey() { return this.items[this.lastRowKey] ? this.lastRowKey : this.rows().at(-1)?.key ?? null; },
        // The cell under the cursor lights its row and column; what it holds now is what Esc goes back to.
        kbFocusIn(event) {
            const el = event.target;
            const field = el?.dataset?.kbField;
            const rowKey = el?.closest?.('[data-kb-row]')?.dataset.kbRow;
            if (!field || !rowKey || !this.items[rowKey]) { this.activeKey = null; this.activeField = null; this.cellStart = null; return; }
            this.activeKey = rowKey; this.activeField = field; this.lastRowKey = rowKey;
            this.cellStart = { key: rowKey, field, value: this.cellValue(rowKey, field) };
            if (this.pickerOpen) this.pickerOpen = false;
        },
        cellValue(rowKey, field) { const line = this.items[rowKey]; return line ? line[field === 'discount' ? 'discount_value' : field] : undefined; },
        untouched(rowKey, field) { return !this.cellStart || this.cellStart.key !== rowKey || this.cellStart.field !== field || String(this.cellStart.value ?? '') === String(this.cellValue(rowKey, field) ?? ''); },
        // Along a row, and from its last cell back to the entry box.
        kbStep(rowKey, field, direction) {
            const order = this.cellOrder();
            const next = order[order.indexOf(field) + direction];
            if (next) this.kbFocusCell(rowKey, next);
            else if (direction > 0) this.kbFocusSearch();
        },
        kbMoveRow(rowKey, field, delta) {
            const rows = this.rows();
            const index = rows.findIndex(row => row.key === rowKey) + delta;
            if (index >= rows.length) this.kbFocusSearch();
            else this.kbFocusCell(rows[Math.max(0, index)].key, field);
        },
        // Every key inside the grid.
        kbKeydown(event) {
            if (event.defaultPrevented) return;
            const el = event.target;
            if (el?.closest?.('[data-ld-bill-row]')) return this.kbBillKeys(event);
            const field = el?.dataset?.kbField;
            const rowKey = el?.closest?.('[data-kb-row]')?.dataset.kbRow;
            if (!field || !rowKey || !this.items[rowKey]) return;
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            if (event.key === '%' && this.canDiscount && !ctrl) {
                // % on a row: a percentage discount on this line, straight into its amount.
                event.preventDefault();
                this.items[rowKey].discount_type = 'percentage';
                this.kbFocusCell(rowKey, 'discount');
                return;
            }
            if (event.key.length === 1 && !ctrl && !event.altKey && !/[\d.]/.test(event.key)) { event.preventDefault(); return; }
            if (event.key.length === 1 && !ctrl && !event.altKey && event.key === '.' && String(el.value).includes('.') && el.selectionStart === el.selectionEnd) { event.preventDefault(); return; }
            if (ctrl && !event.shiftKey && (event.key === 'z' || event.key === 'Z') && this.untouched(rowKey, field) && this.removedRows.length) { event.preventDefault(); this.undoRemove(); return; }
            switch (event.key) {
                case 'Enter':
                    event.preventDefault();
                    if (event.repeat) return;
                    if (ctrl) { this.kbFocusSearch(); return; }
                    this.kbStep(rowKey, field, event.shiftKey ? -1 : 1);
                    return;
                case 'ArrowDown': case 'ArrowUp':
                    if (!plain) return;
                    event.preventDefault();
                    this.kbMoveRow(rowKey, field, event.key === 'ArrowDown' ? 1 : -1);
                    return;
                case 'ArrowRight': case 'ArrowLeft':
                    if (!plain) return;
                    event.preventDefault();
                    this.kbStep(rowKey, field, event.key === 'ArrowRight' ? 1 : -1);
                    return;
                case 'Escape':
                    event.preventDefault();
                    // A value typed over: put back. Otherwise, out of the row.
                    if (!this.untouched(rowKey, field)) {
                        this.items[rowKey][field === 'discount' ? 'discount_value' : field] = this.cellStart.value;
                        this.$nextTick(() => { try { el.select(); } catch { /* gone */ } });
                        return;
                    }
                    this.kbFocusSearch();
                    return;
                case 'Delete':
                    if (!ctrl || event.shiftKey) return;
                    event.preventDefault();
                    this.removeRow(rowKey, field);
                    return;
            }
        },
        // The entry box: what is scanned or typed goes onto the invoice. "6*" makes the
        // next item six of it, + and - on an empty box add or take one from the row last
        // worked on, ↑ goes up into the rows, Ctrl+Z brings back the row last removed.
        kbEntryKeys(event) {
            const el = event.target;
            const typed = String(el?.value ?? '').trim();
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            const shown = this.pickerOpen && typed !== '';
            if (event.key === '*' && !ctrl && !event.altKey) {
                if (/^\d{1,5}(\.\d{1,4})?$/.test(typed) && Number(typed) > 0) {
                    event.preventDefault();
                    this.pendingQty = round(Number(typed), 4);
                    this.search = ''; if (el) el.value = '';
                    this.pickerOpen = false; this.lookupError = ''; this.scanNotice = '';
                }
                return;
            }
            if ((event.key === '+' || event.key === '-') && !ctrl && !event.altKey && !typed) {
                event.preventDefault();
                const rowKey = this.kbLastKey();
                const line = rowKey && this.items[rowKey];
                if (!line) return;
                const next = round((Number(line.quantity) || 0) + (event.key === '+' ? 1 : -1), 4);
                if (next <= 0) { this.lookupError = `${this.productName(line)}: there is only ${quantityText(line.quantity)}. Ctrl+Del removes the row.`; return; }
                line.quantity = next; this.lookupError = '';
                this.scanNotice = `${this.productName(line)}: ${quantityText(next)} on row ${this.rows().findIndex(row => row.key === rowKey) + 1}.`;
                return;
            }
            switch (event.key) {
                case 'Enter':
                    if (event.ctrlKey || event.metaKey || event.altKey) return;
                    event.preventDefault();
                    if (event.repeat) return;
                    if (typed) this.chooseHighlighted();
                    else this.scanNotice = this.rows().length ? 'Ctrl+S saves the invoice. F6 adds a bill discount, F8 goes to what was already paid.' : 'Scan or type the first item.';
                    return;
                case 'ArrowDown':
                    if (!plain) return;
                    event.preventDefault();
                    if (shown) this.highlighted = Math.min(this.highlighted + 1, this.results.length - 1);
                    return;
                case 'ArrowUp':
                    if (!plain) return;
                    event.preventDefault();
                    if (shown) { this.highlighted = Math.max(0, this.highlighted - 1); return; }
                    if (this.kbLastKey()) { this.pickerOpen = false; this.kbFocusCell(this.rows().at(-1).key, 'quantity'); }
                    return;
                case 'Escape':
                    event.preventDefault();
                    if (typed) { this.search = ''; if (el) el.value = ''; this.pickerOpen = false; }
                    else if (this.pendingQty !== null) this.pendingQty = null;
                    else { this.pickerOpen = false; this.lookupError = ''; }
                    return;
                case 'z': case 'Z':
                    if (!ctrl || event.shiftKey || typed || !this.removedRows.length) return;
                    event.preventDefault();
                    this.undoRemove();
            }
        },

        // ── The bill's discounts ─────────────────────────────────────────
        // A short row each (an amount, what for); Enter on the last box starts the
        // next, Enter on one left empty finishes. In the amount, % switches between
        // a percentage and rupees; Ctrl+Del removes a row; Alt+↑ ↓ moves one, since
        // each comes off what the ones above it leave.
        addBill() {
            if (!this.canDiscount) return;
            const list = this.billList();
            const last = list.at(-1);
            if (!last || amountOf(last.value) > 0 || String(last.label || '').trim()) {
                this.billDiscounts = [...list, { label: '', type: 'fixed', value: '' }];
            }
            this.kbFocusBill(this.billList().length - 1, 'value');
        },
        removeBill(index) {
            this.billDiscounts = this.billList().filter((_, position) => position !== index);
        },
        moveBill(index, direction) {
            const list = [...this.billList()];
            const target = index + direction;
            if (target < 0 || target >= list.length) return;
            [list[index], list[target]] = [list[target], list[index]];
            this.billDiscounts = list;
        },
        kbFocusBill(index, step) {
            this.kbFocus(() => {
                const row = this.$root.querySelectorAll('[data-ld-bill-row]')[index < 0 ? this.billList().length - 1 : index];
                return row?.querySelector(`[data-ld-step="${step}"]`) ?? null;
            });
        },
        kbBillKeys(event) {
            const el = event.target;
            const row = el.closest('[data-ld-bill-row]');
            const index = Number(row.dataset.ldIndex);
            const step = el.dataset.ldStep;
            const discount = this.billList()[index];
            if (!discount || !step) return;
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            if (event.key === '%' && step === 'value' && !ctrl) { event.preventDefault(); discount.type = discount.type === 'percentage' ? 'fixed' : 'percentage'; return; }
            if (step === 'value' && event.key.length === 1 && !ctrl && !event.altKey && !/[\d.]/.test(event.key)) { event.preventDefault(); return; }
            if (event.key === 'Escape') { event.preventDefault(); this.kbFocusSearch(); return; }
            if (event.key === 'Delete' && ctrl && !event.shiftKey) {
                event.preventDefault();
                this.removeBill(index);
                if (this.billList().length) this.kbFocusBill(Math.min(index, this.billList().length - 1), 'value'); else this.kbFocusSearch();
                return;
            }
            if (event.altKey && !event.ctrlKey && !event.metaKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
                event.preventDefault();
                const direction = event.key === 'ArrowDown' ? 1 : -1;
                this.moveBill(index, direction);
                this.kbFocusBill(Math.max(0, Math.min(this.billList().length - 1, index + direction)), step);
                return;
            }
            if (event.key !== 'Enter' || ctrl || event.altKey) return;
            event.preventDefault();
            if (event.repeat) return;
            const last = index === this.billList().length - 1;
            if (step === 'value' && !event.shiftKey) { this.kbFocusBill(index, 'label'); return; }
            if (step === 'label' && event.shiftKey) { this.kbFocusBill(index, 'value'); return; }
            if (!last) { this.kbFocusBill(index + 1, 'value'); return; }
            // The last one: filled in starts the next; left empty, it is dropped and the entry box has the cursor.
            if (amountOf(discount.value) > 0) this.addBill();
            else { this.removeBill(index); this.kbFocusSearch(); }
        },

        // Anywhere on the page: the function keys, and Enter in the invoice's own
        // boxes on to the next one rather than saving the invoice half filled in.
        kbPageKeydown(event) {
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            if (plain && /^F\d{1,2}$/.test(event.key)) {
                if (event.key === 'F2') { event.preventDefault(); this.kbFocusSearch(); } else if (event.key === 'F6' && this.canDiscount) { event.preventDefault(); this.addBill(); } else if (event.key === 'F8') {
                    event.preventDefault();
                    this.kbFocus(() => this.$refs.settled);
                }
                return;
            }
            const el = event.target;
            const form = this.$root.closest('form');
            if (event.key !== 'Enter' || !plain || event.defaultPrevented || !form || el?.tagName !== 'INPUT' || !form.contains(el)) return;
            if (this.$root.contains(el) || el.closest('.fi-select-input') || ['checkbox', 'radio', 'submit', 'button'].includes(el.type)) return;
            event.preventDefault();
            const fields = [...form.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), textarea')]
                .filter(field => visible(field) && !field.readOnly && !field.closest('.fi-select-input-dropdown') && !this.$root.contains(field));
            const next = fields[fields.indexOf(el) + 1];
            if (!next) this.kbFocusSearch();
            else { next.focus(); try { next.select?.(); } catch { /* not a text field */ } }
        },
    });
    window.VellixLegacyInvoiceEditor.calculate = calculate;
})();
