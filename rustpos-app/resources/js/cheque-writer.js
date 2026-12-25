/* Cheque Writer: draws a cheque, and runs the Write Cheque page.
 *
 * One drawing routine (marks) makes both the live preview and the printed leaf,
 * so what is on the screen is what lands on the cheque. It is an SVG measured
 * in millimetres: text sits on an exact baseline, and turning the leaf for the
 * printer is one transform.
 *
 * Bank layouts come from App\Support\Cheque\SriLankanBanks. words() is the same
 * as App\Support\Cheque\AmountInWords, and tests/JavaScript/cheque-writer.test.mjs
 * holds the two together; PHP stays authoritative when a cheque is saved. */
(() => {
    if (window.VellixCheque) return;

    const WIDTH = 177.8, HEIGHT = 88.9, PT = 0.352778;
    const FONT = 'Arial, Helvetica, sans-serif';

    // ── The amount ───────────────────────────────────────────────────────
    const UNITS = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
        'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    const SCALES = [[1e9, 'Billion'], [1e6, 'Million'], [1e3, 'Thousand'], [1, '']];

    // "1,250.5" → "1250.5"; '' when it is not a cheque amount. Kept as text:
    // the cents must never pass through a float.
    const cleanAmount = value => {
        const text = String(value ?? '').replace(/[,\s]/g, '');
        return /^\d{1,10}(\.\d{0,2})?$/.test(text) && Number(text) > 0 ? text.replace(/\.$/, '') : '';
    };
    const belowThousand = number => {
        const words = [];
        if (number >= 100) { words.push(`${UNITS[Math.floor(number / 100)]} Hundred`); number %= 100; }
        if (number >= 20) { words.push(TENS[Math.floor(number / 10)]); number %= 10; }
        if (number > 0) words.push(UNITS[number]);
        return words.join(' ');
    };
    const words = value => {
        const text = cleanAmount(value);
        if (!text) return '';
        const [whole, fraction = ''] = text.split('.');
        let rupees = Number(whole);
        const cents = Number(fraction.padEnd(2, '0')), spelled = [], parts = [];
        for (const [size, name] of SCALES) {
            const count = Math.floor(rupees / size);
            rupees %= size;
            if (count) spelled.push(`${belowThousand(count)} ${name}`.trim());
        }
        if (spelled.length) parts.push(spelled.join(' '));
        if (cents) parts.push(`Cents ${belowThousand(cents)}`);
        return `${parts.join(' and ')} Only`;
    };
    const figures = value => {
        const text = cleanAmount(value);
        if (!text) return '';
        const [whole, fraction = ''] = text.split('.');
        return `${String(Number(whole)).replace(/\B(?=(\d{3})+$)/g, ',')}.${fraction.padEnd(2, '0')}`;
    };

    // ── The drawing ──────────────────────────────────────────────────────
    const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    const safe = value => String(value ?? '').replace(/[&<>"']/g, c => ENTITIES[c]);
    const n = value => Number(Number(value || 0).toFixed(3));

    let pen = null;
    const measure = (value, size, bold = false) => {
        pen ??= document.createElement('canvas').getContext('2d');
        pen.font = `${bold ? 'bold ' : ''}100px ${FONT}`;
        return pen.measureText(value).width * size / 100;
    };
    const text = (x, y, size, value, extra = '') => `<text x="${n(x)}" y="${n(y)}" font-size="${n(size)}" ${extra}>${safe(value)}</text>`;
    // The largest size, from `size` down to 6pt, at which the text fits.
    const fit = (value, width, size, bold = false) => Math.max(6 * PT, Math.min(size, size * width / Math.max(measure(value, size, bold), 0.01)));

    // Words broken over the leaf's three lines; smaller type if they need more.
    const breakLines = (value, widths, size) => {
        const lines = [''];
        for (const word of value.split(' ')) {
            const last = lines.length - 1, joined = `${lines[last]} ${word}`.trim();
            if (!lines[last] || measure(joined, size) <= widths[Math.min(last, widths.length - 1)]) lines[last] = joined;
            else lines.push(word);
        }
        return lines;
    };
    const wrapWords = (value, widths) => {
        let size = 11 * PT, lines = breakLines(value, widths, size);
        while (lines.length > widths.length && size > 5 * PT) { size -= 0.25 * PT; lines = breakLines(value, widths, size); }
        return { size, lines };
    };

    /** The marks that go on the paper, and nothing the bank already printed. */
    const marks = (layout, cheque, nudges = {}) => {
        const out = [];
        const place = (field, body) => {
            const { x = 0, y = 0 } = nudges?.[field] || {};
            if (body) out.push(`<g data-mark="${field}" transform="translate(${n(x)} ${n(y)})">${body}</g>`);
        };
        const { date, payee, words: lines, amount } = layout;

        const day = /^(\d{4})-(\d{2})-(\d{2})$/.exec(cheque.date || '');
        if (day) {
            const size = 12 * PT;
            // Boxes five and six already say "20" on most leaves.
            place('date', [...`${day[3]}${day[2]}${day[1]}`].map((digit, i) => (!cheque.four_digit_year && (i === 4 || i === 5) ? ''
                : text(date.x + i * date.step, date.y + size * 0.36, size, digit, 'text-anchor="middle"'))).join(''));
        }
        if (cheque.payee?.trim()) {
            const value = `**${cheque.payee.trim()}**`;
            place('payee', text(payee.x + 1.5, payee.rule - 1.2, fit(value, payee.right - payee.x - 3, 11 * PT), value));
        }
        const spelled = cheque.words || words(cheque.amount);
        if (spelled) {
            const starts = [lines.x + 1, lines.x2 + 1, lines.x2 + 1];
            const wrapped = wrapWords(`**${spelled}**`, starts.map(x => lines.right - 1 - x));
            place('words', wrapped.lines.map((line, i) => text(starts[Math.min(i, 2)], lines.rule + i * lines.step - 1.2, wrapped.size, line)).join(''));
        }
        const figure = figures(cheque.amount);
        if (figure) {
            const value = `**${figure}**`, size = fit(value, amount.right - amount.left - 4, 13 * PT, true);
            place('amount', text((amount.left + amount.right) / 2, (amount.top + amount.bottom) / 2 + size * 0.36, size, value, 'text-anchor="middle" font-weight="bold"'));
        }
        if (cheque.crossed) {
            out.push('<path data-mark="crossing" d="M0 17.8L24.7 0M0 25L34.7 0" stroke="#000" stroke-width="0.35" fill="none"/>');
        }
        if (cheque.account_payee) {
            out.push(`<g data-mark="account-payee" transform="translate(15.6 11.6) rotate(-35.78)">${text(0, 0, 7.5 * PT, 'A/C PAYEE ONLY', 'text-anchor="middle" font-weight="bold"')}</g>`);
        }
        if (cheque.seal) {
            const middle = (amount.left + amount.right) / 2, width = amount.right - amount.left;
            out.push(`<g data-mark="seal">${String(cheque.seal).split(/\r?\n/).slice(0, 4).map((line, i) => (line.trim()
                ? text(middle, amount.bottom + 5 + i * 4, fit(line, width, 9 * PT, true), line, 'text-anchor="middle" font-weight="bold"') : '')).join('')}</g>`);
        }
        return out.join('');
    };

    /** What the bank's leaf already has on it, for the screen and the test print. */
    const leaf = (name, layout, label = {}) => {
        const { date, payee, words: lines, amount } = layout;
        const rule = (from, to, y) => `<path d="M${n(from)} ${n(y)}H${n(to)}"/>`;
        const small = (x, y, value, extra = '') => text(x, y, 2.3, value, `fill="#64748b" stroke="none" ${extra}`);
        const middle = (amount.left + amount.right) / 2;
        return '<g fill="none" stroke="#94a3b8" stroke-width="0.2">'
            + text(37, 8.5, fit(name, 68, 4.4, true), name, 'fill="#334155" stroke="none" font-weight="bold"')
            + (label.branch ? text(37, 12.8, 2.6, label.branch, 'fill="#64748b" stroke="none"') : '')
            + Array.from({ length: 8 }, (_, i) => `<rect x="${n(date.x + (i - 0.5) * date.step)}" y="${n(date.y - 3.2)}" width="${n(date.step)}" height="6.4"/>`
                + small(date.x + i * date.step, date.y + 6.2, 'DDMMYYYY'[i], 'text-anchor="middle"')).join('')
            + (label.century ? ['2', '0'].map((digit, i) => text(date.x + (4 + i) * date.step, date.y + 1.5, 4.2, digit, 'text-anchor="middle" fill="#94a3b8" stroke="none"')).join('') : '')
            + small(date.x - 9.5, date.y + 0.8, 'Date')
            + rule(payee.x, payee.right, payee.rule) + small(payee.x - 5.5, payee.rule, 'Pay')
            + small(payee.right, payee.rule + 3, 'or Bearer', 'text-anchor="end"')
            + [0, 1, 2].map(i => rule(i ? lines.x2 : lines.x, lines.right, lines.rule + i * lines.step)).join('')
            + small(Math.max(lines.x - 9.5, 1), lines.rule, 'Rupees')
            + `<rect x="${n(amount.left)}" y="${n(amount.top)}" width="${n(amount.right - amount.left)}" height="${n(amount.bottom - amount.top)}"/>`
            + small(amount.left - 5, (amount.top + amount.bottom) / 2 + 1, 'Rs.')
            + rule(amount.left, amount.right, 68.5) + small(middle, 71.3, 'Authorised signatory', 'text-anchor="middle"')
            + `<path d="M0 73H${WIDTH}" stroke-dasharray="1 1"/>`
            + text(52, 82.5, 4.4, `${label.number || '000000'}   ${label.code || '0000'}`, 'fill="#94a3b8" stroke="none" font-family="monospace"')
            + '</g>';
    };

    /** Where the leaf lies on the page the printer is told about. */
    const feedPage = feed => {
        const across = left => ({ width: 210, height: 297, turned: false, transform: `translate(${n(left)} 0)` });
        // Turned a quarter clockwise: the leaf's left edge goes in first.
        const turned = (width, height, left) => ({ width, height, turned: true, transform: `translate(${n(left + HEIGHT)} 0) rotate(90)` });
        const pages = {
            cheque: { width: WIDTH, height: HEIGHT, turned: false, transform: 'translate(0 0)' },
            cheque_turned: turned(HEIGHT, WIDTH, 0),
            a4_turned_center: turned(210, 297, (210 - HEIGHT) / 2),
            a4_turned_left: turned(210, 297, 0),
            a4_wide_center: across((210 - WIDTH) / 2),
            a4_wide_left: across(0),
        };
        return pages[feed] || pages.cheque;
    };

    const svg = (width, height, body, attributes) =>
        `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" font-family="${FONT}" fill="#000" ${attributes}>${body}</svg>`;
    const shifted = (setup, body) => `<g transform="translate(${n(setup.offset_x)} ${n(setup.offset_y)})">${body}</g>`;

    /** The leaf on the screen: the bank's printing in grey, ours in black. */
    const previewSvg = ({ bank, cheque, setup = {}, label = {} }) => svg(WIDTH, HEIGHT,
        leaf(label.name || bank.name, bank.layout, { ...label, code: bank.code }) + shifted(setup, marks(bank.layout, cheque, setup.nudges)),
        'style="display:block;width:100%;height:auto"');

    /** The sheet sent to the printer. `outline` adds the leaf, for a test on plain paper. */
    const printSvg = ({ bank, cheque, setup = {}, label = {}, outline = false }) => {
        const page = feedPage(setup.feed);
        const drawn = outline
            ? `<rect width="${WIDTH}" height="${HEIGHT}" fill="none" stroke="#000" stroke-width="0.2"/>${leaf(label.name || bank.name, bank.layout, { ...label, code: bank.code })}`
            : '';
        const body = shifted(setup, drawn + marks(bank.layout, cheque, setup.nudges));
        return {
            page,
            markup: svg(page.width, page.height, `<g transform="${page.transform}">${body}</g>`,
                `width="${page.width}mm" height="${page.height}mm" style="display:block"`),
        };
    };

    window.VellixCheque = { words, figures, cleanAmount, marks, feedPage, previewSvg, printSvg };

    // ── The Write Cheque page ────────────────────────────────────────────
    const copy = value => JSON.parse(JSON.stringify(value));

    window.VellixChequeWriter = config => ({
        banks: config.banks,
        accounts: config.accounts,
        bankKey: '',
        accountId: '',
        form: { cheque_date: config.today, payee: '', amount: '', cheque_number: '', details: '' },
        accountPayee: true,
        crossed: true,
        seal: false,
        fourDigitYear: false,
        errors: {},
        busy: false,
        done: null,
        account: { errors: {} },
        setup: null,

        init() {
            const first = this.accounts.find(a => String(a.id) === this.recall()) || this.accounts[0];
            if (first) {
                this.accountId = String(first.id);
                this.pickAccount();
            }
            this.$nextTick(() => this.$refs[first ? 'payee' : 'bank']?.focus());
        },
        // The account used last on this device is the one the page opens on.
        recall() { try { return localStorage.getItem(`vellix.cheque.${config.tenant}.account`); } catch { return null; } },
        remember(id) { try { localStorage.setItem(`vellix.cheque.${config.tenant}.account`, id); } catch { /* private window */ } },

        get current() { return this.accounts.find(a => String(a.id) === String(this.accountId)) || null; },
        get shownAccounts() { return this.accounts.filter(a => !this.bankKey || a.bank_key === this.bankKey); },
        get bank() { return this.banks[this.bankKey] || null; },
        get inWords() { return words(this.form.amount); },

        pickAccount() {
            const account = this.current;
            this.errors = {};
            if (!account) return;
            this.bankKey = account.bank_key;
            this.form.cheque_number = account.next_number;
            this.fourDigitYear = !account.century_printed;
            this.remember(account.id);
        },
        // The layout follows the bank at once, and the bank's first account with it.
        pickBank() {
            const first = this.shownAccounts[0];
            this.accountId = first ? String(first.id) : '';
            if (first) return this.pickAccount();
            this.errors = {};
            this.form.cheque_number = '';
            this.fourDigitYear = !this.bank?.layout.century;
        },
        tidyAmount() { this.form.amount = figures(this.form.amount) || this.form.amount; },

        draft() {
            return {
                date: this.form.cheque_date, payee: this.form.payee, amount: this.form.amount,
                account_payee: this.accountPayee, crossed: this.crossed, four_digit_year: this.fourDigitYear,
                seal: this.seal ? (this.current?.seal_text || config.seal) : '',
            };
        },
        label(century) {
            return { name: this.current?.bank_name, branch: this.current?.branch_name, number: this.form.cheque_number, century };
        },
        // As it should land on the leaf: what the printer needs nudging by is
        // only shown in the printer setup.
        preview() {
            if (!this.bank) return '';
            return previewSvg({ bank: this.bank, cheque: this.draft(), label: this.label(this.current?.century_printed ?? this.bank.layout.century) });
        },
        setupPreview() {
            if (!this.bank || !this.setup) return '';
            return previewSvg({
                bank: this.bank, setup: this.setup, label: this.label(this.setup.century_printed),
                cheque: { ...this.draft(), payee: this.form.payee || 'Sample Payee', amount: cleanAmount(this.form.amount) || '125750.50', four_digit_year: !this.setup.century_printed },
            });
        },

        // Enter walks down the form, and prints from the last box.
        next(event) {
            const boxes = [...this.$refs.form.querySelectorAll('[data-step]')].filter(el => !el.disabled);
            const box = boxes[boxes.indexOf(event.target) + 1];
            if (!box) return this.print();
            box.focus();
            box.select?.();
        },
        fail(errors) {
            this.errors = errors;
            this.$nextTick(() => this.$refs.form.querySelector('[aria-invalid="true"]')?.focus());
        },
        check() {
            const errors = {};
            if (!this.bankKey) errors.bank = 'Choose a bank.';
            else if (!this.current) errors.cheque_account_id = 'Choose the account the cheque is drawn on, or add it.';
            if (!this.form.cheque_date) errors.cheque_date = 'Enter the date to print on the cheque.';
            if (!this.form.payee.trim()) errors.payee = 'Enter who the cheque is paid to.';
            if (!cleanAmount(this.form.amount)) errors.amount = 'Enter an amount above zero, with up to two decimals.';
            if (!/^\d{1,12}$/.test(this.form.cheque_number)) errors.cheque_number = 'Enter the number printed on the cheque leaf (digits only).';
            return errors;
        },
        async print() {
            if (this.busy) return;
            const errors = this.check();
            if (Object.keys(errors).length) return this.fail(errors);
            this.busy = true;
            this.errors = {};
            this.done = null;
            try {
                const saved = await this.$wire.writeCheque({
                    ...copy(this.form), amount: cleanAmount(this.form.amount), cheque_account_id: Number(this.accountId),
                    is_account_payee: this.accountPayee, is_crossed: this.crossed, has_company_seal: this.seal, four_digit_year: this.fourDigitYear,
                });
                if (!saved?.ok) return this.fail(saved?.errors || { form: 'The cheque was not saved. Try again.' });
                this.done = { number: this.form.cheque_number, payee: this.form.payee.trim(), amount: figures(this.form.amount) };
                this.replaceAccount(saved.account);
                this.send(saved.print_url);
                this.form = { ...this.form, payee: '', amount: '', details: '', cheque_number: saved.account.next_number };
            } catch {
                this.fail({ form: 'No answer from the server. Look in Cheque Details before printing this cheque again.' });
            } finally {
                this.busy = false;
            }
        },
        // The sheet prints itself from a hidden frame, so the page stays put.
        send(url) { this.$refs.printer.src = `${url}${url.includes('?') ? '&' : '?'}t=${Date.now()}`; },
        replaceAccount(account) {
            const at = this.accounts.findIndex(a => a.id === account.id);
            if (at < 0) this.accounts.push(account);
            else this.accounts.splice(at, 1, account);
        },

        // ── Dialogs ──────────────────────────────────────────────────────
        openAccount() {
            this.account = { bank_key: this.bankKey || 'commercial', bank_name: '', branch_name: '', account_number: '', last_cheque_number: '', errors: {} };
            this.$refs.accountDialog.showModal();
        },
        async saveAccount() {
            if (this.busy) return;
            this.busy = true;
            try {
                const { errors, ...values } = copy(this.account);
                const saved = await this.$wire.addAccount(values);
                if (!saved?.ok) {
                    this.account.errors = saved?.errors || {};
                    return;
                }
                this.replaceAccount(saved.account);
                this.bankKey = saved.account.bank_key;
                this.$refs.accountDialog.close();
                // Once the account's own option has been drawn.
                this.$nextTick(() => {
                    this.accountId = String(saved.account.id);
                    this.pickAccount();
                    this.$refs.payee.focus();
                });
            } finally {
                this.busy = false;
            }
        },
        openSetup() {
            if (!this.current) return;
            const { feed, offset_x, offset_y, century_printed, nudges } = this.current;
            this.setup = copy({ feed, offset_x, offset_y, century_printed, nudges, errors: {} });
            this.$refs.setupDialog.showModal();
        },
        async saveSetup(test) {
            if (this.busy || !this.setup) return;
            this.busy = true;
            try {
                const { errors, ...values } = copy(this.setup);
                const saved = await this.$wire.savePrinterSetup(this.current.id, values);
                if (!saved?.ok) {
                    this.setup.errors = saved?.errors || {};
                    return;
                }
                this.setup.errors = {};
                this.replaceAccount(saved.account);
                this.fourDigitYear = !saved.account.century_printed;
                if (test) this.send(saved.test_url);
                else this.$refs.setupDialog.close();
            } finally {
                this.busy = false;
            }
        },

        // How the leaf goes in, drawn for the feed chosen.
        feedPicture() {
            const page = feedPage(this.setup?.feed || this.current?.feed || 'cheque');
            const tray = 226, length = page.turned ? 184 : 96;
            const body = `<path d="M113 22V5M106 12L113 4L120 12" stroke="#16a34a" stroke-width="3" fill="none"/>`
                + `<rect x="3" y="26" width="${tray - 6}" height="24" rx="5" fill="#64748b"/><rect x="${n((tray - page.width) / 2 - 2)}" y="37" width="${n(page.width + 4)}" height="4" rx="2" fill="#0f172a"/>`
                + `<g transform="translate(${n((tray - page.width) / 2)} 54)">`
                + (page.width === 210 ? `<rect width="210" height="${length}" fill="none" stroke="#94a3b8" stroke-dasharray="4 4"/>` : '')
                + `<g transform="${page.transform}"><rect width="${WIDTH}" height="${HEIGHT}" fill="#ecfeff" stroke="#0e7490"/>`
                + '<path d="M0 17.8L24.7 0M0 25L34.7 0M12 26H170M12 37H108M8 44H108M0 73H177.8" stroke="#0e7490" stroke-width="0.7"/>'
                + text(40, 15, 9, 'BANK', 'fill="#0e7490" font-weight="bold"')
                + '<rect x="119" y="7" width="51" height="8" fill="none" stroke="#0e7490"/><rect x="118" y="33" width="52" height="13" fill="none" stroke="#0e7490"/></g></g>';
            return svg(tray, 60 + length, body, 'style="display:block;margin:auto;width:100%;max-height:20rem"');
        },
    });
})();
