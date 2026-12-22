/* Deferred receipt editor. PHP remains authoritative when the GRN is saved. */
(() => {
    if (window.VellixGrnEditor) return;
    const values = value => Object.values(value || {});
    const shift = (value, places) => {
        const [coefficient, exponent = 0] = String(value).split('e');
        return Number(`${coefficient}e${Number(exponent) + places}`);
    };
    // Discard binary multiplication noise before applying decimal half-up,
    // e.g. 16.65 * 3.5 must round 58.275 to 58.28, as PHP round() does.
    const round = (value, places = 2) => shift(Math.round(shift(Number(value.toPrecision(15)), places)), -places);
    const blank = value => value === null || value === undefined || String(value).trim() === '';
    const numeric = value => !blank(value) && Number.isFinite(Number(value));
    const number = (value, label, max = 9e15, places = 2) => {
        if (!numeric(value) || Number(value) < 0 || Number(value) > max) {
            throw new Error(`${label}: enter a valid number between 0 and ${max}.`);
        }
        return round(Number(value), places);
    };
    // A row's Qty is what is paid for and Free comes on top of it. Pricing,
    // serial numbers and labels go by everything received, as the server does
    // (GrnResource::receivedLine()). An invalid amount is left to be refused.
    const received = line => numeric(line.quantity) && numeric(line.free_quantity) && Number(line.quantity) >= 0 && Number(line.free_quantity) > 0
        ? round(Number(line.quantity) + Number(line.free_quantity), 4) : line.quantity;
    const price = (value, label) => value === null || value === undefined || value === '' ? null : number(value, label, 9999999999.99);
    const discountRows = (rows, label, line) => values(rows).map(row => {
        if (!['fixed', 'percentage'].includes(row.type)) throw new Error(`${label}: choose a discount type.`);
        if (line && !['unit', 'line'].includes(row.scope)) throw new Error(`${label}: choose per unit or whole line.`);
        const result = {
            label: String(row.label || '').trim(), type: row.type,
            value: number(row.value, label, row.type === 'percentage' ? 100 : 9e15, row.type === 'percentage' ? 4 : 2),
        };
        if (line) result.scope = row.scope;
        else for (const field of ['minimum_amount', 'minimum_quantity']) {
            result[field] = row[field] === null || row[field] === undefined || row[field] === '' ? null
                : number(row[field], label, 9e15, field === 'minimum_quantity' ? 4 : 2);
        }
        return result;
    });
    const check = (amount, remaining, label) => {
        if (amount > remaining) throw new Error(`${label}: discount exceeds the remaining amount.`);
    };
    const allocate = (amount, balances) => {
        const total = balances.reduce((sum, value) => sum + value, 0);
        const shares = balances.map(() => 0);
        if (amount <= 0 || total <= 0) return shares;
        const cents = Math.round(amount * 100);
        let allocated = 0;
        const fractions = balances.map((balance, index) => {
            const exact = cents * balance / total;
            const whole = Math.floor(exact);
            shares[index] = whole / 100;
            allocated += whole;
            return { index, remainder: exact - whole };
        }).sort((a, b) => b.remainder - a.remainder || a.index - b.index);
        for (const { index } of fractions) {
            if (allocated >= cents) break;
            shares[index] = round(shares[index] + 0.01);
            allocated++;
        }
        return shares;
    };
    const calculate = (lines, discounts = [], freeGoods = 'item', expenses = []) => {
        let quantity = 0;
        let complete = true;
        let hasFree = false;
        const weights = [];
        const method = freeGoods === 'bill' ? 'bill' : 'item';
        const items = values(lines).map((line, index) => {
            const label = `Line ${index + 1}`;
            const qty = number(line.quantity, `${label} quantity`, 99999999.9999, 4);
            if (qty <= 0) throw new Error(`${label}: received quantity must be greater than zero.`);
            const free = number(line.free_quantity === '' || line.free_quantity == null ? 0 : line.free_quantity, `${label} free quantity`, qty, 4);
            const unitCost = price(line.unit_cost, `${label} supplier price`);
            const batchCost = price(line.batch_cost, `${label} batch cost`);
            const override = blank(line.cost_override) ? null : number(line.cost_override, `${label} cost price`, 9999999999.99, 6);
            const supplierPrice = batchCost ?? unitCost;
            // A Cost Price typed in on its own already covers every unit
            // received, free ones included.
            const entered = supplierPrice === null && override !== null;
            const cost = entered ? override : supplierPrice;
            const rows = discountRows(line.discounts, label, true);
            if (supplierPrice === null && rows.length) throw new Error(`${label}: enter a supplier price before adding discounts.`);
            const gross = cost === null ? null : round(qty * cost);
            if (gross > 9e15) throw new Error(`${label}: receipt amount is too large.`);
            const freeAmount = cost === null ? null : entered ? 0 : round(free * cost);
            let remaining = gross === null ? null : round(gross - freeAmount);
            const before = remaining;
            for (const row of rows) {
                const amount = row.type === 'percentage' ? round(remaining * row.value / 100)
                    : round(row.value * (row.scope === 'unit' ? qty - free : 1));
                check(amount, remaining, label);
                row.basis = remaining;
                row.amount = amount;
                remaining = round(remaining - amount);
            }
            quantity += qty;
            complete &&= cost !== null;
            const charged = entered ? qty : round(qty - free, 4);
            // What every unit received is worth at the price after line
            // discounts: the line's weight when the whole bill is shared out.
            weights.push(remaining === null ? 0 : charged > 0 ? remaining * qty / charged : gross);
            hasFree ||= !entered && free > 0;
            return { quantity: qty, unit_cost: unitCost, batch_cost: batchCost, cost_override: override, free_quantity: free, discounts: rows,
                gross_total: gross, free_discount_total: freeAmount,
                line_discount_total: before === null ? null : round(before - remaining), bill_discount_total: 0, net_total: remaining };
        });
        const rows = discountRows(discounts, 'Bill discount', false);
        if (!complete && rows.length) throw new Error('Enter supplier prices for every item before adding bill discounts.');
        const sum = field => items.reduce((total, item) => total + (item[field] || 0), 0);
        const subtotal = round(sum('net_total'));
        if (subtotal > 9e15) throw new Error('Receipt amount is too large.');
        let remaining = subtotal;
        for (const row of rows) {
            row.eligible = subtotal >= (row.minimum_amount || 0) && round(quantity, 4) >= (row.minimum_quantity || 0);
            const amount = !row.eligible ? 0 : row.type === 'percentage' ? round(remaining * row.value / 100) : row.value;
            check(amount, remaining, 'Bill discount');
            row.basis = remaining;
            row.amount = amount;
            const shares = allocate(amount, items.map(item => item.net_total));
            items.forEach((item, index) => {
                item.bill_discount_total = round(item.bill_discount_total + shares[index]);
                item.net_total = round(item.net_total - shares[index]);
            });
            remaining = round(remaining - amount);
        }
        // Calculate expenses
        let expenseTotal = 0;
        expenses.forEach((expense, index) => {
            if (expense.amount === null || expense.amount === undefined || expense.amount === '') {
                throw new Error(`Expense ${index + 1}: enter a valid amount.`);
            }
            const amount = number(expense.amount, `Expense ${index + 1} amount`, 9e15, 2);
            if (amount < 0) throw new Error(`Expense ${index + 1}: amount cannot be negative.`);
            expenseTotal += amount;
        });

        // Allocate expenses across lines based on their net_total share
        const expenseShares = expenseTotal > 0 && complete ? allocate(expenseTotal, items.map(item => item.net_total)) : [];
        items.forEach((item, index) => {
            item.expense_total = expenseShares[index] || 0;
            item.net_total = round(item.net_total + item.expense_total);
        });

        // Free goods come last: only once every discount is off the bill is
        // what is left spread over the units received, free ones included.
        const shared = method === 'bill' && complete && hasFree && weights.some(weight => weight > 0)
            ? allocate(remaining, weights) : null;
        items.forEach((item, index) => {
            const total = shared ? shared[index] : item.net_total;
            item.calculated_unit_cost = total === null ? null : round(total / item.quantity, 6);
            item.cost_total = item.cost_override !== null ? round(item.cost_override * item.quantity, 6) : total;
            item.effective_unit_cost = item.cost_override ?? item.calculated_unit_cost;
        });

        // Add expenses to net total
        const finalNetTotal = complete ? round(remaining + expenseTotal) : null;

        return { items, header: { discounts: rows, expenses: expenses, gross_total: complete ? round(sum('gross_total')) : null,
            free_discount_total: round(sum('free_discount_total')), line_discount_total: round(sum('line_discount_total')),
            bill_discount_total: round(subtotal - remaining), expense_total: expenseTotal, net_total: finalNetTotal, total_cost: finalNetTotal,
            free_goods_allocation: method } };
    };

    // The price levels, by the same rules as App\Support\Pricing\PriceLevels.
    // No markup set counts as 0%: the minimum is then the cost itself.
    const minimumPrice = (cost, markup) => !numeric(cost) || Number(cost) < 0
        ? null : round(Number(cost) * (1 + (numeric(markup) ? Number(markup) : 0) / 100));
    const priceLevels = (selling, cost, markup, limit, share = 50, entered = null) => {
        const minimum = numeric(entered) && Number(entered) >= 0 ? round(Number(entered)) : minimumPrice(cost, markup);
        let level = numeric(limit) ? Number(limit) : null;
        if (!numeric(selling)) return { selling: null, limit: level, minimum };
        const asked = Number(selling);
        const floor = minimum === null ? null : Math.min(minimum, asked);
        if (level === null && floor !== null) level = round(asked - (asked - floor) * Math.min(100, Math.max(0, share)) / 100);
        if (level !== null) level = round(Math.min(asked, Math.max(level, floor ?? 0)));
        return { selling: round(asked), limit: level, minimum: floor };
    };

    const amountText = value => Number(value || 0).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const quantityText = value => Number(value || 0).toLocaleString('en-LK', { maximumFractionDigits: 4 });
    // How one line's Cost Price is arrived at, step by step — the live twin of
    // App\Services\CostBreakdown, which shows a saved line the same way.
    const costSteps = (item, header) => {
        if (!item || item.net_total === null || item.net_total === undefined) return [];
        const received = item.quantity;
        const supplierPrice = item.batch_cost ?? item.unit_cost;
        if (supplierPrice === null) {
            return [{ label: 'Cost Price entered', detail: 'No Supplier Price was given, so there was nothing to calculate.',
                line: round(item.cost_override * received), unit: item.cost_override, kind: 'total' }];
        }
        const free = item.free_quantity;
        const charged = round(received - free, 4);
        const each = amount => charged > 0 ? amount / charged : null;
        const steps = [{ label: 'Supplier Price', detail: `${quantityText(charged)} charged${free > 0 ? ` (plus ${quantityText(free)} free)` : ''}`,
            line: round(supplierPrice * charged), unit: supplierPrice, kind: 'start' }];
        for (const row of item.discounts) {
            const text = row.type === 'percentage' ? `${quantityText(row.value)}% of ${amountText(row.basis)}`
                : `${amountText(row.value)}${row.scope === 'unit' ? ' a unit' : ' off the line'}`;
            steps.push({ label: row.scope === 'unit' ? 'Unit discount' : 'Line discount', detail: row.label ? `${row.label} — ${text}` : text,
                line: -row.amount, unit: each(-row.amount), kind: 'minus' });
        }
        if (item.bill_discount_total > 0) {
            const names = [...new Set((header?.discounts || []).filter(row => row.eligible).map(row => row.label || 'Bill discount'))].join(', ');
            steps.push({ label: 'Bill discounts', detail: names ? `This line's share of: ${names}` : "This line's share",
                line: -item.bill_discount_total, unit: each(-item.bill_discount_total), kind: 'minus' });
        }
        if (item.expense_total > 0) {
            const names = (header?.expenses || []).map(row => row.name || 'Expense').join(', ');
            steps.push({ label: 'Expenses', detail: names ? `This line's share of: ${names}` : "This line's share",
                line: item.expense_total, unit: each(item.expense_total), kind: 'add' });
        }
        if (charged > 0 && (steps.length > 1 || free > 0)) {
            steps.push({ label: 'Net price', detail: 'After every discount, per unit paid for', line: item.net_total, unit: each(item.net_total), kind: 'subtotal' });
        }
        const calculated = item.calculated_unit_cost;
        const worth = round(calculated * received);
        if (header?.free_goods_allocation === 'bill' && Math.abs(worth - item.net_total) >= 0.01) {
            steps.push({ label: 'Free goods across the bill', detail: 'The net bill is shared over every unit on it, free goods included',
                line: round(worth - item.net_total), unit: charged > 0 ? calculated - item.net_total / charged : calculated, kind: 'adjust' });
        } else if (free > 0) {
            steps.push({ label: 'Free goods', detail: `Spread over ${quantityText(received)} received (${quantityText(charged)} charged + ${quantityText(free)} free)`,
                line: 0, unit: charged > 0 ? calculated - item.net_total / charged : 0, kind: 'adjust' });
        }
        const typed = item.cost_override !== null;
        steps.push({ label: typed ? 'Calculated cost' : 'Cost Price', detail: null, line: worth, unit: calculated, kind: typed ? 'subtotal' : 'total' });
        if (typed) {
            steps.push({ label: 'Cost Price entered', detail: 'Entered in place of the calculated cost',
                line: round(item.cost_override * received), unit: item.cost_override, kind: 'total' });
        }
        return steps;
    };

    // Filled in from the supplier's price list, and refilled when the supplier
    // changes — unless the operator has typed something else over it since.
    const PREFILLED = ['unit_cost', 'sale_price', 'discount_limit_price', 'min_sale_price'];
    // The products a GRN may take, searched and scanned in the browser the way
    // the POS terminal does (window.VellixCatalog). Held here, outside Alpine's
    // reactive state: proxying tens of thousands of products costs every keystroke.
    const catalogues = new Map();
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
    // Same ranking as the POS: exact barcode, exact SKU, exact name, code prefix, name prefix, code and name substring.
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
    const same = (a, b) => blank(a) ? blank(b) : !blank(b) && Number(a) === Number(b);

    // ── Keyboard entry ───────────────────────────────────────────────────
    // A row is filled the way a bill is rung up at the till: Enter goes on to
    // the next field the operator chose to stop at ("Enter stops at"), and
    // from the last one back to the product search for the next item.
    const STOPS_KEY = 'vellix.grn.enterStops';
    const DEFAULT_STOPS = ['quantity', 'unit_cost', 'sale_price'];
    // The next field along a row from `from` (either way), in the order the
    // row shows them: one the operator stops at that can be typed in. Null:
    // the row is done.
    const stepField = (order, from, stops, open, direction = 1) => {
        let index = order.indexOf(from);
        if (index === -1) index = direction > 0 ? -1 : order.length;
        for (index += direction; index >= 0 && index < order.length; index += direction) {
            if (stops.includes(order[index]) && open(order[index])) return order[index];
        }
        return null;
    };
    // What a row still needs before it is done, after `from`: the expiry
    // date of a dated lot, then one serial number per unit received. Without
    // them the GRN cannot be saved, so Enter visits them on its way back.
    const EXTRAS = ['expiry_date', 'serials'];
    const pendingExtra = (line, product, from = null) => {
        const start = EXTRAS.indexOf(from) + 1;
        for (const field of EXTRAS.slice(start)) {
            if (field === 'expiry_date' && product.is_batch_tracked && product.is_expiry_tracked && blank(line.expiry_date)) return field;
            if (field === 'serials' && product.is_serial_tracked && values(line.serial_numbers).length < Number(received(line) || 0)) return field;
        }
        return null;
    };
    // When the last printable key went down: a scanner's Enter lands within
    // a few milliseconds of its code, a person's does not.
    let lastPrintableAt = 0;
    const now = () => (typeof performance !== 'undefined' ? performance.now() : Date.now());
    const visible = el => !!el && !el.disabled && el.getClientRects().length > 0;
    const HEADER_FIELDS = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), select, button.fi-select-input-btn';

    window.VellixGrnPricing = { calculate };
    Object.assign(window.VellixGrnPricing, { priceLevels, minimumPrice, costSteps });
    window.VellixGrnKeys = { stepField, pendingExtra, DEFAULT_STOPS };
    // A draft kept in this browser from when Qty still included the free units
    // (see items-draft.blade.php).
    window.VellixGrnDraftUpgrade = data => ({ ...data, items: Object.fromEntries(Object.entries(data.items || {}).map(([key, line]) => [key,
        numeric(line?.quantity) && numeric(line?.free_quantity) && Number(line.free_quantity) > 0
            ? { ...line, quantity: Math.max(0, round(Number(line.quantity) - Number(line.free_quantity), 4)) } : line])) });
    window.VellixGrnEditor = options => ({
        freeGoods: 'item', cashierShare: 50, costEditable: false, hasApprovalPasswordAccess: false, kbFields: [],
        ...options, metadata: {}, loadingIds: new Set(), search: '', results: [], resultsQuery: null,
        // Which store in `catalogues` is this editor's, and whether it is still loading.
        catalogueId: null, catalogueLoading: false, catalogueRequest: 0,
        searching: false, pickerOpen: false, replacingKey: null, highlighted: 0, searchRequest: 0, supplierRequest: 0,
        // The row whose own product search is open (Add, or an empty row's
        // product cell), and what is typed in it. Null: the search above the table.
        rowSearchKey: null, rowSearch: '', rowResultsStyle: '',
        // Scans, one after another in the order they arrived; the last one's outcome.
        scanQueue: Promise.resolve(), scanNotice: '', unregisterScan: null,
        expanded: {}, pricing: null, pricingError: '', lookupError: '', sequence: 0,
        // Price approval state
        priceApprovalOpen: false, priceApprovalCode: '', priceApprovalBusy: false, priceApprovalError: '',
        priceApprovalField: null, unlockedFields: new Set(), allFieldsUnlocked: false,
        // Keyboard entry (the row's fields come in as kbFields: { field, label },
        // in order): the ones Enter stops at, the row last worked on, and the
        // detail panels Enter opened itself (and so closes again on its way out).
        enterStops: [...DEFAULT_STOPS], lastRowKey: null, autoExpanded: {}, unregisterKeys: null,
        // The POS-style desk: how many of the next item ("6*" before it), the
        // cell the cursor is in (its column lights up), what that cell held
        // when the cursor arrived (Esc puts it back), rows removed (Ctrl+Z
        // brings the last one back), and the keys sheet (F1).
        pendingQty: null, activeKey: null, activeField: null, lastField: 'quantity', cellStart: null,
        removedRows: [], helpOpen: false, labelError: '',
        // "Not from this supplier": { messages, keys of the rows to offer removing }.
        supplierPrompt: null,
        init() {
            this.items ||= {};
            this.billDiscounts ||= [];
            this.freeGoods ||= 'item';
            this.expenses ||= [];
            this.supplierAdjustment ||= 0;
            this.paymentAllocations ||= [];
            this.prnCredits ||= [];
            this.$watch('items', () => { this.recalculate(); this.hydrateProducts(); });
            this.$watch('billDiscounts', () => this.recalculate());
            this.$watch('freeGoods', () => this.recalculate());
            this.$watch('expenses', () => this.recalculate());
            this.$watch('supplierAdjustment', () => this.recalculate());
            this.$watch('prnCredits', () => this.recalculate());
            // The products on offer follow the supplier: the ones it handles
            // (Suppliers → What this supplier handles), else every product.
            this.catalogueId = this.uid();
            if (this.supplierPath) this.$watch(`$wire.${this.supplierPath}`, async () => {
                try {
                    // Finish the supplier's form update before renderless catalogue lookups.
                    await this.$wire.$commit();
                } catch {
                    this.lookupError = 'The supplier could not be updated. Choose the supplier again.';
                    return;
                }
                const priced = this.refreshSupplierPrices();
                this.loadCatalogue();
                await priced;
                this.promptForeignRows();
            });
            // The same for the filter-only supplier of an account without supplier access.
            if (this.filterSupplierPath) this.$watch(`$wire.${this.filterSupplierPath}`, async () => {
                this.invalidateSearch(); this.pickerOpen = false;
                try {
                    await this.$wire.$commit();
                } catch {
                    this.lookupError = 'The supplier could not be updated. Choose the supplier again.';
                    return;
                }
                this.loadCatalogue();
                this.promptForeignRows();
            });
            this.loadCatalogue();
            // The category filters above the grid narrow the search.
            for (const path of Object.values(this.filterPaths || {})) {
                this.$watch(`$wire.${path}`, () => { if (this.pickerOpen) this.searchProducts(); });
            }
            // A scan anywhere on the receipt adds the product: the page-wide
            // listener (filament.partials.scan-capture-script) catches it, keeps
            // it out of whatever field had the cursor, and hands it here.
            this.unregisterScan = window.VellixScan?.register(this.$root, code => { this.onScan(code); return true; }) ?? null;
            this.enterStops = this.loadStops();
            if (typeof document !== 'undefined') {
                const listener = event => this.kbPageKeydown(event);
                document.addEventListener('keydown', listener);
                this.unregisterKeys = () => document.removeEventListener('keydown', listener);
            }
            this.recalculate();
            this.hydrateProducts();
            // The side column (grn-summary.blade.php) shows and edits this
            // receipt's totals, bill discounts and expenses through this editor.
            window.VellixGrnActive = this;
            window.dispatchEvent?.(new CustomEvent('vellix-grn-editor', { detail: this }));
        },
        destroy() {
            this.unregisterScan?.(); this.unregisterKeys?.(); catalogues.delete(this.catalogueId);
            if (window.VellixGrnActive === this) window.VellixGrnActive = null;
        },
        // ── The products on offer ────────────────────────────────────────
        // Only while it is the chosen supplier's list: never the one loaded before
        // it, so nothing else slips in while the new one is on its way.
        catalogue() {
            const store = catalogues.get(this.catalogueId);
            return store && store.supplierId === this.narrowId() ? store : null;
        },
        async loadCatalogue() {
            this.catalogueId ||= this.uid();
            const request = ++this.catalogueRequest;
            this.catalogueLoading = true;
            try {
                const supplierId = this.narrowId();
                const result = await this.$wire.grnCatalogue(supplierId);
                if (request !== this.catalogueRequest) return;
                catalogues.set(this.catalogueId, { ...indexCatalogue(result?.products || []), supplierId });
                this.catalogueLoading = false;
                if (this.pickerOpen) this.searchProducts();
            } catch {
                if (request === this.catalogueRequest) { this.catalogueLoading = false; this.lookupError = 'The product list could not be loaded. Choose the supplier again, or reload the page.'; }
            }
        },
        // The product with exactly this code: its barcode, else its SKU, else a
        // carton's barcode (which brings the carton's size). Null when none.
        findCode(code) {
            const store = this.catalogue();
            const q = key(code);
            if (!store || !q) return null;
            const product = store.byBarcode.get(q) || store.bySku.get(q);
            return product ? { product, factor: 1, unit: null } : store.byUnit.get(q) || null;
        },
        // A product with its prices for this supplier and branch: what a line starts from.
        async productDetails(id) {
            try {
                const [product] = await this.$wire.grnProductOptions('', [Number(id)], this.branchId(), this.supplierId());
                if (product) this.metadata[product.id] = product;
                return product || null;
            } catch { this.lookupError = 'The product could not be loaded. Check the connection and try again.'; return null; }
        },
        // A product picked from the suggestions: onto the row being filled, with its prices.
        async pickProduct(entry) {
            const target = this.replacingKey;
            this.pickerOpen = false;
            const product = await this.productDetails(entry.id);
            if (!product) return;
            if (target !== null && this.items[target]) this.replacingKey = target;
            this.chooseProduct(product);
        },
        // ── Scanning ─────────────────────────────────────────────────────
        onScan(code) {
            this.scanQueue = this.scanQueue.then(() => this.receiveScan(code)).catch(() => {});
            return this.scanQueue;
        },
        // The product with that exact barcode or code: into the row whose
        // search is open, else one more on the row it is already on, else a
        // new row. A carton's own barcode adds the carton's size in base units.
        async receiveScan(code) {
            if (this.showBarcodeModal || this.priceApprovalOpen) return;
            this.lookupError = ''; this.scanNotice = '';
            // Matched exactly against this supplier's products in the browser, as the
            // POS does; only a code that is not among them goes to the server, which
            // says why (another supplier's product, switched off, or no such code).
            const match = this.findCode(code);
            let result;
            if (match) {
                const found = await this.productDetails(match.product.id);
                if (!found) return;
                result = { ok: true, product: found, quantity: match.factor, unit: match.unit };
            } else {
                try {
                    result = await this.$wire.grnScanProduct(String(code).trim(), this.branchId(), this.supplierId(), this.filterSupplierId());
                } catch { this.lookupError = `"${code}" could not be looked up. Check the connection and scan it again.`; return; }
            }
            if (!result?.ok) {
                this.lookupError = result?.message || `No product has the barcode or code "${code}".`;
                if (result?.reason === 'supplier') this.promptSupplier(this.lookupError);
                return;
            }

            const product = result.product;
            const size = Number(result.quantity) > 0 ? Number(result.quantity) : 1;
            // "6*" typed before the scan: six of them (six cartons, for a carton's code).
            const times = this.takeQuantity() ?? 1;
            const step = round(size * times, 4);
            this.metadata[product.id] = product;
            const pack = (result.unit ? ` (${times > 1 ? `${quantityText(times)} × ` : 'a '}${result.unit} of ${size})` : '');
            const open = this.rowSearchKey ?? this.replacingKey;
            const existing = open === null ? this.rows().find(row => Number(row.line.product_id) === Number(product.id)) : null;

            if (existing) {
                existing.line.quantity = Math.round((Number(existing.line.quantity) || 0) * 10000 + step * 10000) / 10000;
                this.items = { ...this.items };
                this.lastRowKey = existing.key;
                this.search = ''; this.pickerOpen = false;
                this.scanNotice = `${product.name}: ${existing.line.quantity} on row ${this.rows().findIndex(row => row.key === existing.key) + 1}${pack}.`;
                this.kbReveal(existing.key);
                return;
            }
            this.chooseProduct(product);
            const row = this.rows().find(entry => Number(entry.line.product_id) === Number(product.id));
            if (row) { row.line.quantity = step; this.items = { ...this.items }; }
            this.scanNotice = `Added ${product.name}${times > 1 && !result.unit ? ` × ${quantityText(times)}` : ''}${pack}.`;
        },
        // How many of the next item, once: what "6*" set, used up by the item it was for.
        takeQuantity() { const quantity = this.pendingQty; this.pendingQty = null; return quantity; },
        // ── Price approval ───────────────────────────────────────────────
        requestPriceEdit(fieldKey) {
            if (this.isPriceFieldUnlocked()) {
                this.$nextTick(() => document.querySelector(`[data-price-field="${fieldKey}"]`)?.focus());
                return;
            }
            this.priceApprovalField = fieldKey;
            this.priceApprovalCode = '';
            this.priceApprovalError = '';
            this.priceApprovalOpen = true;
            this.$nextTick(() => {
                if (this.$refs.priceApprovalInput) this.$refs.priceApprovalInput.focus();
            });
        },
        async submitPriceApproval() {
            if (!this.priceApprovalCode) {
                this.priceApprovalError = 'Please enter a password';
                return;
            }
            this.priceApprovalBusy = true;
            this.priceApprovalError = '';
            try {
                const result = await this.$wire.call('verifyApprovalPassword', this.priceApprovalCode, 'GRN_PRICE_EDIT');
                if (result.success) {
                    this.allFieldsUnlocked = true;
                    this.priceApprovalOpen = false;
                    this.priceApprovalCode = '';
                    this.$nextTick(() => document.querySelector(`[data-price-field="${this.priceApprovalField}"]`)?.focus());
                } else {
                    this.priceApprovalError = result.message || 'Invalid password';
                }
            } catch (error) {
                this.priceApprovalError = 'Error verifying password. Please try again.';
            } finally {
                this.priceApprovalBusy = false;
            }
        },
        isPriceFieldUnlocked() {
            return this.allFieldsUnlocked || this.hasApprovalPasswordAccess;
        },
        rows() { return Object.entries(this.items || {}).map(([key, line]) => ({ key, line })); },
        uid() { return window.crypto?.randomUUID?.() || `grn-${Date.now()}-${++this.sequence}`; },
        blankLine() { return { product_id: null, source_item_id: null, quantity: 1, free_quantity: 0,
            unit_cost: null, cost_override: null, sale_price: null, discount_limit_price: null, min_sale_price: null, batch_cost: null,
            expiry_date: null, manufacture_date: null, serial_numbers: [], discounts: [], _auto: {} }; },
        addLine() { const key = this.uid(); this.items = { ...this.items, [key]: this.blankLine() }; return key; },
        removeLine(key) { const items = { ...this.items }; delete items[key]; this.items = items; delete this.expanded[key]; },
        product(line) { return this.metadata[line.product_id] || {}; },
        productName(line) { return this.product(line).name || (line.product_id ? 'Loading product…' : 'Choose product'); },
        costs() { return !!this.costsEnabled; },
        branchId() { return Number(this.$wire.$get(this.branchPath)) || null; },
        // The category filters chosen above the grid: [field, id] pairs, only those set.
        productFilters() {
            return Object.entries(this.filterPaths || {})
                .map(([field, path]) => [field, Number(this.$wire.$get(path)) || null])
                .filter(([, id]) => id);
        },
        supplierId() { return this.supplierPath ? Number(this.$wire.$get(this.supplierPath)) || null : null; },
        filterSupplierId() { return this.filterSupplierPath ? Number(this.$wire.$get(this.filterSupplierPath)) || null : null; },
        // Whose products the GRN takes: its supplier's, else the filter-only one's.
        narrowId() { return this.supplierId() || this.filterSupplierId(); },
        // ── Not from this supplier ───────────────────────────────────────
        // A line whose product is not the chosen supplier's own.
        foreign(line) {
            const owner = this.metadata[line?.product_id]?.supplier_id;
            if (owner === undefined) return false;
            const supplier = this.narrowId();
            return !!supplier && Number(owner) !== supplier;
        },
        // Stays up until dismissed; later refusals are added, so none is lost
        // while scanning carries on behind it.
        promptSupplier(message, keys = []) {
            const open = this.supplierPrompt || { messages: [], keys: [] };
            this.supplierPrompt = {
                messages: open.messages.includes(message) ? open.messages : [...open.messages, message],
                keys: [...new Set([...open.keys, ...keys])],
            };
            this.$nextTick?.(() => this.$refs?.supplierPromptOk?.focus());
        },
        // After the supplier changes: the lines already on the GRN that are not theirs.
        promptForeignRows() {
            this.supplierPrompt = null;
            const rows = this.rows().filter(row => this.foreign(row.line));
            if (!rows.length) return;
            const names = rows.slice(0, 5).map(row => this.productName(row.line)).join(', ');
            this.promptSupplier(
                `${rows.length === 1 ? '1 item on this GRN is' : `${rows.length} items on this GRN are`} not from the chosen supplier: ${names}${rows.length > 5 ? ', …' : ''}.`,
                rows.map(row => row.key),
            );
        },
        closeSupplierPrompt() { this.supplierPrompt = null; this.kbFocusSearch(); },
        removeForeignRows() {
            for (const key of this.supplierPrompt?.keys || []) {
                if (this.items[key] && this.foreign(this.items[key])) this.removeRow(key);
            }
            this.closeSupplierPrompt();
        },
        money(value) { return value === null || value === undefined ? '—' : `Rs. ${Number(value).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
        paymentAllocationTotal() {
            return round(values(this.paymentAllocations).reduce(
                (total, allocation) => total + (numeric(allocation?.amount) ? Number(allocation.amount) : 0),
                0,
            ));
        },
        prnCreditTotal() {
            return round(values(this.prnCredits).reduce(
                (total, credit) => total + (numeric(credit?.amount) ? Number(credit.amount) : 0),
                0,
            ));
        },
        paymentDue() {
            const netTotal = this.pricing?.header?.net_total;
            return netTotal === null || netTotal === undefined ? null : Math.max(0, round(netTotal - Number(this.supplierAdjustment || 0) - this.prnCreditTotal()));
        },
        paymentIssue() {
            const netTotal = this.pricing?.header?.net_total;
            if (netTotal === null || netTotal === undefined) return null;
            const adjustment = Number(this.supplierAdjustment || 0);
            if (adjustment > netTotal) return 'Supplier adjustment cannot exceed the net purchase total.';
            if (this.prnCreditTotal() > netTotal - adjustment) return 'PRN credits cannot exceed the amount after supplier adjustment.';
            return null;
        },
        paymentAllocationDifference() {
            const due = this.paymentDue();
            return due === null ? null : round(due - this.paymentAllocationTotal());
        },
        paymentAllocationSummary() {
            const difference = this.paymentAllocationDifference();
            if (difference === null) return 'Complete all required cost prices to calculate the split payment total.';
            if (difference === 0) return 'Payment allocations match the total after PRN credits.';
            return difference > 0
                ? `${this.money(difference)} remains to allocate.`
                : `${this.money(Math.abs(difference))} overallocated.`;
        },
        // A unit price to as many decimals as it really has (free goods rarely divide evenly).
        unitMoney(value) { return value === null || value === undefined ? '—' : `Rs. ${Number(value).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 4 })}`; },
        linePricing(key) { const index = Object.keys(this.items || {}).indexOf(String(key)); return this.pricing?.items[index] || {}; },
        recalculate() {
            for (const line of values(this.items)) {
                // Fold restored legacy draft overrides into the single Supplier Price.
                if (line.batch_cost !== null && line.batch_cost !== undefined && line.batch_cost !== '') {
                    line.unit_cost = line.batch_cost;
                    line.batch_cost = null;
                }
                // Left on a draft from when costs could be typed in here.
                if (!this.costEditable && !blank(line.cost_override)) line.cost_override = null;
                this.followSupplierPrice(line);
                this.followSellingPrice(line);
            }
            this.pricingError = '';
            try {
                this.pricing = calculate(values(this.items).map(line => ({ ...line, quantity: received(line) })), this.billDiscounts, this.freeGoods, this.expenses);
                this.paymentAmount = this.paymentDue();
            } catch (error) {
                this.pricing = null;
                this.paymentAmount = null;
                if (this.rows().some(row => row.line.product_id)) this.pricingError = error.message;
            }
        },
        // A Selling Price filled in from the product's defaults follows the
        // Supplier Price the way the minimum follows the cost: Supplier Price +
        // the product's Markup Percentage. Only while the Selling Price is still
        // the one filled in, and never for a product with no markup.
        followSupplierPrice(line) {
            const markup = this.product(line).markup_percentage;
            const auto = line._auto || {};
            if (!this.costs() || !numeric(markup) || !numeric(line.unit_cost) || Number(line.unit_cost) < 0) return;
            if (!('sale_cost' in auto) || same(auto.sale_cost, line.unit_cost)) return;
            if (blank(auto.sale_price) || !same(line.sale_price, auto.sale_price)) return;
            const price = round(Number(line.unit_cost) * (1 + Number(markup) / 100));
            line.sale_price = price;
            line._auto = { ...auto, sale_price: price, sale_cost: Number(line.unit_cost) };
        },
        // The Cashier Discount Limit filled in from the supplier's prices is
        // Selling Price - their Max. Cashier Discount. A Selling Price changed
        // here keeps it that far below, until the limit itself is typed over.
        followSellingPrice(line) {
            const discount = this.product(line).max_discount;
            const discountType = this.product(line).max_discount_type || 'fixed';
            const auto = line._auto || {};
            if (!numeric(discount) || !numeric(line.sale_price) || blank(auto.discount_limit_price)) return;
            if (!same(line.discount_limit_price, auto.discount_limit_price)) return;
            const amount = discountType === 'percentage'
                ? Number(line.sale_price) * Math.min(Math.max(Number(discount), 0), 100) / 100
                : Math.min(Math.max(Number(discount), 0), Number(line.sale_price));
            const limit = round(Math.max(0, Number(line.sale_price) - amount));
            if (same(limit, line.discount_limit_price)) return;
            line.discount_limit_price = limit;
            line._auto = { ...auto, discount_limit_price: limit };
        },
        // Entered costs' Last Price, shown as the Max. Cashier Discount it
        // leaves (Selling − Last Price), and typed that way too: only the
        // price is kept. Blank is no discount without a password.
        maxDiscountOf(line) {
            return numeric(line.sale_price) && numeric(line.discount_limit_price)
                ? round(Math.max(0, Number(line.sale_price) - Number(line.discount_limit_price))) : '';
        },
        setMaxDiscount(line, value) {
            line.discount_limit_price = blank(value) || !numeric(line.sale_price)
                ? null : round(Math.max(0, Number(line.sale_price) - Math.max(0, Number(value))));
        },
        // ── Price levels ─────────────────────────────────────────────────
        // Cost Price + the product's markup: the minimum when none is entered.
        calculatedMinimum(row) { return this.costs() ? minimumPrice(this.linePricing(row.key).effective_unit_cost, this.product(row.line).markup_percentage) : null; },
        enteredMinimum(row) { return numeric(row.line.min_sale_price) && Number(row.line.min_sale_price) >= 0 ? round(Number(row.line.min_sale_price)) : null; },
        minimumFor(row) { return this.enteredMinimum(row) ?? this.calculatedMinimum(row); },
        markupSet(row) { return numeric(this.product(row.line).markup_percentage); },
        markupText(row) { return `${this.markupSet(row) ? Number(this.product(row.line).markup_percentage) : 0}%`; },
        minimumSource(row, long = false) {
            if (this.enteredMinimum(row) !== null) return 'Entered';
            if (this.calculatedMinimum(row) === null) return 'Cost Price unknown';
            // No markup on the product counts as 0%: the minimum is the Cost Price.
            if (!this.markupSet(row)) return long ? 'the Cost Price: the product has no markup' : 'cost, no markup';
            return long ? `Cost Price + ${this.markupText(row)} markup` : `cost + ${this.markupText(row)}`;
        },
        levelsFor(row) {
            return priceLevels(row.line.sale_price, this.costs() ? this.linePricing(row.key).effective_unit_cost : null,
                this.product(row.line).markup_percentage, row.line.discount_limit_price, this.cashierShare, row.line.min_sale_price);
        },
        marginFor(row) {
            const cost = this.linePricing(row.key).effective_unit_cost;
            const selling = Number(row.line.sale_price);
            return !this.costs() || cost === null || cost === undefined || !(selling > 0) ? null : (selling - cost) / selling * 100;
        },
        // The prices must be in order, Minimum <= Cashier Discount Limit <=
        // Selling, as GrnService refuses to save them otherwise.
        levelWarning(row) {
            const { sale_price: selling, discount_limit_price: limit } = row.line;
            const entered = this.enteredMinimum(row);
            const minimum = this.minimumFor(row);
            if (numeric(selling) && numeric(limit) && Number(limit) > Number(selling) + 0.0001) return 'The cashier discount limit cannot be above the selling price.';
            if (numeric(selling) && entered !== null && entered > Number(selling) + 0.0001) return 'The minimum selling price cannot be above the selling price.';
            if (numeric(selling) && minimum !== null && Number(selling) < minimum - 0.0001) {
                return `The selling price is below the minimum selling price of ${this.money(minimum)} (${this.minimumSource(row, true)}). Raise it, or enter a lower minimum selling price.`;
            }
            if (numeric(limit) && minimum !== null && Number(limit) < minimum - 0.0001) return `The cashier discount limit cannot be below the minimum selling price of ${this.money(minimum)}.`;
            const cost = this.costs() ? this.linePricing(row.key).effective_unit_cost : null;
            if (entered !== null && numeric(cost) && entered < Number(cost) - 0.0001) return `The minimum selling price is below the Cost Price of ${this.unitMoney(cost)}, so these goods could be sold at a loss.`;
            return '';
        },
        breakdown(key) { return costSteps(this.linePricing(key), this.pricing?.header); },
        // The goods paid for, before discounts; free units are no part of it.
        goodsTotal() {
            const header = this.pricing?.header;
            return header?.gross_total === null || header?.gross_total === undefined ? null : round(header.gross_total - header.free_discount_total);
        },
        stockValue() { return round((this.pricing?.items || []).reduce((sum, item) => sum + (item.cost_total || 0), 0)); },
        freeUnits() { return (this.pricing?.items || []).reduce((sum, item) => sum + (item.free_quantity || 0), 0); },
        // ── Supplier price list ──────────────────────────────────────────
        prefill(line, product) {
            const auto = { ...(line._auto || {}) };
            for (const field of PREFILLED) {
                if (field === 'unit_cost' && !this.costs()) continue;
                if (!blank(line[field]) && !same(line[field], auto[field])) continue;
                line[field] = product[field] ?? null;
                auto[field] = line[field];
                if (field === 'sale_price') auto.sale_cost = line.unit_cost ?? null;
            }
            line._auto = auto;
        },
        async refreshSupplierPrices() {
            const request = ++this.supplierRequest;
            this.searchRequest++; this.results = []; this.pickerOpen = false;
            const ids = [...new Set(this.rows().map(row => row.line.product_id).filter(Boolean))];
            if (!ids.length) { this.metadata = {}; return; }
            try {
                const products = await this.$wire.grnProductOptions('', ids.map(Number), this.branchId(), this.supplierId());
                if (request !== this.supplierRequest) return;
                this.metadata = {};
                products.forEach(product => { this.metadata[product.id] = product; });
                for (const { line } of this.rows()) if (this.metadata[line.product_id]) this.prefill(line, this.metadata[line.product_id]);
                this.recalculate();
            } catch { if (request === this.supplierRequest) this.lookupError = 'Supplier prices could not be loaded. Choose the supplier again.'; }
        },
        // ── Discounts ────────────────────────────────────────────────────
        discountsFor(key) { return values(key === null ? this.billDiscounts : this.items[key]?.discounts); },
        setDiscounts(key, rows) { if (key === null) this.billDiscounts = rows; else this.items[key].discounts = rows; },
        addDiscount(key) { this.setDiscounts(key, [...this.discountsFor(key), { _key: this.uid(), label: '', scope: 'line', type: 'fixed', value: 0, minimum_amount: null, minimum_quantity: null }]); },
        removeDiscount(key, index) { this.setDiscounts(key, this.discountsFor(key).filter((_, position) => position !== index)); },
        moveDiscount(key, index, direction) {
            const rows = this.discountsFor(key); const next = index + direction;
            if (next < 0 || next >= rows.length) return;
            [rows[index], rows[next]] = [rows[next], rows[index]];
            this.setDiscounts(key, rows);
        },
        discountAmount(key, index) { return key === null ? this.pricing?.header.discounts[index] : this.linePricing(key).discounts?.[index]; },
        // ── Expenses ─────────────────────────────────────────────────────
        moveExpense(index, direction) {
            const rows = this.expenses; const next = index + direction;
            if (next < 0 || next >= rows.length) return;
            [rows[index], rows[next]] = [rows[next], rows[index]];
            this.expenses = rows;
        },
        serialText(line) { return values(line.serial_numbers).map(value => typeof value === 'object' ? value.serial : value).join('\n'); },
        updateSerials(key, text) { this.items[key].serial_numbers = text.split(/[\n,]+/).map(value => value.trim()).filter(Boolean).map(serial => ({ serial })); },
        async hydrateProducts() {
            const ids = [...new Set(this.rows().map(row => row.line.product_id).filter(id => id && !this.metadata[id] && !this.loadingIds.has(id)))];
            if (!ids.length) return;
            ids.forEach(id => this.loadingIds.add(id));
            try {
                const products = await this.$wire.grnProductOptions('', ids.map(Number), this.branchId(), this.supplierId());
                products.forEach(product => { this.metadata[product.id] = product; });
            } catch { this.lookupError = 'Product details could not be loaded. Try searching again.'; }
            finally { ids.forEach(id => this.loadingIds.delete(id)); }
        },
        // What is typed in whichever product search is open.
        query() { return this.rowSearchKey !== null ? this.rowSearch : this.search; },
        // The suggestions: this supplier's products matching what is typed, best
        // match first, without asking the server. Products already on the GRN
        // are left out (scanning one again adds to its row instead).
        async searchProducts() {
            this.searchRequest++;
            this.pickerOpen = true; this.lookupError = '';
            const store = this.catalogue();
            const q = this.query();
            if (!store) { this.searching = true; this.results = []; this.resultsQuery = null; return; }
            this.searching = false;
            const onGrn = new Set(this.rows().map(row => Number(row.line.product_id)).filter(Boolean));
            const filters = this.productFilters();
            const results = [];
            for (const product of rankCatalogue(store.list, q)) {
                if (onGrn.has(product.id)) continue;
                if (filters.some(([field, id]) => Number(product[field]) !== id)) continue;
                results.push(product);
                if (results.length >= RESULT_LIMIT) break;
            }
            this.results = results; this.resultsQuery = q; this.highlighted = 0;
        },
        invalidateSearch() { this.searchRequest++; this.results = []; this.resultsQuery = null; },
        // Enter in a search box. A code typed or scanned into it is the product
        // with exactly that code, as at the till — never the first name that
        // merely contains it; otherwise the highlighted suggestion.
        async chooseHighlighted() {
            const typed = this.query().trim();
            if (typed && this.findCode(typed)) { await this.onScan(typed); return; }
            if (this.resultsQuery !== this.query()) await this.searchProducts();
            const product = this.results[this.highlighted];
            if (product) await this.pickProduct(product);
            else if (typed && this.catalogue()) await this.onScan(typed);
        },
        chooseProduct(product) {
            const key = this.replacingKey ?? this.rows().find(row => !row.line.product_id)?.key ?? this.addLine();
            const quantity = this.takeQuantity() ?? (this.items[key]?.quantity || 1);
            this.metadata[product.id] = product;
            const line = { ...this.blankLine(), quantity, product_id: product.id, unit_id: product.base_unit_id };
            this.prefill(line, product);
            this.items[key] = line;
            this.lastRowKey = key;
            this.replacingKey = null; this.search = ''; this.pickerOpen = false;
            this.rowSearchKey = null; this.rowSearch = '';
            this.kbReveal(key);
        },
        replaceProduct(key) { this.closeRowSearch(this.rowSearchKey); this.replacingKey = key; this.$refs.productSearch.focus(); this.searchProducts(); },
        // Add: a new row, straight into a product search of its own.
        addAndSearch() { const key = this.addLine(); this.searchInRow(key); return key; },
        searchInRow(key) {
            this.replacingKey = key; this.rowSearchKey = key; this.rowSearch = '';
            this.invalidateSearch(); this.searchProducts();
        },
        // Only the row whose search is open closes it, so opening another one
        // (or pressing Add again) is not undone by this one's click outside.
        closeRowSearch(key) {
            if (key === null || this.rowSearchKey !== key) return;
            this.rowSearchKey = null; this.rowSearch = ''; this.replacingKey = null; this.pickerOpen = false;
            this.invalidateSearch();
        },
        // The row's results sit on the screen under its search box (above it
        // when there is more room there), clear of the sideways-scrolling table.
        placeRowResults(box) {
            const rect = box.getBoundingClientRect();
            const below = window.innerHeight - rect.bottom;
            const above = below < 220 && rect.top > below;
            const room = Math.max(160, Math.min(320, (above ? rect.top : below) - 12));
            const width = Math.min(Math.max(rect.width, 320), 640);
            const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
            this.rowResultsStyle = (above ? `bottom: ${window.innerHeight - rect.top + 4}px;` : `top: ${rect.bottom + 4}px;`)
                + ` left: ${left}px; width: ${width}px; max-height: ${room}px;`;
        },
        // ── Keyboard entry ───────────────────────────────────────────────
        // Which fields Enter stops at, kept in this browser. The quantity is
        // always one: it is what every row is for.
        loadStops() {
            const known = this.kbFields.map(entry => entry.field);
            let saved = null;
            try { saved = JSON.parse(window.localStorage?.getItem(STOPS_KEY) ?? 'null'); } catch { saved = null; }
            const stops = Array.isArray(saved) ? saved : DEFAULT_STOPS;
            return ['quantity', ...stops.filter(field => field !== 'quantity' && known.includes(field))];
        },
        isStop(field) { return this.enterStops.includes(field); },
        toggleStop(field) {
            if (field === 'quantity') return;
            this.enterStops = this.isStop(field) ? this.enterStops.filter(entry => entry !== field) : [...this.enterStops, field];
            try { window.localStorage?.setItem(STOPS_KEY, JSON.stringify(this.enterStops)); } catch { /* private window: this page only */ }
        },
        stopsText() { return this.kbFields.filter(entry => this.isStop(entry.field)).map(entry => entry.label).join(' → '); },
        kbRow(key) { return this.$root.querySelector(`[data-kb-row="${CSS.escape(String(key))}"]`); },
        kbCell(key, field) { return this.kbRow(key)?.querySelector(`[data-kb-field="${field}"]`) || null; },
        // Into a field, its contents selected so that typing replaces them.
        // Rows are drawn by Alpine after the state changes, so it waits for one.
        kbFocus(find, tries = 6) {
            const attempt = left => {
                const el = find();
                if (visible(el)) {
                    el.focus();
                    try { el.select?.(); } catch { /* date inputs have no selection */ }
                    el.scrollIntoView?.({ block: 'nearest' });
                } else if (left > 0) requestAnimationFrame(() => attempt(left - 1));
            };
            this.$nextTick(() => attempt(tries));
        },
        kbFocusCell(key, field) { this.kbFocus(() => this.kbCell(key, field)); },
        kbFocusSearch() {
            this.closeRowSearch(this.rowSearchKey);
            this.replacingKey = null; this.search = '';
            this.kbFocus(() => this.$refs.productSearch);
        },
        // The row's cells in the order it shows them, its product first.
        kbOrder(key) { return [...(this.kbRow(key)?.querySelectorAll('.grn-main-row [data-kb-field]') || [])].map(el => el.dataset.kbField); },
        kbOpen(key, field) { const el = this.kbCell(key, field); return visible(el) && !el.readOnly; },
        kbStep(key, from, direction) {
            const next = stepField(this.kbOrder(key), from, this.enterStops, field => this.kbOpen(key, field), direction);
            if (next) this.kbFocusCell(key, next);
            else if (direction > 0) this.kbFinishRow(key);
        },
        // Out of a row: by way of whatever it still needs, then back to the
        // product search for the next item.
        kbFinishRow(key, from = null) {
            const line = this.items[key];
            const extra = line ? pendingExtra(line, this.product(line), from) : null;
            if (extra) {
                if (!this.expanded[key]) { this.expanded[key] = true; this.autoExpanded[key] = true; }
                this.kbFocusCell(key, extra);
                return;
            }
            this.kbCollapse(key);
            this.kbFocusSearch();
        },
        kbCollapse(key) {
            if (!this.autoExpanded[key]) return;
            delete this.autoExpanded[key];
            this.expanded[key] = false;
        },
        // Enter in a product search: the product typed or scanned, then on into
        // its quantity. A scanner's Enter stays in the search, ready for the
        // next scan (scanning the same product again adds one to its row).
        // Nothing typed: on into the row last worked on.
        async kbSearchEnter(event) {
            if (event.repeat) return;
            const scanned = now() - lastPrintableAt < 150;
            const typed = String(event.target.value ?? '').trim();
            if (!typed) {
                const key = this.items[this.lastRowKey] ? this.lastRowKey : this.rows().at(-1)?.key;
                if (key) { this.pickerOpen = false; this.closeRowSearch(this.rowSearchKey); this.kbFocusCell(key, 'quantity'); }
                return;
            }
            this.lastRowKey = null;
            await this.chooseHighlighted();
            this.kbAfterPick(scanned, event.target);
        },
        kbAfterPick(scanned = false, box = null) {
            const key = this.items[this.lastRowKey] ? this.lastRowKey : null;
            // Nothing found: stay, the code selected so the next scan or what
            // is typed next replaces it.
            if (!key) { try { box?.select?.(); } catch { /* gone */ } return; }
            if (!scanned) { this.kbFocusCell(key, 'quantity'); return; }
            if (typeof document !== 'undefined' && document.activeElement !== this.$refs.productSearch) this.kbFocusSearch();
        },
        // Anywhere on the page: the function keys (the sheet F1 opens lists
        // them), and Enter in the header's fields on to the next one rather
        // than saving the GRN half filled in. A select keeps its own Enter.
        kbPageKeydown(event) {
            if (this.priceApprovalOpen || this.showBarcodeModal) return;
            if (this.supplierPrompt) {
                if (event.key === 'Escape') { event.preventDefault(); this.closeSupplierPrompt(); }
                return;
            }
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            if (this.helpOpen) {
                if (['Escape', 'F1', 'Enter'].includes(event.key)) { event.preventDefault(); this.helpOpen = false; }
                return;
            }
            if (plain && /^F\d{1,2}$/.test(event.key) && this.kbFunctionKey(event.key)) {
                event.preventDefault();
                return;
            }
            if (event.defaultPrevented) return;
            if (this.costInfoKey !== null && event.key === 'Escape') { event.preventDefault(); this.closeCostInfo(true); return; }
            const el = event.target;
            // The side column's bill discounts and expenses, and the payment.
            if (!this.$root.contains(el) && this.kbListKeys(event)) return;
            if (el?.closest?.('[data-grn-pay]') && this.kbPayKeys(event)) return;
            const form = this.$root.closest('form');
            if (event.key !== 'Enter' || !plain || event.defaultPrevented || !form || el?.tagName !== 'INPUT' || !form.contains(el)) return;
            if (this.$root.contains(el) || el.closest('.fi-select-input') || el.type === 'checkbox' || el.type === 'radio') return;
            event.preventDefault();
            const fields = [...form.querySelectorAll(HEADER_FIELDS)].filter(field => visible(field) && !field.readOnly && !field.closest('.fi-select-input-dropdown'));
            const next = fields[fields.indexOf(el) + 1];
            if (!next || this.$root.contains(next)) this.kbFocusSearch();
            else { next.focus(); try { next.select?.(); } catch { /* not a text field */ } }
        },
        // F1–F10, wherever the cursor is. True: the key was this page's.
        kbFunctionKey(name) {
            switch (name) {
                case 'F1': this.helpOpen = true; return true;
                case 'F2': this.kbFocusSearch(); return true;
                case 'F3': return this.kbFocusOutside('supplier', 'Supplier');
                case 'F4': {
                    const key = this.items[this.activeKey] ? this.activeKey : this.items[this.lastRowKey] ? this.lastRowKey : this.rows().at(-1)?.key;
                    if (key) this.kbToggleDetails(key);
                    return true;
                }
                case 'F6':
                    if (!this.costs()) return false;
                    this.kbAddToList('bill');
                    return true;
                case 'F7':
                    if (!this.costs()) return false;
                    this.kbAddToList('expense');
                    return true;
                case 'F8': this.kbFocusPayment(); return true;
                case 'F9': this.openLabels(); return true;
                // The save bar's own binding saves; this only keeps the
                // browser's menu bar from taking the key as well.
                case 'F10': return true;
            }
            return false;
        },
        // Into a field of the form outside this grid (data-grn-field on its wrapper).
        kbFocusOutside(name, label, missing = null) {
            const wrapper = document.querySelector(`[data-grn-field="${name}"]`);
            const target = wrapper && [...wrapper.querySelectorAll('button.fi-select-input-btn, input:not([type=hidden]), select, button')].find(visible);
            if (!target) { this.scanNotice = ''; this.lookupError = missing || `${label} cannot be changed here.`; return true; }
            this.lookupError = '';
            target.focus();
            target.scrollIntoView?.({ block: 'nearest' });
            return true;
        },
        // A row's details (dates, serial numbers, its discounts, how its cost
        // is worked out): open, the cursor into the first of them; shut, back
        // into the row.
        kbToggleDetails(key) {
            const open = !this.expanded[key];
            this.expanded[key] = open;
            delete this.autoExpanded[key];
            if (open) this.kbFocus(() => [...(this.kbRow(key)?.querySelectorAll('.grn-detail-row input, .grn-detail-row textarea, .grn-detail-row [data-grn-add]') || [])].find(visible));
            else this.kbFocusCell(key, this.lastField || 'quantity');
        },

        // ── Discounts and expenses, from the keyboard ────────────────────
        // Each is a short row of boxes (data-grn-list-row); Enter walks the
        // ones marked data-grn-step, and from the last box of the last row
        // starts a new one, as the till's payment panel takes one tender
        // after another. Enter on a new row left empty drops it and goes
        // back to where the goods are entered. In the amount, % switches
        // between a percentage and rupees; Ctrl+Del removes the row,
        // Alt+↑ ↓ moves a discount (their order matters), Esc leaves.
        listEntries(list, owner = null) {
            return list === 'expense' ? values(this.expenses) : this.discountsFor(list === 'line' ? owner : null);
        },
        listBlank(list, entry) {
            if (!entry) return true;
            return list === 'expense'
                ? !String(entry.name ?? '').trim() && !(Number(entry.amount) > 0)
                : !String(entry.label ?? '').trim() && !(Number(entry.value) > 0);
        },
        listRows(list, owner = null) {
            const selector = `[data-grn-list-row][data-grn-list="${list}"]` + (list === 'line' ? `[data-grn-owner="${CSS.escape(String(owner))}"]` : '');
            return typeof document === 'undefined' ? [] : [...document.querySelectorAll(selector)];
        },
        kbFocusListRow(list, owner, index, last = false) {
            this.kbFocus(() => {
                const rows = this.listRows(list, owner);
                const steps = [...(rows[index < 0 ? rows.length - 1 : index]?.querySelectorAll('[data-grn-step]') || [])].filter(visible);
                return last ? steps.at(-1) : steps[0];
            });
        },
        // A new discount or expense — unless the last one is still empty,
        // which is where the cursor goes instead.
        kbAddToList(list, owner = null) {
            if (list === 'line') { this.expanded[owner] = true; }
            const entries = this.listEntries(list, owner);
            if (!entries.length || !this.listBlank(list, entries.at(-1))) {
                if (list === 'expense') this.expenses = [...values(this.expenses), { name: '', amount: 0 }];
                else this.addDiscount(list === 'line' ? owner : null);
            }
            this.kbFocusListRow(list, owner, -1);
        },
        kbRemoveFromList(list, owner, index) {
            if (list === 'expense') this.expenses = values(this.expenses).filter((_, position) => position !== index);
            else this.removeDiscount(list === 'line' ? owner : null, index);
        },
        kbLeaveList(list, owner) {
            if (list === 'line' && this.items[owner]) {
                if (this.autoExpanded[owner]) this.kbCollapse(owner);
                this.kbFocusCell(owner, this.lastField || 'quantity');
            } else this.kbFocusSearch();
        },
        kbListKeys(event) {
            const el = event.target;
            const row = el?.closest?.('[data-grn-list-row]');
            if (!row || event.defaultPrevented) return false;
            const list = row.dataset.grnList;
            const owner = row.dataset.grnOwner ?? null;
            const index = Number(row.dataset.grnIndex);
            const entries = this.listEntries(list, owner);
            const entry = entries[index];
            if (!entry) return false;
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            const step = el.dataset?.grnStep;
            if (event.key === '%' && step === 'value' && !ctrl) {
                event.preventDefault();
                entry.type = entry.type === 'percentage' ? 'fixed' : 'percentage';
                this.setDiscounts(list === 'line' ? owner : null, [...entries]);
                return true;
            }
            if (event.key === 'Escape') { event.preventDefault(); this.kbLeaveList(list, owner); return true; }
            if (event.key === 'Delete' && ctrl && !event.shiftKey) {
                event.preventDefault();
                this.kbRemoveFromList(list, owner, index);
                if (entries.length > 1) this.kbFocusListRow(list, owner, Math.min(index, entries.length - 2));
                else this.kbLeaveList(list, owner);
                return true;
            }
            if (event.altKey && !event.ctrlKey && !event.metaKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown') && list !== 'expense') {
                event.preventDefault();
                const direction = event.key === 'ArrowDown' ? 1 : -1;
                this.moveDiscount(list === 'line' ? owner : null, index, direction);
                const target = Math.max(0, Math.min(entries.length - 1, index + direction));
                this.kbFocus(() => this.listRows(list, owner)[target]?.querySelector(`[data-grn-step="${step}"]`) ?? null);
                return true;
            }
            if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey) return false;
            event.preventDefault();
            if (event.repeat) return true;
            const last = index === entries.length - 1;
            const steps = [...row.querySelectorAll('[data-grn-step]')].filter(visible);
            if (!event.shiftKey && last && steps.indexOf(el) === 0 && this.listBlank(list, entry)) {
                // Enter on a new row left empty: done with this list.
                this.kbRemoveFromList(list, owner, index);
                this.kbLeaveList(list, owner);
                return true;
            }
            const next = steps[steps.indexOf(el) + (event.shiftKey ? -1 : 1)];
            if (next) { next.focus(); try { next.select?.(); } catch { /* a select */ } return true; }
            if (event.shiftKey) { if (index > 0) this.kbFocusListRow(list, owner, index - 1, true); return true; }
            if (!last) { this.kbFocusListRow(list, owner, index + 1); return true; }
            this.kbAddToList(list, owner);
            return true;
        },

        // ── The payment, from the keyboard ───────────────────────────────
        // As in the till's payment panel: ← → ↑ ↓ pick the method, Enter
        // takes it and walks its details (reference, cheque number, bank,
        // date…); for a split payment, Enter on the last box of the last
        // row adds the next payment while some of the total is still
        // unallocated. Once everything is in, Enter lands on Save GRN.
        payFields() {
            if (typeof document === 'undefined') return [];
            const seen = new Set();
            return [...document.querySelectorAll('[data-grn-pay] input:not([type=hidden]), [data-grn-pay] select, [data-grn-pay] textarea, [data-grn-pay] button.fi-select-input-btn')]
                .filter(el => visible(el) && !el.readOnly && !el.closest('.fi-select-input-dropdown') && el.type !== 'checkbox')
                .filter(el => {
                    if (el.type !== 'radio') return true;
                    // A group of options is one stop: the one picked, else the first.
                    if (seen.has(el.name)) return false;
                    seen.add(el.name);
                    return true;
                })
                .map(el => el.type === 'radio' ? (document.querySelector(`[data-grn-pay] input[type=radio][name="${CSS.escape(el.name)}"]:checked`) || el) : el);
        },
        kbFocusPayment() {
            const first = this.payFields()[0];
            if (!first) { this.scanNotice = ''; this.lookupError = 'Choose the supplier first (F3): a payment is made to a supplier.'; return; }
            this.lookupError = '';
            first.focus();
            first.scrollIntoView?.({ block: 'nearest' });
        },
        // Waits for the server's answer to have redrawn the form: until
        // `ready` says so, or a few seconds at most.
        afterServer(ready, timeout = 4000) {
            const start = now();
            return new Promise(resolve => {
                const check = () => (ready() || now() - start > timeout ? resolve() : requestAnimationFrame(check));
                requestAnimationFrame(check);
            });
        },
        kbFocusEl(el) { if (!el) return; el.focus(); try { el.select?.(); } catch { /* not a text field */ } el.scrollIntoView?.({ block: 'nearest' }); },
        kbPayKeys(event) {
            const el = event.target;
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            if (event.key === 'Escape') { event.preventDefault(); this.kbFocusSearch(); return true; }
            if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey || el?.closest?.('.fi-select-input')) return false;
            event.preventDefault();
            if (event.repeat) return true;
            if (el.type === 'radio') {
                const name = el.name;
                const after = () => {
                    const fields = this.payFields();
                    const at = fields.findIndex(field => field.type === 'radio' && field.name === name);
                    this.kbPayNext(fields[at + 1] ?? null);
                };
                if (!el.checked) {
                    el.checked = true;
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                    el.dispatchEvent(new Event('input', { bubbles: true }));
                    // The fields this method needs arrive with the server's answer.
                    const before = this.payFields().length;
                    this.afterServer(() => this.payFields().length !== before, 1500).then(after);
                } else after();
                return true;
            }
            const fields = this.payFields();
            const index = fields.indexOf(el);
            if (event.shiftKey) { this.kbFocusEl(fields[index - 1]); return true; }
            if (!plain) return true;
            this.kbPayNext(fields[index + 1] ?? null);
            return true;
        },
        // On to the next payment box; past the last, another split payment
        // while money is still unallocated, else Save GRN.
        kbPayNext(next) {
            if (next) { this.kbFocusEl(next); return; }
            const add = this.paymentType === 'split' && (this.paymentAllocationDifference() ?? 1) > 0 ? this.payAddButton() : null;
            if (add) {
                const before = this.payMethodBoxes().length;
                add.click();
                this.afterServer(() => this.payMethodBoxes().length > before).then(() => this.kbFocusEl(this.payMethodBoxes().at(-1)));
                return;
            }
            const save = this.saveButton();
            if (save) { save.focus(); this.lookupError = ''; this.scanNotice = 'Payment done — Enter saves the GRN.'; }
        },
        payAddButton() { return [...document.querySelectorAll('[data-grn-pay] button')].find(button => visible(button) && button.textContent.trim() === 'Add payment') ?? null; },
        payMethodBoxes() { return [...document.querySelectorAll('[data-grn-pay] select')]; },
        saveButton() { return document.querySelector('.fi-form-actions button[type=submit]'); },
        // ── How a row's Cost Price is worked out (the ⓘ, or i on the row) ─
        costInfoKey: null, costInfoStyle: '',
        toggleCostInfo(key, anchor = null) {
            if (this.costInfoKey === key) { this.closeCostInfo(); return; }
            const button = anchor || this.kbRow(key)?.querySelector('[data-grn-cost-btn]');
            if (!button) return;
            const rect = button.getBoundingClientRect();
            const width = Math.min(26 * 16, window.innerWidth - 16);
            const left = Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8));
            const below = window.innerHeight - rect.bottom > 300 || rect.top < 300;
            this.costInfoStyle = `left: ${left}px; width: ${width}px; ` + (below ? `top: ${rect.bottom + 6}px;` : `bottom: ${window.innerHeight - rect.top + 6}px;`);
            this.costInfoKey = key;
        },
        closeCostInfo(refocus = false) {
            const key = this.costInfoKey;
            this.costInfoKey = null;
            if (refocus && key && this.items[key]) this.kbFocusCell(key, this.lastField || 'quantity');
        },
        costInfoRow() { return this.costInfoKey !== null && this.items[this.costInfoKey] ? { key: this.costInfoKey, line: this.items[this.costInfoKey] } : null; },
        // Every key inside the receipt table.
        kbKeydown(event) {
            if (event.key?.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) lastPrintableAt = now();
            const el = event.target;
            if (this.supplierPrompt) {
                if (event.key === 'Escape') { event.preventDefault(); this.closeSupplierPrompt(); }
                return;
            }
            if (this.priceApprovalOpen) {
                if (event.key === 'Escape') { event.preventDefault(); this.cancelPriceApproval(); }
                return;
            }
            if (this.showBarcodeModal) {
                if (event.key === 'Escape') { event.preventDefault(); this.closeLabels(); }
                else if (event.key === 'Enter' && el?.tagName !== 'SELECT') { event.preventDefault(); if (!event.repeat) this.printSelectedBarcodes(); }
                return;
            }
            if (event.defaultPrevented) return;
            if (this.costInfoKey !== null && event.key === 'Escape') { event.preventDefault(); this.closeCostInfo(true); return; }
            if (this.kbListKeys(event)) return;
            const field = el?.dataset?.kbField;
            const key = el?.closest?.('[data-kb-row]')?.dataset.kbRow;
            if (!field || !key || !this.items[key]) {
                // Any other box: Enter on to the next box, never the form's own submit.
                if (event.key === 'Enter' && el?.tagName === 'INPUT' && !['checkbox', 'radio'].includes(el.type)) { event.preventDefault(); this.kbNextInput(el); }
                return;
            }
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            const rowCell = !['serials', 'expiry_date', 'manufacture_date'].includes(field);
            // % on a row: a discount on this line, straight into its amount.
            if (rowCell && event.key === '%' && !ctrl && !event.altKey && this.costs()) {
                event.preventDefault();
                if (!this.expanded[key]) { this.expanded[key] = true; this.autoExpanded[key] = true; }
                this.kbAddToList('line', key);
                return;
            }
            // i on a row: how its Cost Price is worked out.
            if (rowCell && (event.key === 'i' || event.key === 'I') && !ctrl && !event.altKey) {
                event.preventDefault();
                this.toggleCostInfo(key);
                return;
            }
            if (field === 'product') return this.kbProductKeys(event, key, plain, ctrl);
            // A locked price: typing in it asks for the approval password.
            if (el.readOnly && el.dataset.priceField && event.key.length === 1 && !ctrl && !event.altKey) {
                event.preventDefault();
                this.requestPriceEdit(el.dataset.priceField);
                return;
            }
            if (field === 'serials') return this.kbSerialKeys(event, key, el, ctrl);
            const extra = field === 'expiry_date' || field === 'manufacture_date';
            if ('kbNumeric' in (el.dataset || {}) && event.key.length === 1 && !ctrl && !event.altKey) {
                // + and - on a quantity just arrived at: one more, one fewer.
                if ((event.key === '+' || event.key === '-') && field === 'quantity' && this.kbUntouched(key, field)) {
                    event.preventDefault();
                    this.kbBump(key, event.key === '+' ? 1 : -1);
                    this.cellStart = { key, field, value: this.items[key].quantity };
                    try { el.select(); } catch { /* gone */ }
                    return;
                }
                // Numbers only: a stray letter never becomes a price.
                if (!/[\d.]/.test(event.key)) { event.preventDefault(); return; }
            }
            if (ctrl && !event.shiftKey && (event.key === 'z' || event.key === 'Z') && this.kbUntouched(key, field) && this.removedRows.length) {
                event.preventDefault();
                this.kbUndoRemove();
                return;
            }
            switch (event.key) {
                case 'Enter':
                    event.preventDefault();
                    if (event.repeat) return;
                    if (ctrl) { this.kbCollapse(key); this.kbFocusSearch(); return; }
                    if (extra) {
                        if (field === 'expiry_date' && blank(el.value) && pendingExtra(this.items[key], this.product(this.items[key])) === 'expiry_date') {
                            this.scanNotice = ''; this.lookupError = `${this.productName(this.items[key])}: enter the expiry date, or press Esc to leave it for now.`;
                            return;
                        }
                        this.lookupError = '';
                        this.kbFinishRow(key, field === 'expiry_date' ? 'expiry_date' : null);
                        return;
                    }
                    this.kbStep(key, field, event.shiftKey ? -1 : 1);
                    return;
                case 'ArrowDown':
                case 'ArrowUp':
                    if (!plain || extra) return;
                    event.preventDefault();
                    this.kbMoveRow(key, field, event.key === 'ArrowDown' ? 1 : -1);
                    return;
                case 'PageDown':
                case 'PageUp':
                    if (!plain || extra) return;
                    event.preventDefault();
                    this.kbMoveRow(key, field, event.key === 'PageDown' ? 10 : -10);
                    return;
                case 'ArrowLeft':
                case 'ArrowRight':
                    if (!plain || extra) return;
                    event.preventDefault();
                    this.kbMoveCell(key, field, event.key === 'ArrowRight' ? 1 : -1);
                    return;
                case 'Tab':
                    if (extra || event.ctrlKey || event.altKey || event.metaKey) return;
                    event.preventDefault();
                    this.kbMoveCell(key, field, event.shiftKey ? -1 : 1, true);
                    return;
                case 'Home':
                case 'End':
                    if (!ctrl || extra) return;
                    event.preventDefault();
                    this.kbMoveRow(key, field, event.key === 'End' ? Infinity : -Infinity);
                    return;
                case 'Escape':
                    event.preventDefault();
                    // A value typed over: put back. Otherwise, out of the row.
                    if (this.kbRevert(key, field, el)) return;
                    this.kbCollapse(key);
                    this.kbFocusSearch();
                    return;
                case 'Delete':
                    if (!ctrl || event.shiftKey) return;
                    event.preventDefault();
                    this.kbRemoveRow(key, extra ? 'quantity' : field);
                    return;
            }
        },
        // The product cell: Enter, or the first letter of a name, opens the
        // row's own search to put another product on it.
        kbProductKeys(event, key, plain, ctrl) {
            const printable = event.key.length === 1 && !ctrl && !event.altKey && event.key !== ' ';
            if ((plain && event.key === 'Enter') || printable) {
                event.preventDefault();
                if (event.repeat && event.key === 'Enter') return;
                this.searchInRow(key);
                if (printable) { this.rowSearch = event.key; this.searchProducts(); }
                return;
            }
            switch (event.key) {
                case 'ArrowDown':
                case 'ArrowUp':
                case 'PageDown':
                case 'PageUp':
                    if (!plain) return;
                    event.preventDefault();
                    this.kbMoveRow(key, 'product', { ArrowDown: 1, ArrowUp: -1, PageDown: 10, PageUp: -10 }[event.key]);
                    return;
                case 'ArrowRight':
                case 'ArrowLeft':
                    if (!plain) return;
                    event.preventDefault();
                    this.kbMoveCell(key, 'product', event.key === 'ArrowRight' ? 1 : -1);
                    return;
                case 'Tab':
                    if (event.ctrlKey || event.altKey || event.metaKey) return;
                    event.preventDefault();
                    this.kbMoveCell(key, 'product', event.shiftKey ? -1 : 1, true);
                    return;
                case 'Escape':
                    event.preventDefault();
                    this.kbFocusSearch();
                    return;
                case 'Delete':
                    if (!ctrl || event.shiftKey) return;
                    event.preventDefault();
                    this.kbRemoveRow(key, 'product');
                    return;
                case 'z':
                case 'Z':
                    if (!ctrl || event.shiftKey || !this.removedRows.length) return;
                    event.preventDefault();
                    this.kbUndoRemove();
            }
        },
        // The entry row's search box, under the last row: what is scanned or
        // typed there goes onto the receipt (kbSearchEnter). The till's quick
        // keys work here too: "6*" makes the next item six of it, + and - on
        // an empty box add or take one from the row last worked on, ↑ goes
        // up into the rows, Ctrl+Z brings back the row last removed.
        kbEntryKeys(event) {
            const el = event.target;
            const typed = String(el?.value ?? '').trim();
            const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
            const ctrl = (event.ctrlKey || event.metaKey) && !event.altKey;
            const shown = this.pickerOpen && typed !== '';
            if (event.key === '*' && !ctrl && !event.altKey) {
                // A count, not a code: a few digits at most.
                if (/^\d{1,5}(\.\d{1,4})?$/.test(typed) && Number(typed) > 0) {
                    event.preventDefault();
                    this.pendingQty = round(Number(typed), 4);
                    this.search = ''; if (el) el.value = '';
                    this.pickerOpen = false; this.lookupError = ''; this.scanNotice = '';
                    return;
                }
                if (!typed) { event.preventDefault(); const key = this.kbLastKey(); if (key) this.kbFocusCell(key, 'quantity'); }
                return;
            }
            if ((event.key === '+' || event.key === '-') && !ctrl && !event.altKey && !typed) {
                event.preventDefault();
                const key = this.kbLastKey();
                if (key) this.kbBump(key, event.key === '+' ? 1 : -1);
                return;
            }
            switch (event.key) {
                case 'Enter':
                    if (event.ctrlKey || event.metaKey || event.altKey) return;
                    event.preventDefault();
                    this.kbSearchEnter(event);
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
                    if (this.kbLastKey()) { this.pickerOpen = false; this.kbFocusCell(this.rows().at(-1).key, this.lastField || 'quantity'); }
                    return;
                case 'PageUp':
                    if (!plain || !this.rows().length) return;
                    event.preventDefault();
                    this.pickerOpen = false;
                    this.kbFocusCell(this.rows().at(Math.max(-this.rows().length, -10)).key, this.lastField || 'quantity');
                    return;
                case 'Escape':
                    event.preventDefault();
                    if (typed) { this.search = ''; if (el) el.value = ''; this.invalidateSearch(); this.pickerOpen = false; }
                    else if (this.pendingQty !== null) this.pendingQty = null;
                    else { this.pickerOpen = false; this.replacingKey = null; this.lookupError = ''; }
                    return;
                case 'z':
                case 'Z':
                    if (!ctrl || event.shiftKey || typed || !this.removedRows.length) return;
                    event.preventDefault();
                    this.kbUndoRemove();
            }
        },
        // The row the quick keys of the entry box act on: the one last worked on, else the last.
        kbLastKey() { return this.items[this.lastRowKey] ? this.lastRowKey : this.rows().at(-1)?.key ?? null; },
        // Where the cursor is: its row and column light up, and what the cell
        // holds now is what Esc goes back to.
        kbFocusIn(event) {
            const el = event.target;
            const field = el?.dataset?.kbField;
            const key = el?.closest?.('[data-kb-row]')?.dataset.kbRow;
            if (!field || !key || !this.items[key]) { this.activeKey = null; this.activeField = null; this.cellStart = null; return; }
            this.activeKey = key; this.activeField = field; this.lastRowKey = key;
            if (!['product', 'serials', 'manufacture_date', 'expiry_date'].includes(field)) this.lastField = field;
            this.cellStart = { key, field, value: this.kbValue(key, field) };
        },
        // A cell's value as the row holds it (the max. discount is the Last Price's).
        kbValue(key, field) { const line = this.items[key]; return line ? line[field === 'max_discount' ? 'discount_limit_price' : field] : undefined; },
        kbUntouched(key, field) {
            const start = this.cellStart;
            return !start || start.key !== key || start.field !== field || String(start.value ?? '') === String(this.kbValue(key, field) ?? '');
        },
        // Esc on a cell typed over: its value as the cursor found it.
        kbRevert(key, field, el) {
            if (this.kbUntouched(key, field)) return false;
            const line = this.items[key];
            line[field === 'max_discount' ? 'discount_limit_price' : field] = this.cellStart.value;
            if (field === 'max_discount' && el) el.value = this.maxDiscountOf(line);
            this.$nextTick?.(() => { try { el?.select?.(); } catch { /* not a text field */ } });
            return true;
        },
        // One more or one fewer on a row; never down to nothing (Ctrl+Del removes
        // a row), unless it still has free units.
        kbBump(key, delta) {
            const line = this.items[key];
            if (!line) return;
            const next = round((Number(line.quantity) || 0) + delta, 4);
            if (next < 0 || (next === 0 && !(Number(line.free_quantity) > 0))) { this.scanNotice = ''; this.lookupError = `${this.productName(line)}: there is only ${quantityText(line.quantity)}. Ctrl+Del removes the row.`; return; }
            line.quantity = next;
            this.lookupError = '';
            this.scanNotice = `${this.productName(line)}: ${quantityText(next)} on row ${this.rows().findIndex(row => row.key === key) + 1}.`;
        },
        // Along a row (← → Tab), product cell included; Tab carries on into
        // the next row, and from the last cell of the last row to the entry box.
        kbMoveCell(key, field, direction, wrap = false) {
            const order = this.kbOrder(key, true);
            let index = order.indexOf(field) + direction;
            for (; index >= 0 && index < order.length; index += direction) {
                if (visible(this.kbCell(key, order[index]))) { this.kbFocusCell(key, order[index]); return; }
            }
            if (!wrap) return;
            const keys = this.rows().map(row => row.key);
            const target = keys[keys.indexOf(key) + direction];
            if (!target) { if (direction > 0) this.kbFocusSearch(); return; }
            const next = this.kbOrder(target, true).filter(name => visible(this.kbCell(target, name)));
            if (next.length) this.kbFocusCell(target, direction > 0 ? next[0] : next.at(-1));
        },
        kbReveal(key) {
            if (!this.$root || typeof requestAnimationFrame === 'undefined') return;
            this.$nextTick?.(() => requestAnimationFrame(() => this.kbRow(key)?.scrollIntoView?.({ block: 'nearest' })));
        },
        kbUndoRemove() {
            const last = this.removedRows.pop();
            if (!last) return;
            const entries = Object.entries(this.items || {});
            entries.splice(Math.min(last.index, entries.length), 0, [last.key, last.line]);
            this.items = Object.fromEntries(entries);
            this.lookupError = '';
            this.scanNotice = `Brought back ${this.productName(last.line)}.`;
            this.kbFocusCell(last.key, 'quantity');
        },
        // A row taken off with its × or Ctrl+Del; Ctrl+Z puts it back.
        removeRow(key) {
            const index = Object.keys(this.items || {}).indexOf(String(key));
            if (index === -1) return;
            this.removedRows = [...this.removedRows.slice(-19), { key, index, line: this.items[key] }];
            this.removeLine(key);
            delete this.autoExpanded[key];
            if (this.lastRowKey === key) this.lastRowKey = null;
            this.scanNotice = `Removed ${this.productName(this.removedRows.at(-1).line)}. Ctrl+Z brings it back.`;
        },
        // What the status line says when nothing has just happened.
        idleText() {
            if (this.catalogueLoading) return 'Loading the products…';
            return this.rows().length
                ? 'Scan the next item. Type 6* first to receive 6 of it.'
                : 'Ready — scan the first item, or type its name or code.';
        },
        // For the templates.
        values(value) { return values(value); },
        numeric(value) { return numeric(value); },
        received(line) { return received(line); },
        units() { return round(this.rows().reduce((sum, row) => sum + (numeric(received(row.line)) ? Number(received(row.line)) : 0), 0), 4); },
        // Everything received, and how many of it came free.
        unitsText() { const free = this.freeUnits(); return `${quantityText(this.units())} units${free > 0 ? ` (${quantityText(free)} free)` : ''}`; },
        quantityText(value) { return quantityText(value); },
        // What a row's details hold, shown on the row so nothing hides behind F4.
        rowBadges(row) {
            const line = row.line;
            const product = this.product(line);
            const badges = [];
            if (this.foreign(line)) badges.push({ text: 'Not from this supplier', tone: 'warn' });
            if (product.is_batch_tracked && product.is_expiry_tracked) {
                badges.push(blank(line.expiry_date) ? { text: 'Expiry date needed', tone: 'warn' } : { text: `Exp. ${line.expiry_date}`, tone: 'plain' });
            }
            if (product.is_serial_tracked) {
                const count = values(line.serial_numbers).length;
                const need = Number(received(line) || 0);
                badges.push({ text: `${count}/${quantityText(need)} serials`, tone: count === need ? 'plain' : 'warn' });
            }
            const discounts = values(line.discounts).length;
            if (discounts) badges.push({ text: `${discounts} discount${discounts === 1 ? '' : 's'}`, tone: 'info' });
            return badges;
        },
        // The serial numbers: one a line, typed or scanned. Enter on an empty
        // line, or the one that makes up the quantity, finishes the row.
        kbSerialKeys(event, key, el, ctrl) {
            if (event.key === 'Escape') { event.preventDefault(); this.kbCollapse(key); this.kbFocusSearch(); return; }
            if (event.key !== 'Enter' || event.shiftKey || event.altKey) return;
            const before = el.value.slice(0, el.selectionStart ?? el.value.length);
            const current = before.slice(before.lastIndexOf('\n') + 1).trim();
            this.updateSerials(key, el.value);
            const enough = values(this.items[key].serial_numbers).length >= Number(received(this.items[key]) || 0);
            if (!ctrl && current && !enough) return; // a new line for the next serial
            event.preventDefault();
            this.kbFinishRow(key, 'serials');
        },
        // Up and down the rows, the same column (PageUp/PageDown ten at a
        // time, Ctrl+Home/End to either end). Down from the last row is the
        // entry box under it.
        kbMoveRow(key, field, direction) {
            const keys = this.rows().map(row => row.key);
            const index = keys.indexOf(key);
            if (direction > 0 && index === keys.length - 1) { this.kbFocusSearch(); return; }
            const target = keys[Math.max(0, Math.min(keys.length - 1, index + direction))];
            if (target && target !== key) this.kbFocusCell(target, field);
        },
        kbRemoveRow(key, field) {
            const keys = this.rows().map(row => row.key);
            const index = keys.indexOf(key);
            const target = keys[index + 1] ?? keys[index - 1];
            this.removeRow(key);
            if (target) this.kbFocusCell(target, field); else this.kbFocusSearch();
        },
        kbNextInput(el) {
            const inputs = [...this.$root.querySelectorAll('input:not([type=hidden]):not([type=checkbox]), select, textarea')].filter(visible);
            const next = inputs[inputs.indexOf(el) + 1];
            if (next) { next.focus(); try { next.select?.(); } catch { /* not a text field */ } }
        },
        cancelPriceApproval() {
            this.priceApprovalOpen = false; this.priceApprovalCode = ''; this.priceApprovalError = '';
            const field = this.priceApprovalField;
            if (field) this.kbFocus(() => document.querySelector(`[data-price-field="${field}"]`));
        },
        calculateLabelCount() {
            if (this.selectedBarcodes.length === 0) return 0;
            let count = 0;
            for (const key of this.selectedBarcodes) {
                const row = this.rows().find(r => r.key === key);
                if (!row) continue;
                if (this.barcodeQuantityMode === 'grn') {
                    count += Number(received(row.line)) || 0;
                } else if (this.barcodeQuantityMode === 'one') {
                    count += 1;
                } else if (this.barcodeQuantityMode === 'fixed') {
                    count += Number(this.barcodeFixedCopies) || 1;
                }
            }
            return count;
        },
        // Labels (F9): every product on the receipt ticked to start with —
        // usually all of it is being labelled — and Enter prints.
        openLabels() {
            const keys = this.rows().filter(row => row.line.product_id).map(row => row.key);
            if (!keys.length) { this.scanNotice = ''; this.lookupError = 'Add the goods first: labels are printed for the products on this GRN.'; return; }
            this.selectedBarcodes = keys;
            this.labelError = '';
            this.showBarcodeModal = true;
            this.kbFocus(() => this.$refs.labelsPrint);
        },
        closeLabels() { this.showBarcodeModal = false; this.labelError = ''; this.kbFocusSearch(); },
        allLabelsSelected() { return this.rows().filter(row => row.line.product_id).every(row => this.selectedBarcodes.includes(row.key)); },
        toggleAllLabels() {
            this.selectedBarcodes = this.allLabelsSelected() ? [] : this.rows().filter(row => row.line.product_id).map(row => row.key);
        },
        printSelectedBarcodes() {
            if (this.selectedBarcodes.length === 0) {
                this.labelError = 'Tick at least one product.';
                return;
            }

            // Build product data to send to Livewire
            const productData = this.selectedBarcodes.map(key => {
                const row = this.rows().find(r => r.key === key);
                if (!row) return null;
                return {
                    product_id: row.line.product_id,
                    quantity: received(row.line),
                };
            }).filter(p => p !== null);

            // Call Livewire method to print barcodes
            this.$wire.call('printGrnBarcodes', productData, this.barcodeQuantityMode, this.barcodeFixedCopies, this.barcodeSize, this.barcodeShowPrice)
                .then(() => this.closeLabels())
                .catch(() => { this.labelError = 'The labels could not be prepared. Check the connection and try again.'; });
        },
    });
})();
