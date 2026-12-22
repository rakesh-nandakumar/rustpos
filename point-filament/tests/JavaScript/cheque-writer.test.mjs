import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/cheque-writer.js', import.meta.url), 'utf8');
const window = {};
// A stand-in for the canvas: every letter is half as wide as the type is high.
const document = { createElement: () => ({ getContext: () => ({ measureText: value => ({ width: value.length * 50 }) }) }) };
const stored = {};
const localStorage = { getItem: key => stored[key] ?? null, setItem: (key, value) => { stored[key] = String(value); } };
runInNewContext(source, { window, document, localStorage, Date, console });
const { words, figures, cleanAmount, marks, feedPage, printSvg } = window.VellixCheque;

const php = code => {
    const run = spawnSync('php', ['-r', `require 'vendor/autoload.php'; ${code}`], { encoding: 'utf8', cwd: new URL('../..', import.meta.url) });
    assert.equal(run.status, 0, run.stderr);
    return JSON.parse(run.stdout.slice(run.stdout.search(/[[{]/)));
};
const banks = php('echo json_encode(App\\Support\\Cheque\\SriLankanBanks::forBrowser());');
const layout = banks.commercial.layout;
const cheque = { date: '2026-12-14', payee: 'Perera', amount: '1250.50', account_payee: true, crossed: true, four_digit_year: false, seal: '' };
const mark = (markup, name) => markup.match(new RegExp(`<g data-mark="${name}".*?</g>`))?.[0] ?? '';

test('the words on the screen are the words the server saves', () => {
    const amounts = ['1', '0.01', '0.10', '10', '11.11', '19.90', '20', '21', '100', '101', '110.05', '999', '1000', '1001', '12345.67',
        '100000', '100001', '1000000', '1000000.01', '12345678', '1000000000', '9999999999.99'];
    for (let i = 0; i < 150; i++) amounts.push(`${(i * 7919 * 104729) % 9999999999}.${String((i * 37) % 100).padStart(2, '0')}`.replace(/^0\.00$/, '1'));
    const expected = php(`echo json_encode(array_map([App\\Support\\Cheque\\AmountInWords::class, 'make'], ${JSON.stringify(amounts)}));`);
    amounts.forEach((amount, i) => assert.equal(words(amount), expected[i], amount));
});

test('amounts are read as typed and shown in figures without losing a cent', () => {
    assert.equal(cleanAmount(' 1,250.5 '), '1250.5');
    assert.equal(figures('1250.5'), '1,250.50');
    assert.equal(figures('9999999999.99'), '9,999,999,999.99');
    for (const wrong of ['', '0', '0.00', '-5', '1.234', 'abc', '1e5', null, undefined, '99999999999']) {
        assert.equal(cleanAmount(wrong), '', String(wrong));
        assert.equal(words(wrong), '');
    }
});

test('the century is left to the leaf unless the year is wanted in four numbers', () => {
    const digits = four => [...mark(marks(layout, { ...cheque, four_digit_year: four }), 'date').matchAll(/>(\d)</g)].map(m => m[1]).join('');
    assert.equal(digits(false), '141226');
    assert.equal(digits(true), '14122026');
});

test('each tick adds its own mark, and what was typed cannot become markup', () => {
    const all = marks(layout, { ...cheque, payee: '<img src=x>&', seal: 'For Visvam\n\nDirector' });
    assert.match(all, /data-mark="crossing"/);
    assert.match(all, /A\/C PAYEE ONLY/);
    assert.match(all, /For Visvam/);
    assert.match(all, /\*\*&lt;img src=x&gt;&amp;\*\*/);
    const plain = marks(layout, { ...cheque, crossed: false, account_payee: false });
    assert.doesNotMatch(plain, /crossing|PAYEE ONLY|data-mark="seal"/);
});

test('the largest amount fits the three lines of every bank', () => {
    for (const [key, bank] of Object.entries(banks)) {
        const lines = [...mark(marks(bank.layout, { ...cheque, amount: '7777777777.77' }), 'words').matchAll(/y="([\d.]+)" font-size="([\d.]+)"/g)];
        assert.ok(lines.length >= 2 && lines.length <= 3, `${key}: ${lines.length} lines`);
        assert.ok(Number(lines[0][2]) >= 5 * 0.3527, `${key}: type too small`);
        assert.ok(Number(lines.at(-1)[1]) < 72, `${key}: runs into the magnetic figures`);
    }
});

test('nudges move the whole sheet, or one part of it', () => {
    const setup = { feed: 'cheque', offset_x: 2, offset_y: -1.5, nudges: { date: { x: 0.5, y: 1 } } };
    const { markup } = printSvg({ bank: banks.commercial, cheque, setup });
    assert.match(markup, /translate\(2 -1\.5\)/);
    assert.match(mark(markup, 'date'), /translate\(0\.5 1\)/);
    assert.match(mark(markup, 'payee'), /translate\(0 0\)/);
    assert.doesNotMatch(markup, /or Bearer/); // the bank's own printing is never printed again
    assert.match(printSvg({ bank: banks.commercial, cheque, setup, outline: true }).markup, /or Bearer/);
});

test('every way of feeding keeps the leaf on the page', () => {
    for (const feed of ['cheque', 'cheque_turned', 'a4_turned_center', 'a4_turned_left', 'a4_wide_center', 'a4_wide_left']) {
        const { width, height, turned, transform } = feedPage(feed);
        const left = Number(/translate\(([\d.]+)/.exec(transform)[1]);
        assert.ok(turned ? left <= width + 0.01 && left >= 88.89 : left + 177.8 <= width + 0.01, feed);
        assert.ok((turned ? 177.8 : 88.9) <= height + 0.01, feed);
    }
});

// The page, with Alpine, the browser and the server stubbed out.
const account = (id, bank_key, over = {}) => ({ id, bank_key, bank_name: bank_key, branch_name: 'Main', last_number: '000009', next_number: '000010',
    century_printed: true, seal_text: 'For Us', feed: 'cheque', offset_x: 0, offset_y: 0, nudges: {}, label: String(id), ...over });
const page = (accounts, wire = {}) => {
    const it = window.VellixChequeWriter({ banks, accounts, today: '2026-12-14', seal: 'For Us', tenant: 1 });
    Object.assign(it, { $wire: wire, $refs: { form: { querySelector: () => null }, printer: {} }, $nextTick: callback => callback() });
    it.init();
    return it;
};

test('choosing a bank changes the cheque at once and brings its account', () => {
    const it = page([account(1, 'commercial'), account(2, 'boc', { next_number: '000500' })]);
    assert.equal(it.bankKey, 'commercial');
    it.bankKey = 'boc';
    it.pickBank();
    assert.equal(it.accountId, '2');
    assert.equal(it.form.cheque_number, '000500');
    it.bankKey = 'union'; // no account saved for it: the leaf still shows
    it.pickBank();
    assert.equal(it.accountId, '');
    assert.equal(it.fourDigitYear, true);
    assert.match(it.preview(), /Union Bank of Colombo/);
    assert.ok(it.check().cheque_account_id);
});

test('a cheque is checked, saved, sent to the printer once and the form made ready for the next', async () => {
    const sent = [];
    const it = page([account(1, 'commercial')], {
        writeCheque: async data => { sent.push(data); return { ok: true, print_url: '/p/1', account: account(1, 'commercial', { last_number: '000010', next_number: '000011' }) }; },
    });
    await it.print();
    assert.equal(sent.length, 0);
    assert.deepEqual(Object.keys(it.errors).sort(), ['amount', 'payee']);
    it.form.payee = 'Perera';
    it.form.amount = '1,250.50';
    await Promise.all([it.print(), it.print()]);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].amount, '1250.50');
    assert.match(it.$refs.printer.src, /^\/p\/1\?t=/);
    assert.equal(it.form.payee, '');
    assert.equal(it.form.cheque_number, '000011');
    assert.equal(it.done.amount, '1,250.50');
});

test('a refused cheque keeps what was typed and is not printed', async () => {
    const it = page([account(1, 'commercial')], { writeCheque: async () => ({ ok: false, errors: { cheque_number: 'Taken' } }) });
    it.form.payee = 'Perera';
    it.form.amount = '5';
    await it.print();
    assert.equal(it.errors.cheque_number, 'Taken');
    assert.equal(it.form.payee, 'Perera');
    assert.equal(it.$refs.printer.src, undefined);
});
