import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// Keyboard billing's payment entry: the balance in the amount box is only a
// placeholder, a card / bank transfer comes filled in, and its reference
// comes first.
const keyboard = readFileSync(new URL('../../resources/views/filament/pos/keyboard/script.blade.php', import.meta.url), 'utf8');
const between = (from, to) => {
    const start = keyboard.indexOf(from);
    const end = keyboard.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the till no longer has ${from.trim()}`);
    return keyboard.slice(start, end);
};
const members = between('        // A card or a bank transfer is paid exactly', '        kbPayFail(message) {')
    + between('        async kbConfirmPay(', '        // The payment panel has the keyboard.')
    + between('        kbPayKeys(e, kind, plain, printable) {', '        get kbChangeDue() {');
const KB_MONEY = /^(\d+(\.\d{0,2})?|\.\d{1,2})$/;

// A stand-in for the box a key was pressed in: just its data-kb.
class Box {
    constructor(kind) { this.kind = kind; }
    matches(selector) { return selector === `[data-kb="${this.kind}"]`; }
}

function key(name, box = 'amount', modifiers = {}) {
    const event = { key: name, target: new Box(box), shiftKey: false, ctrlKey: false, altKey: false, metaKey: false, prevented: false, ...modifiers };
    event.preventDefault = () => { event.prevented = true; };
    return event;
}

function till(state = {}) {
    const pos = new Function('KB_MONEY', 'performance', 'Element', `return {${members}}`)(KB_MONEY, { now: () => 10000 }, Box);
    const calls = [];
    Object.assign(pos, {
        calls,
        kbPayOpenedAt: 0,
        activeMethod: 'cash',
        pmAmount: '',
        pmReference: '',
        remaining: 1500,
        cardMachines: [],
        payments: [],
        submitting: false,
        kbBusy: false,
        $nextTick: (callback) => callback(),
        kbQuery: (selector) => ({ focus: () => calls.push(['focus', selector]), select() {} }),
        kbFocusAmount: () => calls.push(['kbFocusAmount']),
        kbPayFail(message) { calls.push(['kbPayFail', message]); return false; },
        kbTenderReady: () => true,
        cashReceivedConfirmationRequired: true,
        paymentMethods: [{ code: 'cash' }, { code: 'card' }, { code: 'bank_transfer' }, { code: 'cheque' }],
        addPayment() { calls.push(['addPayment', this.pmAmount]); },
        money: (value) => 'Rs. ' + Number(value).toFixed(2),
        ...state,
    });
    return pos;
}

test('a blank amount never counts: the balance shown is only a placeholder', async () => {
    for (const method of ['cash', 'card', 'bank_transfer', 'cheque']) {
        const pos = till({ activeMethod: method });
        await pos.kbConfirmPay();
        assert.ok(pos.calls.some(([called, message]) => called === 'kbPayFail' && /Type the amount received/.test(message)), method);
        assert.ok(! pos.calls.some(([called]) => called === 'addPayment'), method);
    }
});

test('a card or a bank transfer comes filled in with what is owed, reference first', () => {
    for (const method of ['card', 'bank_transfer']) {
        const pos = till();
        pos.kbSetMethod(method);
        assert.equal(pos.pmAmount, '1500.00', method);
        assert.ok(pos.calls.some(([called, selector]) => called === 'focus' && selector.includes('pay-ref')), method);
    }

    // Back to cash: the filled-in amount goes, cash is typed.
    const pos = till();
    pos.kbSetMethod('card');
    pos.kbSetMethod('cash');
    assert.equal(pos.pmAmount, '');
});

test('a card starts at its card machine, once the branch has any', () => {
    const focused = (pos) => pos.calls.filter(([called]) => called === 'focus').map(([, selector]) => selector);
    const machines = { cardMachines: [{ id: 1, name: 'Bank A' }] };

    const card = till(machines);
    card.kbSetMethod('card');
    assert.deepEqual(focused(card), ['[data-kb="pay-machine"]']);

    // A transfer goes through no machine.
    const transfer = till(machines);
    transfer.kbSetMethod('bank_transfer');
    assert.deepEqual(focused(transfer), ['[data-kb="pay-ref"]']);
});

test('the card machine list: ↑ ↓ move, Enter picks and goes on, Tab picks on its way out', () => {
    const list = () => till({
        activeMethod: 'card',
        cardMachines: [{ id: 1 }, { id: 2 }, { id: 3 }],
        chosenCardMachineId: 2,
        chooseCardMachine(id) { this.calls.push(['choose', id]); },
        kbGlobalKeys: () => false,
    });
    const press = (pos, name) => {
        const event = key(name, 'pay-machine');
        pos.kbPayKeys(event, 'pay-machine', true, false);
        return event;
    };

    const pos = list();
    pos.kbMachineFocus();
    assert.equal(pos.kbMachineId, 2, 'opens on the machine already chosen');
    assert.ok(press(pos, 'ArrowDown').prevented);
    press(pos, 'ArrowDown');
    assert.equal(pos.kbMachineId, 3, 'stops at the last');
    assert.ok(press(pos, 'Enter').prevented);
    assert.deepEqual(pos.calls.find(([called]) => called === 'choose'), ['choose', 3]);
    assert.ok(pos.calls.some(([called, selector]) => called === 'focus' && selector.includes('pay-ref')));

    const tabbing = list();
    tabbing.kbMachineFocus();
    press(tabbing, 'ArrowUp');
    assert.ok(! press(tabbing, 'Tab').prevented, 'the browser moves the focus on');
    assert.deepEqual(tabbing.calls.find(([called]) => called === 'choose'), ['choose', 1]);
});

test('◂ ▸ change the method, in the order the buttons sit; ↑ ↓ no longer do', () => {
    const pos = till();
    const plain = (event) => ! event.ctrlKey && ! event.altKey && ! event.metaKey;
    const press = (name, box, modifiers) => {
        const event = key(name, box, modifiers);
        return [pos.kbMethodArrow(event, plain(event)), event.prevented];
    };

    assert.deepEqual(press('ArrowRight'), [true, true]);
    assert.equal(pos.activeMethod, 'card');
    press('ArrowRight');
    assert.equal(pos.activeMethod, 'bank_transfer');
    press('ArrowLeft');
    press('ArrowLeft');
    press('ArrowLeft');
    assert.equal(pos.activeMethod, 'cheque', 'wraps round from the first to the last');

    for (const [name, modifiers] of [['ArrowUp'], ['ArrowDown'], ['ArrowRight', { shiftKey: true }], ['ArrowRight', { ctrlKey: true }]]) {
        assert.deepEqual(press(name, 'amount', modifiers), [false, false], name + JSON.stringify(modifiers ?? {}));
        assert.equal(pos.activeMethod, 'cheque');
    }
});

test('leaving a card for cash from its reference box goes back to the amount box', () => {
    const pos = till({ activeMethod: 'card' });
    pos.kbMethodArrow(key('ArrowLeft', 'pay-ref'), true);
    assert.equal(pos.activeMethod, 'cash');
    assert.ok(pos.calls.some(([called]) => called === 'kbFocusAmount'));

    // From the amount box it stays where it is.
    const fromAmount = till({ activeMethod: 'card' });
    fromAmount.kbMethodArrow(key('ArrowLeft'), true);
    assert.ok(! fromAmount.calls.some(([called]) => called === 'kbFocusAmount'));
});

test('a typed amount is taken as it is', async () => {
    const pos = till({ activeMethod: 'card', pmAmount: '1500.00' });
    await pos.kbConfirmPay();
    assert.deepEqual(pos.calls.find(([called]) => called === 'addPayment'), ['addPayment', '1500.00']);
});
