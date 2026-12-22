import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// The till draws a receipt's barcode in the browser (pos-outbox-script); the
// server draws the same one for every other print (App\Support\Invoice\InvoiceBarcode).
const outbox = readFileSync(new URL('../../resources/views/filament/partials/pos-outbox-script.blade.php', import.meta.url), 'utf8');

const NUMBERS = ['I2611000123', 'T3261100041', 'T12261100041', 'i2612000007', 'INV-000123', '0012', '7', ''];

const php = (() => {
    const run = spawnSync('php', ['-r', `
        require 'vendor/autoload.php';
        echo json_encode([
            'patterns' => App\\Support\\Invoice\\InvoiceBarcode::PATTERNS,
            'svg' => array_map(fn ($n) => App\\Support\\Invoice\\InvoiceBarcode::svg($n), json_decode($argv[1], true)),
        ]);
    `, JSON.stringify(NUMBERS)], { cwd: new URL('../..', import.meta.url), encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    return JSON.parse(run.stdout);
})();

const invoiceBarcode = (() => {
    const start = outbox.indexOf('// invoice-barcode:start');
    const end = outbox.indexOf('// invoice-barcode:end');
    assert.ok(start >= 0 && end > start, 'pos-outbox-script.blade.php lost its invoice-barcode markers');
    const digits = /const barcodeDigits = .*;/.exec(outbox)[0];
    const source = outbox.slice(start, end).replace(/@js\([^)]*PATTERNS\)/, JSON.stringify(php.patterns));
    return new Function(`${digits}\n${source}\nreturn invoiceBarcode;`)();
})();

// Reads the bars back as a scanner does: widths → Code 128 values → text,
// refusing a wrong check digit or a missing quiet zone.
const decode = (svg) => {
    const modules = Number(/viewBox="0 0 (\d+) 1"/.exec(svg)[1]);
    const line = new Array(modules).fill(0);
    for (const [, x, w] of svg.matchAll(/<rect x="(\d+)" y="0" width="(\d)" height="1"\/>/g)) {
        for (let i = 0; i < Number(w); i++) line[Number(x) + i] = 1;
    }
    assert.ok(line.slice(0, 10).every(m => m === 0) && line.slice(-10).every(m => m === 0), 'quiet zones');
    const runs = [];
    for (let i = 10, n = 1; i < modules - 10; i++, n++) {
        if (line[i + 1] !== line[i] || i === modules - 11) { runs.push(n); n = 0; }
    }
    const values = [];
    for (let i = 0; i < runs.length; i += 6) {
        const pattern = runs.slice(i, i + (runs.length - i === 7 ? 7 : 6)).join('');
        const value = php.patterns.indexOf(pattern);
        assert.ok(value >= 0, `unknown symbol ${pattern}`);
        values.push(value);
        if (pattern.length === 7) break;
    }
    assert.equal(values.at(-1), 106, 'stop');
    const data = values.slice(0, -2);
    const check = data.reduce((sum, v, i) => sum + (i === 0 ? v : i * v), 0) % 103;
    assert.equal(values.at(-2), check, 'check digit');
    let set = data[0] === 105 ? 'C' : 'B', text = '';
    for (const v of data.slice(1)) {
        if (v === 100) { set = 'B'; continue; }
        text += set === 'C' ? String(v).padStart(2, '0') : String.fromCharCode(v + 32);
    }
    return { text, set: data[0] === 105 ? 'C' : 'B', modules };
};

test('the till draws exactly the barcode the server prints', () => {
    NUMBERS.forEach((number, i) => assert.equal(invoiceBarcode(number), php.svg[i], number));
});

test('a scanner reads the number back, without its letter', () => {
    assert.deepEqual(decode(php.svg[0]), { text: '2611000123', set: 'C', modules: 110 });
    assert.deepEqual(decode(php.svg[1]), { text: '3261100041', set: 'C', modules: 110 });
    assert.equal(decode(php.svg[2]).text, '12261100041');
    assert.equal(decode(php.svg[3]).text, '2612000007');
    assert.deepEqual(decode(php.svg[4]), { text: 'INV-000123', set: 'B', modules: 165 });
    assert.equal(decode(php.svg[5]).text, '0012');
    assert.equal(decode(php.svg[6]).text, '7');
    assert.equal(php.svg[7], '');
});

test('three thermal dots a module, 8 mm tall, never wider than the paper', () => {
    assert.match(php.svg[0], /width:41\.25mm;max-width:100%;height:8mm;/);
    assert.match(php.svg[0], /shape-rendering="crispEdges"/);
});
