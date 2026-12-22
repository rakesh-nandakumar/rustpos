import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The till's own source: the catalogue it keeps, the search over it, and the
// members that put changes on screen.
const read = (path) => readFileSync(new URL(`../../resources/views/filament/${path}`, import.meta.url), 'utf8');
const script = (text) => text.slice(text.indexOf('<script>') + 8, text.lastIndexOf('</script>'));
const search = script(read('partials/catalog-search-script.blade.php'));
const store = script(read('pos/catalog-store.blade.php'))
    .replace('@js($catalogKey)', "'t1.b1'").replace('@js($selectedBranchId)', '1')
    .replace("@js(route('pos.updates'))", "'http://elsewhere.test/shop/pos/updates'")
    .replace('@js($updates ?? (object) [])', "{ page_cursor: 'opened', held_signature: 'h1' }");
const methods = read('pos/catalog-methods.blade.php') + read('pos/deal-methods.blade.php') + read('pos/discount-limit-methods.blade.php');

// Enough of IndexedDB for one store of named values.
function browserStore() {
    const kept = new Map();
    const later = (work) => { const request = {}; queueMicrotask(() => { request.result = work(); request.onsuccess?.(); }); return request; };
    const objectStore = () => ({
        get: (key) => ({ result: structuredClone(kept.get(key)) }),
        getAllKeys: () => ({ result: [...kept.keys()] }),
        put: (value, key) => { kept.set(key, structuredClone(value)); return {}; },
        delete: (key) => { kept.delete(key); return {}; },
    });
    const database = { transaction: () => { const t = { objectStore }; setTimeout(() => t.oncomplete?.()); return t; } };
    return { kept, open: () => later(() => database) };
}

const product = (id, name, quantity, extra = {}) => ({
    id, name, sku: 'S' + id, barcode: 'B' + id, quantity, department: null, main_category: null, main_category_id: null, sub_category: null, deal: null,
    front_lot: { id: id * 10, sale_price: 100, available_quantity: quantity, cost_price: 60, limit_price: null, max_discount: null, internal_batch_number: 'L' + id }, ...extra,
});
const reply = (extra = {}) => ({ cursor: 'c1', catalog_signature: 's1', seen: {}, deals_version: 'd1', held_signature: 'h1', page_signature: 'p1', ...extra });

/** A page load: `answers` are what the server says, in turn (an Error is no connection). */
function page({ answers = [], idb = browserStore() } = {}) {
    const asked = [];
    const notices = [];
    const window = { location: { href: 'https://shop.test/shop/app/pos' }, addEventListener() {}, CompressionStream };
    const document = { cookie: 'XSRF-TOKEN=abc%3D', querySelector: () => null };
    const fetch = async (url, options) => {
        asked.push({ url, headers: options.headers, ...JSON.parse(options.body) });
        const answer = answers.shift();
        if (! answer || answer instanceof Error) throw answer ?? new Error('offline');
        return { ok: true, text: async () => JSON.stringify(answer) };
    };
    const Alpine = { raw: (value) => value, reactive: (value) => value };
    class FilamentNotification { title(t) { notices.push(t); return this; } body() { return this; } info() { return this; } send() {} }
    const run = new Function('window', 'document', 'indexedDB', 'fetch', 'Alpine', 'FilamentNotification', 'catalogScans', `${search};${store};return {${methods}}`);
    const till = run(window, document, idb, fetch, Alpine, FilamentNotification, []);
    Object.assign(till, {
        catalogKey: 't1.b1', selectedBranchId: 1, cart: [], products: [], packagingProducts: [], customers: [], heldSales: [], checkoutOpen: false, submitting: false,
        cents: (value) => Math.round(value * 100) / 100, money: (value) => String(value),
        lineNet: (line) => (line.price - (line.discount_type === 'fixed' ? line.discount_value : 0)) * line.quantity,
        restoreDraft() {}, trackDraft() {}, openWaitingSale() {}, reapplyPendingStock() {}, followUpdates(now) { this.asksAtOnce = now; },
        $nextTick: async () => {}, catalogPage: { isConnected: true },
        deductLines(items) { for (const item of items) { const p = this.products.find((x) => x.id === item.product_id); if (p) p.quantity -= item.quantity; } },
    });
    return { till, store: window.VellixPosCatalog, window, asked, notices, idb };
}
const names = (list) => list.map((p) => p.name);
const saved = () => new Promise((resolve) => setTimeout(resolve, 1700));
const line = (id, extra = {}) => ({ product_id: id, name: 'Line ' + id, quantity: 2, batch_id: id * 10, price: 100, _base_price: 100, deal: null, discount_type: null, discount_value: 0, _auto_discount: null, ...extra });

