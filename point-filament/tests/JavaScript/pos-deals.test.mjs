import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The terminal's own source: the deal members, and the discount members they use.
const read = (path) => readFileSync(new URL(`../../resources/views/filament/pos/${path}`, import.meta.url), 'utf8');
const methods = read('deal-methods.blade.php') + read('discount-limit-methods.blade.php');

const ten = { id: 1, name: 'Ten off', discount_type: 'percentage', discount_value: 10 };

function terminal(state = {}) {
    const sent = [];
    class FilamentNotification {
        title(text) { sent.push(text); return this; }
        body() { return this; }
        info() { return this; }
        send() {}
    }
    const Alpine = { raw: (value) => value, reactive: (value) => value };
    const pos = new Function('Alpine', 'FilamentNotification', `return {${methods}}`)(Alpine, FilamentNotification);
    return Object.defineProperties(pos, Object.getOwnPropertyDescriptors({
        sent, cart: [], products: [], packagingProducts: [], discountLimitsEnabled: true,
        cents: (value) => Math.round(value * 100) / 100,
        ...state,
    }));
}

const line = (overrides = {}) => ({ product_id: 7, deal: null, max_discount: 15, discount_type: 'fixed', discount_value: 15, _auto_discount: 15, ...overrides });

test('a deal that starts replaces the discount the line was rung up with', () => {
    const pos = terminal({ products: [{ id: 7, deal: null }, { id: 8, deal: null }], cart: [line()] });
    pos.applyDeals([{ ...ten, products: [7] }]);
    assert.deepEqual(pos.products.map((product) => product.deal?.id ?? null), [1, null]);
    assert.equal(pos.cart[0].deal.id, 1);
    assert.equal(pos.cart[0].discount_type, null);
    assert.deepEqual(pos.sent, ['Deal prices updated']);
});

test('a discount the cashier gave is kept, and quoted lines are left alone', () => {
    const pos = terminal({ cart: [line({ discount_value: 5 }), line({ quotation_item_id: 3 })] });
    pos.applyDeals([{ ...ten, products: [7] }]);
    assert.equal(pos.cart[0].discount_value, 5);
    assert.equal(pos.cart[1].deal, null);
    assert.equal(pos.cart[1].discount_value, 15);
});

test('a deal that ends gives the line its normal discount back', () => {
    const pos = terminal({ products: [{ id: 7, deal: ten }], cart: [line({ deal: ten, discount_type: null, discount_value: 0, _auto_discount: null })] });
    pos.applyDeals([]);
    assert.equal(pos.products[0].deal, null);
    assert.equal(pos.cart[0].deal, null);
    assert.equal(pos.cart[0].discount_value, 15);
});

test('nothing is said when the deals are the same', () => {
    const pos = terminal({ products: [{ id: 7, deal: ten }], cart: [line({ deal: ten, discount_type: null, discount_value: 0, _auto_discount: null })] });
    pos.applyDeals([{ ...ten, products: [7] }]);
    assert.deepEqual(pos.sent, []);
});

// Enough of the cart's own sums for what a price change does to the bill.
const priced = (state) => {
    const pos = terminal(state);
    const window = { VellixCatalog: { byId: (list, id) => (list ?? []).find((product) => product.id === id) } };
    const take = new Function('window', `return {${methods}}`)(window);
    Object.assign(pos, { takeServerPrices: take.takeServerPrices, updateCatalogPrice: take.updateCatalogPrice });
    pos.money = (value) => 'Rs. ' + value.toFixed(2);
    pos.lineNet = (l) => {
        const deal = l.deal && ! l.quotation_item_id ? l.price * l.deal.discount_value / 100 : 0;
        return pos.cents((l.price - (l.discount_type === 'fixed' ? l.discount_value : 0) - deal) * l.quantity);
    };
    return Object.defineProperty(pos, 'expectedInvoiceTotal', { get() { return this.cents(this.cart.reduce((sum, l) => sum + this.lineNet(l), 0)); } });
};
const sold = (overrides = {}) => line({ name: 'Rice', quantity: 2, price: 100, _base_price: 100, batch_id: 5, max_discount: null, discount_type: null, discount_value: 0, _auto_discount: null, ...overrides });
const now = (overrides = {}) => ({ product_id: 7, bundle_id: null, price: 100, batch_id: 5, limit_price: null, max_discount: null, deal: null, ...overrides });

test('a refused total puts the bill and the catalogue at the current price, and says so', () => {
    const product = { id: 7, deal: null, lot_count: 1, front_lot: { id: 5, sale_price: 100 } };
    const pos = priced({ products: [product], cart: [sold()] });
    const said = pos.takeServerPrices({ lines: [now({ price: 90 })], cart_rules: [] });
    assert.equal(pos.cart[0].price, 90);
    assert.equal(pos.cart[0]._base_price, 90);
    assert.equal(product.front_lot.sale_price, 90);
    assert.equal(product.price_min, 90);
    assert.match(said, /now Rs\. 180\.00 \(it was Rs\. 200\.00\): “Rice” Rs\. 200\.00 → Rs\. 180\.00/);
});

test('a refused total brings in a deal the till had missed, on packaging too', () => {
    const product = { id: 7, deal: null, lot_count: 1, front_lot: { id: 5, sale_price: 100 } };
    const pos = priced({ packagingProducts: [product], cart: [sold({ discount_type: 'fixed', discount_value: 15, _auto_discount: 15 })] });
    pos.takeServerPrices({ lines: [now({ deal: ten, max_discount: 15 })] });
    assert.equal(pos.cart[0].deal.id, 1);
    assert.equal(pos.cart[0].discount_type, null);
    assert.equal(product.deal.id, 1);
    assert.equal(pos.expectedInvoiceTotal, 180);
});

test('a typed price stays the cashier\'s and is not put in the catalogue', () => {
    const product = { id: 7, deal: null, is_batch_tracked: false, front_lot: { id: 5, sale_price: 100 } };
    const pos = priced({ products: [product], cart: [sold({ price: 80, price_override: true }), sold()] });
    pos.takeServerPrices({ lines: [now({ price: 80 }), now({ price: 80 })] });
    assert.deepEqual(pos.cart.map((l) => [l.price, l._base_price]), [[80, 100], [80, 80]]);
    assert.equal(product.front_lot.sale_price, 100);
});

test('says nothing when the prices do not explain the difference', () => {
    assert.equal(priced({ products: [], cart: [sold()] }).takeServerPrices({ lines: [now()] }), null);
});
