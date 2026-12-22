import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const methods = readFileSync(new URL('../../resources/views/filament/pos/exchange-cover-methods.blade.php', import.meta.url), 'utf8');

// A 1000 return against a replacement of `total`.
function till(total, { asks = true, wire = {} } = {}) {
    const state = new Function('$wire', `return {${methods}}`)(wire);

    return Object.assign(state, {
        exchange: { request_key: 'ex-1', amount: 1000 },
        exchangeCredit: 1000,
        expectedInvoiceTotal: total,
        cart: total > 0 ? [{ key: 'a' }] : [],
        approvalNeeded: { pos_exchange_cash_back: asks },
        cents: (value) => Math.round(value * 100) / 100,
        money: (value) => 'Rs. ' + Number(value).toFixed(2),
        $nextTick: (callback) => callback(),
        $refs: {},
        checkoutOpen: false,
        paid: 0,
        openCheckout() { this.paid++; },
    });
}

test('says how much more has to be bought until the return amount is covered', () => {
    const empty = till(0);
    assert.equal(empty.exchangeUncovered, 1000);
    assert.equal(empty.exchangeShort, false);

    const short = till(400);
    assert.equal(short.exchangeShort, true);
    assert.deepEqual([short.exchangeDueLabel, short.exchangeDueAmount], ['Still to buy', 600]);
    assert.equal(short.exchangeCoveredPercent, 40);

    const even = till(1000);
    assert.equal(even.exchangeShort, false);
    assert.deepEqual([even.exchangeDueLabel, even.exchangeDueAmount], ['Payable', 0]);

    assert.deepEqual([till(1500).exchangeDueLabel, till(1500).exchangeDueAmount], ['Payable', 500]);
});

test('cash back needs a good password, then goes on to payment', async () => {
    const state = till(400, { wire: {
        verifyExchangeCashBack: async (code) => code === '4321' ? { ok: true, approver: 'Manager' } : { ok: false, errors: ['No.'] },
    } });
    state.openExchangeCover();
    assert.equal(state.exchangeCoverStep, 'items');
    state.exchangeChooseCash();

    await state.approveExchangeCash();
    assert.match(state.exchangeCashError, /4-digit/);
    state.exchangeCashCode = '1111';
    await state.approveExchangeCash();
    assert.equal(state.exchangeCashError, 'No.');
    assert.equal(state.exchangeCashBack, 0);

    state.exchangeCashCode = '4321';
    await state.approveExchangeCash();
    assert.equal(state.exchangeCoverOpen, false);
    assert.equal(state.paid, 1);
    assert.deepEqual(state.exchangeCashRequest(), { cash_back: 600, cash_back_password: '4321' });
});

test('an approval covers its amount or less, and only the exchange it was given for', async () => {
    const state = till(400, { asks: false });
    state.openExchangeCover('cash');
    await state.approveExchangeCash();
    assert.equal(state.exchangeCashBack, 600);

    state.expectedInvoiceTotal = 700;
    assert.equal(state.exchangeCashBack, 300);
    state.expectedInvoiceTotal = 200;
    assert.equal(state.exchangeCashBack, 0);
    assert.equal(state.exchangeShort, true);

    state.expectedInvoiceTotal = 400;
    state.exchange = { request_key: 'ex-2', amount: 1000 };
    assert.equal(state.exchangeCashBack, 0);
    assert.deepEqual(state.exchangeCashRequest(), {});
});

test('what is still to buy or to give back is red and minus; the excess the customer pays is green and plus', async () => {
    const short = till(400);
    assert.deepEqual([short.exchangeDueFlow, short.exchangeDueText], ['out', '-Rs. 600.00']);
    assert.match(short.exchangeDueClass, /red/);

    // Cash given back is still money going out.
    short.openExchangeCover('cash');
    await short.approveExchangeCash.call(Object.assign(short, { approvalNeeded: {} }));
    assert.equal(short.exchangeCashBack, 600);
    assert.deepEqual([short.exchangeDueFlow, short.exchangeDueText, short.exchangeDueLabel], ['out', '-Rs. 600.00', 'Cash to give back']);

    const over = till(1500);
    assert.deepEqual([over.exchangeDueFlow, over.exchangeDueText], ['in', '+Rs. 500.00']);
    assert.match(over.exchangeDueClass, /green/);

    const even = till(1000);
    assert.deepEqual([even.exchangeDueFlow, even.exchangeDueText], ['even', 'Rs. 0.00']);
    assert.doesNotMatch(even.exchangeDueClass, /red|green/);
});
