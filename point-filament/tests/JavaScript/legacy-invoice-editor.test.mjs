import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/legacy-invoice-editor.js', import.meta.url), 'utf8');
const window = {};
runInNewContext(source, { window, Date, console, Set, Map, WeakMap, CSS: { escape: value => value } });
const { calculate } = window.VellixLegacyInvoiceEditor;
// Values made inside the editor's own context carry that context's prototypes.
const plain = value => JSON.parse(JSON.stringify(value));

const line = (quantity, unit_price, discount_type = null, discount_value = '') => ({ product_id: 1, quantity, unit_price, discount_type, discount_value });
const bill = (value, type = 'fixed', label = '') => ({ label, type, value });

// An editor with the browser, Alpine and the server stubbed out.
const editor = (overrides = {}) => {
    const products = {
        1: { id: 1, name: 'Widget', sku: 'W-1', unit_label: 'pcs', is_active: true, price: 120 },
        2: { id: 2, name: 'Gadget', sku: 'G-1', unit_label: 'pcs', is_active: true, price: null },
        3: { id: 3, name: 'Retired', sku: 'R-1', unit_label: 'pcs', is_active: false, price: 10 },
    };
    const instance = window.VellixLegacyInvoiceEditor({
        items: {}, billDiscounts: [], total: '', settled: '', branchPath: 'data.branch_id', currency: 'Rs.', canDiscount: true, ...overrides,
    });
    instance.$wire = {
        $get: () => 5,
        legacyProducts: async ids => ids.map(id => products[id]).filter(Boolean),
        legacyScan: async code => ({ ok: false, message: `No product has the barcode or code "${code}".` }),
    };
    instance.$nextTick = callback => callback();
    instance.$refs = {};
    instance.focused = [];
    instance.kbFocus = () => {};
    instance.kbFocusCell = (key, field) => instance.focused.push([key, field]);
    instance.kbFocusSearch = () => instance.focused.push(['search']);
    return instance;
};

test('the live sums match the PHP calculator across discounts, rounding and lump totals', () => {
    const fixtures = [
        { lines: [line(2, 150), line(1, 49.5)], bill: [], lump: 0 },
        { lines: [line(3, 100, 'percentage', 10), line(4, 50, 'fixed', 5)], bill: [], lump: 0 },
        { lines: [line(2, 100, null, 15)], bill: [], lump: 0 },
        { lines: [line(2, 10, 'fixed', 15), line(1, 80, 'percentage', 150)], bill: [], lump: 0 },
        { lines: [line(10, 100)], bill: [bill(10, 'percentage', 'Trade'), bill(50, 'fixed', 'Cash'), bill(10, 'percentage')], lump: 0 },
        { lines: [line(10, 100, 'percentage', 20)], bill: [bill(10, 'percentage')], lump: 0 },
        { lines: [line(1, 200)], bill: [bill('', 'fixed'), bill(20, 'fixed', ' Loyal customer ')], lump: 0 },
        { lines: [line(1, 100)], bill: [bill(80), bill(80)], lump: 0 },
        { lines: [], bill: [bill(5, 'percentage', 'Settlement')], lump: 5000 },
        { lines: [line(1, 100)], bill: [], lump: 9999 },
        { lines: [line(3, 33.33, 'percentage', 7.5), line(2.5, 19.99)], bill: [bill(1.01)], lump: 0 },
        { lines: [line('1.005', '1'), line('0.335', '3', 'percentage', '33.3')], bill: [bill(0.01, 'percentage')], lump: 0 },
    ];
    for (let index = 1; index <= 100; index++) {
        fixtures.push({
            lines: [1, 2, 3].map(multiplier => line(multiplier + index / 10, index * 1.11, index % 3 ? 'percentage' : 'fixed', index % 2 ? 7.5 : 0.35)),
            bill: [bill(index % 5 ? 5.5 : 0.03, 'percentage', 'Promotion'), bill(index / 3, 'fixed'), bill(2.25, 'percentage')],
            lump: 0,
        });
    }
    const php = spawnSync('php', ['-r', 'require "vendor/autoload.php"; $fixtures = json_decode(stream_get_contents(STDIN), true); echo json_encode(array_map(fn ($f) => App\\Support\\Invoice\\LegacyInvoiceTotals::calculate($f["lines"], $f["bill"], (float) ($f["lump"] ?? 0)), $fixtures));'],
        { input: JSON.stringify(fixtures), encoding: 'utf8', cwd: new URL('../..', import.meta.url) });
    assert.equal(php.status, 0, php.stderr);
    const expected = JSON.parse(php.stdout);
    fixtures.forEach((fixture, index) => {
        const actual = JSON.parse(JSON.stringify(calculate(fixture.lines, fixture.bill, fixture.lump)));
        assert.deepEqual(actual, expected[index], `fixture ${index}`);
    });
});

