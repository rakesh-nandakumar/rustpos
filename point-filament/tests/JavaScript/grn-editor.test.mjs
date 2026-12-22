import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/grn-editor.js', import.meta.url), 'utf8');
const catalogSearch = readFileSync(new URL('../../resources/views/filament/partials/catalog-search-script.blade.php', import.meta.url), 'utf8')
    .replace(/\{\{--[\s\S]*?--\}\}/, '').replace('<script>', '').replace('</script>', '');
const window = {};
runInNewContext(catalogSearch, { window, WeakMap, Map });
runInNewContext(source, { window, Date, console, Set, Map, WeakMap });
const plain = value => JSON.parse(JSON.stringify(value));
const discount = (value, type = 'fixed', scope) => ({ label: 'Promotion', type, value, ...(scope ? { scope } : {}) });

test('supplier changes finish rendering before starting renderless product lookups', async () => {
    const watchers = {};
    const events = [];
    let finishCommit;
    const editor = window.VellixGrnEditor({ items: {}, supplierPath: 'data.supplier_id' });
    editor.$watch = (path, callback) => { watchers[path] = callback; };
    editor.$wire = { $commit: () => new Promise(resolve => { finishCommit = resolve; }) };
    editor.loadCatalogue = () => events.push('catalogue');
    editor.refreshSupplierPrices = () => events.push('prices');
    editor.init();
    events.length = 0;

    const update = watchers['$wire.data.supplier_id']();
    assert.deepEqual(events, []);
    finishCommit();
    await update;
    assert.deepEqual(events, ['prices', 'catalogue']);
});

test('browser previews match the authoritative PHP calculator across discount combinations and rounding', () => {
    const fixtures = [
        { lines: [{ quantity: 12, unit_cost: 100, free_quantity: 2, discounts: [discount(10, 'fixed', 'unit'), discount(10, 'percentage', 'unit'), discount(100, 'fixed', 'line'), discount(10, 'percentage', 'line')] }], discounts: [discount(39), discount(10, 'percentage'), discount(40)] },
        { lines: [{ quantity: 13, unit_cost: 1000, free_quantity: 1 }], discounts: [{ ...discount(1500), minimum_amount: 12000, minimum_quantity: 13 }, { ...discount(500), minimum_amount: 12000 }, { ...discount(100), minimum_quantity: 14 }] },
        { lines: [{ quantity: 1, unit_cost: 1 }, { quantity: 1, unit_cost: 1 }, { quantity: 1, unit_cost: 1 }, { quantity: 2, unit_cost: 10, free_quantity: 2 }], discounts: [discount(0.01), discount(50, 'percentage')] },
        { lines: [{ quantity: 3.25, unit_cost: '100.005', batch_cost: '80.005', free_quantity: 0.25, discounts: [discount(12.3456, 'percentage', 'line')] }], discounts: [discount(10.01)] },
        { lines: [{ quantity: 5, unit_cost: null }, { quantity: 2, unit_cost: 10 }], discounts: [] },
        { lines: [{ quantity: 5, unit_cost: 100 }], discounts: [discount(100, 'percentage')] },
        // Cost Price typed in: over a calculated one, on its own, and with free goods it already covers.
        { lines: [{ quantity: 12, unit_cost: 100, free_quantity: 2, cost_override: '90.123456' }, { quantity: 12, free_quantity: 2, cost_override: 75 }], discounts: [discount(100)] },
        // Free goods across the whole bill: beside paid lines, on a wholly free line, with nothing free, with a cost unknown.
        { freeGoods: 'bill', lines: [{ quantity: 12, unit_cost: 100, free_quantity: 2 }, { quantity: 5, unit_cost: 200 }], discounts: [discount(200)] },
        { freeGoods: 'bill', lines: [{ quantity: 10, unit_cost: 33.33, discounts: [discount(7.5, 'percentage', 'unit')] }, { quantity: 2, unit_cost: 45, free_quantity: 2 }], discounts: [discount(1.01)] },
        { freeGoods: 'bill', lines: [{ quantity: 3, unit_cost: 1 }, { quantity: 3, unit_cost: 1 }], discounts: [discount(0.01)] },
        { freeGoods: 'bill', lines: [{ quantity: 5, unit_cost: null }, { quantity: 4, unit_cost: 10, free_quantity: 1 }], discounts: [] },
    ];
    for (let index = 1; index <= 80; index++) {
        fixtures.push({ lines: [1, 2, 3].map(multiplier => ({ quantity: multiplier + index / 10,
            unit_cost: index * 1.11, free_quantity: 0.1,
            discounts: [discount(7.5, 'percentage', 'unit'), discount(0.01, 'fixed', 'line')] })),
        discounts: [discount(0.03), discount(5.5, 'percentage'), { ...discount(1), minimum_amount: 5000 }], freeGoods: index % 2 ? 'bill' : 'item' });
    }
    const php = spawnSync('php', ['-r', 'require "vendor/autoload.php"; $calculator = new App\\Services\\GrnDiscountCalculator; $fixtures = json_decode(stream_get_contents(STDIN), true); echo json_encode(array_map(fn ($fixture) => $calculator->calculate($fixture["lines"], $fixture["discounts"], $fixture["freeGoods"] ?? "item"), $fixtures));'],
        { input: JSON.stringify(fixtures), encoding: 'utf8', cwd: new URL('../..', import.meta.url) });
    assert.equal(php.status, 0, php.stderr);
    const expected = JSON.parse(php.stdout);
    fixtures.forEach((fixture, index) => assert.deepEqual(plain(window.VellixGrnPricing.calculate(fixture.lines, fixture.discounts, fixture.freeGoods)), expected[index], `Fixture ${index}`));
});

