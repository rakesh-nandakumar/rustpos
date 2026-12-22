{{--
    Shared catalogue search for the three product pickers — the POS terminal,
    the Sales Order create terminal and the Sales Order edit grid. Rendered
    into every tenant page from TenantPanelProvider, exactly like
    scan-capture-script, so all three stay in step instead of drifting apart.

    WHY THIS EXISTS
    Each picker holds the whole branch catalogue in memory and filtered it by
    lowercasing four fields of every product on every keystroke — and Alpine
    re-evaluates a filter getter on every reactive change, not just when the
    search box changes. On an 8,000-line catalogue that is ~33,000 string
    allocations per keypress, and then a render of up to 8,000 cards, which is
    what made the grids feel like they were thinking.

    Two fixes, both here:
      index()  — builds each product's lowercase haystack ONCE, when the
                 catalogue arrives, so filtering is one substring test per
                 product instead of four lowercase conversions plus four tests.
      cap()    — the DOM is the real limit. Matching 8,000 products is cheap;
                 rendering 8,000 cards is not. The grid renders at most
                 RENDER_LIMIT of them and says so, rather than locking the tab.

    Neither changes WHAT matches — only how fast the answer is found and how
    much of it is drawn at once.
--}}
<script>
    window.VellixCatalog = {
        // Cards drawn at once. Past this the grid shows a "refine your search"
        // note instead: a cashier cannot read 8,000 cards, and building them
        // costs more than every other part of a keystroke put together.
        RENDER_LIMIT: 200,

        /**
         * The catalogue without Alpine's proxies. Reading a large one through
         * them costs more than the search itself, so the searches below walk
         * the plain products and wrap only what they return.
         *
         * Reading `length` is what still makes a getter run again when a
         * product is added. One whose searched text changes must arrive in a
         * new array (VellixPosCatalog.merge() does that).
         */
        plain(products) {
            if (! products || products.length === 0) return products || [];

            return window.Alpine?.raw?.(products) ?? products;
        },

        // A found product as the caller's list would have given it.
        _found(product, products) {
            return product && this.plain(products) !== products ? window.Alpine.reactive(product) : product ?? null;
        },

        /**
         * Attach the lowercase search keys a filter needs. Call once per
         * catalogue load; safe to call again (it overwrites, never appends).
         *
         *   _n  name, lowercased — for ranking name matches
         *   _k  sku, lowercased — for ranking identifier matches
         *   _b  barcode, lowercased — barcode-only search and ranking
         *   _s  name + sku + barcode + department + main_category + subcategory, lowercased — ordinary search
         *
         * Returns the same array, so it can wrap an assignment.
         */
        index(products) {
            const list = products || [];

            for (const p of list) {
                p._b = (p.barcode || '').toLowerCase();
                p._k = (p.sku || '').toLowerCase();
                p._n = (p.name || '').toLowerCase();
                p._s = [p.name, p.sku, p.barcode, p.department, p.main_category, p.sub_category]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase();
            }

            return list;
        },

        /**
         * Does this product match the typed query?
         *
         * barcodeOnly narrows it to the barcode field alone. That is the
         * point of the mode: "500" matches a hundred product names but only
         * the barcodes that actually contain it, so a code typed by hand
         * lands on one row instead of a page of guesses.
         */
        matches(p, q, barcodeOnly = false) {
            if (! q) return true;
            if (! p._s) this.index([p]);

            return barcodeOnly ? p._b.includes(q) : p._s.includes(q);
        },

        /**
         * The filtered list, ranked best-match first.
         *
         * An exact barcode-field match outranks everything: the barcode column
         * carries both physical barcodes and the short codes typed by hand, so
         * a code means the product whose barcode field says exactly that —
         * never a product whose name merely contains it. Rank order:
         * exact barcode, exact sku, exact name, identifier prefix, name
         * prefix, identifier substring, name substring. Ties keep the
         * catalogue order the server sent (a stable sort).
         *
         * @param {Array}  products
         * @param {Object} opts  { q, department, mainCat, subCat, barcodeOnly, departmentMapping }
         */
        filter(products, opts = {}) {
            const q = (opts.q || '').trim().toLowerCase();
            const { department, mainCat, subCat, barcodeOnly, departmentMapping } = opts;

            if (! q && ! department && ! mainCat && ! subCat) return products || [];

            const plain = this.plain(products);
            const matches = plain.filter((p) => {
                // Filter by department using the main category's department mapping
                if (department) {
                    const mainCatDept = p.main_category_id ? (departmentMapping || {})[p.main_category_id] : null;
                    // Also check the direct department field
                    const productDept = p.department || null;
                    if (mainCatDept !== department && productDept !== department) return false;
                }
                if (mainCat && p.main_category !== mainCat) return false;
                if (subCat && p.sub_category !== subCat) return false;

                return this.matches(p, q, barcodeOnly);
            });

            if (q) matches.sort((a, b) => (this.rank(a, q, barcodeOnly) ?? 99) - (this.rank(b, q, barcodeOnly) ?? 99));

            return plain === products || ! products ? matches : window.Alpine.reactive(matches);
        },

        /**
         * How strongly a product matches the typed query — lower is better.
         * See filter() for the tier order; null means "no query" (never a
         * match, so it sorts last when there is one).
         */
        rank(p, q, barcodeOnly = false) {
            if (! q) return null;
            if (! p._n) this.index([p]);

            if (barcodeOnly) {
                if (p._b === q) return 0;
                if (p._b.startsWith(q)) return 1;
                return 2;
            }

            if (p._b === q) return 0;
            if (p._k && p._k === q) return 1;
            if (p._n === q) return 2;
            if ((p._b && p._b.startsWith(q)) || (p._k && p._k.startsWith(q))) return 3;
            if (p._n.startsWith(q)) return 4;
            if ((p._b && p._b.includes(q)) || (p._k && p._k.includes(q))) return 5;
            return 6;
        },

        /**
         * An exact code match — what a scanner produces.
         *
         * Barcode-only mode compares the barcode alone; otherwise a SKU is
         * accepted too, which is the long-standing behaviour of both
         * terminals.
         */
        exact(products, code, barcodeOnly = false) {
            const q = (code || '').trim().toLowerCase();
            if (! q) return null;

            return this._found(this.plain(products).find((p) => (p.barcode && p.barcode.toLowerCase() === q)
                || (! barcodeOnly && p.sku && p.sku.toLowerCase() === q)), products);
        },

        /**
         * A product by id, without walking the catalogue.
         *
         * Deducting a sold cart from an 8,000 product catalogue walked all
         * of it PER LINE, immediately after checkout — the moment the cashier is waiting on. This builds the id
         * map once per catalogue and answers from it after that.
         *
         * Keyed by the array itself (weakly, so a replaced catalogue is not
         * retained) and rebuilt when its length no longer matches: a product is
         * only ever added to an array in place, anything else replaces it.
         */
        _byId: new WeakMap(),

        byId(products, id) {
            if (! products) return null;

            const plain = this.plain(products);
            let map = this._byId.get(plain);

            if (! map || map.size !== plain.length) {
                map = new Map();
                for (const p of plain) map.set(p.id, p);
                this._byId.set(plain, map);
            }

            return this._found(map.get(id), products);
        },

        /** The slice actually rendered. */
        cap(list, limit = null) {
            const max = limit ?? this.RENDER_LIMIT;

            return list.length > max ? list.slice(0, max) : list;
        },
    };
</script>
