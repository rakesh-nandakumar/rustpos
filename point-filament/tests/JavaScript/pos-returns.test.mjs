import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const initial = readFileSync(new URL('../../resources/views/filament/pos/return-state.blade.php', import.meta.url), 'utf8');
const methods = readFileSync(new URL('../../resources/views/filament/pos/return-methods.blade.php', import.meta.url), 'utf8');
const keyboardTerminal = readFileSync(new URL('../../resources/views/filament/pos/keyboard/terminal.blade.php', import.meta.url), 'utf8');

test('keyboard POS exposes Return independently of cash-withdrawal till controls', () => {
    assert.match(
        keyboardTerminal,
        /<template x-if="canCreateReturns">\s*<button[^>]*x-on:click="kbOpenReturn\(\)"[\s\S]*?<\/template>\s*<template x-if="activeSession && canWithdrawCash">/
    );
});

test('the Returns menu starts the same quick return flow with all required helpers', () => {
    let source = readFileSync(new URL('../../resources/views/filament/partials/return-document-script.blade.php', import.meta.url), 'utf8');
    source = source.replace("@include('filament.pos.return-state')", initial).replace("@include('filament.pos.return-methods')", methods)
        .replace('<script>', '').replace('</script>', '');
    const factory = new Function(source + '; return returnDocument;')();
    const menu = factory({}, { indexUrl: '/returns', walkinOnly: false });
    menu.$watch = () => {};
    menu.$nextTick = callback => callback();
    menu.$root = { querySelector: () => null };
    menu.init();
    assert.equal(menu.retOpen, true);
    assert.equal(menu.retBasis, 'invoice');
    assert.equal(menu.canTakeReturns, true);
    assert.equal(menu.formatQty(2.5), '2.5');
    assert.equal(menu.money(10), 'Rs. 10.00');
    assert.equal(typeof menu.confirmReturn, 'function');
});

function terminal(wire = {}) {
    const notification = class {
        title() { return this; }
        body() { return this; }
        warning() { return this; }
        success() { return this; }
        send() {}
    };
    const state = new Function('$wire', 'FilamentNotification', `return {${initial}${methods}}`)(wire, notification);
    Object.assign(state, {
        canCreateReturns: true,
        customers: [{ id: 1, business_name: 'First Customer', phone: '0771111111' }, { id: 2, business_name: 'Second Customer', phone: '0772222222' }],
        $nextTick: (callback) => callback(),
        $root: { querySelector: () => null },
        cents: (value) => Math.round(value * 100) / 100,
        money: (value) => String(value),
        applyReturnStock: () => {},
    });
    return state;
}

function sale(id = 10) {
    return {
        invoice_id: id,
        refundable: 100,
        refunds: [{ code: 'cash', name: 'Cash' }],
        lines: [{ invoice_item_id: id, product_id: 1, returnable: 1, unit_price: 100 }],
    };
}

function deferred() {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });
    return { promise, resolve };
}

test('opens on invoice search and switches all three modes without a request', () => {
    const state = terminal(new Proxy({}, { get() { throw new Error('Unexpected network request'); } }));
    state.openReturn();
    assert.equal(state.retBasis, 'invoice');
    for (const basis of ['product', 'customer', 'invoice']) {
        state.retSale = sale();
        state.retQty = { 10: '1' };
        state.retSwitchBasis(basis);
        assert.equal(state.retBasis, basis);
        assert.equal(state.retSale, null);
        assert.deepEqual(state.retQty, {});
        assert.equal(state.retLoading, false);
    }
});

test('opens waiting for a scan, even with a finished sale on the screen', () => {
    const state = terminal(new Proxy({}, { get() { throw new Error('Unexpected network request'); } }));
    state.saleCompleteOpen = true;
    state.lastReceipt = { invoice_number: 'I2612000001', reference: 'T1261200001' };
    state.openReturn();
    assert.equal(state.retOpen, true);
    assert.equal(state.retBasis, 'invoice');
    assert.equal(state.retCode, '');
    assert.equal(state.retSale, null);
    assert.equal(state.retLoading, false);
});