test('adding editing removing and reordering discounts and items never calls the server', () => {
    let calls = 0;
    const editor = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    editor.$wire = { grnProductOptions() { calls++; throw new Error('Unexpected request'); } };
    const key = editor.addLine();
    Object.assign(editor.items[key], { quantity: 10, unit_cost: 100, free_quantity: 2, sale_price: 200 });
    editor.addDiscount(key);
    Object.assign(editor.items[key].discounts[0], { value: 10, scope: 'unit' });
    editor.addDiscount(null);
    editor.billDiscounts[0].value = 50;
    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, 850);
    editor.addDiscount(null);
    editor.billDiscounts[1].type = 'percentage';
    editor.billDiscounts[1].value = 10;
    editor.moveDiscount(null, 1, -1);
    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, 760);
    editor.removeDiscount(null, 0);
    editor.removeDiscount(key, 0);
    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, 950);
    editor.updateSerials(key, 'ONE\nTWO, THREE');
    assert.deepEqual(plain(editor.items[key].serial_numbers), [{ serial: 'ONE' }, { serial: 'TWO' }, { serial: 'THREE' }]);
    editor.removeLine(key);
    assert.equal(editor.rows().length, 0);
    assert.equal(calls, 0);
});

test('invalid discounts produce an immediate error rather than a misleading total', () => {
    const editor = window.VellixGrnEditor({ items: { first: { product_id: 1, quantity: 5, free_quantity: -1, unit_cost: 100 } }, billDiscounts: [] });
    editor.recalculate();
    assert.equal(editor.pricing, null);
    assert.match(editor.pricingError, /free quantity/);
    editor.items.first.free_quantity = 0;
    editor.billDiscounts = [discount(501)];
    editor.recalculate();
    assert.match(editor.pricingError, /exceeds/);
});

test('Qty is what is paid for: the free units come on top, in stock, serials and labels but not in the goods total', () => {
    const items = { a: { product_id: 5, quantity: 10, free_quantity: '2', unit_cost: 100, serial_numbers: [], discounts: [] }, b: { product_id: 6, quantity: 0, free_quantity: 3, unit_cost: 50, discounts: [] } };
    const editor = window.VellixGrnEditor({ items, billDiscounts: [], costsEnabled: true, selectedBarcodes: ['a', 'b'], barcodeQuantityMode: 'grn' });
    editor.metadata[5] = { id: 5, name: 'Soap', is_serial_tracked: true };
    editor.recalculate();
    assert.equal(editor.pricingError, '');
    assert.equal(editor.pricing.header.net_total, 1000);
    assert.equal(editor.goodsTotal(), 1000);
    assert.equal(editor.linePricing('a').quantity, 12);
    assert.equal(editor.linePricing('a').effective_unit_cost, 83.333333);
    assert.equal(editor.linePricing('b').effective_unit_cost, 0);
    assert.equal(editor.unitsText(), '15 units (5 free)');
    assert.equal(editor.calculateLabelCount(), 15);
    assert.equal(editor.rowBadges({ key: 'a', line: items.a })[0].text, '0/12 serials');
    // What was typed stays as typed.
    assert.deepEqual([items.a.quantity, items.a.free_quantity], [10, '2']);
});

test('a browser draft from when Qty included the free units is converted to what is paid for', () => {
    const upgraded = plain(window.VellixGrnDraftUpgrade({ reference: 'A', items: { a: { quantity: '12', free_quantity: '2' }, b: { quantity: 4, free_quantity: 0 }, c: { quantity: 2, free_quantity: 2 } } }));
    assert.deepEqual(upgraded, { reference: 'A', items: { a: { quantity: 10, free_quantity: '2' }, b: { quantity: 4, free_quantity: 0 }, c: { quantity: 0, free_quantity: 2 } } });
});

test('the cheque amount follows the final net purchase total and clears when pricing is incomplete', () => {
    const editor = window.VellixGrnEditor({
        items: { first: { quantity: 2, unit_cost: 100, free_quantity: 0, discounts: [] } },
        billDiscounts: [discount(10)],
        expenses: [{ name: 'Delivery', amount: 20 }],
        paymentAmount: null,
        costsEnabled: true,
    });

    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, 210);
    assert.equal(editor.paymentAmount, editor.pricing.header.net_total);

    editor.billDiscounts = [];
    editor.items.first.unit_cost = null;
    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, null);
    assert.equal(editor.paymentAmount, null);
});

test('split payment totals show exact balance, remaining amount, and overpayment', () => {
    const editor = window.VellixGrnEditor({
        items: {},
        billDiscounts: [],
        paymentAllocations: [{ amount: '40.10' }, { amount: '59.90' }],
        costsEnabled: true,
    });
    editor.pricing = { header: { net_total: 100 } };

    assert.equal(editor.paymentAllocationTotal(), 100);
    assert.equal(editor.paymentAllocationDifference(), 0);
    assert.match(editor.paymentAllocationSummary(), /match the total after PRN credits/);

    editor.paymentAllocations[1].amount = '59.89';
    assert.equal(editor.paymentAllocationDifference(), 0.01);
    assert.match(editor.paymentAllocationSummary(), /remains to allocate/);

    editor.paymentAllocations[1].amount = '59.91';
    assert.equal(editor.paymentAllocationDifference(), -0.01);
    assert.match(editor.paymentAllocationSummary(), /overallocated/);

    editor.prnCredits = [{ amount: '20.00' }];
    editor.paymentAllocations = [{ amount: '40.10' }, { amount: '39.90' }];
    assert.equal(editor.paymentDue(), 80);
    assert.equal(editor.paymentAllocationDifference(), 0);
});

test('browser price levels match the authoritative PHP levels', () => {
    const fixtures = [];
    for (const selling of [null, 0, 80, 99.99, 100, 250.5]) for (const cost of [null, 0, 66.666667, 100]) for (const markup of [null, 0, 12.5, 20])
        for (const limit of [null, 0, 70, 95.55, 300]) for (const share of [0, 33.33, 50, 100]) for (const minimum of [null, 0, 84.995, 120])
            fixtures.push({ selling, cost, markup, limit, share, minimum });
    const php = spawnSync('php', ['-r', 'require "vendor/autoload.php"; echo json_encode(array_map(fn ($f) => App\\Support\\Pricing\\PriceLevels::resolve($f["selling"], $f["cost"], $f["markup"], $f["limit"], $f["share"], $f["minimum"]), json_decode(stream_get_contents(STDIN), true)));'],
        { input: JSON.stringify(fixtures), encoding: 'utf8', cwd: new URL('../..', import.meta.url), maxBuffer: 1 << 26 });
    assert.equal(php.status, 0, php.stderr);
    const expected = JSON.parse(php.stdout);
    fixtures.forEach((f, index) => assert.deepEqual(plain(window.VellixGrnPricing.priceLevels(f.selling, f.cost, f.markup, f.limit, f.share, f.minimum)), expected[index], JSON.stringify(f)));
});