test('a row says what is wrong with it, and what it is worth is shown beside it', () => {
    const ed = editor();
    assert.equal(ed.rowIssue(line(1, 100)), '');
    assert.equal(ed.rowIssue(line('', 100)), 'Enter the quantity.');
    assert.equal(ed.rowIssue(line(0, 100)), 'Enter the quantity.');
    assert.equal(ed.rowIssue(line(1, '')), 'Enter the price from the paper invoice.');
    assert.equal(ed.rowIssue(line(1, 100, 'percentage', 120)), 'A discount cannot be more than 100%.');
    assert.equal(ed.rowIssue(line(1, 100, 'fixed', 150)), 'The discount off each unit is more than the price.');
    assert.equal(ed.rowIssue(line(1, 100, null, 150)), 'The discount off each unit is more than the price.');
    assert.equal(ed.discountCaption(line(3, 100, 'percentage', 10)), '10% = −Rs. 30.00');
    assert.equal(ed.discountCaption(line(4, 50, 'fixed', 5)), '5 each = −Rs. 20.00');
    assert.equal(ed.discountCaption(line(1, 50)), '');
});

test('the invoice total, the bill discounts and the balance follow what is typed', () => {
    const ed = editor({ items: { a: line(10, 100, 'percentage', 20), b: line(1, 200) }, billDiscounts: [bill(10, 'percentage', 'Trade'), bill('', 'fixed'), bill(100, 'fixed', 'Cash')], settled: '300' });
    const totals = ed.calc();
    assert.equal(totals.subtotal, 1200);
    assert.equal(totals.line_discount_total, 200);
    assert.deepEqual(plain(totals.bill_discounts.map(entry => [entry.index, entry.amount])), [[0, 100], [2, 100]]);
    assert.equal(totals.net_total, 800);
    assert.equal(ed.billAmount(2), 100);
    assert.equal(ed.billAmount(1), 0);
    assert.equal(ed.balance(), 500);
    assert.equal(ed.problems(), 0);

    ed.settled = '900';
    assert.match(ed.settledIssue(), /More than the invoice comes to/);
    assert.equal(ed.problems(), 1);

    ed.billDiscounts = [bill(150, 'percentage')];
    assert.match(ed.billIssue(0), /more than 100%/);
});

test('without the discount permission no discount counts, even one left in the state', () => {
    const ed = editor({ canDiscount: false, items: { a: line(2, 100) }, billDiscounts: [bill(50)] });
    assert.equal(ed.calc().bill_discount_total, 0);
    assert.equal(ed.calc().net_total, 200);
    assert.deepEqual(plain(ed.cellOrder()), ['quantity', 'unit_price']);
});

test('adding a product opens a row, another scan of it adds one more, and 6* makes the next six', async () => {
    const ed = editor();
    await ed.addProduct(1);
    assert.equal(ed.rows().length, 1);
    const [row] = ed.rows();
    assert.deepEqual({ quantity: row.line.quantity, price: row.line.unit_price, product: row.line.product_id }, { quantity: 1, price: 120, product: 1 });
    assert.deepEqual(ed.focused.at(-1), [row.key, 'quantity']);

    await ed.addProduct(1);
    assert.equal(ed.rows().length, 1);
    assert.equal(ed.rows()[0].line.quantity, 2);
    assert.deepEqual(ed.focused.at(-1), ['search']);

    ed.pendingQty = 6;
    await ed.addProduct(1);
    assert.equal(ed.rows()[0].line.quantity, 8);
    assert.equal(ed.pendingQty, null);
});

