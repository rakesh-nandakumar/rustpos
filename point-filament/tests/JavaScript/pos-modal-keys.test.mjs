import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = (name) => readFileSync(new URL(`../../resources/views/filament/pos/${name}.blade.php`, import.meta.url), 'utf8');

// A button or box on the screen: where it is, and what it is.
function control(name, rect, { tag = 'BUTTON', type = '', attrs = {} } = {}) {
    const [left, top, width, height] = rect;

    return {
        name, tagName: tag, type, tabIndex: 0, disabled: false,
        getBoundingClientRect: () => ({ left, top, right: left + width, bottom: top + height }),
        hasAttribute: (key) => key in attrs,
        getAttribute: (key) => attrs[key] ?? null,
        focus() { env.document.activeElement = this; },
        select() {},
        click() { env.clicks.push(name); },
    };
}

const env = { document: { activeElement: null, modals: [] }, clicks: [] };

// The modal in front, holding `controls`.
function modal(controls, { dialog = true } = {}) {
    const el = {
        controls,
        contains: (other) => controls.includes(other),
        hasAttribute: (key) => dialog && key === 'data-kb-dialog',
        querySelectorAll: () => controls,
    };
    env.document.modals = [el];
    env.document.activeElement = null;
    env.clicks = [];

    return el;
}

function till(extra = {}) {
    const members = read('modal-keys');
    const kbIsVisible = () => true;
    const kbIsTextEntry = (el) => !! el && (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || (el.tagName === 'INPUT' && ! ['checkbox', 'radio', 'button'].includes(el.type)));
    const document = { get activeElement() { return env.document.activeElement; }, querySelectorAll: () => env.document.modals };
    const state = new Function('kbIsVisible', 'kbIsTextEntry', 'document', 'getComputedStyle', `return {${members}}`)(kbIsVisible, kbIsTextEntry, document, () => ({ zIndex: '95' }));

    return Object.assign(state, { keyboardMode: false, touchInput: false, $nextTick: (callback) => callback() }, extra);
}

const key = (name, extra = {}) => ({ key: name, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra });

test('arrows switch between the buttons of a modal and Enter presses the one chosen', () => {
    // "Add more items" over "Give back in cash", full width, as in the exchange dialog.
    const add = control('add', [0, 0, 300, 50], { attrs: { 'data-kb-primary': '' } });
    const cash = control('cash', [0, 60, 300, 50]);
    modal([add, cash]);
    const pos = till();

    // The first arrow lands on the main button.
    assert.equal(pos.modalKeys(key('ArrowDown')), true);
    assert.equal(env.document.activeElement, add);

    for (const [arrow, expected] of [['ArrowDown', cash], ['ArrowUp', add], ['ArrowRight', cash], ['ArrowLeft', add], ['ArrowUp', cash], ['ArrowDown', add]]) {
        const event = key(arrow);
        assert.equal(pos.modalKeys(event), true, arrow);
        assert.equal(event.defaultPrevented, true);
        assert.equal(env.document.activeElement, expected, arrow);
    }

    // Enter is left to the button, which clicks itself; a held key is not an answer.
    const enter = key('Enter');
    assert.equal(pos.modalKeys(enter), true);
    assert.equal(enter.defaultPrevented, false);
    const held = key('Enter', { repeat: true });
    pos.modalKeys(held);
    assert.equal(held.defaultPrevented, true);
});

test('side by side buttons, and a box above them', () => {
    const box = control('code', [0, 0, 300, 50], { tag: 'INPUT', type: 'password' });
    const left = control('left', [0, 70, 140, 50]);
    const right = control('right', [160, 70, 140, 50]);
    modal([box, left, right]);
    const pos = till();

    box.focus();
    // The caret keeps the sideways arrows; ↓ goes to the buttons.
    assert.equal(pos.modalKeys(key('ArrowLeft')), false);
    pos.modalKeys(key('ArrowDown'));
    assert.equal(env.document.activeElement, left);
    pos.modalKeys(key('ArrowRight'));
    assert.equal(env.document.activeElement, right);
    pos.modalKeys(key('ArrowUp'));
    assert.equal(env.document.activeElement, box);

    // Enter in the box is the box's own (it submits).
    assert.equal(pos.modalKeys(key('Enter')), false);
});