test('the cost breakdown spreads free goods last and ends at the cost price', () => {
    const result = window.VellixGrnPricing.calculate([{ quantity: 12, unit_cost: 100, free_quantity: 2, discounts: [discount(10, 'fixed', 'unit'), discount(10, 'percentage', 'line')] }], [{ ...discount(90), label: 'Cash payment' }]);
    const steps = window.VellixGrnPricing.costSteps(result.items[0], result.header);
    assert.deepEqual(plain(steps.map(step => step.label)), ['Supplier Price', 'Unit discount', 'Line discount', 'Bill discounts', 'Net price', 'Free goods', 'Cost Price']);
    assert.deepEqual(plain(steps.map(step => step.line)), [1000, -100, -90, -90, 720, 0, 720]);
    assert.equal(steps.at(-2).unit, -12);
    assert.equal(steps.at(-1).unit, 60);
});

test('choosing another supplier refills only the prices the operator has not typed over', async () => {
    const list = { 1: { unit_cost: 80, sale_price: 150, discount_limit_price: 130 }, 2: { unit_cost: 90, sale_price: 160, discount_limit_price: null } };
    let supplier = 1;
    const editor = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true, branchPath: 'data.branch_id', supplierPath: 'data.supplier_id' });
    editor.$nextTick = () => {};
    editor.$wire = { $get: path => path === 'data.supplier_id' ? supplier : 7, grnProductOptions: async (search, ids, branch, supplierId) => ids.map(id => ({ id, markup_percentage: 10, ...list[supplierId] })) };
    editor.chooseProduct({ id: 5, base_unit_id: 1, markup_percentage: 10, ...list[1] });
    const line = editor.rows()[0].line;
    assert.deepEqual([line.unit_cost, line.sale_price, line.discount_limit_price], [80, 150, 130]);
    line.sale_price = 155;
    supplier = 2;
    await editor.refreshSupplierPrices();
    assert.deepEqual([line.unit_cost, line.sale_price, line.discount_limit_price], [90, 155, null]);
});

test('the filled-in cashier limit stays the supplier\'s max. discount below a selling price changed on the line', () => {
    const editor = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    editor.$nextTick = () => {};
    editor.chooseProduct({ id: 5, base_unit_id: 1, markup_percentage: 10, unit_cost: 80, sale_price: 150, discount_limit_price: 135, max_discount: 15 });
    const line = editor.rows()[0].line;
    assert.equal(line.discount_limit_price, 135);

    line.sale_price = 160;
    editor.recalculate();
    assert.equal(line.discount_limit_price, 145);

    // Typed over, the limit is the operator's and no longer moves.
    line.discount_limit_price = 140;
    line.sale_price = 170;
    editor.recalculate();
    assert.equal(line.discount_limit_price, 140);

    // A limit that came from the last lot, not the supplier's prices, never moves.
    const lot = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    lot.$nextTick = () => {};
    lot.chooseProduct({ id: 6, base_unit_id: 1, unit_cost: 80, sale_price: 150, discount_limit_price: 120, max_discount: null });
    lot.rows()[0].line.sale_price = 200;
    lot.recalculate();
    assert.equal(lot.rows()[0].line.discount_limit_price, 120);
});

test('an entered-cost Last Price is typed as a price or as the max. discount it leaves, and keeps that discount on a new selling price', () => {
    const editor = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    editor.$nextTick = () => {};
    // As SupplierPricing::prefill() sends it with Last Prices: the newest lot's 152 on 160.
    editor.chooseProduct({ id: 7, base_unit_id: 1, unit_cost: 100, sale_price: 160, discount_limit_price: 152, max_discount: 8, max_discount_type: 'fixed' });
    const line = editor.rows()[0].line;
    assert.equal(editor.maxDiscountOf(line), 8);

    line.sale_price = 170;
    editor.recalculate();
    assert.equal(line.discount_limit_price, 162);

    editor.setMaxDiscount(line, '20');
    assert.equal(line.discount_limit_price, 150);
    assert.equal(editor.maxDiscountOf(line), 20);

    // More than the price leaves a Last Price of 0; blank leaves none (the Selling Price).
    editor.setMaxDiscount(line, '500');
    assert.equal(line.discount_limit_price, 0);
    editor.setMaxDiscount(line, '');
    assert.equal(line.discount_limit_price, null);
    assert.equal(editor.maxDiscountOf(line), '');
});

test('a supplier answer that arrives late cannot overwrite a newer choice', async () => {
    const pending = [];
    const editor = window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1 } }, billDiscounts: [], costsEnabled: true, branchPath: 'data.branch_id', supplierPath: 'data.supplier_id' });
    editor.$wire = { $get: () => 1, grnProductOptions: () => new Promise(resolve => pending.push(resolve)) };
    const first = editor.refreshSupplierPrices();
    const second = editor.refreshSupplierPrices();
    pending[1]([{ id: 5, unit_cost: 20, sale_price: 30 }]);
    await second;
    pending[0]([{ id: 5, unit_cost: 99, sale_price: 99 }]);
    await first;
    assert.equal(editor.items.a.unit_cost, 20);
});

test('price levels show the minimum, the limit in force and what is wrong with them', () => {
    const editor = window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 10, unit_cost: 100, sale_price: 150 } }, billDiscounts: [], costsEnabled: true, cashierShare: 50 });
    editor.metadata = { 5: { markup_percentage: 20 } };
    editor.recalculate();
    const row = editor.rows()[0];
    assert.equal(editor.minimumFor(row), 120);
    assert.equal(editor.levelsFor(row).limit, 135);
    assert.equal(editor.levelWarning(row), '');
    row.line.discount_limit_price = 160;
    assert.match(editor.levelWarning(row), /cannot be above/);
    row.line.discount_limit_price = null;
    row.line.sale_price = 110;
    assert.match(editor.levelWarning(row), /below the minimum selling price/);
});

