{{--
    The till's copy of the catalogue: window.VellixPosCatalog.

    A large shop's catalogue is tens of megabytes. Sent inside the page it made
    the terminal slow to open, again on every reload, and it was old from the
    moment it arrived. So the browser keeps it (IndexedDB, per workspace and
    branch) and the terminal asks the server only for what changed since
    (pos/updates, App\Services\Pos\TerminalChanges).

      load()     the catalogue to start with: the kept one brought up to date,
                 or, the first time on a device, all of it from the server
      ask()      what changed since the last answer that was taken
      take()     that answer is on screen now: keep it, and ask from there on
      merge()    puts changed products into a catalogue

    What is kept is what the server said, never what this till took off it for
    its own sales. Nothing here is needed to sell: when the browser will not
    keep it (private window, full disk), every page load fetches it again.

    Runs with the page rather than with the component, so the kept copy is
    being read while the rest of the page is still on its way.

    $catalogKey null (no branch chosen yet) loads nothing.
--}}
<script>
    window.VellixPosCatalog = ((CFG) => {
        const STORE = 'kept';
        // Kept catalogues beyond this many (other branches, other workspaces) are dropped, oldest first.
        const MAX_KEPT = 3;
        // Fetched whole again once this old or this patched, when the till is quiet: a net under the updates.
        const MAX_AGE = 12 * 60 * 60 * 1000;
        const MAX_LATER = 1500;

        // What the server is told this till has.
        let known = { ...CFG.start };
        // The products that changed since the whole catalogue was kept: id => { list, json } (json null = gone).
        let later = {};
        let keptAt = 0;
        let sinceKeptAt = 0;
        let saveTimer = null;
        // Products to be told about again whatever the server thinks this till has.
        const recheck = new Set();

        // ── keeping it ───────────────────────────────────────────────────
        let opening = null;
        const open = () => opening ??= new Promise((resolve, reject) => {
            const request = indexedDB.open('vellix-pos-catalog', 1);
            request.onupgradeneeded = () => request.result.createObjectStore(STORE);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
            request.onblocked = () => reject(new Error('blocked'));
        });
        const run = async (mode, work) => {
            const transaction = (await open()).transaction(STORE, mode);
            const result = work(transaction.objectStore(STORE));
            return new Promise((resolve, reject) => {
                transaction.oncomplete = () => resolve(result?.result);
                transaction.onerror = transaction.onabort = () => reject(transaction.error);
            });
        };
        const through = async (data, stream) => new Response(new Blob([data]).stream().pipeThrough(stream));
        const pack = async (text) => window.CompressionStream
            ? (await through(text, new CompressionStream('gzip'))).arrayBuffer()
            : text;
        const unpack = async (data) => typeof data === 'string'
            ? data
            : (await through(data, new DecompressionStream('gzip'))).text();

        const read = async () => {
            try {
                const [whole, since] = await Promise.all([
                    run('readonly', (store) => store.get('whole:' + CFG.key)),
                    run('readonly', (store) => store.get('since:' + CFG.key)),
                ]);
                // `since` belongs to the copy it was made for, and to no other.
                if (! whole || ! since || since.of !== whole.at) return null;

                return { whole, since, catalog: JSON.parse(await unpack(whole.data)) };
            } catch (e) {
                return null;
            }
        };

        const since = () => ({
            of: keptAt, later,
            cursor: known.cursor, catalog_signature: known.catalog_signature, seen: known.seen,
        });

        const keepWhole = async (text) => {
            const at = Date.now();
            keptAt = at;
            later = {};
            const mark = since();
            try {
                const data = await pack(text);
                const keys = await run('readonly', (store) => store.getAllKeys());
                const others = [];
                for (const key of keys.filter((key) => key.startsWith('whole:') && key !== 'whole:' + CFG.key)) {
                    others.push({ key: key.slice(6), at: (await run('readonly', (store) => store.get(key)))?.at ?? 0 });
                }
                others.sort((a, b) => b.at - a.at);
                await run('readwrite', (store) => {
                    for (const { key } of others.slice(MAX_KEPT - 1)) {
                        store.delete('whole:' + key);
                        store.delete('since:' + key);
                    }
                    store.put({ at, data }, 'whole:' + CFG.key);
                    store.put(mark, 'since:' + CFG.key);
                });
            } catch (e) {
                // Not kept: the next page load fetches it again.
            }
        };

        const keepLater = () => {
            clearTimeout(saveTimer);
            saveTimer = setTimeout(() => {
                run('readwrite', (store) => store.put(since(), 'since:' + CFG.key)).catch(() => {});
            }, 1500);
        };

        // ── asking ───────────────────────────────────────────────────────
        const token = () => {
            const cookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
            return cookie
                ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice(11)) }
                : { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' };
        };

        const ask = async ({ whole = false, active = false } = {}) => {
            // This page's own origin, whatever host the server thinks it has.
            const path = new URL(CFG.url, window.location.href).pathname;
            const again = [...recheck];
            const response = await fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...token() },
                body: JSON.stringify({ ...known, ...(whole ? { cursor: null } : {}), branch_id: CFG.branch, recheck: again, active }),
            });
            if (! response.ok) throw new Error('HTTP ' + response.status);

            const text = await response.text();

            return { ...JSON.parse(text), text, again };
        };

        const take = (answer) => {
            for (const id of answer.again) recheck.delete(id);
            const before = known;
            known = {
                cursor: answer.cursor,
                page_cursor: answer.cursor,
                catalog_signature: answer.catalog_signature,
                seen: answer.seen,
                deals_version: answer.deals_version,
                customers_seen: answer.customers_seen,
                held_signature: answer.held_signature,
                page_signature: answer.page_signature,
                page_hash: answer.page_hash ?? before.page_hash,
            };

            if (answer.full) {
                keepWhole(answer.text);

                return;
            }
            for (const list of ['products', 'packaging']) {
                for (const row of answer[list] ?? []) later[row.id] = { list, json: JSON.stringify(row) };
            }
            for (const id of answer.removed ?? []) later[id] = { list: null, json: null };

            if (answer.products || answer.removed?.length || Date.now() - sinceKeptAt > 60000) {
                sinceKeptAt = Date.now();
                keepLater();
            }
        };

        // ── putting changes in ───────────────────────────────────────────
        const collator = new Intl.Collator(undefined, { sensitivity: 'base' });
        // The order the server sends them in: the grid has what is in stock first.
        const order = {
            products: (a, b) => (Number(b.quantity) > 0) - (Number(a.quantity) > 0) || collator.compare(a.name ?? '', b.name ?? ''),
            packaging: (a, b) => collator.compare(a.sub_category ?? '', b.sub_category ?? '') || collator.compare(a.name ?? '', b.name ?? ''),
        };
        const insert = (list, product, compare) => {
            let low = 0, high = list.length;
            while (low < high) {
                const middle = (low + high) >> 1;
                if (compare(list[middle], product) <= 0) low = middle + 1; else high = middle;
            }
            list.splice(low, 0, product);
        };
        const copy = (target, row) => {
            for (const key in row) {
                const value = row[key];
                if (value !== null && typeof value === 'object'
                    ? JSON.stringify(target[key]) !== JSON.stringify(value)
                    : target[key] !== value) target[key] = value;
            }
        };

        // Changed products keep their object, so whatever on screen points at one
        // follows it; `live` gives the object to write through (Alpine's proxy).
        // A list comes back as a new array when something joined, left or moved
        // in it, or is found by other words than before (VellixCatalog.plain()).
        const FOUND_BY = ['name', 'sku', 'barcode', 'department', 'main_category', 'main_category_id', 'sub_category'];
        const merge = (catalog, changes, live = (product) => product) => {
            const where = new Map();
            for (const list of ['products', 'packaging']) {
                for (const product of catalog[list]) where.set(product.id, { list, product });
            }

            const out = { products: new Set(), packaging: new Set() };
            const add = { products: [], packaging: [] };
            const reworded = new Set();
            for (const id of changes.removed ?? []) {
                const found = where.get(id);
                if (found) out[found.list].add(found.product);
            }
            for (const list of ['products', 'packaging']) {
                for (const row of changes[list] ?? []) {
                    const found = where.get(row.id);
                    if (! found) {
                        add[list].push(row);
                        continue;
                    }
                    const moves = found.list !== list || (list === 'products' && Number(row.quantity) > 0 && ! (Number(found.product.quantity) > 0));
                    if (FOUND_BY.some((key) => found.product[key] !== row[key])) reworded.add(found.list);
                    copy(live(found.product), row);
                    if (moves) {
                        out[found.list].add(found.product);
                        add[list].push(found.product);
                    }
                }
            }

            const result = {};
            for (const list of ['products', 'packaging']) {
                result[list] = catalog[list];
                if (! out[list].size && ! add[list].length && ! reworded.has(list)) continue;

                result[list] = catalog[list].filter((product) => ! out[list].has(product));
                for (const product of add[list]) insert(result[list], product, order[list]);
            }

            return result;
        };

        // ── loading ──────────────────────────────────────────────────────
        const reading = CFG.key ? read() : Promise.resolve(null);

        const load = async () => {
            const kept = await reading;

            if (! kept) {
                const answer = await ask();
                take(answer);

                return { products: answer.products, packaging: answer.packaging, answer };
            }

            keptAt = kept.whole.at;
            later = kept.since.later;
            Object.assign(known, { cursor: kept.since.cursor, catalog_signature: kept.since.catalog_signature, seen: kept.since.seen });

            const changes = { products: [], packaging: [], removed: [] };
            for (const [id, { list, json }] of Object.entries(later)) {
                if (list) changes[list].push(JSON.parse(json)); else changes.removed.push(Number(id));
            }
            let catalog = merge(kept.catalog, changes);

            // Today's prices before the first sale, but a slow or missing
            // connection does not keep the till shut: the kept copy opens, and
            // the question is asked again as soon as it is running.
            const answer = await Promise.race([
                ask().catch(() => null),
                new Promise((resolve) => setTimeout(() => resolve(null), 4000)),
            ]);
            if (answer) {
                take(answer);
                catalog = answer.full ? answer : merge(catalog, answer);
                if (answer.deals) {
                    const deals = new Map();
                    for (const { products, ...deal } of answer.deals) for (const id of products) deals.set(id, deal);
                    for (const list of [catalog.products, catalog.packaging]) {
                        for (const product of list) product.deal = deals.get(product.id) ?? null;
                    }
                }
            }

            return { products: catalog.products, packaging: catalog.packaging, answer };
        };

        return {
            load, ask, take, merge,
            wantsWhole: () => keptAt > 0 && (Date.now() - keptAt > MAX_AGE || Object.keys(later).length > MAX_LATER),
            forget: (name) => { known[name] = null; },
            recheck: (ids) => { for (const id of ids) if (id) recheck.add(id); },
        };
    })({
        key: @js($catalogKey),
        branch: @js($selectedBranchId),
        url: @js(route('pos.updates')),
        start: @js($updates ?? (object) []),
    });
</script>