test('a finished return goes to the side panel in keyboard billing, and stays in the dialog elsewhere', async () => {
    const result = { ok: true, return_number: 'RTN1', refund_amount: 100, refund_method: 'Cash', sale: sale() };
    const take = async (extra) => {
        const state = Object.assign(terminal({ createReturn: async () => result }), extra);
        state.openReturn();
        state.applyReturnSale({ sale: sale(), reasons: [{ code: 'wrong', name: 'Wrong item' }] });
        state.retQty = { 10: '1' };
        state.retMethod = 'cash';
        await state.confirmReturn();
        return state;
    };

    let shown = null;
    const keyboard = await take({ keyboardMode: true, kbShowReturnDone(done) { shown = done; } });
    assert.equal(keyboard.retError, '');
    assert.equal(shown, result);

    // The touch layout, and the Returns menu's page (no keyboard script).
    for (const extra of [{ keyboardMode: false, kbShowReturnDone() { assert.fail(); } }, { keyboardMode: true }]) {
        const state = await take(extra);
        assert.equal(state.retOpen, true);
        assert.equal(state.retDone, result);
    }

    assert.match(keyboardTerminal, /@include\('filament\.pos\.keyboard\.return-complete'\)/);
});

test('customer search supports phone and arrow/Enter selection', async () => {
    let filters;
    const state = terminal({ returnSearch: async (value) => { filters = value; return { ok: true, invoices: [] }; } });
    state.openReturn();
    state.retSwitchBasis('customer');
    state.retLookupQuery = '077';
    const key = (key) => ({ key, preventDefault() {} });
    state.retLookupKeys(key('ArrowDown'));
    assert.equal(state.retMatchIndex, 1);
    state.retLookupKeys(key('Enter'));
    assert.equal(filters.customer_id, 2);
    assert.equal(filters.basis, 'customer');
    state.retLookupQuery = '077111';
    state.retLookupInput();
    assert.equal(state.retLookupMatches[0].id, 1);
});

test('product scans use product lookup and open a single matching invoice', async () => {
    let filters;
    const state = terminal({
        returnProducts: async () => [{ id: 9, name: 'Shoe', barcode: '1234' }],
        returnSearch: async (value) => { filters = value; return { ok: true, invoices: [{ id: 10, code: 'INV10' }] }; },
        returnLookup: async () => ({ ok: true, sale: sale(), reasons: [{ code: 'size' }] }),
    });
    state.openReturn();
    state.retSwitchBasis('product');
    state.retFrom = '2026-11-01';
    state.retUntil = '2026-11-15';
    await state.retOnScan('1234');
    assert.equal(filters.product_id, 9);
    assert.equal(filters.from, '2026-11-01');
    assert.equal(filters.until, '2026-11-15');
    assert.equal(state.retSale.invoice_id, 10);
    assert.equal(state.retAddBack, true);
});

test('a product QR label scan selects its product and keeps the date range', async () => {
    let filters;
    const state = terminal({
        returnProducts: async () => [{ id: 9, name: 'Shoe', sku: 'SHOE-9', scan_code: 'LBL-QR-123' }],
        returnSearch: async (value) => { filters = value; return { ok: true, invoices: [] }; },
    });
    state.openReturn();
    state.retSwitchBasis('product');
    state.retFrom = '2026-11-01';
    state.retUntil = '2026-11-15';
    await state.retOnScan('  LBL-QR-123  ');
    assert.equal(state.retProductId, 9);
    assert.equal(filters.from, '2026-11-01');
    assert.equal(filters.until, '2026-11-15');
});