test('a minimum can be entered, with or without a markup, and the prices must stay in order', () => {
    const editor = window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 10, unit_cost: 100, sale_price: 150 } }, billDiscounts: [], costsEnabled: true, cashierShare: 50 });
    editor.metadata = { 5: { markup_percentage: null } };
    editor.recalculate();
    const row = editor.rows()[0];
    // No markup counts as 0%: the minimum is the Cost Price.
    assert.equal(editor.minimumFor(row), 100);
    assert.equal(editor.minimumSource(row), 'cost, no markup');
    assert.equal(editor.minimumSource(row, true), 'the Cost Price: the product has no markup');
    row.line.sale_price = 99;
    assert.match(editor.levelWarning(row), /below the minimum selling price of Rs\. 100\.00 \(the Cost Price: the product has no markup\)/);
    row.line.sale_price = 150;
    row.line.min_sale_price = '130';
    assert.equal(editor.minimumFor(row), 130);
    assert.equal(editor.minimumSource(row), 'Entered');
    assert.equal(editor.levelsFor(row).limit, 140);
    assert.equal(editor.levelWarning(row), '');
    row.line.discount_limit_price = 125;
    assert.match(editor.levelWarning(row), /cannot be below the minimum selling price/);
    row.line.discount_limit_price = null;
    row.line.min_sale_price = 151;
    assert.match(editor.levelWarning(row), /minimum selling price cannot be above the selling price/);
    row.line.min_sale_price = 90;
    assert.match(editor.levelWarning(row), /below the Cost Price/);
    // An entered minimum stands in for cost + markup.
    editor.metadata = { 5: { markup_percentage: 20 } };
    row.line.min_sale_price = 110;
    row.line.sale_price = 115;
    assert.equal(editor.calculatedMinimum(row), 120);
    assert.equal(editor.minimumFor(row), 110);
    assert.equal(editor.levelWarning(row), '');
    row.line.min_sale_price = '';
    assert.match(editor.levelWarning(row), /below the minimum selling price of Rs\. 120\.00 \(Cost Price \+ 20% markup\)/);
});

test('a typed cost price is dropped where the workspace only allows calculated ones', () => {
    const editor = window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1, unit_cost: 10, cost_override: 3 } }, billDiscounts: [], costsEnabled: true });
    editor.recalculate();
    assert.equal(editor.items.a.cost_override, null);
    assert.equal(editor.linePricing('a').effective_unit_cost, 10);
});

// ── Searching and scanning in the browser, as the POS does ────────────────
const CATALOGUE = [
    { id: 5, name: 'Already on the GRN', sku: 'S5', barcode: '4790000000005', unit_label: 'PCS', codes: [] },
    { id: 7, name: 'Soap', sku: 'S7', barcode: '4790000000017', unit_label: 'PCS', codes: [{ code: 'CTN-7', factor: 12, unit: 'Carton' }] },
    { id: 8, name: 'Soap dish 4790000000017', sku: 'S8', barcode: '4790000000017-9', unit_label: 'PCS', codes: [] },
    { id: 9, name: 'Aloe soap', sku: 'SL-100', barcode: null, unit_label: 'PCS', codes: [] },
];
const priced = id => ({ ...CATALOGUE.find(p => p.id === id), base_unit_id: 1, unit_cost: 80, sale_price: 120 });

async function editorWithCatalogue(items = {}, wire = {}) {
    const editor = window.VellixGrnEditor({ items, billDiscounts: [], costsEnabled: true, cashierShare: 50, branchPath: 'data.branch_id', supplierPath: 'data.supplier_id' });
    editor.$nextTick = () => {};
    editor.calls = [];
    editor.$wire = {
        $get: path => (path === 'data.branch_id' ? 3 : path === 'data.supplier_id' ? 11 : null),
        grnCatalogue: async supplier => { editor.calls.push(['grnCatalogue', supplier]); return { ok: true, products: CATALOGUE.map(p => ({ ...p })) }; },
        grnProductOptions: async (search, ids, branch, supplier) => { editor.calls.push(['grnProductOptions', ids, branch, supplier]); return ids.map(priced); },
        grnScanProduct: async (code, branch, supplier) => { editor.calls.push(['grnScanProduct', code, branch, supplier]); return { ok: false, message: `"${code}" is not one of the products Perfume House handles.` }; },
        ...wire,
    };
    await editor.loadCatalogue();
    editor.calls = editor.calls.filter(([name]) => name !== 'grnCatalogue');
    return editor;
}

test('the supplier\'s products are loaded once and searched in the browser, best match first', async () => {
    const editor = await editorWithCatalogue({ a: { product_id: 5, quantity: 1 } });

    // Each keystroke: no request at all.
    editor.search = 'soap';
    await editor.searchProducts();
    assert.deepEqual(plain(editor.calls), []);
    // A name that starts with it before one that merely contains it; the one on the GRN left out.
    assert.deepEqual(plain(editor.results.map(p => p.id)), [7, 8, 9]);

    editor.search = 'sl-1';
    await editor.searchProducts();
    assert.deepEqual(plain(editor.results.map(p => p.id)), [9]);

    // Picking one fetches that product's prices, and nothing else.
    editor.search = 'aloe';
    await editor.searchProducts();
    await editor.chooseHighlighted();
    assert.deepEqual(plain(editor.calls), [['grnProductOptions', [9], 3, 11]]);
    assert.equal(editor.rows()[1].line.product_id, 9);
    assert.equal(editor.rows()[1].line.unit_cost, 80);
});

