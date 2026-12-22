import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The terminal's own source: the discount limit members, and the cart sums they
// are worked out from.
const methods = readFileSync(new URL('../../resources/views/filament/pos/discount-limit-methods.blade.php', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../resources/views/filament/pages/pos.blade.php', import.meta.url), 'utf8');
const between = (from, to) => {
    const start = page.indexOf(from);
    const end = page.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `pos.blade.php no longer has ${from.trim()} … ${to.trim()}`);
    return page.slice(start, end);
};
const sums = between('            cents(value) {', '            // The rule the current cart clears')
    + between('            get netSubtotal() {', '            get netTotal() {');

function terminal({ wire = {}, cart = [], online = true, ...state } = {}) {
    const pos = new Function('$wire', 'navigator', `return {${sums}${methods}}`)(wire, { onLine: online });
    return Object.defineProperties(pos, Object.getOwnPropertyDescriptors({
        cart,
        discountType: 'fixed',
        discountValue: 0,
        discountLimitsEnabled: true,
        customerId: '',
        amending: false,
        touchInput: false,
        $refs: {},
        $nextTick: (callback) => callback(),
        money: (value) => Number(value).toFixed(2),
        cartPayload() {
            return this.cart.map((line) => ({ product_id: line.product_id, quantity: line.quantity, price: line.price, price_override: !! line.price_override, discount_type: line.discount_type, discount_value: line.discount_value }));
        },
        completed: 0,
        completeSale() { this.completed++; },
        ...state,
    }));
}

let keys = 0;
const line = (overrides = {}) => ({
    key: `l${++keys}`, product_id: keys, name: 'Kettle', quantity: 1, price: 150, _base_price: 150, limit_price: 135,
    discount_type: null, discount_value: 0, deal: null, ...overrides,
});

// ── The rule ───────────────────────────────────────────────────────────────

test('only governed goods have a limit, and only while limits are on', () => {
    const pos = terminal();
    assert.equal(pos.lineLimit(line()), 135);
    assert.equal(pos.lineLimit(line({ limit_price: null })), null);
    assert.equal(pos.lineLimit(line({ limit_price: undefined })), null);
    assert.equal(pos.lineLimit(line({ limit_price: 0 })), 0);
    assert.equal(pos.lineLimit(line({ bundle_id: 4 })), null);
    assert.equal(pos.lineLimit(line({ is_unlisted: true })), null);
    assert.equal(terminal({ discountLimitsEnabled: false }).lineLimit(line()), null);
});

test('a line goes below its limit by its discount, its price, or both together', () => {
    const pos = terminal();
    const off = (value, type = 'fixed') => ({ discount_type: type, discount_value: value });
    assert.equal(pos.lineBelowLimit(line()), false);
    assert.equal(pos.lineBelowLimit(line(off(15))), false);
    assert.equal(pos.lineBelowLimit(line(off(15.02))), true);
    assert.equal(pos.lineBelowLimit(line(off(10, 'percentage'))), false);
    assert.equal(pos.lineBelowLimit(line(off(10.1, 'percentage'))), true);
    assert.equal(pos.lineBelowLimit(line({ price: 135 })), false);
    assert.equal(pos.lineBelowLimit(line({ price: 134 })), true);
    assert.equal(pos.lineBelowLimit(line({ price: 140, ...off(5) })), false);
    assert.equal(pos.lineBelowLimit(line({ price: 140, ...off(6) })), true);
    assert.equal(pos.lineBelowLimit(line(), off(16)), true, 'a change still being considered');
    assert.equal(pos.lineBelowLimit(line({ quantity: 2.5, ...off(15) })), false);
    assert.equal(pos.lineBelowLimit(line({ quantity: 2.5, ...off(15.5) })), true);
    assert.equal(pos.lineBelowLimit(line({ price: 100, _base_price: 100, limit_price: 135 })), false, 'already priced below it');
});

test('a deal asks for nothing by itself, only for what the cashier adds to it', () => {
    const pos = terminal();
    const deal = { discount_type: 'percentage', discount_value: 20 };
    assert.equal(pos.lineBelowLimit(line({ deal })), false);
    assert.equal(pos.lineBelowLimit(line({ deal, discount_type: 'fixed', discount_value: 1 })), true);
});

test('a bill discount is judged by the share of it on governed goods', () => {
    const pos = terminal({ cart: [line(), line({ limit_price: null })] });
    assert.equal(pos.invoiceDiscountRoom, 30);
    assert.equal(pos.invoiceBeyondLimit('fixed', 30), false);
    assert.equal(pos.invoiceBeyondLimit('fixed', 30.1), true);
    assert.equal(pos.invoiceBeyondLimit('percentage', 10), false);
    assert.equal(pos.invoiceBeyondLimit('percentage', 11), true);

    // A line already given to its limit leaves the room to the others.
    pos.cart = [line({ discount_type: 'fixed', discount_value: 15 }), line()];
    assert.equal(pos.invoiceDiscountRoom, 15);

    pos.cart = [line({ limit_price: null })];
    assert.equal(pos.invoiceDiscountRoom, null);
    assert.equal(pos.invoiceBeyondLimit('fixed', 150), false);
    assert.equal(terminal({ cart: [] }).invoiceDiscountRoom, null);
});

test('says how much may be given without a password', () => {
    const pos = terminal({ cart: [line()] });
    assert.match(pos.discountLimitText(pos.cart[0]), /Up to 15\.00 off each .*not below 135\.00/);
    assert.match(pos.discountLimitText(line({ limit_price: 150 })), /needs an approval password or an authorization code/);
    assert.equal(pos.discountLimitText(line({ limit_price: null })), '');
    assert.match(pos.invoiceLimitText, /Up to 15\.00 off the bill/);
    pos.cart = [line({ limit_price: 150 })];
    assert.match(pos.invoiceLimitText, /needs an approval password or an authorization code/);
    pos.cart = [line({ limit_price: null })];
    assert.equal(pos.invoiceLimitText, '');
});

// ── The Max. Cashier Discount ──────────────────────────────────────────────

test('rings an item up with its Max. Cashier Discount already off', () => {
    const pos = terminal();
    assert.deepEqual(pos.autoDiscount({ deal: null }, { max_discount: 15 }), { discount_type: 'fixed', discount_value: 15, _auto_discount: 15 });
    const none = { discount_type: null, discount_value: 0, _auto_discount: null };
    assert.deepEqual(pos.autoDiscount({ deal: null }, { max_discount: null }), none);
    assert.deepEqual(pos.autoDiscount({ deal: null }, { max_discount: 0 }), none);
    assert.deepEqual(pos.autoDiscount({ deal: { discount_type: 'fixed', discount_value: 5 } }, { max_discount: 15 }), none, 'not on top of a deal');
    assert.deepEqual(terminal({ discountLimitsEnabled: false }).autoDiscount({}, { max_discount: 15 }), none);

    // Rung up that way it asks for nothing; less is the cashier's own to give.
    const rung = line({ ...pos.autoDiscount({}, { max_discount: 15 }) });
    assert.equal(pos.lineBelowLimit(rung), false);
    assert.equal(pos.applyLineDiscount(rung, 'fixed', 5), true);
    assert.equal(pos.hasAutoDiscount(rung), false, 'changed by the cashier');
});

test('asks for a password to give more than the Max. Cashier Discount', () => {
    const pos = terminal({ cart: [line({ discount_type: 'fixed', discount_value: 15, _auto_discount: 15 })] });
    assert.equal(pos.applyLineDiscount(pos.cart[0], 'fixed', 16), false);
    assert.equal(pos.approvalOpen, true);
    assert.equal(pos.cart[0].discount_value, 15, 'not given yet');
});

test('keeps the discount inside the limit when the price is changed by hand', () => {
    const pos = terminal({ wire: new Proxy({}, { get() { throw new Error('Unexpected request'); } }) });
    const rung = () => line({ discount_type: 'fixed', discount_value: 15, _auto_discount: 15 });

    let edited = rung();
    assert.equal(pos.applyLinePrice(edited, 140), true, 'no password for lowering the price');
    assert.deepEqual([edited.price, edited.discount_value, pos.lineNet(edited)], [140, 5, 135]);

    edited = rung();
    assert.equal(pos.applyLinePrice(edited, 135), true);
    assert.deepEqual([edited.discount_type, edited.discount_value], [null, 0]);

    edited = rung();
    assert.equal(pos.applyLinePrice(edited, 160), true);
    assert.equal(edited.discount_value, 15, 'a raised price keeps the discount');

    // A discount the cashier chose is theirs: it is not moved.
    edited = line({ discount_type: 'fixed', discount_value: 10, _auto_discount: 15 });
    assert.equal(pos.applyLinePrice(edited, 145), true);
    assert.equal(edited.discount_value, 10);
});

test('moves the discount with the line to another lot, unless the cashier changed it', () => {
    const pos = terminal();
    const moved = line({ discount_type: 'fixed', discount_value: 15, _auto_discount: 15 });
    pos.followAutoDiscount(moved, {}, { max_discount: 8 });
    assert.deepEqual([moved.discount_value, moved._auto_discount], [8, 8]);

    const kept = line({ discount_type: 'fixed', discount_value: 3, _auto_discount: 15 });
    pos.followAutoDiscount(kept, {}, { max_discount: 8 });
    assert.equal(kept.discount_value, 3);
});

// ── Giving a discount ──────────────────────────────────────────────────────

test('gives a discount within the limit at once, without asking the server', () => {
    const pos = terminal({ wire: new Proxy({}, { get() { throw new Error('Unexpected request'); } }), cart: [line()] });
    assert.equal(pos.applyLineDiscount(pos.cart[0], 'fixed', 15), true);
    assert.deepEqual([pos.cart[0].discount_type, pos.cart[0].discount_value, pos.approvalOpen], ['fixed', 15, false]);

    pos.cart = [line()];
    assert.equal(pos.applyLinePrice(pos.cart[0], 140), true);
    assert.deepEqual([pos.cart[0].price, pos.cart[0].price_override], [140, true]);
    assert.equal(pos.applyLinePrice(pos.cart[0], 150), true);
    assert.equal(pos.cart[0].price_override, false, 'back at its own price');

    pos.cart = [line()];
    assert.equal(pos.applyInvoiceDiscount('percentage', 10), true);
    assert.deepEqual([pos.discountType, pos.discountValue], ['percentage', 10]);
});

test('waits for a code before a discount beyond the limit, and gives it when the code is accepted', async () => {
    const asked = [];
    const pos = terminal({ cart: [line()], wire: { authorizeDiscount: async (...args) => { asked.push(args); return { ok: true, hint: '678' }; } } });

    assert.equal(pos.applyLineDiscount(pos.cart[0], 'fixed', 20), false);
    assert.equal(pos.approvalOpen, true);
    assert.equal(pos.cart[0].discount_value, 0, 'not given yet');
    assert.match(pos.approvalReasons[0], /Kettle.*130\.00.*135\.00/);

    pos.approvalCode = '1234 5678';
    await pos.submitApproval();

    assert.equal(asked[0][0], '12345678');
    assert.equal(asked[0][1].items[0].discount_value, 20, 'the server judges the cart as it would be');
    assert.deepEqual([pos.cart[0].discount_type, pos.cart[0].discount_value], ['fixed', 20]);
    assert.deepEqual([pos.approvalOpen, pos.discountApproval.hint, pos.discountApproval.code], [false, '678', '12345678']);
});

test('asks the server about an edited price and a bill discount as they would be', async () => {
    const asked = [];
    const pos = terminal({ cart: [line(), line({ limit_price: null })], wire: { authorizeDiscount: async (code, cart) => { asked.push(cart); return { ok: true, hint: '678' }; } } });

    pos.applyLinePrice(pos.cart[0], 125);
    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.deepEqual([asked[0].items[0].price, asked[0].items[0].price_override, asked[0].discount], [125, true, 0]);
    assert.deepEqual([pos.cart[0].price, pos.cart[0].price_override], [125, true]);

    pos.discountApproval = null;
    pos.applyInvoiceDiscount('percentage', 20);
    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.equal(asked[1].discount, 55, '20% of 275');
    assert.deepEqual([pos.discountType, pos.discountValue], ['percentage', 20]);

    // A percentage on the bill follows a line that gets cheaper.
    pos.discountApproval = null;
    pos.applyLineDiscount(pos.cart[0], 'fixed', 25);
    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.equal(asked[2].discount, 50, '20% of 250');
});

test('changes nothing when the code is refused or the dialog is closed', async () => {
    const pos = terminal({ cart: [line()], wire: { authorizeDiscount: async () => ({ ok: false, message: 'That discount authorization code has expired.' }) } });
    pos.applyLineDiscount(pos.cart[0], 'fixed', 20);

    await pos.submitApproval();
    assert.equal(pos.approvalError, 'Enter the password or code.');

    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.deepEqual([pos.approvalOpen, pos.approvalError, pos.approvalCode, pos.approvalBusy], [true, 'That discount authorization code has expired.', '', false]);
    assert.deepEqual([pos.cart[0].discount_value, pos.discountApproval], [0, null]);

    pos.closeApproval();
    assert.deepEqual([pos.approvalOpen, pos.approvalApply, pos.approvalTrial, pos.approvalReasons.length], [false, null, null, 0]);
    assert.equal(pos.cart[0].discount_value, 0);
});

test('asks for the password again for every discount past the limit, even with one already accepted', async () => {
    const asked = [];
    const pos = terminal({ cart: [line(), line({ name: 'Iron' })], wire: { authorizeDiscount: async (code) => { asked.push(code); return { ok: true, hint: '678' }; } } });
    pos.discountApproval = { code: '12345678', hint: '678' };

    pos.applyLineDiscount(pos.cart[0], 'fixed', 20);
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual([pos.approvalOpen, pos.cart[0].discount_value, asked], [true, 0, []], 'nothing given, nothing sent: it asks');

    pos.approvalCode = '87654321';
    await pos.submitApproval();
    assert.deepEqual([pos.approvalOpen, pos.cart[0].discount_value, asked], [false, 20, ['87654321']]);

    // The next one asks again too.
    pos.applyLineDiscount(pos.cart[1], 'fixed', 20);
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual([pos.approvalOpen, pos.cart[1].discount_value], [true, 0]);
});

test('holds no code when it turned out not to need one', async () => {
    const pos = terminal({ cart: [line()], wire: { authorizeDiscount: async () => ({ ok: true, hint: null }) } });
    pos.applyLineDiscount(pos.cart[0], 'fixed', 20);
    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.deepEqual([pos.discountApproval, pos.cart[0].discount_value], [null, 20]);
});

test('says when a code cannot be checked, and leaves the cart alone', async () => {
    for (const [online, message] of [[false, /no internet connection/], [true, /did not answer/]]) {
        const pos = terminal({ cart: [line()], online, wire: { authorizeDiscount: async () => { throw new Error('network'); } } });
        pos.applyLineDiscount(pos.cart[0], 'fixed', 20);
        pos.approvalCode = '12345678';
        await pos.submitApproval();
        assert.match(pos.approvalError, message);
        assert.deepEqual([pos.approvalOpen, pos.approvalBusy, pos.cart[0].discount_value], [true, false, 0]);
    }
});

test('does not send a code twice while the first answer is on its way', async () => {
    let answer, sent = 0;
    const pos = terminal({ cart: [line()], wire: { authorizeDiscount: () => { sent++; return new Promise((resolve) => { answer = resolve; }); } } });
    pos.applyLineDiscount(pos.cart[0], 'fixed', 20);
    pos.approvalCode = '12345678';
    const first = pos.submitApproval();
    await pos.submitApproval();
    answer({ ok: true, hint: '678' });
    await first;
    assert.equal(sent, 1);
});

// ── Ringing it up ──────────────────────────────────────────────────────────

test('asks before a sale that is beyond the limit is rung up, then rings it up', async () => {
    // A held sale brought back: its discount was never asked about here.
    const pos = terminal({ cart: [line({ discount_type: 'fixed', discount_value: 25 })], wire: { authorizeDiscount: async () => ({ ok: true, hint: '678' }) } });
    assert.equal(pos.approvalRequired, true);
    assert.equal(pos.heldForApproval(), true);
    assert.deepEqual([pos.approvalOpen, pos.completed], [true, 0]);

    pos.approvalCode = '12345678';
    await pos.submitApproval();
    assert.equal(pos.completed, 1);
    assert.equal(pos.heldForApproval(), false, 'authorized');
});

test('does not hold up a sale that needs nothing, or a correction the server may still cover', () => {
    assert.equal(terminal({ cart: [line({ discount_type: 'fixed', discount_value: 15 })] }).heldForApproval(), false);

    const correction = terminal({ amending: true, cart: [line({ discount_type: 'fixed', discount_value: 25 })] });
    assert.equal(correction.heldForApproval(), false);
    assert.equal(correction.approvalOpen, false);
});

test('lists every reason a sale needs a code', () => {
    const pos = terminal({ cart: [line({ discount_type: 'fixed', discount_value: 25 }), line({ name: 'Iron', price: 120 }), line()], discountValue: 40 });
    assert.equal(pos.approvalNeeds.length, 3);
    assert.match(pos.approvalNeeds[0], /Kettle/);
    assert.match(pos.approvalNeeds[1], /Iron/);
    assert.match(pos.approvalNeeds[2], /Bill discount of 40\.00 .* 15\.00/);
});

// ── The same answer as the server ──────────────────────────────────────────

test('needs a code for exactly the carts the server would ask about', () => {
    // A fixed sequence, so a failure can be looked at again.
    let seed = 20261126;
    const random = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
    const pick = (...options) => options[Math.floor(random() * options.length)];
    const amount = (from, to) => Math.round((from + random() * (to - from)) * 100) / 100;

    const carts = Array.from({ length: 1500 }, () => ({
        lines: Array.from({ length: 1 + Math.floor(random() * 4) }, () => {
            const base = amount(5, 900);
            const type = pick(null, null, 'fixed', 'percentage');
            return line({
                quantity: pick(1, 2, 3, 7, 0.25, 1.333, 12.5),
                _base_price: base,
                price: pick(base, base, base, Math.round(base * amount(0.6, 1.1) * 100) / 100),
                limit_price: pick(null, Math.round(base * amount(0.6, 1) * 100) / 100, Math.round(base * amount(0.8, 1) * 100) / 100),
                discount_type: type,
                discount_value: type === 'percentage' ? amount(0, 40) : type === 'fixed' ? amount(0, base * 0.4) : 0,
                deal: pick(null, null, null, { discount_type: 'percentage', discount_value: amount(1, 30) }),
            });
        }),
        type: pick('fixed', 'percentage'),
        value: pick(0, 0, 1) * amount(0, 45),
    }));

    const mine = carts.map(({ lines, type, value }) => {
        const pos = terminal({ cart: lines, discountType: type, discountValue: value });
        return {
            lines: lines.map((cartLine) => pos.lineBelowLimit(cartLine)),
            bill: pos.invoiceBeyondLimit(),
            discount: pos.invoiceDiscountAmount,
            nets: lines.map((cartLine) => pos.lineNet(cartLine)),
            deals: lines.map((cartLine) => pos.lineDealDiscount(cartLine)),
        };
    });

    const php = spawnSync('php', ['-r', `
        require 'vendor/autoload.php';
        $discount = new ReflectionMethod(App\\Services\\InvoiceService::class, 'computeLineDiscount');
        $invoices = (new ReflectionClass(App\\Services\\InvoiceService::class))->newInstanceWithoutConstructor();
        $checks = new ReflectionClass(App\\Services\\Pos\\DiscountLimitCheck::class);
        echo json_encode(array_map(function (array $cart) use ($discount, $invoices, $checks): array {
            $levels = $lines = $totals = [];
            foreach ($cart['lines'] as $i => $line) {
                $levels[$i + 1] = new App\\Support\\Pricing\\PriceLevels($line['base'], $line['limit'], null);
                $gross = $line['quantity'] * $line['price'];
                $off = $discount->invoke($invoices, $gross, $line['quantity'], $line['type'], $line['value']);
                $deal = round(min(max($line['deal'], 0), max(0, $gross - $off)), 2);
                $lines[] = ['product_id' => $i + 1, 'batch_id' => $i + 1, 'quantity' => $line['quantity'], 'unit_price' => $line['price']];
                $totals[] = ['line_total' => round($gross - $off - $deal, 2), 'gross_total' => round($gross, 2), 'discount_amount' => $off, 'deal_discount_amount' => $deal, 'vat_amount' => 0];
            }
            $check = $checks->newInstanceWithoutConstructor();
            $checks->getProperty('levels')->setValue($check, $levels);
            $result = $check->evaluate($lines, $totals, $cart['discount']);
            $found = array_merge($result['approval'], $result['refused']);
            return ['lines' => array_values(array_filter(array_column($found, 'product_id'))), 'bill' => in_array(null, array_column($found, 'product_id'), true)];
        }, json_decode(stream_get_contents(STDIN), true)));
    `], {
        cwd: new URL('../../', import.meta.url), encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
        input: JSON.stringify(carts.map((cart, i) => ({
            discount: mine[i].discount,
            lines: cart.lines.map((cartLine, j) => ({
                base: cartLine._base_price, price: cartLine.price, limit: cartLine.limit_price, quantity: cartLine.quantity,
                type: cartLine.discount_type, value: cartLine.discount_value, deal: mine[i].deals[j],
            })),
        }))),
    });
    assert.equal(php.status, 0, php.stderr || php.stdout);
    const theirs = JSON.parse(php.stdout);

    let asked = 0;
    carts.forEach((cart, i) => {
        const flagged = mine[i].lines.flatMap((below, j) => below ? [j + 1] : []);
        if (flagged.length || mine[i].bill) asked++;
        assert.deepEqual({ lines: flagged, bill: mine[i].bill }, theirs[i], JSON.stringify({ i, cart, mine: mine[i] }));
    });
    assert.ok(asked > 300 && asked < 1400, `a sample worth checking (${asked} of ${carts.length} carts need a code)`);
});
