import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// Keyboard billing's strip under the bill: for the item in the search list under
// the cursor (or the line selected on the bill) it shows the product's total
// stock — every batch added up — beside its last price and cost price.
const keyboard = readFileSync(new URL('../../resources/views/filament/pos/keyboard/script.blade.php', import.meta.url), 'utf8');
const start = keyboard.indexOf('        get kbCostTarget() {');
const end = keyboard.indexOf('        kbIsTypedCell(line, field) {', start);
assert.ok(start >= 0 && end > start, 'the till no longer has the cost strip helpers');
const members = keyboard.slice(start, end);

function till(state = {}) {
    const window = { VellixCatalog: { byId: (list, id) => list.find((p) => p.id === id) ?? null } };
    const pos = new Function('window', `return {${members}}`)(window);
    const unit = { code: 'kg', name: 'Kilogram' };

    return Object.assign(pos, {
        products: [
            { id: 1, name: 'Rice', quantity: 12.5, base_unit: unit, front_lot: { id: 10, cost_price: 80, limit_price: 95 } },
            { id: 2, name: 'Sugar', quantity: 0, base_unit: unit, front_lot: null, list_cost: 60 },
            { id: 3, name: 'Salt', quantity: 4, base_unit: null, front_lot: { id: 30, cost_price: null, limit_price: null } },
        ],
        packagingProducts: [{ id: 9, name: 'Bag', quantity: 40, base_unit: null, front_lot: null }],
        allowNegativeStock: false, costTrackingMode: 'optional',
        kbResultsVisible: false, kbResultList: [], kbResultIndex: -1, kbTargetLine: null,
        money: (value) => 'Rs. ' + Number(value).toFixed(2),
        formatQtyWithUnit(value, u) { return String(value) + (u?.code ? ' ' + u.code : ''); },
        ...state,
    });
}

const result = (id, tillState) => ({ type: 'product', id: 'p' + id, product: tillState.products.find((p) => p.id === id) });

test('a search result under the cursor shows its total stock, last price and cost price', () => {
    const pos = till();
    pos.kbResultsVisible = true;
    pos.kbResultList = [result(1, pos)];
    pos.kbResultIndex = 0;

    const target = pos.kbCostTarget;
    assert.equal(pos.kbStockLabel(target), '12.5 kg');
    assert.equal(pos.kbLastPriceLabel(target), 'Rs. 95.00');
    assert.equal(pos.kbCostLabel(target), 'Rs. 80.00');
    assert.equal(pos.kbStockEmpty(target), false);
});

test('a line on the bill shows the stock of its product and its own last price', () => {
    const pos = till({ kbTargetLine: { product_id: 1, name: 'Rice', batch_id: 10, cost_price: 70, limit_price: 90 } });

    const target = pos.kbCostTarget;
    assert.equal(pos.kbStockLabel(target), '12.5 kg');
    assert.equal(pos.kbLastPriceLabel(target), 'Rs. 90.00');
    assert.equal(pos.kbCostLabel(target), 'Rs. 70.00');
});

test('a product with nothing left says so, in red, and has no last price', () => {
    const pos = till();
    pos.kbResultsVisible = true;
    pos.kbResultList = [result(2, pos)];
    pos.kbResultIndex = 0;

    const target = pos.kbCostTarget;
    assert.equal(pos.kbStockLabel(target), 'Out of stock');
    assert.equal(pos.kbStockEmpty(target), true);
    assert.equal(pos.kbLastPriceLabel(target), '');
    // The cost falls back to what the goods last cost, as it did before.
    assert.equal(pos.kbCostLabel(target), 'Rs. 60.00');

    pos.allowNegativeStock = true;
    assert.equal(pos.kbStockLabel(target), 'Negative stock allowed');
});

test('a batch with no last price set shows no last price chip', () => {
    const pos = till();
    pos.kbResultsVisible = true;
    pos.kbResultList = [result(3, pos)];
    pos.kbResultIndex = 0;

    const target = pos.kbCostTarget;
    assert.equal(pos.kbLastPriceLabel(target), '');
    assert.equal(pos.kbStockLabel(target), '4');
});

test('a packaging item is found too, and an unknown product shows no stock', () => {
    const pos = till();

    assert.equal(pos.kbStockLabel({ product_id: 9 }), '40');
    assert.equal(pos.kbStockLabel({ product_id: 404 }), '');
    assert.equal(pos.kbStockEmpty({ product_id: 404 }), false);
    assert.equal(pos.kbStockLabel(null), '');
});

test('the strip is wired into the terminal view', () => {
    const view = readFileSync(new URL('../../resources/views/filament/pos/keyboard/terminal.blade.php', import.meta.url), 'utf8');

    for (const call of ['kbStockLabel(kbCostTarget)', 'kbLastPriceLabel(kbCostTarget)', 'kbCostLabel(kbCostTarget)']) {
        assert.ok(view.includes(call), `the strip no longer shows ${call}`);
    }
});