test('a code scanned into the search box is the product with exactly that code, never the first name containing it', async () => {
    const editor = await editorWithCatalogue();

    // "Soap dish 4790000000017" and "4790000000017-9" contain the code; only Soap has it.
    editor.search = '4790000000017';
    await editor.searchProducts();
    await editor.chooseHighlighted();
    assert.equal(editor.rows().length, 1);
    assert.equal(editor.rows()[0].line.product_id, 7);
    assert.equal(editor.search, '');

    // The same code again: one more on its row. A SKU works the same way.
    editor.search = '4790000000017';
    await editor.chooseHighlighted();
    assert.equal(editor.rows()[0].line.quantity, 2);
    editor.search = 'sl-100';
    await editor.chooseHighlighted();
    assert.equal(editor.rows()[1].line.product_id, 9);
    assert.ok(! editor.calls.some(([name]) => name === 'grnScanProduct'));
});

test('a scan anywhere adds the product, again adds one more, and a carton adds its size', async () => {
    const editor = await editorWithCatalogue();

    await editor.onScan('4790000000017');
    assert.equal(editor.rows().length, 1);
    assert.equal(editor.rows()[0].line.product_id, 7);
    assert.equal(editor.rows()[0].line.quantity, 1);
    assert.equal(editor.scanNotice, 'Added Soap.');

    // Scans are taken in the order they arrive, each one more on the same row.
    editor.onScan('4790000000017');
    await editor.onScan('ctn-7');
    assert.equal(editor.rows().length, 1);
    assert.equal(editor.rows()[0].line.quantity, 14);
    assert.equal(editor.scanNotice, 'Soap: 14 on row 1 (a Carton of 12).');

    // Not among this supplier's products: the server says why, and nothing is added.
    await editor.onScan('OTHER-SUPPLIER-1');
    assert.deepEqual(plain(editor.calls.at(-1)), ['grnScanProduct', 'OTHER-SUPPLIER-1', 3, 11]);
    assert.match(editor.lookupError, /not one of the products Perfume House handles/);
    assert.equal(editor.rows().length, 1);

    // With a row's own search open (Add), the scan fills that row.
    editor.items = {};
    const key = editor.addAndSearch();
    await editor.onScan('CTN-7');
    assert.equal(editor.items[key].product_id, 7);
    assert.equal(editor.items[key].quantity, 12);
    assert.equal(editor.rowSearchKey, null);

    // Nothing happens behind the barcode-printing dialog.
    editor.showBarcodeModal = true;
    await editor.onScan('4790000000017');
    assert.equal(editor.items[key].quantity, 12);
});

test('Add opens a product search in a new row, and the product picked fills that row', async () => {
    const editor = await editorWithCatalogue({ a: { product_id: 5, quantity: 2, unit_cost: 10 } });

    const key = editor.addAndSearch();
    assert.equal(editor.rows().length, 2);
    assert.equal(editor.rowSearchKey, key);
    assert.equal(editor.pickerOpen, true);

    // What is typed in the row is what is searched.
    editor.rowSearch = 'aloe';
    await editor.searchProducts();
    assert.deepEqual(plain(editor.results.map(p => p.id)), [9]);
    await editor.chooseHighlighted();
    assert.equal(editor.items[key].product_id, 9);
    assert.equal(editor.items.a.product_id, 5);
    assert.equal(editor.rowSearchKey, null);
    assert.equal(editor.replacingKey, null);

    // Add again while a row's search is open: the earlier row's click outside does not undo it.
    const first = editor.addAndSearch();
    const second = editor.addAndSearch();
    editor.closeRowSearch(first);
    assert.equal(editor.rowSearchKey, second);
    editor.closeRowSearch(second);
    assert.equal(editor.rowSearchKey, null);
    assert.equal(editor.pickerOpen, false);
    assert.equal(editor.rows().length, 4);
});

test('the products on offer follow the supplier, and a late answer for the old one is ignored', async () => {
    const pending = [];
    const editor = await editorWithCatalogue();
    editor.$wire.grnCatalogue = supplier => new Promise(resolve => pending.push(resolve));
    const first = editor.loadCatalogue();
    const second = editor.loadCatalogue();
    pending[1]({ ok: true, products: [{ ...CATALOGUE[3] }] });
    await second;
    pending[0]({ ok: true, products: [{ ...CATALOGUE[1] }] });
    await first;
    editor.search = '';
    await editor.searchProducts();
    assert.deepEqual(plain(editor.results.map(p => p.id)), [9]);
});

test('a product that is not the supplier\x27s is refused with a prompt that stays up while scanning goes on', async () => {
    const editor = await editorWithCatalogue({}, {
        grnScanProduct: async code => ({ ok: false, reason: 'supplier', message: `"${code}" is bought from someone else.` }),
    });
    await editor.onScan('OTHER-1');
    assert.deepEqual(plain(editor.supplierPrompt.messages), ['"OTHER-1" is bought from someone else.']);
    assert.equal(editor.rows().length, 0);

    // The next good scan still lands, and the next bad one joins the prompt.
    await editor.onScan('4790000000017');
    await editor.onScan('OTHER-2');
    assert.equal(editor.rows().length, 1);
    assert.equal(editor.supplierPrompt.messages.length, 2);
});

test('choosing a supplier marks the lines that are not theirs and offers to remove only those', async () => {
    const editor = await editorWithCatalogue({ a: { product_id: 5, quantity: 1 }, b: { product_id: 7, quantity: 2 }, c: { product_id: 9, quantity: 1 } });
    editor.kbFocusSearch = () => {};
    // 11 is the chosen supplier: another's, its own, and one with none.
    editor.metadata = { 5: { id: 5, name: 'Theirs not', supplier_id: 12 }, 7: { id: 7, name: 'Soap', supplier_id: 11 }, 9: { id: 9, name: 'Loose', supplier_id: null } };
    editor.promptForeignRows();
    assert.deepEqual(plain(editor.supplierPrompt.keys), ['a', 'c']);
    assert.match(editor.supplierPrompt.messages[0], /2 items on this GRN are not from the chosen supplier: Theirs not, Loose/);
    assert.equal(editor.rowBadges(editor.rows()[0])[0].text, 'Not from this supplier');
    assert.equal(editor.foreign(editor.items.b), false);

    editor.removeForeignRows();
    assert.deepEqual(plain(editor.rows().map(row => row.key)), ['b']);
    assert.equal(editor.supplierPrompt, null);
});

