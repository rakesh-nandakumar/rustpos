import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

function picker(name) {
    const blade = readFileSync(new URL(`../../resources/views/filament/forms/${name}.blade.php`, import.meta.url), 'utf8');
    return runInNewContext(`(${blade.match(/x-data="([\s\S]*?)"\s+class=/)[1]})`);
}

function input(value, checked = false) {
    return { value, checked, clicks: 0, click() { this.checked = !this.checked; this.clicks++; } };
}

test('role permission changes update shared menus and remain scoped to the picker', () => {
    const state = picker('permission-picker');
    const inputs = [input('pos.access', true), input('pos.access'), input('dashboard.access')];
    state.$root = { querySelectorAll: () => inputs };
    let refreshes = 0;
    state.refreshAllCounts = () => refreshes++;
    state.onSectionChange(inputs[0]);
    assert.deepEqual(inputs.map(i => i.checked), [true, true, false]);
    inputs[1].checked = false;
    state.onSectionChange(inputs[1]);
    assert.deepEqual(inputs.map(i => i.checked), [false, false, false]);
    assert.equal(refreshes, 2);
});

test('user grant revoke and inherit changes update every shared menu', () => {
    const state = picker('permission-override-picker');
    const chip = (perm) => {
        const grant = input(perm);
        const revoke = input(perm);
        return { dataset: { perm, state: 'inherit', disabled: '0' }, grant, revoke,
            querySelector: (selector) => selector === '.perm-grant' ? grant : revoke };
    };
    const chips = [chip('reports_expenses.access'), chip('reports_expenses.access'), chip('reports_sales.access')];
    state.$root = { querySelectorAll: () => chips };
    for (const next of ['grant', 'revoke', 'inherit']) {
        state.apply(chips[0], next);
        for (const shared of chips.slice(0, 2)) {
            assert.equal(shared.dataset.state, next);
            assert.equal(shared.grant.checked, next === 'grant');
            assert.equal(shared.revoke.checked, next === 'revoke');
        }
        assert.equal(chips[2].dataset.state, 'inherit');
    }
    // Only the original inputs dispatch model changes; aliases mirror them.
    assert.equal(chips[1].grant.clicks + chips[1].revoke.clicks, 0);
});
