import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The till's own source: the shared last-bill and reprint members, and
// keyboard billing's function keys.
const page = readFileSync(new URL('../../resources/views/filament/pages/pos.blade.php', import.meta.url), 'utf8');
const keyboard = readFileSync(new URL('../../resources/views/filament/pos/keyboard/script.blade.php', import.meta.url), 'utf8');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the till no longer has ${from.trim()} … ${to.trim()}`);
    return source.slice(start, end);
};
const billState = between(page, '            // Reprint a bill (F3): this shift', '            receiptPaper:');
const billMembers = between(page, '            // ── The last bill (F2) and reprinting a bill (F3)', '            resetCart() {');
const keyMembers = between(keyboard, '        kbGlobalKeys(e) {', '        // The bill grid: the entry row')
    + between(keyboard, '        // F1: start billing.', '        // ── Tapping Shift')
    + between(keyboard, '        kbGridKeys(e, kind, plain, printable) {', '        // Escape in the entry row')
    + between(keyboard, '        kbPayKeys(e, kind, plain, printable) {', '        get kbChangeDue() {');
const voucherMembers = between(page, '            checkVoucher() {', '            clearVoucher() {');
// The keyboard script's own helpers, as the page defines them.
const kbIsTextEntry = (el) => !! el && ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName);
const kbIsControl = (el) => !! el && el.tagName === 'BUTTON';
const page$ = { activeElement: null };

const notices = [];
class FilamentNotification {
    title(text) { notices.push(text); return this; }
    warning() { return this; }
    send() {}
}

function till({ wire = {}, ...state } = {}) {
    const pos = new Function('$wire', 'FilamentNotification', 'kbIsTextEntry', 'kbIsControl', 'document', `return {${billState}${billMembers}${keyMembers}${voucherMembers}}`)(wire, FilamentNotification, kbIsTextEntry, kbIsControl, page$);
    const calls = [];
    const stub = (name) => function (...args) { calls.push([name, ...args]); return true; };
    Object.assign(pos, {
        cart: [],
        lastReceipt: null,
        kbLastSale: null,
        receiptPaper: 'thermal80',
        saleCompleteOpen: false,
        checkoutOpen: false,
        keyboardMode: true,
        canEditLastSale: false,
        calls,
        $nextTick: (callback) => callback(),
        $refs: {},
        $root: { querySelector: () => null },
        loadReceipt: stub('loadReceipt'),
        printDocument: stub('printDocument'),
        kbRefocus: stub('kbRefocus'),
        kbFlash: stub('kbFlash'),
        kbGoEntry: stub('kbGoEntry'),
        kbCommitCell: () => true,
        kbDismissSale: stub('kbDismissSale'),
        kbFocusSearchFromAnywhere: stub('kbFocusSearchFromAnywhere'),
        kbSaleReference() { return this.lastReceipt?.invoice_number ?? ''; },
        kbFocusAmount: stub('kbFocusAmount'),
        kbQuery: () => null,
        selectedBranchId: 1,
        customerId: '',
        netSubtotal: 1000,
        vatTotal: 0,
        vouchersEnabled: true,
        canVoucher: true,
        voucherCode: '',
        appliedVoucher: null,
        voucherChecking: false,
        voucherError: '',
        money: (value) => 'Rs. ' + Number(value).toFixed(2),
        markAsTa: false,
        taEnabled: true,
        isTaUser: true,
        pmAmount: '',
        payments: [],
        ...Object.fromEntries(['kbHold', 'kbOpenHeld', 'kbCancelBill', 'kbPrintInvoiceA4', 'kbOpenPay', 'kbConfirmPay', 'kbOpenDiscount',
            'kbEditPayment', 'kbOpenUnlisted', 'kbOpenCustomer', 'kbOpenReturn', 'kbPrintReceipt'].map((name) => [name, stub(name)])),
        ...state,
    });
    Object.defineProperty(pos, 'voucherDiscount', { get() { return this.appliedVoucher?.discount ?? 0; } });

    return pos;
}

const key = (name, mods = {}) => ({ key: name, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, repeat: false, preventDefault() {}, ...mods });
const bill = (id, extra = {}) => ({ id, invoice_number: `INV-${id}`, at: '2026-11-28T10:15:00+05:30', this_shift: true, total: 1250, paid: 1250,
    tendered: 1500, change: 250, balance: 0, items: 3, customer: null, can_print: true, ...extra });

test('F1 picks employees, F2 recalls the last bill, F3 reprints, F4 holds, F5 lists held bills and F6 clears the bill', async () => {
    const pos = till({ wire: { recentBills: async () => ({ ok: true, bills: [] }) } });
    pos.kbF1 = function () { this.calls.push(['kbF1']); };
    pos.kbRecallLastBill = function () { this.calls.push(['kbRecallLastBill']); };
    pos.kbOpenReprint = function () { this.calls.push(['kbOpenReprint']); };

    const expected = { F1: 'kbF1', F2: 'kbRecallLastBill', F3: 'kbOpenReprint', F4: 'kbHold', F5: 'kbOpenHeld', F6: 'kbCancelBill', F7: 'kbPrintInvoiceA4' };
    for (const [name, method] of Object.entries(expected)) {
        pos.calls.length = 0;
        assert.equal(pos.kbGlobalKeys(key(name)), true, name);
        assert.deepEqual(pos.calls.map(([called]) => called), [method], name);
    }

    // The customer moved off F3, to Alt+C; Ctrl+Delete still clears the bill.
    pos.calls.length = 0;
    pos.kbGlobalKeys(key('c', { altKey: true }));
    pos.kbGlobalKeys(key('Delete', { ctrlKey: true }));
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbOpenCustomer', 'kbCancelBill']);
});

test('Numpad Enter twice on the empty search bar opens payment; the main Enter keeps its item-entry behavior', () => {
    globalThis.Element ??= class {};
    globalThis.kbLastPrintableAt = -1000;
    const pos = till({ kbOnEntry: true, kbField: 'item', search: '', cart: [{ key: 'a' }, { key: 'b' }], netTotal: 1500, exchangeCredit: 0 });
    pos.kbEnterLine = function () { this.calls.push(['kbEnterLine']); };

    // The first press only asks; nothing opens.
    pos.kbGridKeys(key('Enter', { code: 'NumpadEnter' }), 'search', true, false);
    assert.equal(pos.kbPayArmed, true);
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbFlash']);

    // The second press pays.
    pos.calls.length = 0;
    pos.kbGridKeys(key('Enter', { code: 'NumpadEnter' }), 'search', true, false);
    assert.equal(pos.kbPayArmed, false);
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbOpenPay']);

    pos.calls.length = 0;
    pos.kbGridKeys(key('Enter', { code: 'Enter' }), 'search', true, false);
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbEnterLine']);

    // A code in the box: Numpad Enter adds it, like Enter.
    const scan = till({ kbOnEntry: true, kbField: 'item', search: '12345' });
    scan.kbSubmitFromKeyboard = function () { this.calls.push(['kbSubmitFromKeyboard']); };
    scan.kbGridKeys(key('Enter', { code: 'NumpadEnter' }), 'search', true, false);
    assert.deepEqual(scan.calls.map(([called]) => called), ['kbSubmitFromKeyboard']);

    // Nothing on the bill: nothing to pay.
    const empty = till({ kbOnEntry: true, kbField: 'item', search: '', cart: [] });
    empty.kbGridKeys(key('Enter', { code: 'NumpadEnter' }), 'search', true, false);
    empty.kbGridKeys(key('Enter', { code: 'NumpadEnter' }), 'search', true, false);
    assert.ok(! empty.calls.some(([called]) => called === 'kbOpenPay'));
});

test('Numpad Enter in a bill cell moves on like Enter instead of paying', () => {
    globalThis.Element ??= class {};
    const pos = till({ kbOnEntry: false, kbLineKey: 'a', kbField: 'qty', kbEdit: { key: 'a', field: 'qty' }, cart: [{ key: 'a' }] });
    pos.kbCellKeys = function () { this.calls.push(['kbCellKeys']); };
    const cell = Object.assign(new globalThis.Element(), { tagName: 'INPUT', closest: (selector) => (selector === '[data-kb-cell]' ? { dataset: { kbCell: 'a:qty' } } : null) });

    pos.kbGridKeys({ ...key('Enter', { code: 'NumpadEnter' }), target: cell }, 'cell', true, false);

    assert.deepEqual(pos.calls.map(([called]) => called), ['kbCellKeys']);
    assert.equal(pos.kbPayArmed ?? false, false);
});

test('F1 opens the employee search, and starts billing where employees are not chosen', () => {
    const pos = till();
    pos.openEmployeePicker = function () { this.calls.push(['openEmployeePicker']); return true; };
    pos.kbStartBilling = function () { this.calls.push(['kbStartBilling']); };
    pos.kbF1();
    assert.deepEqual(pos.calls.map(([called]) => called), ['openEmployeePicker']);

    const off = till();
    off.openEmployeePicker = function () { this.calls.push(['openEmployeePicker']); return false; };
    off.kbStartBilling = function () { this.calls.push(['kbStartBilling']); };
    off.kbF1();
    assert.deepEqual(off.calls.map(([called]) => called), ['openEmployeePicker', 'kbStartBilling']);

    // Mid-payment too: the picker opens over the payment panel.
    const paying = till({ checkoutOpen: true });
    paying.openEmployeePicker = function () { this.calls.push(['openEmployeePicker']); return true; };
    paying.kbClosePay = function () { this.calls.push(['kbClosePay']); };
    paying.kbPayKeys({ ...key('F1'), target: null }, 'amount', true, false);
    assert.deepEqual(paying.calls.map(([called]) => called), ['openEmployeePicker']);
});

test('F1 leaves the sale just completed and goes to the entry row', () => {
    const pos = till({ saleCompleteOpen: true });
    pos.kbStartBilling();
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbDismissSale', 'kbFocusSearchFromAnywhere']);
});

test('F2 brings back the last bill only over an empty bill, from memory or from the server', async () => {
    const asked = [];
    const wire = { recentBills: async (...args) => { asked.push(args); return { ok: true, bills: [bill(42)] }; } };

    // Something on the bill: not now, and why.
    const busy = till({ wire, cart: [{ key: 'a' }], lastReceipt: { invoice_id: 41, invoice_number: 'INV-41' } });
    const refused = await busy.recallLastBill();
    assert.equal(refused.ok, false);
    assert.match(refused.message, /^Last bill INV-41\. Hold \(F4\) or clear \(F6\) this bill first/);
    assert.equal(busy.saleCompleteOpen, false);

    // Still in memory since the sale: no request.
    const remembered = till({ wire, lastReceipt: { invoice_id: 41, invoice_number: 'INV-41', can_print: true } });
    assert.deepEqual(await remembered.recallLastBill(), { ok: true });
    assert.equal(remembered.saleCompleteOpen, true);
    assert.equal(remembered.lastReceipt.recalled, true);
    assert.equal(asked.length, 0);

    // After a reload: the server's last bill of this shift.
    const fresh = till({ wire });
    assert.deepEqual(await fresh.recallLastBill(), { ok: true });
    assert.deepEqual(asked, [[null, 1]]);
    assert.deepEqual(fresh.lastReceipt, { invoice_id: 42, invoice_number: 'INV-42', can_print: true, paper: 'thermal80', recalled: true });
    assert.equal(fresh.kbLastSale.total, 1250);
    assert.equal(fresh.kbLastSale.change, 250);
    assert.deepEqual(fresh.calls.map(([called]) => called), ['loadReceipt']);

    const none = till({ wire: { recentBills: async () => ({ ok: true, bills: [] }) } });
    assert.deepEqual(await none.recallLastBill(), { ok: false, message: 'No bills on this shift yet.' });

    // The touch layout says the same thing as a notification.
    notices.length = 0;
    await busy.touchRecallLastBill();
    assert.match(notices[0], /Hold \(F4\) or clear \(F6\)/);
});

test('F3 lists this shift\'s bills and prints the chosen one, as a receipt or as an A4 invoice', async () => {
    const searches = [];
    const printed = [];
    const wire = {
        recentBills: async (search) => {
            searches.push(search);
            return { ok: true, bills: search ? [bill(7, { invoice_number: 'INV-7' }), bill(77, { invoice_number: 'INV-77' })] : [bill(3), bill(2), bill(1)] };
        },
        receiptDocument: async (id, paper) => { printed.push([id, paper]); return { ok: true, html: `<p>${id}</p>` }; },
    };
    const pos = till({ wire });

    pos.openReprint();
    await pos.loadReprintBills();
    assert.equal(pos.reprintOpen, true);
    assert.deepEqual(pos.reprintBills.map((entry) => entry.id), [3, 2, 1]);
    assert.equal(pos.reprintIndex, 0);

    pos.reprintKeys(key('ArrowDown'));
    pos.reprintKeys(key('ArrowDown'));
    pos.reprintKeys(key('ArrowDown'));
    assert.equal(pos.reprintIndex, 2);
    pos.reprintKeys(key('Enter'));
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(printed, [[1, 'thermal80']]);
    assert.ok(pos.calls.some(([called, html, paper]) => called === 'printDocument' && html === '<p>1</p>' && paper === 'thermal80'));
    assert.equal(pos.reprintOpen, false);

    // A scanned receipt goes straight to its bill; Shift+Enter prints the A4 invoice.
    pos.openReprint();
    pos.reprintScan(' INV-77 ');
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(searches.at(-1), 'INV-77');
    assert.equal(pos.reprintIndex, 1);
    pos.reprintKeys(key('Enter', { shiftKey: true }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(printed.at(-1), [77, 'a4']);

    // Without print permission nothing is printed, and it says why.
    pos.openReprint();
    await pos.reprintBill(bill(9, { can_print: false }));
    assert.equal(printed.length, 2);
    assert.equal(pos.reprintError, 'You do not have permission to print invoices.');
    pos.reprintKeys(key('Escape'));
    assert.equal(pos.reprintOpen, false);
});

test('a bill in the reprint list reads its time, items, customer and shift', () => {
    const pos = till();
    assert.match(pos.reprintDetail(bill(1, { customer: 'Perera Stores' })), /3 items · Perera Stores$/);
    assert.match(pos.reprintDetail(bill(2, { items: 1, this_shift: false })), /1 item · earlier shift$/);
});

test('Alt+V opens the voucher box: on the payment panel, or by opening it from the bill', () => {
    const focused = [];
    const voucherBox = { focus() { focused.push('voucher'); }, select() {} };
    const pos = till({ cart: [{ key: 'a' }] });
    pos.kbQuery = (selector) => (selector === '[data-kb="pay-voucher"]' ? voucherBox : null);
    pos.kbOpenPay = function () { this.calls.push(['kbOpenPay']); this.checkoutOpen = true; };
    pos.kbOpenVoucher = pos.kbOpenVoucher.bind(pos);

    pos.calls.length = 0;
    assert.equal(pos.kbGlobalKeys(key('v', { altKey: true })), true);
    assert.deepEqual(pos.calls.map(([called]) => called), ['kbOpenPay']);
    return new Promise((resolve) => setTimeout(() => {
        assert.deepEqual(focused, ['voucher']);

        // Nothing to take it off, switched off, not allowed, or one already on the bill.
        const flashes = (state) => {
            const other = till(state);
            other.kbOpenVoucher();
            return other.calls.filter(([called]) => called === 'kbFlash').map(([, , text]) => text);
        };
        assert.match(flashes({ cart: [] })[0], /Add the items first/);
        assert.match(flashes({ cart: [{ key: 'a' }], vouchersEnabled: false })[0], /switched off/);
        assert.match(flashes({ cart: [{ key: 'a' }], canVoucher: false })[0], /permission/);
        assert.match(flashes({ cart: [{ key: 'a' }], appliedVoucher: { code: 'GIFT-1' } })[0], /GIFT-1 is already on this bill/);
        resolve();
    }, 5));
});

test('Enter in the voucher box applies it and goes back to the amount; a failed check says so', async () => {
    const asked = [];
    const pos = till({ wire: { previewVoucher: async (...args) => { asked.push(args); return { ok: true, name: 'Birthday', discount: 250, rule: null }; } }, checkoutOpen: true, voucherCode: ' GIFT-250 ' });

    await pos.kbApplyVoucher();
    assert.deepEqual(asked, [['GIFT-250', null, 1, 1000]]);
    assert.deepEqual(pos.appliedVoucher, { code: 'GIFT-250', name: 'Birthday', discount: 250, rule: null });
    assert.ok(pos.calls.some(([called]) => called === 'kbFocusAmount'));
    assert.ok(pos.calls.some(([called, , text]) => called === 'kbFlash' && /GIFT-250 applied: Rs\. 250\.00 off/.test(text)));

    const refused = till({ wire: { previewVoucher: async () => ({ ok: false, message: 'This voucher has expired.' }) }, voucherCode: 'OLD-1' });
    await refused.kbApplyVoucher();
    assert.equal(refused.appliedVoucher, null);
    assert.equal(refused.voucherError, 'This voucher has expired.');
    assert.ok(! refused.calls.some(([called]) => called === 'kbFocusAmount'));

    const offline = till({ wire: { previewVoucher: async () => { throw new Error('offline'); } }, voucherCode: 'GIFT-9' });
    await offline.kbApplyVoucher();
    assert.equal(offline.voucherChecking, false);
    assert.match(offline.voucherError, /could not be checked/);
});

test('a voucher scanned into the voucher box goes into it, and nowhere else', () => {
    const pos = till({ checkoutOpen: true });
    const inBox = { closest: (selector) => (selector === '[data-pos-voucher]' ? {} : null) };
    const elsewhere = { closest: () => null };

    page$.activeElement = elsewhere;
    assert.equal(pos.scanIntoVoucher('GIFT-7'), false);
    page$.activeElement = inBox;
    assert.equal(pos.scanIntoVoucher(' GIFT-7 '), true);
    assert.equal(pos.voucherCode, 'GIFT-7');
    pos.appliedVoucher = { code: 'GIFT-7' };
    assert.equal(pos.scanIntoVoucher('GIFT-8'), false);
    page$.activeElement = null;
});

test('T types into the voucher box, and toggles TA only from the amount box', () => {
    const pos = till({ checkoutOpen: true });
    let prevented = 0;
    const typed = (kind, tagName) => pos.kbPayKeys({ ...key('t'), target: null, preventDefault() { prevented++; } }, kind, true, true);

    globalThis.Element ??= class {};
    const field = Object.assign(new globalThis.Element(), { tagName: 'INPUT' });
    pos.kbPayKeys({ ...key('t'), target: field, preventDefault() { prevented++; } }, 'pay-voucher', true, true);
    assert.equal(pos.markAsTa, false);
    assert.equal(prevented, 0);

    pos.kbPayKeys({ ...key('t'), target: field, preventDefault() { prevented++; } }, 'amount', true, true);
    assert.equal(pos.markAsTa, true);
    assert.equal(prevented, 1);
});

test('Numpad Enter confirms payment from the amount box', () => {
    const pos = till();

    pos.kbPayKeys(key('Enter', { code: 'NumpadEnter' }), 'amount', true, false);

    assert.deepEqual(pos.calls.map(([called]) => called), ['kbConfirmPay']);
});