test('the list loaded for the supplier before is never used while the new one is on its way', async () => {
    const editor = await editorWithCatalogue();
    assert.ok(editor.findCode('4790000000017'));
    editor.$wire.$get = path => (path === 'data.branch_id' ? 3 : path === 'data.supplier_id' ? 12 : null);
    assert.equal(editor.findCode('4790000000017'), null);

    // The scan is answered by the server, for the new supplier.
    await editor.onScan('4790000000017');
    assert.deepEqual(plain(editor.calls.at(-1)), ['grnScanProduct', '4790000000017', 3, 12]);
    assert.equal(editor.rows().length, 0);
});

// ── Keyboard entry ───────────────────────────────────────────────────────
// The DOM is stood in for: which fields a row shows, which can be typed in,
// and where focus is sent.
function keyboardEditor(editor, { order = ['quantity', 'free_quantity', 'unit_cost', 'min_sale_price', 'discount_limit_price', 'sale_price'], locked = [] } = {}) {
    editor.focused = [];
    editor.kbOrder = () => order;
    editor.kbOpen = (key, field) => !locked.includes(field);
    editor.kbFocusCell = (key, field) => editor.focused.push([key, field]);
    editor.kbFocusSearch = () => editor.focused.push(['search']);
    return editor;
}

test('Enter goes through the fields it stops at, skipping locked ones, then back to the product search', () => {
    const { stepField } = window.VellixGrnKeys;
    const order = ['quantity', 'free_quantity', 'unit_cost', 'sale_price'];
    const open = field => field !== 'unit_cost';
    assert.equal(stepField(order, 'quantity', ['quantity', 'unit_cost', 'sale_price'], open), 'sale_price');
    assert.equal(stepField(order, 'sale_price', ['quantity', 'sale_price'], open), null);
    assert.equal(stepField(order, 'sale_price', ['quantity', 'sale_price'], open, -1), 'quantity');
    // A field Enter does not stop at, reached with Tab: on to the next stop after it.
    assert.equal(stepField(order, 'free_quantity', ['quantity', 'sale_price'], open), 'sale_price');

    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1 } }, costsEnabled: true }), { locked: ['unit_cost'] });
    editor.metadata[5] = { id: 5, name: 'Soap' };
    editor.kbStep('a', 'quantity', 1);
    editor.kbStep('a', 'sale_price', 1);
    assert.deepEqual(plain(editor.focused), [['a', 'sale_price'], ['search']]);
});

test('a dated or serial-numbered product stops at its expiry date and serial numbers before the next item', () => {
    const { pendingExtra } = window.VellixGrnKeys;
    const dated = { is_batch_tracked: true, is_expiry_tracked: true };
    assert.equal(pendingExtra({ quantity: 2, expiry_date: null }, dated), 'expiry_date');
    assert.equal(pendingExtra({ quantity: 2, expiry_date: '2027-01-01' }, dated), null);
    assert.equal(pendingExtra({ quantity: 2, serial_numbers: [{ serial: 'A' }] }, { is_serial_tracked: true }), 'serials');
    assert.equal(pendingExtra({ quantity: 2, serial_numbers: [{ serial: 'A' }] }, { is_serial_tracked: true }, 'serials'), null);
    assert.equal(pendingExtra({ quantity: 1 }, { is_batch_tracked: true, is_expiry_tracked: false }), null);

    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1, expiry_date: null, serial_numbers: [] } }, costsEnabled: true }));
    editor.metadata[5] = { id: 5, name: 'Milk', ...dated };
    editor.kbFinishRow('a');
    assert.deepEqual(plain(editor.focused), [['a', 'expiry_date']]);
    assert.equal(editor.expanded.a, true);
    editor.items.a.expiry_date = '2027-01-01';
    editor.kbFinishRow('a', 'expiry_date');
    // The details Enter opened close again on the way out.
    assert.deepEqual(plain(editor.focused.at(-1)), ['search']);
    assert.equal(editor.expanded.a, false);
});

test('Enter in an empty product search goes into the last row rather than adding the first product listed', async () => {
    const editor = keyboardEditor(await editorWithCatalogue());
    editor.search = '';
    await editor.searchProducts();
    assert.ok(editor.results.length > 0);
    await editor.kbSearchEnter({ repeat: false, target: { value: '' } });
    assert.equal(editor.rows().length, 0);

    editor.search = 'aloe';
    await editor.searchProducts();
    await editor.kbSearchEnter({ repeat: false, target: { value: 'aloe' } });
    const [row] = editor.rows();
    assert.equal(row.line.product_id, 9);
    // Typed and chosen: straight into its quantity.
    assert.deepEqual(plain(editor.focused), [[row.key, 'quantity']]);

    await editor.kbSearchEnter({ repeat: false, target: { value: '' } });
    assert.deepEqual(plain(editor.focused.at(-1)), [row.key, 'quantity']);
    assert.equal(editor.rows().length, 1);
});

test('the fields Enter stops at always include the quantity and keep only fields the table has', () => {
    const editor = window.VellixGrnEditor({ items: {}, kbFields: [{ field: 'quantity', label: 'Received qty' }, { field: 'free_quantity', label: 'Free qty' }, { field: 'sale_price', label: 'Selling price' }] });
    assert.deepEqual(plain(editor.loadStops()), ['quantity', 'sale_price']);
    editor.enterStops = editor.loadStops();
    editor.toggleStop('quantity');
    editor.toggleStop('free_quantity');
    assert.deepEqual(plain(editor.enterStops), ['quantity', 'sale_price', 'free_quantity']);
    // Shown in the table's own order.
    assert.equal(editor.stopsText(), 'Received qty → Free qty → Selling price');
    editor.toggleStop('sale_price');
    assert.deepEqual(plain(editor.enterStops), ['quantity', 'free_quantity']);
});

// ── The POS-style desk ───────────────────────────────────────────────────
const key = (name, extra = {}) => ({ key: name, repeat: false, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false,
    defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra });

