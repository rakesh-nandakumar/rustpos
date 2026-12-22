import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import { test } from 'node:test';

const read = (path) => readFileSync(new URL('../' + path, import.meta.url), 'utf8');
const pos = read('resources/views/filament/pages/pos.blade.php');
const keyboard = read('resources/views/filament/pos/keyboard/script.blade.php');
const outbox = read('resources/views/filament/partials/pos-outbox-script.blade.php');
const method = (source, start, end, globals = {}) => vm.runInNewContext(
    '({' + source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start))) + '})', globals,
);

test('delayed auto print keeps 0105 when the next sale is 0106', () => {
    const timers = [];
    const printed = [];
    const methods = method(keyboard, 'kbPrintWhenReady() {', 'kbPrintReceipt() {', {
        setTimeout: (callback) => timers.push(callback),
    });
    const state = {
        lastReceipt: { uuid: 'sale-105', can_print: true },
        receiptPaper: 'thermal80', receiptHtml: 'T49261100105', receiptLoading: false,
        printDocument: (html) => printed.push(html), kbAfterPrint() {},
    };
    methods.kbPrintWhenReady.call(state);
    state.lastReceipt = { uuid: 'sale-106', can_print: true };
    state.receiptHtml = 'T49261100106';
    timers.shift()();
    assert.deepEqual(printed, ['T49261100105']);
});

test('waiting auto print cannot print the following sale', () => {
    const timers = [];
    const methods = method(keyboard, 'kbPrintWhenReady() {', 'kbPrintReceipt() {', {
        setTimeout: (callback) => timers.push(callback),
    });
    const state = {
        lastReceipt: { uuid: 'sale-105', can_print: true },
        receiptPaper: 'thermal80', receiptHtml: '', receiptLoading: true,
        printDocument: () => assert.fail('printed a different sale'), kbAfterPrint() {},
    };
    methods.kbPrintWhenReady.call(state);
    state.lastReceipt = { uuid: 'sale-106', can_print: true };
    state.receiptHtml = 'T49261100106';
    state.receiptLoading = false;
    timers.shift()();
});

test('late server receipt cannot replace the current offline receipt', async () => {
    let resolve;
    const methods = method(pos, 'async loadReceipt() {', 'setReceiptPaper(paper) {', {
        $wire: { receiptDocument: () => new Promise((done) => { resolve = done; }) },
    });
    const state = {
        lastReceipt: { invoice_id: 105, can_print: true },
        receiptPaper: 'a4', receiptHtml: '', receiptLoading: false,
    };
    const pending = methods.loadReceipt.call(state);
    state.lastReceipt = { uuid: 'sale-106', can_print: true };
    state.receiptPaper = 'thermal80';
    state.receiptHtml = 'T49261100106';
    state.receiptLoading = false;
    resolve({ ok: true, html: 'T49261100105' });
    await pending;
    assert.equal(state.receiptHtml, 'T49261100106');
    assert.equal(state.receiptLoading, false);
});

for (const mode of ['basic', 'idb']) {
    test(`${mode} keeps a saved sale number on retry and increments only for a new sale`, async () => {
        const data = { entries: {}, seq: {} };
        const meta = new Map();
        const context = {
            mode, CFG: { owner: 1, tenant: 1, user: 1 }, entries: [], connect() {},
            yymm: () => '2611', seqFloor: () => 104, seqSeen() {}, changed() {},
            lsRead: () => data, lsWrite() {}, console,
            tx: async (_, __, work) => {
                const requests = [];
                const result = work({ objectStore: (name) => ({
                    get: (key) => {
                        const request = {};
                        requests.push(() => {
                            request.result = name === 'meta' ? meta.get(key) : data.entries[key];
                            request.onsuccess();
                        });
                        return request;
                    },
                    put: (value) => meta.set(value.key, value),
                    add: (value) => { data.entries[value.uuid] = value; },
                }) });
                while (requests.length) requests.shift()();
                return result();
            },
        };
        const start = outbox.indexOf('const enqueue = async');
        const end = outbox.indexOf('// Basic storage: change', start);
        const enqueue = vm.runInNewContext(outbox.slice(start, end) + '\nenqueue', context);
        const first = await enqueue({ uuid: 'sale-105', till_id: 49, payload: { total: 100 } });
        const retry = await enqueue({ uuid: 'sale-105', till_id: 49, payload: { total: 999 } });
        const next = await enqueue({ uuid: 'sale-106', till_id: 49 });
        assert.equal(first.reference, 'T49261100105');
        assert.equal(retry.reference, first.reference);
        assert.equal(retry.payload.total, 100);
        assert.equal(next.reference, 'T49261100106');
    });
}