const catalogue = () => [product(1, 'Apple', 5), product(2, 'Mango', 5), product(3, 'Banana', 0)];

test('the first time on a device the whole catalogue is fetched, on this page\'s own origin', async () => {
    const { till, asked } = page({ answers: [reply({ full: true, products: catalogue(), packaging: [] })] });
    await till.loadCatalog();
    assert.deepEqual(names(till.products), ['Apple', 'Mango', 'Banana']);
    assert.equal(asked[0].url, '/shop/pos/updates');
    assert.equal(asked[0].headers['X-XSRF-TOKEN'], 'abc=');
    assert.equal(asked[0].cursor, undefined);
    assert.equal(till.asksAtOnce, false);
});

test('a reload opens on the kept catalogue and asks only for what changed', async () => {
    const first = page({ answers: [reply({ full: true, products: catalogue(), packaging: [] }), reply({ cursor: 'c2', seen: { 1: 'x' }, products: [product(1, 'Apple', 9)], packaging: [], removed: [2] })] });
    await first.till.loadCatalog();
    await saved();
    first.till.takeUpdates(await first.store.ask());
    await saved();

    const second = page({ idb: first.idb, answers: [reply({ cursor: 'c3', products: [product(4, 'Cherry', 1)], packaging: [], removed: [] })] });
    await second.till.loadCatalog();
    assert.equal(second.asked.length, 1);
    assert.equal(second.asked[0].cursor, 'c2');
    assert.deepEqual(second.asked[0].seen, { 1: 'x' });
    assert.equal(second.asked[0].page_cursor, 'opened');
    assert.deepEqual(second.till.products.map((p) => [p.name, p.quantity]), [['Apple', 9], ['Cherry', 1], ['Banana', 0]]);
});

test('without a connection the till opens on what it kept, and asks again at once', async () => {
    const first = page({ answers: [reply({ full: true, products: catalogue(), packaging: [] })] });
    await first.till.loadCatalog();
    await saved();
    const second = page({ idb: first.idb, answers: [new Error('offline')] });
    await second.till.loadCatalog();
    assert.equal(second.till.products.length, 3);
    assert.equal(second.till.asksAtOnce, true);
});

test('scans made before the products are there are rung up in order once they are', async () => {
    const { till } = page({ answers: [reply({ full: true, products: catalogue(), packaging: [] })] });
    const rung = [];
    const scan = (code) => { if (till.waitsForCatalog(() => scan(code))) return; rung.push(code); };
    scan('B1');
    scan('B2');
    assert.deepEqual(rung, []);
    await till.loadCatalog();
    scan('B3');
    assert.deepEqual(rung, ['B1', 'B2', 'B3']);
});

test('a changed product keeps its object and place; one back in stock moves up', () => {
    const { store } = page();
    const products = catalogue();
    const before = { products, packaging: [] };
    let after = store.merge(before, { products: [product(1, 'Apple', 4)] });
    assert.equal(after.products, products);
    assert.equal(products[0].quantity, 4);

    const banana = products[2];
    after = store.merge(before, { products: [product(3, 'Banana', 6)] });
    assert.deepEqual(names(after.products), ['Apple', 'Banana', 'Mango']);
    assert.equal(after.products[1], banana);

    // Sold out stays where it is under the cashier's finger until the next load.
    assert.equal(store.merge(after, { products: [product(1, 'Apple', 0)] }).products, after.products);
});