test('"6*" in the entry box makes the next item six of it — or six cartons — and is used up by it', async () => {
    const editor = keyboardEditor(await editorWithCatalogue());
    const box = { value: '6' };
    editor.search = '6';
    const star = key('*', { target: box });
    editor.kbEntryKeys(star);
    assert.ok(star.defaultPrevented);
    assert.equal(editor.pendingQty, 6);
    assert.equal(editor.search, '');

    await editor.onScan('4790000000017');
    assert.equal(editor.rows()[0].line.quantity, 6);
    assert.equal(editor.scanNotice, 'Added Soap × 6.');
    assert.equal(editor.pendingQty, null);

    editor.pendingQty = 2;
    await editor.onScan('ctn-7');
    assert.equal(editor.rows()[0].line.quantity, 30);
    assert.equal(editor.scanNotice, 'Soap: 30 on row 1 (2 × Carton of 12).');

    // Typed and picked: the same.
    editor.pendingQty = 3;
    editor.search = 'aloe';
    await editor.searchProducts();
    await editor.chooseHighlighted();
    assert.equal(editor.rows()[1].line.quantity, 3);

    // Esc on an empty box drops a multiplier set by mistake.
    editor.pendingQty = 4;
    editor.kbEntryKeys(key('Escape', { target: { value: '' } }));
    assert.equal(editor.pendingQty, null);
});

test('+ and - on an empty entry box change the row last worked on, never to nothing', () => {
    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1 }, b: { product_id: 6, quantity: 2 } } }));
    editor.metadata[5] = { id: 5, name: 'Soap' };
    editor.metadata[6] = { id: 6, name: 'Salt' };
    editor.lastRowKey = 'a';
    editor.kbEntryKeys(key('+', { target: { value: '' } }));
    assert.equal(editor.items.a.quantity, 2);
    editor.kbEntryKeys(key('-', { target: { value: '' } }));
    editor.kbEntryKeys(key('-', { target: { value: '' } }));
    assert.equal(editor.items.a.quantity, 1);
    assert.match(editor.lookupError, /Ctrl\+Del removes the row/);
    // Typed into a name, + is just a character.
    const plus = key('+', { target: { value: 'soap' } });
    editor.kbEntryKeys(plus);
    assert.ok(!plus.defaultPrevented);
});

test('a removed row comes back with Ctrl+Z, in its place', () => {
    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 1 }, b: { product_id: 6, quantity: 2 }, c: { product_id: 7, quantity: 3 } } }));
    editor.metadata[6] = { id: 6, name: 'Salt' };
    editor.kbRemoveRow('b', 'quantity');
    assert.deepEqual(Object.keys(editor.items), ['a', 'c']);
    assert.match(editor.scanNotice, /Removed Salt/);
    editor.kbEntryKeys(key('z', { ctrlKey: true, target: { value: '' } }));
    assert.deepEqual(Object.keys(editor.items), ['a', 'b', 'c']);
    assert.equal(editor.items.b.quantity, 2);
    assert.deepEqual(plain(editor.focused.at(-1)), ['b', 'quantity']);
});

test('up and down keep the column, stop at the first row, and go from the last into the entry box', () => {
    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5 }, b: { product_id: 6 }, c: { product_id: 7 } } }));
    editor.kbMoveRow('a', 'sale_price', -1);
    assert.deepEqual(plain(editor.focused), []);
    editor.kbMoveRow('a', 'sale_price', 10);
    editor.kbMoveRow('c', 'sale_price', 1);
    editor.kbMoveRow('c', 'unit_cost', -Infinity);
    assert.deepEqual(plain(editor.focused), [['c', 'sale_price'], ['search'], ['a', 'unit_cost']]);
});

test('Esc puts back what a cell held when the cursor arrived; + on an untouched quantity adds one', () => {
    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 4, sale_price: 100 } } }));
    editor.metadata[5] = { id: 5, name: 'Soap' };
    const cell = field => ({ dataset: { kbField: field }, closest: () => ({ dataset: { kbRow: 'a' } }) });
    editor.kbFocusIn({ target: cell('sale_price') });
    assert.equal(editor.activeKey, 'a');
    assert.equal(editor.activeField, 'sale_price');
    editor.items.a.sale_price = '120';
    assert.equal(editor.kbRevert('a', 'sale_price', null), true);
    assert.equal(editor.items.a.sale_price, 100);
    assert.equal(editor.kbRevert('a', 'sale_price', null), false);

    editor.kbFocusIn({ target: cell('quantity') });
    const qty = { ...cell('quantity'), dataset: { kbField: 'quantity', kbNumeric: '' }, readOnly: false, select() {} };
    editor.kbKeydown(key('+', { target: qty }));
    assert.equal(editor.items.a.quantity, 5);
    // A letter never lands in a price.
    const letter = key('x', { target: qty });
    editor.kbKeydown(letter);
    assert.ok(letter.defaultPrevented);
});

test('labels start with every product on the GRN ticked', () => {
    const editor = keyboardEditor(window.VellixGrnEditor({ items: { a: { product_id: 5, quantity: 2 }, b: { product_id: null }, c: { product_id: 7, quantity: 1 } }, selectedBarcodes: [], barcodeQuantityMode: 'grn' }));
    editor.kbFocus = () => {};
    editor.openLabels();
    assert.equal(editor.showBarcodeModal, true);
    assert.deepEqual(plain(editor.selectedBarcodes), ['a', 'c']);
    assert.equal(editor.calculateLabelCount(), 3);
    editor.toggleAllLabels();
    assert.deepEqual(plain(editor.selectedBarcodes), []);
    editor.printSelectedBarcodes();
    assert.equal(editor.labelError, 'Tick at least one product.');
});

// ── Discounts, expenses and the payment from the keyboard ────────────────
// The rows of a list stand in for the DOM: each has its boxes (steps) in order.
function listEditor(items = { a: { product_id: 5, quantity: 2, unit_cost: 100, discounts: [] } }) {
    const editor = keyboardEditor(window.VellixGrnEditor({ items, billDiscounts: [], expenses: [], costsEnabled: true }));
    editor.metadata[5] = { id: 5, name: 'Soap' };
    editor.focusedList = [];
    editor.kbFocusListRow = (list, owner, index, last = false) => editor.focusedList.push([list, owner, index, last]);
    return editor;
}
const listBox = (list, owner, index, step, steps = list === 'expense' ? ['name', 'amount'] : ['value', 'label']) => {
    const row = { dataset: { grnList: list, grnOwner: owner ?? undefined, grnIndex: String(index) } };
    const boxes = steps.map(name => ({ dataset: { grnStep: name }, focused: false, disabled: false, getClientRects: () => [1], focus() { this.focused = true; }, select() {}, closest: selector => selector === '[data-grn-list-row]' ? row : null }));
    row.querySelectorAll = () => boxes;
    return { row, boxes, box: boxes[steps.indexOf(step)] };
};

