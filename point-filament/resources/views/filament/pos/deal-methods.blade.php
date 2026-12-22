            // ── Deals ───────────────────────────────────────────────────────
            // Each product carries the deal running on it (`product.deal`),
            // which replaces the discount its lot would start with. Kept up to
            // date with the rest of the catalogue (catalog-methods): the server
            // charges the deal running when the sale is made, and refuses a
            // total that was worked out from another.
            // Members of the POS terminal component.

            applyDeals(deals) {
                const byProduct = new Map();
                for (const { products, ...deal } of deals) {
                    for (const id of products) byProduct.set(id, deal);
                }
                const same = (a, b) => (a?.id ?? null) === (b?.id ?? null)
                    && a?.name === b?.name
                    && a?.discount_type === b?.discount_type
                    && Number(a?.discount_value ?? 0) === Number(b?.discount_value ?? 0);

                // Read past Alpine's proxies: only what changes goes through one.
                for (const list of [this.products, this.packagingProducts]) {
                    for (const product of Alpine.raw(list ?? [])) {
                        const deal = byProduct.get(product.id) ?? null;
                        if (! same(product.deal, deal)) Alpine.reactive(product).deal = deal;
                    }
                }

                let changed = 0;
                for (const line of this.cart) {
                    if (! line.product_id || line.bundle_id || line.is_unlisted || line.quotation_item_id) continue;
                    const deal = byProduct.get(line.product_id) ?? null;
                    if (same(line.deal, deal)) continue;

                    this.setLineDeal(line, deal);
                    changed++;
                }

                if (changed > 0) {
                    new FilamentNotification()
                        .title('Deal prices updated')
                        .body('A deal started, ended or changed, and this sale was updated to match.')
                        .info()
                        .send();
                }
            },

            setLineDeal(line, deal) {
                const had = !! line.deal;
                line.deal = deal;
                if (deal) this.preferDeal(line);
                // Its deal is over: back to the discount it normally starts
                // with, unless the cashier gave one.
                else if (had && ! line.discount_type) Object.assign(line, this.autoDiscount({ deal: null }, line));
            },

            // ── Prices that moved ───────────────────────────────────────────
            // Lot prices, too, are only as fresh as the last update. When one has
            // changed since (a GRN, a price edit at another till), checkout refuses the
            // total and answers with what every line sells at now
            // (Pos::currentPrices()). The bill and the catalogue take those
            // prices, and the cashier gets a sentence saying what moved; null
            // when nothing on this bill explains the difference.
            takeServerPrices(prices) {
                const before = this.expectedInvoiceTotal;
                const moved = [];
                // A typed price reaches the catalogue only once its sale is made.
                const typed = new Set(this.cart.filter((line) => line.price_override).map((line) => line.product_id));

                this.cartRules = prices?.cart_rules ?? this.cartRules;

                this.cart.forEach((line, index) => {
                    const now = prices?.lines?.[index];
                    if (! now || (! line.product_id && ! line.bundle_id)
                        || (line.product_id ?? null) !== now.product_id || (line.bundle_id ?? null) !== now.bundle_id) return;

                    const was = this.lineNet(line);
                    line.price = Number(now.price) || 0;

                    if (line.product_id && ! line.quotation_item_id) {
                        if (! line.price_override) line._base_price = line.price;
                        if (now.batch_id) {
                            line.limit_price = now.limit_price;
                            line.max_discount = now.max_discount;
                            if (line.is_batch_tracked === false) line.batch_id = now.batch_id;
                            if (! line.price_override) this.followAutoDiscount(line, line, line);
                        }
                        this.setLineDeal(line, now.deal);
                        this.updateCatalogPrice(now, ! typed.has(line.product_id));
                    }

                    const net = this.lineNet(line);
                    if (Math.abs(net - was) >= 0.005) moved.push('“' + line.name + '” ' + this.money(was) + ' → ' + this.money(net));
                });

                const total = this.expectedInvoiceTotal;
                if (Math.abs(total - before) < 0.005) return null;

                const shown = moved.slice(0, 3).join(', ') + (moved.length > 3 ? ' and ' + (moved.length - 3) + ' more' : '');

                return 'Prices changed since this bill was rung up. The total is now ' + this.money(total) + ' (it was ' + this.money(before) + ')'
                    + (shown ? ': ' + shown : '') + '. Tell the customer, check the payment, then confirm again.';
            },

            updateCatalogPrice(now, withPrice) {
                const product = window.VellixCatalog.byId(this.products, now.product_id)
                    ?? window.VellixCatalog.byId(this.packagingProducts, now.product_id);
                if (! product) return;

                product.deal = now.deal;

                const lot = product.front_lot;
                const pooled = product.is_batch_tracked === false;
                if (! withPrice || ! lot || ! now.batch_id || (! pooled && lot.id !== now.batch_id)) return;

                Object.assign(lot, { id: now.batch_id, sale_price: now.price, limit_price: now.limit_price, max_discount: now.max_discount });
                if (pooled || Number(product.lot_count) <= 1) product.price_min = product.price_max = now.price;
            },

            // A line rung up with its default discount, before the deal on its
            // product: the deal replaces it. One the cashier gave is kept.
            preferDeal(line) {
                if (line.deal && ! line.quotation_item_id && this.hasAutoDiscount(line)) {
                    Object.assign(line, { discount_type: null, discount_value: 0, _auto_discount: null });
                }
            },