test('a renamed product is a new list, so an open search finds it', () => {
    const { till, window } = page();
    till.products = window.VellixCatalog.index(catalogue());
    const before = till.products;
    till.applyCatalogChanges({ products: [product(2, 'Papaya', 5)], packaging: [], removed: [] });
    assert.notEqual(till.products, before);
    assert.deepEqual(names(window.VellixCatalog.filter(till.products, { q: 'papa' })), ['Papaya']);
    assert.equal(window.VellixCatalog.filter(till.products, { q: 'mango' }).length, 0);
});

test('a product can move to packaging', () => {
    const { store } = page();
    const after = store.merge({ products: catalogue(), packaging: [] }, { products: [], packaging: [product(2, 'Mango', 5, { sub_category: 'Bags' })] });
    assert.deepEqual([names(after.products), names(after.packaging)], [['Apple', 'Banana'], ['Mango']]);
});

test('lines on the bill take the new price, and the cashier is told', () => {
    const { till, notices } = page();
    till.products = catalogue();
    till.cart = [line(1), line(1, { price: 80, price_override: true }), line(1, { quotation_item_id: 4 }), line(2)];
    const changed = product(1, 'Apple', 5);
    changed.front_lot.sale_price = 120;
    till.applyCatalogChanges({ products: [changed], packaging: [], removed: [] });
    assert.deepEqual(till.cart.map((l) => l.price), [120, 80, 100, 100]);
    assert.deepEqual(notices, ['Prices updated']);
});

test('more stock alone says nothing, but lifts the line\'s limit', () => {
    const { till, notices } = page();
    till.products = catalogue();
    till.cart = [line(1, { stock: 5 })];
    till.applyCatalogChanges({ products: [product(1, 'Apple', 50)], packaging: [], removed: [] });
    assert.equal(till.cart[0].stock, 50);
    assert.deepEqual(notices, []);
});

test('a sale still on this device stays off the shelf when the server\'s figure comes in', async () => {
    const { till, window } = page();
    till.products = catalogue();
    window.VellixOutbox = { entries: () => [{ branch_id: 1, payload: { items: [{ product_id: 1, quantity: 2 }] } }, { branch_id: 2, payload: { items: [{ product_id: 1, quantity: 1 }] } }] };
    till.takeUpdates({ ...reply({ products: [product(1, 'Apple', 30)], packaging: [], removed: [] }), again: [] });
    assert.equal(till.products[0].quantity, 28);
});

test('products of a sale just posted are asked about until an answer is taken', async () => {
    const { store, asked } = page({ answers: [reply(), reply(), reply()] });
    store.recheck([1, null, 2]);
    await store.ask();
    const answer = await store.ask();
    assert.deepEqual(asked.map((question) => question.recheck), [[1, 2], [1, 2]]);
    store.take(answer);
    await store.ask();
    assert.deepEqual(asked[2].recheck, []);
});

test('nothing changes while a sale is being paid or sent', () => {
    const { till } = page();
    assert.equal(till.canTakeUpdates(), true);
    till.checkoutOpen = true;
    assert.equal(till.canTakeUpdates(), false);
    Object.assign(till, { checkoutOpen: false, submitting: true });
    assert.equal(till.canTakeUpdates(), false);
});

test('held sales are not replaced under a cashier choosing from them, and are asked for again', async () => {
    const { till, store, asked } = page({ answers: [reply()] });
    till.heldOpen = true;
    till.takeUpdates({ ...reply({ held_signature: 'h2', held: [{ id: 1 }] }), again: [] });
    assert.deepEqual(till.heldSales, []);
    await store.ask();
    assert.equal(asked[0].held_signature, null);
});

test('customers are added, renamed and removed in order', () => {
    const { till } = page();
    till.customers = [{ id: 1, business_name: 'Ann' }, { id: 2, business_name: 'Cid' }];
    till.applyPageUpdates({ customers: { rows: [{ id: 3, business_name: 'Bea' }, { id: 2, business_name: 'Zed' }], removed: [1] } });
    assert.deepEqual(till.customers.map((c) => c.business_name), ['Bea', 'Zed']);
});
