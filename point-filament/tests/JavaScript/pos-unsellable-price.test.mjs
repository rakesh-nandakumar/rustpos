import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The price of a product with nothing to sell (sold out, below zero, never
// received) is shown when it is scanned, in both layouts, and never sold at.
const read = (path) => readFileSync(new URL(`../../resources/views/filament/${path}`, import.meta.url), 'utf8');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the terminal no longer has ${from.trim()} … ${to.trim()}`);

    return source.slice(start, end);
};
const page = read('pages/pos.blade.php');
const members = between(page, '            async addProduct(product) {', '            // Creates or mutates a cart line for a chosen lot')
    + between(page, '            priceLabel(product) {', '            // ── What each lot has LEFT')
    + between(page, '            deductSoldLot(product, line) {', '            closeSaleComplete() {')
    + between(read('pos/keyboard/script.blade.php'), '        async kbAddProduct(product) {', '        // ── Scans that did not come through the entry row');

function terminal(state = {}) {
    const said = [];
    class FilamentNotification {
        title(text) { this.said = [text]; return this; }
        body(text) { this.said.push(text); return this; }
        warning() { return this; }
        danger() { return this; }
        send() { said.push(this.said.join(': ')); }
    }
    const pos = new Function('FilamentNotification', `return {${members}}`)(FilamentNotification);

    return Object.assign(pos, {
        said, added: [], allowNegativeStock: false, lotPickerRequest: 0,
        money: (value) => 'Rs. ' + Number(value).toFixed(2),
        kbFlash(tone, text) { said.push(text); },
        showLotPicker() {},
        addLineWithLot(product, lot) { this.added.push(Number(lot.sale_price)); },
        ...state,
    });
}

const unsellable = (overrides = {}) => ({
    id: 7, name: 'Kettle', quantity: -2, price_min: null, price_max: null, lot_count: 0, front_lot: null,
    is_batch_tracked: false, list_price: 250, ...overrides,
});

test('a product with no lot to sell from shows its list price', () => {
    const pos = terminal();
    assert.equal(pos.priceLabel(unsellable()), 'Rs. 250.00');
    assert.equal(pos.priceLabel(unsellable({ list_price: null })), '—');
    assert.equal(pos.priceLabel({ lot_count: 1, price_min: 90, price_max: 90, list_price: null }), 'Rs. 90.00');
});

test('scanning it says the price and adds nothing while negative stock is off', async () => {
    const touch = terminal();
    await touch.addProduct(unsellable());
    assert.deepEqual(touch.said, ['Out of stock: "Kettle" has no stock at this branch. Its price is Rs. 250.00.']);

    const keyboard = terminal();
    assert.equal(await keyboard.kbAddProduct(unsellable()), 'missing');
    assert.deepEqual(keyboard.said, ['“Kettle” is out of stock at this branch. Its price is Rs. 250.00.']);
    assert.deepEqual([...touch.added, ...keyboard.added], []);
});

test('a product with no price anywhere is refused without naming one', async () => {
    const pos = terminal();
    await pos.addProduct(unsellable({ list_price: null }));
    assert.deepEqual(pos.said, ['Out of stock: "Kettle" has no stock at this branch.']);
});

test('a list price is never sold at: the product still needs a priced lot', async () => {
    for (const is_batch_tracked of [false, true]) {
        const pos = terminal({ allowNegativeStock: true });
        await pos.addProduct(unsellable({ is_batch_tracked }));
        assert.deepEqual(pos.added, []);
        assert.match(pos.said[0], /^Cannot be sold yet: .* Its price is Rs\. 250\.00\.$/);
    }
});

test('below zero it goes on the bill at its lot\'s price while negative stock is on', async () => {
    const pos = terminal({ allowNegativeStock: true });
    await pos.kbAddProduct(unsellable({ price_min: 255, price_max: 255, lot_count: 1, front_lot: { id: 3, sale_price: 255 }, list_price: null }));
    assert.deepEqual(pos.added, [255]);
});

test('the price stays once this till has sold the last of it', () => {
    const pos = terminal();
    const product = { price_min: 90, price_max: 90, lot_count: 1, is_batch_tracked: true, front_lot: { id: 3, available_quantity: 1 }, list_price: null };
    pos.deductSoldLot(product, { batch_id: 3, quantity: 1 });
    assert.equal(product.lot_count, 0);
    assert.equal(pos.priceLabel(product), 'Rs. 90.00');
});

test('the cost of a highlighted product is its lot\'s, or the last known one with no lot', () => {
    const script = read('pos/keyboard/script.blade.php');
    const cost = (product) => Object.assign(
        Object.create(new Function(`return {${between(script, '        get kbCostTarget() {', '        kbCostLabel(line) {')}}`)()),
        { kbResultsVisible: true, kbResultIndex: 0, kbResultList: [{ type: 'product', product }] },
    ).kbCostTarget.cost_price;

    assert.equal(cost(unsellable({ list_cost: 33.5 })), 33.5);
    assert.equal(cost(unsellable({ front_lot: { cost_price: 40 }, list_cost: null })), 40);
    assert.equal(cost(unsellable({ front_lot: { cost_price: null }, list_cost: null })), null);
});
