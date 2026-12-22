import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The lot picker lists the batches that have stock; where the workspace sells
// into minus stock, a small toggle (or L) adds the legacy ones with none left.
// And "Create new batch" from the price dialog takes the price already typed:
// it asks only for opening stock, or for nothing at all in a minus-stock workspace.
const page = readFileSync(new URL('../../resources/views/filament/pages/pos.blade.php', import.meta.url), 'utf8');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start + from.length);
    assert.ok(start >= 0 && end > start, `the terminal no longer has ${from.trim()} … ${to.trim()}`);

    return source.slice(start, end);
};
const members = between(page, '            prepareLotGroups(groups, targetLine) {', '            // "Change lot" / "Select lot" on a cart line')
    + between(page, '            // Legacy batches in or out of the picker', '            pickLot(group, lot, applyPrice) {')
    + between(page, '            openQuickBatch(product, price) {', '            // Cancelling the dialog cancels the price change')
    + between(page, '            // Cancelling the dialog cancels the price change', '            // ── Quick product creation from the till');

function terminal(state = {}) {
    const said = [];
    class FilamentNotification {
        title(text) { this.said = [text]; return this; }
        body(text) { this.said.push(text); return this; }
        warning() { return this; }
        danger() { return this; }
        success() { return this; }
        send() { said.push(this.said.join(': ')); }
    }
    const created = [];
    const $wire = { createBatch: async (payload) => { created.push(payload); return { ok: true, batch: { id: 99, sale_price: payload.sale_price, available_quantity: payload.quantity, internal_batch_number: 'B-99', expiry_date: null } }; } };
    const pos = new Function('FilamentNotification', '$wire', `return {${members}}`)(FilamentNotification, $wire);

    return Object.assign(pos, {
        said, created, added: [], priced: [],
        allowNegativeStock: false, canOverrideBatch: true, selectedBranchId: 1, touchInput: true,
        lotPickerOpen: true, lotPickerLoading: false, lotPickerShowLegacy: false, lotPickerRaw: [], lotPickerTargetLine: null,
        lotPickerGroups: [], lotPickerEmpty: '', lotPickerLegacy: { total: 0, hidden: 0 },
        quickBatchOpen: false, quickBatchProduct: null, quickBatchQuantity: '', quickBatchPrice: '', quickBatchNotes: '',
        priceChangePendingLine: null, priceChangePendingPrice: null, cart: [],
        pendingSoldByLot: () => ({}), cartQtyByLot: () => ({}),
        money: (value) => 'Rs. ' + Number(value).toFixed(2), formatQty: (value) => String(value),
        $nextTick: (callback) => callback(), $refs: {},
        addLineWithLot(product, lot, line) { this.added.push({ lot: lot.id, line }); },
        applyLinePrice(line, price) { this.priced.push(price); },
        ...state,
    });
}

const lot = (id, available, extra = {}) => ({ id, available_quantity: available, sell_order: id, is_fefo_front: id === 1, internal_batch_number: 'B-' + id, sale_price: 100, ...extra });
const groups = [{ grn_number: 'GRN-1', lots: [lot(1, 5), lot(2, 0), lot(3, 3), lot(4, 0)] }];
const ids = (prepared) => prepared.groups.flatMap((group) => group.lots.map((l) => l.id));

test('only the batches with stock are listed by default, even where minus stock is allowed', () => {
    const pos = terminal({ allowNegativeStock: true });
    const prepared = pos.prepareLotGroups(groups, null);

    assert.deepEqual(ids(prepared), [1, 3]);
    assert.equal(prepared.legacyTotal, 2);
    assert.equal(prepared.legacyHidden, 2);
});

test('showing the legacy batches adds the sold-out ones, marked, after the ones with stock', () => {
    const pos = terminal({ allowNegativeStock: true, lotPickerShowLegacy: true });
    const prepared = pos.prepareLotGroups(groups, null);

    assert.deepEqual(ids(prepared), [1, 2, 3, 4]);
    assert.equal(prepared.legacyHidden, 0);
    assert.deepEqual(prepared.groups[0].lots.map((l) => l.is_legacy), [false, true, false, true]);
});

test('next to sell is a batch with stock, never a legacy one', () => {
    const pos = terminal({ allowNegativeStock: true, lotPickerShowLegacy: true });
    const first = [{ lots: [lot(1, 0, { is_fefo_front: true }), lot(2, 4)] }];
    const prepared = pos.prepareLotGroups(first, null);

    assert.deepEqual(prepared.lots.filter((l) => l.is_next).map((l) => l.id), [2]);
});

test('without minus stock the sold-out batches are never offered, toggle or not', () => {
    const pos = terminal({ allowNegativeStock: false, lotPickerShowLegacy: true });

    assert.deepEqual(ids(pos.prepareLotGroups(groups, null)), [1, 3]);
    pos.toggleLotLegacy();
    assert.equal(pos.lotPickerShowLegacy, true, 'the toggle does nothing, there is nothing to show');
});

test('a cashier who may only take the next lot keeps it even when it is sold out', () => {
    const pos = terminal({ allowNegativeStock: true, canOverrideBatch: false });
    const prepared = pos.prepareLotGroups([{ lots: [lot(1, 0), lot(2, 4)] }], null);

    assert.deepEqual(ids(prepared), [1, 2]);
});

