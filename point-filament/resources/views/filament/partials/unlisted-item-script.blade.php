{{--
    Shared "unlisted item" maths for the POS terminal, the Sales Order create
    terminal and the Sales Order edit grid. Rendered into every tenant page
    from TenantPanelProvider, exactly like catalog-search-script, so all three
    builders agree on the arithmetic instead of each growing its own.

    WHAT AN UNLISTED ITEM IS
    Goods physically on the counter that the system has not caught up with --
    delivered but not yet GRN'd, so there is no product to scan and no lot to
    price from. Rather than turn the customer away at the busiest hour, the
    operator types the line: a name, a unit, a quantity and a price. It sells
    and prints like any other line and moves no stock (see the 2026_09_06
    migration and InvoiceService::sellLine()).

    WHY THE MATHS LIVES HERE
    A line has four numbers and only three degrees of freedom:

        net = quantity x unit price - discount

    At a rush counter the operator knows a different three of them every time.
    Sometimes it is "2 at 500, less 100" and the net is the answer; just as
    often it is "two of these for 900 all in" and the UNIT PRICE is the answer.
    Making them do that division in their head -- or worse, on the calculator
    beside the till while a queue builds -- is exactly the friction this
    feature exists to remove. So solve() takes whatever has been typed and
    fills in the one field that has not.

    WHICH FIELD GETS SOLVED
    Not "the empty one" -- every field always holds something, so emptiness
    says nothing. The rule is: solve the field the operator has shown least
    interest in, which is the one they have not typed into at all (priority
    order below), falling back to the one they typed longest ago once all four
    are theirs. A candidate that would produce nonsense (a negative discount, a
    zero or negative quantity or price) is skipped rather than shown, so the
    panel can never answer "quantity: -1.8" and call it help.
--}}
<script>
    window.VellixUnlisted = {
        /**
         * The default name for the next unlisted line: "Other 1", "Other 2", …
         * numbered by how many are already on the cart, so two lines are never
         * both "Other 1" on the printed invoice. Counted rather than
         * incremented, so deleting "Other 2" and adding again reuses the
         * number instead of climbing forever.
         *
         * The operator overwrites it with the real name whenever there is time
         * to; the placeholder exists so there is always SOMETHING printable on
         * the invoice when there is not.
         */
        defaultName(existingCount) {
            return 'Other ' + ((Number(existingCount) || 0) + 1);
        },

        /**
         * The order fields are considered for solving. Net first: with a
         * quantity and a price typed, the total is what the operator wants
         * computed, and it is the field they are least likely to have opinions
         * about. Unit price second: "two for 900" is the other common shape,
         * and it is the one nobody can do in their head. Discount and quantity
         * come last because a wrong guess there is a wrong PRICE, not just a
         * wrong total.
         */
        SOLVE_ORDER: ['net', 'unit_price', 'discount', 'quantity'],

        /**
         * Fill in the one number the operator has not given.
         *
         * @param  {quantity:number, unit_price:number, discount:number, net:number} values
         *         Everything currently in the panel.
         * @param  {string[]} touched
         *         Fields the operator has typed into, MOST RECENT FIRST.
         * @return {quantity:number, unit_price:number, discount:number, net:number, solved:string|null}
         *         The reconciled set, plus which field was computed (null when
         *         nothing could be solved without producing nonsense -- the
         *         caller then leaves the panel exactly as it was typed).
         */
        solve(values, touched) {
            const v = {
                quantity: this.num(values.quantity),
                unit_price: this.num(values.unit_price),
                discount: this.num(values.discount),
                net: this.num(values.net),
            };
            const seen = Array.isArray(touched) ? touched : [];

            const rate = this.rate(values);
            if (rate) return this.solveWithRate(v, seen, rate);

            // Untouched fields first, in SOLVE_ORDER; then the touched ones
            // from the oldest edit to the most recent, so the number the
            // operator just typed is the last thing that would be overwritten.
            const untouched = this.SOLVE_ORDER.filter((f) => ! seen.includes(f));
            const stale = [...seen].reverse();

            for (const field of [...untouched, ...stale]) {
                const solved = this.solveFor(field, v);
                if (solved === null) continue;

                return { ...v, [field]: solved, solved: field };
            }

            return { ...v, solved: null };
        },

        /**
         * Rearrangements of  net = quantity x unit price - discount.
         *
         * Returns null when this field cannot be the answer -- either the
         * arithmetic divides by zero, or the result is one a line cannot
         * legally hold. Returning null is what makes solve() move on to the
         * next candidate instead of writing a nonsense figure into the panel.
         */
        solveFor(field, v) {
            if (field === 'net') {
                const net = this.round(v.quantity * v.unit_price - v.discount);

                // A discount bigger than the line is an operator mid-typing,
                // not an instruction to invoice a negative amount.
                return net < 0 ? null : net;
            }

            if (field === 'discount') {
                const discount = this.round(v.quantity * v.unit_price - v.net);

                return discount < 0 ? null : discount;
            }

            if (field === 'unit_price') {
                if (v.quantity <= 0) return null;
                const price = this.round((v.net + v.discount) / v.quantity);

                return price < 0 ? null : price;
            }

            if (field === 'quantity') {
                if (v.unit_price <= 0) return null;
                // Quantities carry four decimals (weights, lengths), unlike
                // the two every money figure rounds to.
                const quantity = Math.round(((v.net + v.discount) / v.unit_price) * 10000) / 10000;

                return quantity <= 0 ? null : quantity;
            }

            return null;
        },

        /**
         * A discount that follows the line instead of being one typed amount:
         * a percentage ("10%" in the discount box) or an amount off each unit
         * (an unlisted item code's default discount). It is what lets a code's
         * discount go on before there is a price to take it from. Null for an
         * amount typed for the whole line -- the plain case above.
         *
         * @param  {discount_rate?:{type:string, value:number}|null} values
         * @return {type:'percentage'|'fixed', value:number}|null
         */
        rate(values) {
            const r = values?.discount_rate;
            const value = this.num(r?.value);
            if (! r || value <= 0 || (r.type !== 'percentage' && r.type !== 'fixed')) return null;

            return { type: r.type, value: r.type === 'percentage' ? Math.min(value, 100) : value };
        },

        /**
         * What a rate takes off `quantity` units at `price` each, the way
         * InvoiceService::computeLineDiscount() works it out: never more than
         * the line itself.
         */
        rateDiscount(rate, quantity, price) {
            const gross = this.num(quantity) * this.num(price);
            if (! rate || gross <= 0) return 0;

            const amount = rate.type === 'percentage' ? gross * (rate.value / 100) : rate.value * this.num(quantity);

            return this.round(Math.min(Math.max(amount, 0), gross));
        },

        /**
         * solve() with a rate: the discount is no longer a free number but
         * follows the quantity and price, so it is never the one solved for.
         * The other three are, by the same rule as solve().
         */
        solveWithRate(v, seen, rate) {
            const order = this.SOLVE_ORDER.filter((f) => f !== 'discount');
            const untouched = order.filter((f) => ! seen.includes(f));
            const stale = [...seen].reverse().filter((f) => f !== 'discount');

            for (const field of [...untouched, ...stale]) {
                const solved = this.solveForRate(field, v, rate);
                if (solved === null) continue;

                const out = { ...v, [field]: solved };
                out.discount = this.rateDiscount(rate, out.quantity, out.unit_price);

                return { ...out, solved: field };
            }

            return { ...v, discount: this.rateDiscount(rate, v.quantity, v.unit_price), solved: null };
        },

        // net = q × p − rate(q, p), rearranged.
        solveForRate(field, v, rate) {
            // What one unit nets: p less its share of the discount.
            const keep = rate.type === 'percentage' ? 1 - rate.value / 100 : null;

            if (field === 'net') {
                return this.round(v.quantity * v.unit_price - this.rateDiscount(rate, v.quantity, v.unit_price));
            }

            if (field === 'unit_price') {
                if (v.quantity <= 0) return null;
                if (keep !== null && keep <= 0) return null;
                const price = this.round(keep !== null ? v.net / (v.quantity * keep) : v.net / v.quantity + rate.value);

                return price < 0 ? null : price;
            }

            if (field === 'quantity') {
                const unitNet = keep !== null ? v.unit_price * keep : v.unit_price - rate.value;
                if (unitNet <= 0) return null;
                const quantity = Math.round((v.net / unitNet) * 10000) / 10000;

                return quantity <= 0 ? null : quantity;
            }

            return null;
        },

        /**
         * The sub categories on offer once a main category is picked -- the
         * whole content of the second dropdown. None until a main category is
         * chosen: a sub category is always one of a main category's children,
         * so there is nothing to list without one.
         *
         * @param  {id:number, name:string, sub_categories:{id:number, name:string}[]}[] categories
         *         The tree the page was rendered with (MainCategory::terminalOptions()).
         * @param  {number|string|null} mainId
         * @return {id:number, name:string}[]
         */
        subCategoriesFor(categories, mainId) {
            if (! mainId) return [];

            const main = (categories || []).find((c) => String(c.id) === String(mainId));

            return main ? main.sub_categories : [];
        },

        /**
         * What a cart line says about its categories: "Beverages › Juice", just
         * "Beverages" when only a main category was picked, and '' when neither
         * was -- the caller then renders nothing at all, since both are optional.
         *
         * An id the tree does not know (a category deactivated since the line
         * was saved) also reads as nothing rather than as a bare number.
         */
        categoryLabel(categories, mainId, subId) {
            const main = (categories || []).find((c) => String(c.id) === String(mainId ?? ''));
            if (! main) return '';

            const sub = (main.sub_categories || []).find((s) => String(s.id) === String(subId ?? ''));

            return sub ? main.name + ' › ' + sub.name : main.name;
        },

        /**
         * Record an edit. Most-recent-first and deduplicated, so solve() can
         * read the operator's attention straight off the front of the list.
         */
        touch(touched, field) {
            const seen = Array.isArray(touched) ? touched : [];

            return [field, ...seen.filter((f) => f !== field)];
        },

        /**
         * A line is sellable once it has a name, a real quantity, and a total
         * that is not negative. A zero price is allowed on purpose: giving
         * something away still belongs on the invoice, and refusing to record
         * it is how items walk out undocumented. The main / sub category are
         * optional and deliberately not part of this check: at the rush hour
         * this feature exists for, nothing about filing the line may stand
         * between the operator and the sale.
         */
        isValid(values) {
            return String(values.name || '').trim().length > 0
                && this.num(values.quantity) > 0
                && this.num(values.unit_price) >= 0
                && this.num(values.net) >= 0;
        },

        /**
         * The line as the server wants it. The net is deliberately NOT sent:
         * it is a display figure the operator steered the other three numbers
         * with, and the server recomputes it from quantity/price/discount
         * anyway (InvoiceService::resolveLineTotals()). Sending it would give
         * the client a second, disagreeing opinion about the total.
         *
         * The discount travels as a per-unit `fixed` amount because that is
         * what computeLineDiscount() means by fixed -- 100 off a 2-unit line
         * is 200 -- so a panel discount of 200 on 2 units is sent as 100.
         */
        toLine(values) {
            const quantity = this.num(values.quantity);
            const discount = this.num(values.discount);
            // A rate travels as itself (10% stays 10% when the price moves),
            // which the server reads exactly as the till does.
            const rate = this.rate(values);

            return {
                name: String(values.name || '').trim(),
                unit_id: values.unit_id ? Number(values.unit_id) : null,
                // Both optional, independently: blank is null, not 0 and not
                // an error. The server settles what may actually be stored
                // (App\Support\LineCategory).
                main_category_id: values.main_category_id ? Number(values.main_category_id) : null,
                sub_category_id: values.sub_category_id ? Number(values.sub_category_id) : null,
                quantity,
                unit_price: this.num(values.unit_price),
                vat_rate: this.num(values.vat_rate),
                discount_type: rate ? rate.type : (discount > 0 ? 'fixed' : null),
                discount_value: rate ? rate.value : ((discount > 0 && quantity > 0) ? this.round(discount / quantity) : 0),
            };
        },

        /**
         * What the server will actually charge for this line, computed the way
         * InvoiceService::computeLineDiscount() computes it -- from the
         * ROUNDED per-unit discount toLine() sends, not the whole-line figure
         * the operator typed.
         *
         * The two can differ by a cent: 100 off three units is 33.33 each,
         * which is 99.99. Rather than hide that, the panel displays this
         * number as the line total, so the figure the operator approves is the
         * figure that prints. Anything else would have the till and the
         * invoice quietly disagree.
         */
        serverNet(values) {
            const line = this.toLine(values);
            if (line.discount_type === 'percentage') {
                const raw = line.quantity * line.unit_price;

                return this.round(raw - this.rateDiscount({ type: 'percentage', value: line.discount_value }, line.quantity, line.unit_price));
            }
            const gross = this.round(line.quantity * line.unit_price);
            const discount = Math.min(this.round(line.discount_value * line.quantity), gross);

            return this.round(gross - Math.max(discount, 0));
        },

        /**
         * The inverse of toLine()'s discount handling, for reopening a line in
         * the panel: the stored per-unit discount back to the whole-line
         * amount the operator typed.
         */
        lineDiscountTotal(line) {
            if ((line.discount_type ?? null) === 'percentage') {
                return this.rateDiscount({ type: 'percentage', value: this.num(line.discount_value) }, line.quantity, line.price);
            }
            if ((line.discount_type ?? null) !== 'fixed') return 0;

            return this.round(this.num(line.discount_value) * this.num(line.quantity));
        },

        num(value) {
            const n = Number(value);

            return Number.isFinite(n) ? n : 0;
        },

        round(value) {
            return Math.round((Number(value) || 0) * 100) / 100;
        },
    };
</script>
