import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const page = readFileSync(new URL('../../resources/views/filament/pages/pos.blade.php', import.meta.url), 'utf8');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the POS terminal no longer has ${from.trim()} … ${to.trim()}`);

    return source.slice(start, end);
};
const methods = between(page, '            addLineWithLot(product, lot, targetLine) {', '            setUnitPrice(line, input) {')
    + between(page, '            scrollCartToEnd() {', '            // ── Keyboard shortcuts');

test('adding a scanned unit to an existing cart line scrolls that cart to the end', () => {
    const pos = new Function('requestAnimationFrame', `return ({${methods}})`)(callback => callback());
    const existing = { product_id: 7, batch_id: 2, quantity: 1, stock: 5 };
    const scrolls = [];

    Object.assign(pos, {
        allowNegativeStock: false,
        cart: [existing],
        $nextTick: callback => callback(),
        $refs: { cartList: { scrollHeight: 420, scrollTo: options => scrolls.push(options) } },
        autoDiscount: () => ({}),
        loadSerials() {},
    });

    pos.addLineWithLot(
        { id: 7, quantity: 5, has_serials: false, is_batch_tracked: true },
        { id: 2, available_quantity: 5, sale_price: 100 },
    );

    assert.equal(existing.quantity, 2);
    assert.deepEqual(scrolls, [{ top: 420, behavior: 'smooth' }]);
});