test('a dropdown and a number box keep the arrows they need', () => {
    const number = control('qty', [0, 0, 100, 40], { tag: 'INPUT', type: 'number' });
    const choice = control('unit', [0, 50, 100, 40], { tag: 'SELECT' });
    const ok = control('ok', [0, 100, 100, 40]);
    modal([number, choice, ok]);
    const pos = till();

    number.focus();
    assert.equal(pos.modalKeys(key('ArrowUp')), false);
    choice.focus();
    assert.equal(pos.modalKeys(key('ArrowDown')), false);
    assert.equal(pos.modalKeys(key('ArrowRight')), true);
    assert.equal(env.document.activeElement, ok);
});

test('keys already handled, shortcuts, and no modal at all are left alone', () => {
    const ok = control('ok', [0, 0, 100, 40]);
    modal([ok]);
    const pos = till();

    assert.equal(pos.modalKeys(key('ArrowDown', { defaultPrevented: true })), false);
    assert.equal(pos.modalKeys(key('ArrowDown', { ctrlKey: true })), false);
    assert.equal(pos.modalKeys(key('a')), false);

    env.document.modals = [];
    assert.equal(pos.modalKeys(key('ArrowDown')), false);
});

test('keyboard billing leaves its own overlays (the lot picker, the price editor) to itself', () => {
    const ok = control('ok', [0, 0, 100, 40]);
    modal([ok], { dialog: false });

    assert.equal(till({ keyboardMode: true }).modalKeys(key('ArrowDown')), false);
    assert.equal(till({ keyboardMode: false }).modalKeys(key('ArrowDown')), true);
});

test('a modal that only asks a question has the keyboard when it opens, and gives it back', () => {
    const keep = control('keep', [0, 0, 100, 40], { attrs: { 'data-kb-primary': '' } });
    const search = control('search', [0, 300, 100, 40], { tag: 'INPUT', type: 'text' });
    modal([keep], { dialog: false });
    search.focus();
    const pos = till();

    pos.modalTakeFocus();
    assert.equal(env.document.activeElement, keep);

    env.document.modals = [];
    env.document.activeElement = null;
    pos.modalTakeFocus();
    assert.equal(env.document.activeElement, search);

    // A modal that asks for typing is left to put the cursor in its own box.
    const code = control('code', [0, 0, 100, 40], { tag: 'INPUT', type: 'password' });
    modal([code, keep]);
    search.focus();
    till().modalTakeFocus();
    assert.equal(env.document.activeElement, search);

    // Not under a finger, and not in keyboard billing.
    modal([keep], { dialog: false });
    search.focus();
    till({ touchInput: true }).modalTakeFocus();
    till({ keyboardMode: true }).modalTakeFocus();
    assert.equal(env.document.activeElement, search);
});

test('deleting a held sale asks for the Administrator password only where it is asked', async () => {
    const methods = read('held-delete-methods');
    const asked = [];
    const wire = {
        discardHeldSale: async (id, code = null) => {
            asked.push([id, code]);

            return code === null || code === '4321' ? { ok: true } : { ok: false, errors: ['No.'] };
        },
    };
    const pos = (needed) => Object.assign(new Function('$wire', `return {${methods}}`)(wire), {
        approvalNeeded: { pos_held_sale_delete: needed },
        heldSales: [{ id: 1 }, { id: 2 }],
        kbHeldIndex: 1,
        touchInput: true,
        $nextTick: (callback) => callback(),
        $refs: {},
    });

    // No passwords: straight away.
    const open = pos(false);
    assert.equal(await open.discard({ id: 1 }), true);
    assert.deepEqual(open.heldSales, [{ id: 2 }]);
    assert.equal(open.heldDeleteOpen, false);

    // Passwords: nothing is sent until one is entered.
    asked.length = 0;
    const guarded = pos(true);
    assert.equal(await guarded.discard({ id: 2 }), false);
    assert.equal(guarded.heldDeleteOpen, true);
    assert.deepEqual(asked, []);

    await guarded.submitHeldDelete();
    assert.match(guarded.heldDeleteError, /4-digit/);

    guarded.heldDeleteCode = '1111';
    await guarded.submitHeldDelete();
    assert.equal(guarded.heldDeleteError, 'No.');
    assert.equal(guarded.heldDeleteCode, '');
    assert.equal(guarded.heldSales.length, 2);

    guarded.heldDeleteCode = '4321';
    await guarded.submitHeldDelete();
    assert.equal(guarded.heldDeleteOpen, false);
    assert.deepEqual(guarded.heldSales, [{ id: 1 }]);
    assert.equal(guarded.kbHeldIndex, 0);
    assert.deepEqual(asked.at(-1), [2, '4321']);
});