test('the toggle re-lists from what the server sent, and says what is hidden when nothing has stock', () => {
    const pos = terminal({ allowNegativeStock: true, lotPickerRaw: [{ lots: [lot(1, 0), lot(2, 0)] }] });

    pos.toggleLotLegacy();
    assert.equal(pos.lotPickerShowLegacy, true);
    assert.deepEqual(pos.lotPickerGroups[0].lots.map((l) => l.id), [1, 2]);

    pos.toggleLotLegacy();
    assert.deepEqual(pos.lotPickerGroups, []);
    assert.match(pos.lotPickerEmpty, /Show the legacy batches/);
    assert.deepEqual(pos.lotPickerLegacy, { total: 2, hidden: 2 });
});

test('a new batch from the price dialog takes the typed price and asks only for the opening stock', () => {
    const pos = terminal();
    pos.priceChangePendingPrice = 125;
    pos.openQuickBatch({ id: 7, name: 'Kettle' }, 125);

    assert.equal(pos.quickBatchOpen, true);
    assert.equal(pos.quickBatchPrice, 125);
    assert.deepEqual(pos.created, []);
});

test('it makes the batch with that price once the stock is entered, and puts the line on it at the new price', async () => {
    const line = { name: 'Kettle' };
    const pos = terminal({ priceChangePendingLine: line, priceChangePendingPrice: 125 });
    pos.openQuickBatch({ id: 7, name: 'Kettle' }, 125);
    pos.quickBatchQuantity = '6';
    await pos.saveQuickBatch();

    assert.deepEqual(pos.created.map((c) => [c.product_id, c.quantity, c.sale_price]), [[7, 6, 125]]);
    assert.deepEqual(pos.added.map((a) => a.lot), [99]);
    assert.deepEqual(pos.priced, [125]);
    assert.equal(pos.quickBatchOpen, false);
});

test('opening stock is required where minus stock is off', async () => {
    const pos = terminal({ priceChangePendingLine: {}, priceChangePendingPrice: 125 });
    pos.openQuickBatch({ id: 7, name: 'Kettle' }, 125);
    pos.quickBatchQuantity = '0';
    await pos.saveQuickBatch();

    assert.deepEqual(pos.created, []);
    assert.deepEqual(pos.said, ['Enter opening stock above zero.']);
    assert.equal(pos.quickBatchOpen, true);
});

test('where minus stock is allowed the new batch is made empty at once, with no dialog', async () => {
    const line = { name: 'Kettle' };
    const pos = terminal({ allowNegativeStock: true, priceChangePendingLine: line, priceChangePendingPrice: 125 });
    pos.openQuickBatch({ id: 7, name: 'Kettle' }, 125);
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(pos.quickBatchOpen, false);
    assert.deepEqual(pos.created.map((c) => [c.quantity, c.sale_price]), [[0, 125]]);
    assert.deepEqual(pos.added.map((a) => a.lot), [99]);
    assert.deepEqual(pos.priced, [125]);
});

test('cancelling the new batch dialog drops the price change that led to it', () => {
    const line = { _price_change_approved: true };
    const pos = terminal({ priceChangePendingLine: line, priceChangePendingPrice: 125 });
    pos.openQuickBatch({ id: 7, name: 'Kettle' }, 125);
    pos.closeQuickBatch();

    assert.equal(pos.quickBatchOpen, false);
    assert.equal(pos.priceChangePendingPrice, null);
    assert.equal(pos.priceChangePendingLine, null);
    assert.equal('_price_change_approved' in line, false);
});

// The picker's title carries the product's whole stock: every batch with stock added up.
test('the picker totals every batch with stock, net of what unsent sales already took', () => {
    const pos = terminal({ pendingSoldByLot: () => ({ 3: 1 }) });
    const prepared = pos.prepareLotGroups(groups, null);

    // 5 in batch 1 and 3 - 1 in batch 3; the sold-out batches add nothing.
    assert.equal(prepared.shelfQty, 7);
    assert.equal(prepared.stockedCount, 2);
});

test('a batch already wholly on this sale still counts toward the total', () => {
    const pos = terminal({ cartQtyByLot: () => ({ 1: 5 }) });
    const prepared = pos.prepareLotGroups(groups, null);

    assert.deepEqual(ids(prepared), [3], 'batch 1 is not offered again');
    assert.equal(prepared.shelfQty, 8, 'but it is still on the shelf');
    assert.equal(prepared.stockedCount, 2);
});

test('fractional batch quantities add up without float noise', () => {
    const pos = terminal();
    const prepared = pos.prepareLotGroups([{ lots: [lot(1, 0.1), lot(2, 0.2)] }], null);

    assert.equal(prepared.shelfQty, 0.3);
});

test('the toggle keeps the total, legacy batches add nothing to it', () => {
    const pos = terminal({ allowNegativeStock: true, lotPickerRaw: groups });

    pos.toggleLotLegacy();
    assert.deepEqual(pos.lotPickerTotal, { qty: 8, lots: 2 });
    pos.toggleLotLegacy();
    assert.deepEqual(pos.lotPickerTotal, { qty: 8, lots: 2 });
});
