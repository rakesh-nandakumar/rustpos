import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// Unlisted item codes at the till: a code's default discount (a rate that
// goes on before the price does), and keyboard billing ringing a code straight
// onto the bill — name, quantity, price and discount typed in the row itself.
const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const partial = read('../../resources/views/filament/partials/unlisted-item-script.blade.php');
const page = read('../../resources/views/filament/pages/pos.blade.php');
const keyboard = read('../../resources/views/filament/pos/keyboard/script.blade.php');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the till no longer has ${from.trim()} … ${to.trim()}`);
    return source.slice(start, end);
};

const VellixUnlisted = new Function(`const window = {}; ${between(partial, 'window.VellixUnlisted = {', '</script>')}; return window.VellixUnlisted;`)();
globalThis.window = { VellixUnlisted, VellixCatalog: { byId: () => null } };
globalThis.Element ??= class {};
globalThis.performance ??= { now: () => Date.now() };

// ── The maths: a rate ──────────────────────────────────────────────────────

test('a percentage goes on before the price and follows it once typed', () => {
    const rate = { type: 'percentage', value: 10 };

    // Rung up: two of them, no price yet — nothing to take 10% of.
    let v = VellixUnlisted.solve({ quantity: 2, unit_price: 0, discount: 0, net: 0, discount_rate: rate }, ['quantity']);
    assert.deepEqual([v.discount, v.net, v.solved], [0, 0, 'net']);

    // The price arrives: 10% of 200 comes off.
    v = VellixUnlisted.solve({ quantity: 2, unit_price: 100, discount: 0, net: 0, discount_rate: rate }, ['unit_price', 'quantity']);
    assert.deepEqual([v.discount, v.net], [20, 180]);

    // "Two for 180 after the 10%": the price is worked out, the discount still follows.
    v = VellixUnlisted.solve({ quantity: 2, unit_price: 0, discount: 0, net: 180, discount_rate: rate }, ['net', 'quantity']);
    assert.deepEqual([v.unit_price, v.discount, v.solved], [100, 20, 'unit_price']);

    // It travels as the percentage, which the server reads the same way.
    const line = VellixUnlisted.toLine({ name: 'Pens', quantity: 2, unit_price: 100, discount: 20, net: 180, discount_rate: rate });
    assert.deepEqual([line.discount_type, line.discount_value], ['percentage', 10]);
    assert.equal(VellixUnlisted.serverNet({ name: 'Pens', quantity: 3, unit_price: 33.33, discount_rate: rate }), 89.99);
});

test('an amount off each unit scales with the quantity', () => {
    const rate = { type: 'fixed', value: 5 };

    let v = VellixUnlisted.solve({ quantity: 3, unit_price: 100, discount: 0, net: 0, discount_rate: rate }, ['unit_price', 'quantity']);
    assert.deepEqual([v.discount, v.net], [15, 285]);

    v = VellixUnlisted.solve({ quantity: 0, unit_price: 100, discount: 0, net: 190, discount_rate: rate }, ['net', 'unit_price']);
    assert.deepEqual([v.quantity, v.discount, v.solved], [2, 10, 'quantity']);

    // Never more than the line: no price yet, nothing off.
    assert.equal(VellixUnlisted.rateDiscount(rate, 3, 0), 0);
    assert.deepEqual(VellixUnlisted.toLine({ name: 'x', quantity: 3, unit_price: 100, discount_rate: rate }).discount_type, 'fixed');
});

test('without a rate the dialog works exactly as before', () => {
    const v = VellixUnlisted.solve({ quantity: 2, unit_price: 100, discount: 30, net: 0 }, ['discount', 'unit_price', 'quantity']);
    assert.deepEqual([v.net, v.solved], [170, 'net']);

    const line = VellixUnlisted.toLine({ name: 'x', quantity: 2, unit_price: 100, discount: 30 });
    assert.deepEqual([line.discount_type, line.discount_value], ['fixed', 15]);
    assert.equal(VellixUnlisted.rate({ discount_rate: { type: 'percentage', value: 0 } }), null);
});

// ── Keyboard billing: a code straight onto the bill ────────────────────────

const keyboardSource = keyboard.slice(keyboard.indexOf('--}}') + 4);
const posKeyboard = new Function(`${keyboardSource}; return posKeyboard;`)();
const pageMembers = between(page, '            cents(value) {', '            lineDiscountAmount(')
    + between(page, '            findUnlistedCode(text) {', '            // ── Gift vouchers');

const star1 = { id: 7, code: '*1', name: 'Stationery', unit_id: null, department_id: 1, main_category_id: 2, sub_category_id: 3,
    default_price: null, default_discount_type: 'percentage', default_discount_value: 10 };

function till(state = {}) {
    const pos = new Function('let unlistedLineSeq = 0; return {' + pageMembers + '};')();
    Object.defineProperties(pos, Object.getOwnPropertyDescriptors(posKeyboard()));
    const flashes = [];
    const calls = [];
    Object.assign(pos, {
        keyboardMode: true,
        unlistedEnabled: true,
        unlistedCodes: [star1],
        unitOptions: [],
        cart: [],
        canLineDiscount: false,
        canEditUnitPrice: false,
        canCheckout: true,
        lotPickerOpen: false,
        flashes,
        calls,
        $nextTick: (callback) => callback(),
        $root: { querySelector: () => null, querySelectorAll: () => [] },
        kbFlash(tone, text) { flashes.push([tone, text]); },
        kbBeep() {},
        isSerialTracked: () => false,
        requiresSerial: () => false,
        hasLot: () => false,
        formatQty: (n) => String(n),
        money: (n) => Number(n).toFixed(2),
        setQty(line, qty) { line.quantity = qty; },
        editUnlisted(line) { calls.push(['editUnlisted', line.key]); },
        get giftVoucherBlocker() { return ''; },
        ...state,
    });

    return pos;
}

const key = (name, mods = {}) => ({ key: name, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, repeat: false, prevented: false, preventDefault() { this.prevented = true; }, ...mods });

test('a code goes straight onto the bill, its default discount on it before any price', () => {
    const pos = till();

    assert.equal(pos.kbAddUnlistedCode(star1), 'added');
    const line = pos.cart[0];

    assert.equal(line.is_unlisted, true);
    assert.equal(line.unlisted_item_code_id, 7);
    assert.equal(line.unlisted_code, '*1');
    assert.equal(line.name, 'Stationery');
    assert.deepEqual([line.main_category_id, line.sub_category_id], [2, 3]);
    assert.deepEqual([line.discount_type, line.discount_value], ['percentage', 10]);
    assert.equal(line.needs_price, true);

    // A second ring-up is a line of its own.
    pos.kbAddUnlistedCode(star1);
    assert.equal(pos.cart.length, 2);
    assert.notEqual(pos.cart[0].key, pos.cart[1].key);
});

test('Enter walks name → quantity → price → discount in the row, by a cashier with no price or discount grant', () => {
    const pos = till();
    pos.kbAddUnlistedCode(star1);
    const line = pos.cart[0];

    // On the name, ready to be typed over.
    pos.kbStepInto(line);
    assert.deepEqual(pos.kbEdit, { key: line.key, field: 'item' });
    assert.equal(pos.kbEditValue, 'Stationery');

    pos.kbEditValue = '  Blue   pens ';
    pos.kbEnterNext();
    assert.equal(line.name, 'Blue pens');
    assert.deepEqual(pos.kbEdit, { key: line.key, field: 'qty' });

    pos.kbEditValue = '3';
    pos.kbEnterNext();
    assert.equal(line.quantity, 3);
    assert.deepEqual(pos.kbEdit, { key: line.key, field: 'price' });
    assert.equal(pos.kbEditValue, '', 'an unpriced line shows an empty price box');

    // Enter on an empty price goes nowhere: the line needs one.
    pos.kbEnterNext();
    assert.deepEqual(pos.kbEdit, { key: line.key, field: 'price' });
    assert.equal(pos.flashes.at(-1)[0], 'warn');

    pos.kbEditValue = '100';
    pos.kbEnterNext();
    assert.equal(line.price, 100);
    assert.equal(pos.unlistedNeedsPrice(line), false);
    assert.deepEqual(pos.kbEdit, { key: line.key, field: 'discount' });
    assert.equal(pos.kbEditValue, '10%', 'the default discount is already there');

    pos.kbEditValue = '25';
    pos.kbEnterNext();
    assert.deepEqual([line.discount_type, line.discount_value], ['fixed', 25]);
    assert.equal(pos.kbLineKey, null, 'done: back to the entry row');
    assert.equal(pos.lineNet(line), 225);
});

test('a price of 0 typed on purpose is a giveaway, and payment waits for a price never typed', () => {
    const pos = till();
    pos.kbAddUnlistedCode(star1);
    pos.kbAddUnlistedCode({ ...star1, id: 8, code: '*2', name: 'Cosmetics', default_price: 40, default_discount_type: null });
    const [first, second] = pos.cart;

    assert.equal(second.price, 40);
    assert.equal(pos.unlistedNeedsPrice(second), false);
    assert.equal(second.discount_type, null);

    // Pay with the first still unpriced: the cursor goes to its price.
    pos.kbOpenPay();
    assert.equal(pos.checkoutOpen, undefined);
    assert.deepEqual([pos.kbLineKey, pos.kbField], [first.key, 'price']);

    pos.kbEditValue = '0';
    pos.kbEnterNext();
    assert.equal(first.price, 0);
    assert.equal(pos.unlistedNeedsPrice(first), false);
});

test('the name cell is a text box: spaces, letters and the caret stay in it; Ctrl+Enter opens the details', () => {
    const pos = till();
    pos.kbOpenPay = function () { this.calls.push(['kbOpenPay']); };
    pos.kbTypeIntoSearch = function (c) { this.calls.push(['kbTypeIntoSearch', c]); };
    pos.kbAddUnlistedCode(star1);
    const line = pos.cart[0];
    pos.kbStepInto(line);
    pos.kbEditValue = 'Blue';

    const caretMid = { value: 'Blue', selectionStart: 2, selectionEnd: 2 };
    for (const [name, printable] of [[' ', true], ['p', true], ['Delete', false]]) {
        const e = key(name, { target: caretMid });
        pos.kbCellKeys(e, true, printable);
        assert.equal(e.prevented, false, name + ' is typing');
    }
    const left = key('ArrowLeft', { target: caretMid });
    pos.kbCellKeys(left, true, false);
    assert.equal(left.prevented, false);
    assert.deepEqual(pos.calls, []);

    pos.kbCellKeys(key('Enter', { ctrlKey: true, target: caretMid }), false, false);
    assert.equal(line.name, 'Blue');
    assert.deepEqual(pos.calls, [['editUnlisted', line.key]]);
});

test('a product line keeps its protected price and its discount grant', () => {
    const pos = till();
    const product = { key: 'p1', product_id: 4, is_unlisted: false, quantity: 1, price: 50, is_batch_tracked: false, discount_type: null, discount_value: 0 };

    assert.equal(pos.kbIsTypedCell(product, 'item'), false);
    assert.equal(pos.kbIsTypedCell(product, 'price'), false);
    assert.equal(pos.kbCanEdit(product, 'discount'), false);
    assert.equal(pos.kbIsStop(product, 'price'), false);
});
