import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The till's "Issue voucher" members, as the page defines them.
const page = readFileSync(new URL('../../resources/views/filament/pages/pos.blade.php', import.meta.url), 'utf8');
const between = (source, from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, `the till no longer has ${from.trim()} … ${to.trim()}`);
    return source.slice(start, end);
};
const members = between(page, '            // ── Issue a voucher on the spot', '            uploadCustomFieldFile(field, file) {');

const notices = [];
class FilamentNotification {
    title(text) { notices.push(text); return this; }
    body() { return this; }
    warning() { return this; }
    success() { return this; }
    send() {}
}

const types = [
    { id: 1, name: 'Discount Voucher', is_balance_based: false, discount_type: 'percentage', value: 10, maximum_discount: 200, minimum_purchase: 0, usage_limit: null, validity_days: null },
    { id: 2, name: 'Gift Voucher', is_balance_based: true, discount_type: null, value: 500, maximum_discount: null, minimum_purchase: 0, usage_limit: 3, validity_days: 30 },
];

function till({ wire = {}, ...state } = {}) {
    const pos = new Function('$wire', 'FilamentNotification', `return {${members}}`)(wire, FilamentNotification);
    return Object.assign(pos, {
        vouchersEnabled: true,
        canVoucher: true,
        voucherIssueMode: 'password',
        voucherTypes: types,
        voucherIssueOpen: false,
        voucherIssueStep: 'form',
        voucherIssueApprovalCode: '',
        voucherIssueBusy: false,
        voucherIssueError: '',
        voucherIssueApprovedBy: null,
        voucherIssueForm: {},
        appliedVoucher: null,
        voucherCode: '',
        voucherError: '',
        cart: [{ key: 'a' }],
        customerId: null,
        netSubtotal: 1000,
        vatTotal: 0,
        voucherDiscount: 0,
        money: (n) => Number(n).toFixed(2),
        $refs: {},
        $nextTick: (fn) => fn(),
    }, state);
}

test('opens on the password step and fills the first type\'s defaults', () => {
    const pos = till();
    pos.openVoucherIssue();

    assert.equal(pos.voucherIssueOpen, true);
    assert.equal(pos.voucherIssueStep, 'approve');
    assert.equal(pos.voucherIssueForm.voucher_type_id, '1');
    assert.equal(pos.voucherIssueForm.discount_type, 'percentage');
    assert.equal(pos.voucherIssueForm.value, '10');
    assert.equal(pos.voucherIssueForm.usage_limit, '1', 'single-use unless the type says otherwise');
    assert.equal(pos.voucherIssuePreview, 100);
});

test('goes straight to the form when no password is needed', () => {
    const pos = till({ voucherIssueMode: 'direct' });
    pos.openVoucherIssue();

    assert.equal(pos.voucherIssueStep, 'form');
});

test('is not offered without a mode, and not over an applied voucher or an empty cart', () => {
    assert.equal(till({ voucherIssueMode: null }).canIssueVoucher, false);
    assert.equal(till({ voucherTypes: [] }).canIssueVoucher, false);

    const applied = till({ appliedVoucher: { code: 'X' } });
    applied.openVoucherIssue();
    assert.equal(applied.voucherIssueOpen, false);

    const empty = till({ cart: [] });
    empty.openVoucherIssue();
    assert.equal(empty.voucherIssueOpen, false);
});

test('picking a balance type takes its value, uses and validity', () => {
    const pos = till();
    pos.voucherIssuePickType(2);

    assert.equal(pos.voucherIssueForm.value, '500');
    assert.equal(pos.voucherIssueForm.usage_limit, '3');
    assert.match(pos.voucherIssueForm.valid_until, /^\d{4}-\d{2}-\d{2}$/);
    assert.equal(pos.voucherIssuePreview, 500);
});

test('an approved password moves to the form', async () => {
    const pos = till({ wire: { verifyVoucherIssueApproval: async (code) => ({ ok: code === '4321', approver: 'Ada', errors: ['Invalid Administrator password.'] }) } });
    pos.openVoucherIssue();

    pos.voucherIssueApprovalCode = '0000';
    await pos.submitVoucherIssueApproval();
    assert.equal(pos.voucherIssueStep, 'approve');
    assert.equal(pos.voucherIssueError, 'Invalid Administrator password.');

    pos.voucherIssueApprovalCode = '4321';
    await pos.submitVoucherIssueApproval();
    assert.equal(pos.voucherIssueStep, 'form');
    assert.equal(pos.voucherIssueApprovedBy, 'Ada');
});

test('an issued voucher is applied to the sale and the dialog closes', async () => {
    let sent;
    const pos = till({
        voucherIssueMode: 'direct',
        wire: {
            issueVoucher: async (payload, customerId, total) => {
                sent = { payload, customerId, total };
                return { ok: true, code: 'V-ABC', name: 'Discount Voucher', discount: 100, rule: { type: 'percentage', value: 10 } };
            },
        },
    });
    pos.openVoucherIssue();
    pos.voucherIssueForm.code = '  ';
    await pos.submitVoucherIssue();

    assert.deepEqual(sent.payload, {
        voucher_type_id: 1, discount_type: 'percentage', value: 10, maximum_discount: '200',
        minimum_purchase: null, usage_limit: 1, valid_until: null, code: null, notes: null,
    });
    assert.equal(sent.total, 1000);
    assert.deepEqual(pos.appliedVoucher, { code: 'V-ABC', name: 'Discount Voucher', discount: 100, rule: { type: 'percentage', value: 10 } });
    assert.equal(pos.voucherIssueOpen, false);
});

test('an expired approval sends the cashier back to the password', async () => {
    const pos = till({ wire: { issueVoucher: async () => ({ ok: false, approval_required: true, errors: ['Administrator approval is needed again.'] }) } });
    pos.openVoucherIssue();
    pos.voucherIssueStep = 'form';
    await pos.submitVoucherIssue();

    assert.equal(pos.voucherIssueStep, 'approve');
    assert.equal(pos.appliedVoucher, null);
    assert.match(pos.voucherIssueError, /approval is needed again/);
});
