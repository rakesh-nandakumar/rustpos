import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

// Exercise the same script that is rendered into the page, without needing a
// browser or duplicating the draft restore implementation in this test.
const blade = readFileSync(new URL('../../resources/views/filament/partials/draft-storage-script.blade.php', import.meta.url), 'utf8');
const script = blade.slice(blade.indexOf('<script>') + '<script>'.length, blade.indexOf('    @foreach'));

async function restoreDraft(initialItems, savedItems, { config = {}, saved = {} } = {}) {
    const key = 'grn-draft';
    const storage = new Map([[key, JSON.stringify({
        v: 1,
        savedAt: Date.now(),
        data: { reference: 'DN-4471', items: savedItems, ...saved },
    })]]);
    const window = {
        addEventListener() {},
        localStorage: {
            getItem: (name) => storage.get(name) ?? null,
            setItem: (name, value) => storage.set(name, value),
            removeItem: (name) => storage.delete(name),
        },
    };
    const document = { addEventListener() {} };
    const errors = [];

    runInNewContext(script, { window, document, console: { error: (...args) => errors.push(args) }, setTimeout, clearTimeout });

    const wire = {
        data: { branch_id: 7, items: initialItems },
        async $set(path, value) {
            assert.equal(path, 'data');
            this.data = value;
        },
        $watch() {},
    };
    const draft = window.vellixFormDraft({ key, ttl: 60_000, itemsPath: 'items', itemField: 'product_id', ...config });
    draft.$wire = wire;
    await draft.init();

    assert.deepEqual(errors, []);
    return { data: JSON.parse(JSON.stringify(wire.data)), restored: draft.restored };
}

test('restoring a GRN draft keeps the mounted row key while retaining every saved line', async () => {
    const mounted = 'mounted-uuid';
    const { data, restored } = await restoreDraft(
        { [mounted]: { product_id: null, quantity: null, unit_cost: null } },
        {
            'saved-uuid-1': { product_id: 11, quantity: 3, sale_price: 100 },
            'saved-uuid-2': { product_id: 12, quantity: 5, sale_price: 200 },
            'blank-row': { product_id: null, quantity: 1 },
        },
    );

    // The product selector on the old DOM still looks up this key during the
    // Livewire update. Removing it triggers a Livewire Entangle Error.
    assert.deepEqual(data.items[mounted], { product_id: 11, quantity: 3, unit_cost: null, sale_price: 100 });
    assert.deepEqual(Object.values(data.items).map((row) => row.product_id), [11, 12]);
    assert.equal(data.branch_id, 7);
    assert.equal(data.reference, 'DN-4471');
    assert.equal(restored.count, 2);
});

test('restoring a draft does not lose a line when a saved key matches the mounted key', async () => {
    const mounted = 'mounted-uuid';
    const { data } = await restoreDraft(
        { [mounted]: { product_id: null } },
        {
            'saved-uuid': { product_id: 11, quantity: 3 },
            [mounted]: { product_id: 12, quantity: 5 },
        },
    );

    assert.equal(data.items[mounted].product_id, 11);
    assert.deepEqual(Object.values(data.items).map((row) => row.product_id), [11, 12]);
});

test('a draft from before a field changed meaning is upgraded once, a current one restored as it is', async () => {
    const config = { revision: 2, upgrade: data => ({ ...data, items: { a: { ...data.items.a, quantity: data.items.a.quantity - 2 } } }) };
    const restore = saved => restoreDraft({}, { a: { product_id: 11, quantity: 12 } }, { config, saved });

    const old = await restore({});
    assert.equal(old.data.items.a.quantity, 10);
    const current = await restore({ _revision: 2 });
    assert.equal(current.data.items.a.quantity, 12);
    // The marker belongs to the draft, never to the form.
    assert.equal('_revision' in current.data, false);
});