test('Enter resolves a product scan even before the debounced search returns', async () => {
    let lookup;
    const state = terminal({
        returnProducts: async (code) => { lookup = code; return [{ id: 9, name: 'Shoe', scan_code: code }]; },
        returnSearch: async () => ({ ok: true, invoices: [] }),
    });
    state.openReturn();
    state.retSwitchBasis('product');
    state.retLookupQuery = 'LBL-QR-123';
    state.retLookupKeys({ key: 'Enter', preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(lookup, 'LBL-QR-123');
    assert.equal(state.retProductId, 9);
});

test('unknown product scans show a message and do not select another product', async () => {
    const state = terminal({ returnProducts: async () => [] });
    state.openReturn();
    state.retSwitchBasis('product');
    await state.retOnScan('UNKNOWN');
    assert.equal(state.retProductId, null);
    assert.match(state.retError, /No sold product matches/);
});

test('late invoice and product responses cannot restore a previous search mode', async () => {
    const invoice = deferred();
    const product = deferred();
    const state = terminal({ returnLookup: () => invoice.promise, returnProducts: () => product.promise });
    state.openReturn();
    state.retCode = 'INV10';
    const loadingInvoice = state.returnLookup();
    state.retSwitchBasis('product');
    state.retLookupQuery = 'Shoe';
    const loadingProduct = state.retLookupChanged();
    state.retSwitchBasis('customer');
    invoice.resolve({ ok: true, sale: sale() });
    product.resolve([{ id: 1, name: 'Shoe' }]);
    await Promise.all([loadingInvoice, loadingProduct]);
    assert.equal(state.retSale, null);
    assert.deepEqual(state.retProductMatches, []);
    assert.equal(state.retBasis, 'customer');
});

test('typing new filters invalidates pending invoice results immediately', async () => {
    const pending = deferred();
    const state = terminal({ returnSearch: () => pending.promise });
    state.openReturn();
    state.retSwitchBasis('customer');
    state.retLookupCustomerId = 1;
    const search = state.retSearchInvoices();
    state.retLookupQuery = 'Second';
    state.retLookupInput();
    pending.resolve({ ok: true, invoices: [{ id: 10, code: 'INV10' }] });
    await search;
    assert.deepEqual(state.retInvoices, []);
    assert.equal(state.retLoading, false);
});

test('unticking stock requires a reason before review and submits it with the held goods', async () => {
    let payload;
    const state = terminal({ createReturn: async (value) => { payload = value; return { ok: true }; } });
    state.openReturn();
    state.applyReturnSale({ sale: sale(), reasons: [{ code: 'size', name: 'Wrong size' }] });
    state.retAddBack = false;
    state.openReturnConfirm();
    assert.equal(state.retConfirmOpen, false);
    assert.match(state.retError, /not being added back/);
    state.retStockReason = 'Hold for inspection';
    state.openReturnConfirm();
    assert.equal(state.retConfirmOpen, true);
    await state.confirmReturn();
    assert.equal(payload.add_back_to_stock, false);
    assert.equal(payload.in_return_box, true);
    assert.equal(payload.stock_reason, 'Hold for inspection');
});

test('keyboard mode shortcuts and Enter through quantities preserve form focus', () => {
    const state = terminal();
    state.openReturn();
    state.retDialogKeys({ altKey: true, key: '2', preventDefault() {}, stopPropagation() {} });
    assert.equal(state.retBasis, 'product');
    let focused = '';
    const first = {};
    const second = { focus: () => { focused = 'second'; } };
    state.$root = {
        querySelectorAll: () => [first, second],
        querySelector: (selector) => selector.includes('return-reason')
            ? { focus: () => { focused = 'reason'; }, getClientRects: () => [1] }
            : null,
    };
    state.retNextQuantity({ target: first });
    assert.equal(focused, 'second');
    state.retNextQuantity({ target: second });
    assert.equal(focused, 'reason');
});

test('Enter walks the rest of the return form and, past the refund choice, asks to confirm', () => {
    const state = terminal();
    state.openReturn();
    state.retSale = sale();
    state.retQty = { 10: '1' };
    state.retReasons = [{ code: 'size' }];
    state.retReason = 'size';
    state.retMethod = 'cash';
    const focusedOn = [];
    const field = (name) => ({ name, disabled: false, getClientRects: () => [1], focus() { focusedOn.push(name); }, matches: (selector) => selector.includes(name) });
    const fields = Object.fromEntries(['return-reason', 'return-note', 'return-addback', 'return-method'].map((name) => [name, field(name)]));
    state.$root = { querySelector: (selector) => Object.entries(fields).find(([name]) => selector.includes('"' + name + '"'))?.[1] ?? null, querySelectorAll: () => [] };
    const enter = (target) => ({ key: 'Enter', target, preventDefault() {}, repeat: false });

    state.retFieldKeys(enter(fields['return-reason']));
    state.retFieldKeys(enter(fields['return-note']));
    state.retFieldKeys(enter(fields['return-addback']));
    assert.deepEqual(focusedOn, ['return-note', 'return-addback', 'return-method']);

    // ▸ changes the refund choice; Enter on it opens the confirmation.
    state.retMethodKeys({ key: 'ArrowRight', target: fields['return-method'], preventDefault() {} });
    state.retMethodKeys({ key: 'Enter', target: fields['return-method'], preventDefault() {}, repeat: false });
    assert.equal(state.retConfirmOpen, true);
});

test('at the till every return opens on Refund With Exchange, and confirming stages it instead of refunding', async () => {
    let quoted = null;
    let refunded = false;
    const state = terminal({
        returnLookup: async () => ({ ok: true, sale: sale(), reasons: [{ code: 'size' }] }),
        quoteExchange: async (request) => { quoted = request; return { ok: true, exchange: { invoice_id: 10, amount: 80, lines: [] } }; },
        createReturn: async () => { refunded = true; return { ok: true }; },
    });
    let staged = null;
    state.retExchangeEnabled = true;
    state.stageExchange = (exchange) => { staged = exchange; };
    state.retMethod = 'cash';
    state.openReturn();
    state.retCode = 'INV10';
    await state.returnLookup();

    assert.equal(state.retMethod, 'exchange');
    assert.equal(state.retMethods[0].code, 'exchange');
    assert.equal(state.retIsExchange, true);

    await state.confirmReturn();
    assert.equal(refunded, false);
    assert.deepEqual(staged, { invoice_id: 10, amount: 80, lines: [] });
    assert.equal(quoted.invoice_id, 10);
    assert.deepEqual(quoted.lines, [{ invoice_item_id: 10, quantity: 1 }]);
    assert.match(quoted.request_key, /^[a-zA-Z0-9-]{1,64}$/);

    // The cashier can still choose a refund instead.
    state.retMethod = 'cash';
    assert.equal(state.retIsExchange, false);
});

test('the Returns menu page offers no exchange (there is no bill to put it on)', async () => {
    const state = terminal({ returnLookup: async () => ({ ok: true, sale: sale(), reasons: [{ code: 'size' }] }) });
    state.openReturn();
    state.retCode = 'INV10';
    await state.returnLookup();
    assert.equal(state.retMethod, 'cash');
    assert.ok(! state.retMethods.some((method) => method.code === 'exchange'));
});

test('a return is worth what the line was paid, discounts and VAT included', () => {
    const state = terminal();
    const line = { invoice_item_id: 1, quantity: 2, unit_price: 1000, paid_total: 1600, returnable: 2 };
    assert.equal(state.retLineAmount(line, 1), 800);
    assert.equal(state.retLineAmount(line, 2), 1600);
    // Older payloads without a paid figure fall back to the list price.
    assert.equal(state.retLineAmount({ quantity: 2, unit_price: 100 }, 1), 100);
});

test('a return cannot be switched or scanned away while its refund is pending', async () => {
    const state = terminal();
    state.openReturn();
    state.retBusy = true;
    state.retSwitchBasis('customer');
    await state.retOnScan('OTHER');
    state.closeReturn();
    assert.equal(state.retBasis, 'invoice');
    assert.equal(state.retOpen, true);
});
