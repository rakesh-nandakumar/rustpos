            // ── The catalogue, kept current ─────────────────────────────────
            // It is not in the page: window.VellixPosCatalog (catalog-store)
            // has the browser's copy of it and asks the server what changed. A
            // GRN, a stock adjustment, a price, a discount or a deal made
            // anywhere is on this till within seconds, bill included, without
            // a reload. Scanning and searching never wait for any of it: they
            // read what is in memory, as they always have.
            // Members of the POS terminal component.
            catalogReady: false,
            catalogWaiting: false,
            catalogProblem: '',

            // The till opens on whatever was kept, so this is normally over
            // before the page has finished drawing.
            async loadCatalog() {
                const waiting = setTimeout(() => { if (! this.catalogReady) this.catalogWaiting = true; }, 400);
                const store = window.VellixPosCatalog;
                let catalog = this.catalogKey ? null : { products: [], packaging: [], answer: null };

                while (! catalog) {
                    try {
                        catalog = await store.load();
                    } catch (e) {
                        console.error('The catalogue could not be loaded.', e);
                        this.catalogProblem = 'The products could not be loaded. Trying again…';
                        await new Promise((resolve) => setTimeout(resolve, 4000));
                        if (! this.catalogPage.isConnected) return;
                    }
                }

                clearTimeout(waiting);
                this.catalogProblem = '';
                window.VellixCatalog?.index(catalog.products);
                window.VellixCatalog?.index(catalog.packaging);
                this.products = catalog.products;
                this.packagingProducts = catalog.packaging;
                if (catalog.answer) this.applyPageUpdates(catalog.answer);

                // A refresh must not cost the cashier a half-rung cart: put
                // back whatever this branch's terminal had, then keep mirroring
                // the cart.
                this.restoreDraft();
                this.trackDraft();
                this.openWaitingSale();
                // Sales still on this device have not reached the server's stock.
                window.VellixOutbox?.ready.then(() => this.reapplyPendingStock());

                // After the cart's own effects have seen the restored lines, so
                // they are not taken for items that were just rung up.
                await this.$nextTick();
                this.catalogReady = true;
                this.catalogWaiting = false;
                for (const scan of catalogScans.splice(0)) await scan();

                if (this.catalogKey) this.followUpdates(! catalog.answer);
            },

            // An item scanned in the moment before the products are there waits
            // its turn instead of being called unknown.
            waitsForCatalog(scan) {
                if (this.catalogReady !== false) return false;
                catalogScans.push(scan);
                this.catalogWaiting = true;

                return true;
            },

            // Every few seconds while the till is in use, less often while it
            // only stands there, at once when the cashier comes back to it, and
            // not at all while it is out of sight.
            followUpdates(now = false) {
                window.VellixPosFollowing?.abort();
                const following = window.VellixPosFollowing = new AbortController();
                const listen = { capture: true, signal: following.signal };
                let asked = now ? 0 : Date.now();
                let used = Date.now();
                let usedSince = true;
                let asking = false;
                let failed = 0;

                const ask = async (whole = false) => {
                    if (asking || document.hidden || navigator.onLine === false || ! this.canTakeUpdates()) return;
                    asking = true;
                    asked = Date.now();
                    const active = usedSince;
                    usedSince = false;
                    try {
                        const answer = await window.VellixPosCatalog.ask({ whole, active });
                        failed = 0;
                        // Not taken: the same question is asked again later.
                        if (this.canTakeUpdates() && ! following.signal.aborted) this.takeUpdates(answer);
                    } catch (e) {
                        // Offline, signed out, or the server is busy.
                        failed++;
                    } finally {
                        asking = false;
                    }
                };

                const tick = setInterval(() => {
                    // Left for another page (the panel swaps pages without a reload).
                    if (! this.catalogPage.isConnected) return following.abort();

                    const idle = Date.now() - used;
                    const wait = failed ? Math.min(60000, 5000 * 2 ** failed) : (idle > 600000 ? 30000 : 5000);
                    if (Date.now() - asked < wait) return;
                    // All of it again now and then, while nobody is in the middle of anything.
                    ask(idle > 5000 && ! this.cart.length && window.VellixPosCatalog.wantsWhole());
                }, 1000);
                following.signal.addEventListener('abort', () => clearInterval(tick));

                const use = () => {
                    const away = Date.now() - used > 5000;
                    used = Date.now();
                    usedSince = true;
                    if (away && Date.now() - asked > 5000) ask();
                };
                window.addEventListener('keydown', use, listen);
                window.addEventListener('pointerdown', use, listen);
                const back = () => { if (! document.hidden && Date.now() - asked > 500) ask(); };
                document.addEventListener('visibilitychange', back, listen);
                window.addEventListener('focus', back, { signal: following.signal });
                window.addEventListener('online', back, { signal: following.signal });
                // Between the server booking a sale made here and this till hearing
                // so, an update could count it twice or not at all.
                window.addEventListener('vellix-outbox:result', (event) => {
                    window.VellixPosCatalog.recheck((event.detail?.entry?.payload?.items ?? []).map((item) => item.product_id));
                }, { signal: following.signal });
                if (now) ask();
            },

            // A total being paid is not changed under the customer, and a sale
            // on its way to the server is about to change the stock itself.
            canTakeUpdates() {
                return ! this.checkoutOpen && ! this.submitting;
            },

            takeUpdates(answer) {
                const waiting = (window.VellixOutbox?.entries() ?? [])
                    .filter((entry) => entry.branch_id === this.selectedBranchId)
                    .flatMap((entry) => entry.payload?.items ?? []);
                window.VellixPosCatalog.take(answer);

                if (answer.products || answer.removed) this.applyCatalogChanges(answer, waiting);
                if (answer.deals) this.applyDeals(answer.deals);
                this.applyPageUpdates(answer);
            },

            applyCatalogChanges(changes, waiting = []) {
                const raw = Alpine.raw;
                window.VellixCatalog.index(changes.products);
                window.VellixCatalog.index(changes.packaging);

                if (changes.full) {
                    this.products = changes.products;
                    this.packagingProducts = changes.packaging;
                } else {
                    const before = { products: raw(this.products), packaging: raw(this.packagingProducts) };
                    const after = window.VellixPosCatalog.merge(before, changes, Alpine.reactive);
                    if (after.products !== before.products) this.products = after.products;
                    if (after.packaging !== before.packaging) this.packagingProducts = after.packaging;
                }

                const changed = new Set([...(changes.products ?? []), ...(changes.packaging ?? [])].map((product) => product.id));
                // What the server has not heard of yet is still off the shelf here.
                this.deductLines(waiting.filter((item) => changed.has(item.product_id)));
                this.refreshCartLines(changed);
            },

            // Lines already on the bill take the new price, limits and stock of
            // the lot they sell from, and the cashier is told. A price they typed
            // or a quotation agreed stays. A line on another lot than the next one
            // to sell is checked at payment (takeServerPrices()).
            refreshCartLines(changed) {
                const moved = [];

                for (const line of this.cart) {
                    if (! line.product_id || line.bundle_id || line.is_unlisted || line.quotation_item_id || ! changed.has(line.product_id)) continue;
                    const product = window.VellixCatalog.byId(this.products, line.product_id)
                        ?? window.VellixCatalog.byId(this.packagingProducts, line.product_id);
                    const lot = product?.front_lot;
                    const pooled = product?.is_batch_tracked === false;
                    if (! lot || (! pooled && lot.id !== line.batch_id)) continue;

                    const was = this.lineNet(line);
                    const price = Number(lot.sale_price) || 0;
                    Object.assign(line, {
                        batch_id: lot.id,
                        _base_price: price,
                        cost_price: lot.cost_price ?? null,
                        limit_price: lot.limit_price ?? null,
                        max_discount: lot.max_discount ?? null,
                        stock: Number(pooled ? product.quantity : lot.available_quantity) || 0,
                        _lot_number: lot.internal_batch_number,
                        _new_lot: !! lot.is_new,
                        _lot_avail: Number(lot.available_quantity) || 0,
                    });
                    if (! line.price_override) {
                        line.price = price;
                        this.followAutoDiscount(line, line, line);
                    }
                    const net = this.lineNet(line);
                    if (Math.abs(net - was) >= 0.005) moved.push('“' + line.name + '” ' + this.money(was) + ' → ' + this.money(net));
                }

                if (moved.length) {
                    new FilamentNotification()
                        .title('Prices updated')
                        .body(moved.slice(0, 3).join(', ') + (moved.length > 3 ? ' and ' + (moved.length - 3) + ' more' : '') + '. This sale was updated to match.')
                        .info()
                        .send();
                }
            },

            // Everything else the page was opened with.
            applyPageUpdates(answer) {
                if (answer.customers) {
                    const changed = new Map(answer.customers.rows.map((customer) => [customer.id, customer]));
                    const gone = new Set(answer.customers.removed);
                    const before = this.customers ?? [];
                    const same = (a, b) => a.business_name === b.business_name && a.phone === b.phone;
                    if (before.some((c) => gone.has(c.id) || (changed.has(c.id) && ! same(c, changed.get(c.id))))
                        || [...changed.keys()].some((id) => ! before.some((c) => c.id === id))) {
                        this.customers = [...before.filter((c) => ! gone.has(c.id) && ! changed.has(c.id)), ...changed.values()]
                            .sort((a, b) => String(a.business_name ?? '').localeCompare(String(b.business_name ?? '')));
                    }
                }

                if (answer.held) {
                    // Not under the hands of a cashier choosing from it.
                    if (this.heldOpen || this.kbHeldOpen || this.confirmResumeId || this.confirmDiscardId) window.VellixPosCatalog.forget('held_signature');
                    else this.heldSales = answer.held;
                }

                for (const [name, value] of Object.entries(answer.page ?? {})) {
                    if (JSON.stringify(this[name]) !== JSON.stringify(value)) this[name] = value;
                }
                if (answer.page && ! this.vouchersEnabled) this.appliedVoucher = null;
            },