test('a product with no price on file asks for the price, and a switched-off one is refused', async () => {
    const ed = editor();
    await ed.addProduct(2);
    const [row] = ed.rows();
    assert.equal(row.line.unit_price, '');
    assert.deepEqual(ed.focused.at(-1), [row.key, 'unit_price']);
    assert.match(ed.scanNotice, /enter the price from the paper invoice/);

    await ed.addProduct(3);
    assert.equal(ed.rows().length, 1);
    assert.match(ed.lookupError, /switched off/);
});

test('Enter walks a row, then goes back to the entry box; Ctrl+Del removes a row and Ctrl+Z brings it back', () => {
    const ed = editor({ items: { a: line(1, 100), b: line(2, 50) } });
    const press = (target, key, extra = {}) => {
        let prevented = false;
        ed.kbKeydown({ key, target, shiftKey: false, ctrlKey: false, metaKey: false, altKey: false, repeat: false, defaultPrevented: false, preventDefault: () => { prevented = true; }, ...extra });
        return prevented;
    };
    const cell = (rowKey, field) => ({ dataset: { kbField: field }, closest: selector => (selector === '[data-ld-bill-row]' ? null : { dataset: { kbRow: rowKey } }), value: '', selectionStart: 0, selectionEnd: 0 });

    press(cell('a', 'quantity'), 'Enter');
    assert.deepEqual(ed.focused.at(-1), ['a', 'unit_price']);
    press(cell('a', 'unit_price'), 'Enter');
    assert.deepEqual(ed.focused.at(-1), ['a', 'discount']);
    press(cell('a', 'discount'), 'Enter');
    assert.deepEqual(ed.focused.at(-1), ['search']);
    press(cell('a', 'unit_price'), 'ArrowDown');
    assert.deepEqual(ed.focused.at(-1), ['b', 'unit_price']);
    press(cell('b', 'unit_price'), 'ArrowDown');
    assert.deepEqual(ed.focused.at(-1), ['search']);

    // A letter never becomes a quantity; % in a row is a percentage discount on it.
    assert.equal(press(cell('a', 'quantity'), 'x'), true);
    press(cell('a', 'quantity'), '%');
    assert.equal(ed.items.a.discount_type, 'percentage');
    assert.deepEqual(ed.focused.at(-1), ['a', 'discount']);

    press(cell('a', 'quantity'), 'Delete', { ctrlKey: true });
    assert.deepEqual(plain(Object.keys(ed.items)), ['b']);
    assert.equal(ed.removedRows.length, 1);
    press(cell('b', 'quantity'), 'z', { ctrlKey: true });
    assert.equal(ed.rows().length, 2);
});

test('bill discounts are keyed in: Enter goes on, an empty last row finishes, % switches the kind', () => {
    const ed = editor();
    ed.focusedBill = [];
    ed.kbFocusBill = (index, step) => ed.focusedBill.push([index, step]);
    ed.addBill();
    assert.equal(ed.billList().length, 1);
    assert.deepEqual(ed.focusedBill.at(-1), [0, 'value']);

    // Adding again while the last one is still empty reuses it.
    ed.addBill();
    assert.equal(ed.billList().length, 1);

    const row = { dataset: { ldIndex: '0' } };
    const step = name => ({ dataset: { ldStep: name }, closest: () => row });
    const press = (target, key, extra = {}) => ed.kbBillKeys({ key, target, shiftKey: false, ctrlKey: false, metaKey: false, altKey: false, repeat: false, preventDefault: () => {}, ...extra });

    press(step('value'), '%');
    assert.equal(ed.billList()[0].type, 'percentage');
    ed.billList()[0].value = '10';
    press(step('value'), 'Enter');
    assert.deepEqual(ed.focusedBill.at(-1), [0, 'label']);
    press(step('label'), 'Enter');
    assert.equal(ed.billList().length, 2, 'Enter on the last, filled-in row starts the next');

    row.dataset.ldIndex = '1';
    press(step('value'), 'Enter');
    press(step('label'), 'Enter');
    assert.equal(ed.billList().length, 1, 'Enter on a new row left empty drops it');
    assert.deepEqual(ed.focused.at(-1), ['search']);
});