test('a line discount: % on the row starts one, % in its amount makes it a percentage, Enter goes on, then adds the next', () => {
    const editor = listEditor();
    // % on a row cell: the row's details open with a new discount, cursor in its amount.
    const cell = { dataset: { kbField: 'quantity', kbNumeric: '' }, readOnly: false, closest: () => ({ dataset: { kbRow: 'a' } }) };
    editor.kbKeydown(key('%', { target: cell }));
    assert.equal(editor.expanded.a, true);
    assert.equal(editor.items.a.discounts.length, 1);
    assert.deepEqual(plain(editor.focusedList.at(-1)), ['line', 'a', -1, false]);

    const first = listBox('line', 'a', 0, 'value');
    editor.items.a.discounts[0].value = '10';
    editor.kbListKeys(key('%', { target: first.box }));
    assert.equal(editor.items.a.discounts[0].type, 'percentage');
    editor.kbListKeys(key('Enter', { target: first.box }));
    assert.ok(first.boxes[1].focused);
    // Enter on the last box of the last discount: the next one.
    editor.kbListKeys(key('Enter', { target: first.boxes[1] }));
    assert.equal(editor.items.a.discounts.length, 2);
    editor.recalculate();
    assert.equal(editor.pricing.items[0].line_discount_total, 20);

    // Enter on that new one left empty: dropped, and back to the row.
    const second = listBox('line', 'a', 1, 'value');
    editor.kbListKeys(key('Enter', { target: second.box }));
    assert.equal(editor.items.a.discounts.length, 1);
    assert.deepEqual(plain(editor.focused.at(-1)), ['a', 'quantity']);
    assert.equal(editor.expanded.a, false);
});

test('bill discounts and expenses go the same way, and Ctrl+Del removes one', () => {
    const editor = listEditor();
    editor.kbAddToList('bill');
    editor.kbAddToList('bill');
    assert.equal(editor.billDiscounts.length, 1, 'an empty one is reused, not doubled');
    editor.billDiscounts[0].value = 50;
    editor.kbListKeys(key('Enter', { target: listBox('bill', null, 0, 'label').box }));
    assert.equal(editor.billDiscounts.length, 2);
    editor.kbListKeys(key('Delete', { ctrlKey: true, target: listBox('bill', null, 1, 'value').box }));
    assert.equal(editor.billDiscounts.length, 1);

    editor.kbAddToList('expense');
    Object.assign(editor.expenses[0], { name: 'Transport', amount: 300 });
    editor.kbListKeys(key('Enter', { target: listBox('expense', null, 0, 'amount').box }));
    assert.equal(editor.expenses.length, 2);
    editor.kbListKeys(key('Enter', { target: listBox('expense', null, 1, 'name').box }));
    assert.equal(editor.expenses.length, 1);
    assert.deepEqual(plain(editor.focused.at(-1)), ['search']);
    editor.recalculate();
    assert.equal(editor.pricing.header.net_total, 450);
});

test('past the last payment box: another split payment while money is unallocated, else Save GRN', () => {
    const editor = listEditor();
    const clicked = [];
    editor.saveButton = () => ({ focus() { clicked.push('save'); } });
    editor.payAddButton = () => ({ click() { clicked.push('add'); } });
    editor.payMethodBoxes = () => [];
    editor.afterServer = () => ({ then() {} });
    editor.recalculate();
    editor.paymentType = 'split';
    editor.paymentAllocations = [{ method: 'cash', amount: 150 }];
    editor.kbPayNext(null);
    assert.deepEqual(clicked, ['add']);
    editor.paymentAllocations = [{ method: 'cash', amount: 200 }];
    editor.kbPayNext(null);
    assert.deepEqual(clicked, ['add', 'save']);
    assert.match(editor.scanNotice, /Enter saves the GRN/);
    // Not a split payment: straight to Save GRN.
    editor.paymentType = 'cash';
    editor.kbPayNext(null);
    assert.deepEqual(clicked, ['add', 'save', 'save']);
});

test('a selling price filled in from the product follows the Supplier Price by the product\'s markup, until it is typed over', () => {
    const editor = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    editor.$nextTick = () => {};
    editor.chooseProduct({ id: 8, base_unit_id: 1, markup_percentage: 20, unit_cost: 100, sale_price: 150, discount_limit_price: 135, max_discount: 15, max_discount_type: 'fixed' });
    const line = editor.rows()[0].line;

    // Untouched: the product's own prices stand.
    editor.recalculate();
    assert.deepEqual([line.unit_cost, line.sale_price, line.discount_limit_price], [100, 150, 135]);

    // A new Supplier Price moves the Selling Price (cost + 20%), and the limit follows it, keeping the discount.
    line.unit_cost = 110;
    editor.recalculate();
    assert.deepEqual([line.sale_price, line.discount_limit_price], [132, 117]);
    line.unit_cost = 120;
    editor.recalculate();
    assert.deepEqual([line.sale_price, line.discount_limit_price], [144, 129]);

    // Typed over, the Selling Price is the operator's.
    line.sale_price = 200;
    line.unit_cost = 130;
    editor.recalculate();
    assert.equal(line.sale_price, 200);

    // A product with no markup never has a price made up for it.
    const plain = window.VellixGrnEditor({ items: {}, billDiscounts: [], costsEnabled: true });
    plain.$nextTick = () => {};
    plain.chooseProduct({ id: 9, base_unit_id: 1, unit_cost: 100, sale_price: 150 });
    plain.rows()[0].line.unit_cost = 120;
    plain.recalculate();
    assert.equal(plain.rows()[0].line.sale_price, 150);
});
