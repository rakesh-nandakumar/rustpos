{{--
    The till's outbox: instant sales waiting on this device to reach the server.
    Rendered into every tenant page for users who can sell (TenantPanelProvider),
    exactly like draft-storage-script, because a sale rung up on the POS has to
    keep syncing — and be visible, printable and backed up — on whatever page
    the cashier is on next.

    WHY THIS EXISTS
    A cashier who has taken the money must not wait for the network. The POS
    completes an eligible sale on the spot, keeps it here, and this script sends
    it to the server in the background (POST pos/sales), again and again until
    the server says it holds it. Nothing is dropped until then.

    WHAT KEEPS A SALE SAFE
      - Storage is IndexedDB, written with `durability: 'strict'` and only
        reported saved when the transaction COMMITS (oncomplete, never the
        request's onsuccess). Opening it is retried whenever a sale needs it.
        If this browser will not open it at all (a damaged profile, a full or
        locked disk), sales are kept in localStorage instead and the pending
        list says so: a cashier who has taken the money must still be able to
        finish the sale. They move into IndexedDB as soon as it opens. Only
        when neither store works is available() false, and the terminal then
        tells the cashier exactly why the sale has to wait for the server.
      - Persistent storage is requested so the browser does not evict it.
      - The server stores a sale before it posts it, and posting is idempotent
        on the sale id (a ULID made here), so retrying a dropped connection,
        two tabs flushing at once, or importing a backup can never create a
        second invoice.
      - A sale leaves this device only on a 200 with `stored: true` and a final
        status (posted / resolved / needs_review / voided). 401, 403, 419, 422,
        5xx and "no answer" all keep it.
      - Closing the tab, reloading, signing out and closing the till are all
        held up while anything is here, with the reason.
      - Every sale can be printed again, saved as a PDF from the print dialog,
        or downloaded as a JSON backup and loaded back on another PC.
      - Once a sale has been saved to a file (PDF or backup) the cashier may
        delete it from this device, after confirming. That is the only way a
        sale leaves here without the server holding it.

    window.VellixOutbox
      ready                       Promise — resolves once storage is open and the list is loaded
      connect()                   Promise — (re)opens storage; resolves 'idb' | 'basic' | null
      available()                 true when sales can be kept here (either store)
      mode()                      'idb' | 'basic' | null
      problem()                   why sales are not kept the proper way, for the cashier ('' when fine)
      count()                     sales waiting for this user (synchronous)
      entries()                   those sales, oldest first
      otherCount()                waiting sales that belong to another user on this device
      health()                    'ok' | 'offline' | 'auth'
      persisted()                 true | false | null (browser protection of the data)
      enqueue(entry)              Promise<entry|null> — commits; allocates the receipt number (T<till><yymm><nnnnn>)
      seedSequence(map)           carry a till's receipt numbering on from the server's highest
      send(uuid)                  Promise — one attempt now; result arrives as an event
      flush(opts)                 Promise — one pass over everything waiting
      remove(uuid)                Promise
      ulid()                      a new sale id
      renderReceipt(entry)        the provisional 80mm receipt, as HTML
      print(html, paper)          print one sheet as a document of its own
      printAll()                  every waiting sale on one printout, through the print dialog
      savePdf()                   every waiting sale as a PDF file, downloaded at once (no dialog; works offline)
      exportJson() / importJson(file)
      openModal(reason)           show the list (reason: 'info' | 'logout' | 'till')

    Events (on window)
      vellix-outbox:changed       the list or the health changed
      vellix-outbox:result        { uuid, entry, response } — the server answered for a sale
      vellix-outbox:open          asks the modal to open ({ reason })
--}}
@php
    $outboxUser = \Illuminate\Support\Facades\Auth::user();
    $invoiceNote = app(\App\Services\CurrentContext::class)->tenant()?->settingsRow?->invoice_note;
    $invoiceTemplate = app(\App\Services\CurrentContext::class)->tenant()?->settingsRow?->invoice_template ?? 'default';
    $employeeCommissionEnabled = app(\App\Services\PosSettings::class)->employeeCommissionEnabled();
    $showDiscountDetails = app(\App\Services\CurrentContext::class)->tenant()?->settingsRow?->pos_show_discount_details ?? false;
@endphp

<script>
    window.VellixOutbox = (() => {
        // What a receipt's barcode carries: the bill or invoice number without its
        // T or I, digits only, since a letter makes it far harder to scan. A scan is
        // read back into the number by App\Support\Invoice\InvoiceCode.
        const barcodeDigits = (number) => { const m = /^[TI](\d+)$/i.exec(String(number ?? '').trim()); return m ? m[1] : String(number ?? '').trim(); };

        // invoice-barcode:start
        // The receipt's barcode, drawn here so it prints with no network: the same
        // markup as App\Support\Invoice\InvoiceBarcode (tests/JavaScript/invoice-barcode.test.mjs).
        // Code 128, set C for digits, 0.375 mm (3 thermal dots) a module, quiet zones.
        const invoiceBarcode = (number) => {
            const code = barcodeDigits(number);
            if (code === '') return '';
            const P = @js(\App\Support\Invoice\InvoiceBarcode::PATTERNS);
            const values = [];
            if (/^\d{2,}$/.test(code)) {
                values.push(105);
                const even = code.length - code.length % 2;
                for (let i = 0; i < even; i += 2) values.push(Number(code.slice(i, i + 2)));
                if (even < code.length) values.push(100, code.charCodeAt(even) - 32);
            } else {
                values.push(104);
                for (const ch of code) { const o = ch.charCodeAt(0); values.push(o >= 32 && o <= 126 ? o - 32 : 0); }
            }
            let sum = values[0];
            for (let i = 1; i < values.length; i++) sum += i * values[i];
            values.push(sum % 103, 106);
            let x = 10, rects = '';
            for (const v of values) {
                let bar = true;
                for (const w of P[v]) {
                    if (bar) rects += '<rect x="' + x + '" y="0" width="' + w + '" height="1"/>';
                    x += Number(w); bar = !bar;
                }
            }
            const modules = x + 10;
            const mm = String(Number((modules * 0.375).toFixed(3)));
            const label = code.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c]);
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + modules + ' 1" preserveAspectRatio="none"'
                + ' shape-rendering="crispEdges" fill="#000" role="img" aria-label="' + label + '"'
                + ' style="display:inline-block;vertical-align:top;background:#fff;width:' + mm + 'mm;max-width:100%;height:8mm;">'
                + rects + '</svg>';
        };
        // invoice-barcode:end

        const CFG = {
            owner: @js(\App\Support\DraftKey::outbox()),
            tenant: @js(app(\App\Services\CurrentContext::class)->tenantId() ?? 0),
            user: @js($outboxUser?->id ?? 0),
            syncUrl: @js(route('pos.sales.sync')),
            css: @js(\App\Support\Invoice\ProvisionalReceipt::css()),
            invoiceNote: @js($invoiceNote),
            invoiceTemplate: @js($invoiceTemplate),
            employeeCommissionEnabled: @js($employeeCommissionEnabled),
            showDiscountDetails: @js($showDiscountDetails),
        };

        // The path only, resolved against the page the cashier is on. The
        // server builds the URL from its configured host and scheme, which
        // behind a proxy (or after an http/https mix-up) can differ from the
        // origin the browser actually loaded — and a background POST to
        // another origin is blocked, so sales would queue up and never send.
        // Path-based and subdomain tenancy both put the tenant in a place the
        // current origin already carries.
        const SYNC_URL = (() => {
            try {
                const u = new URL(CFG.syncUrl, window.location.href);

                return u.pathname + u.search;
            } catch (e) {
                return CFG.syncUrl;
            }
        })();

        const DB_NAME = 'vellix-pos';
        const DB_VERSION = 1;
        const RETRY_MS = 15000;
        // A sale still only on this device after this long gets a nudge to save a backup.
        const BACKUP_NUDGE_MS = 10 * 60 * 1000;
        const FINAL = ['posted', 'resolved', 'needs_review', 'voided'];

        // Where sales are kept: 'idb' (IndexedDB, the proper store), 'basic'
        // (localStorage, only while IndexedDB will not open in this browser),
        // or null (neither works, so sales have to wait for the server).
        let mode = null;
        let persisted = null;
        let lowSpace = false;
        let storageError = null;
        let health = 'ok';
        let entries = [];
        let others = 0;
        let flushing = false;
        let allowUnload = false;
        const inflight = new Map();

        const bc = 'BroadcastChannel' in window ? new BroadcastChannel('vellix-outbox') : null;

        // ── helpers ────────────────────────────────────────────────────────
        const dispatch = (name, detail) => window.dispatchEvent(new CustomEvent(name, { detail }));
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const num = (v) => Number(v) || 0;
        // The printed date and time on a receipt: "01/12/2026 16:35" — 24-hour,
        // no AM/PM, whatever the browser's locale — exactly as the server's
        // invoice layouts print it (InvoiceDocument: 'd/m/Y H:i').
        const receiptDate = (d) => {
            if (! (d instanceof Date) || isNaN(d)) return '';
            const two = (n) => String(n).padStart(2, '0');

            return two(d.getDate()) + '/' + two(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
        };
        const fixed = (v) => num(v).toFixed(2);
        const qty = (v) => { const n = num(v); return Number.isInteger(n) ? String(n) : String(+n.toFixed(3)); };

        const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        const ulid = () => {
            let t = Date.now();
            let time = '';
            for (let i = 0; i < 10; i++) { time = CROCKFORD[t % 32] + time; t = Math.floor(t / 32); }
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            let rand = '';
            for (let i = 0; i < 16; i++) rand += CROCKFORD[bytes[i] % 32];
            return time + rand;
        };

        const readCookie = (name) => {
            const m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[-.]/g, '\\$&') + '=([^;]*)'));
            return m ? decodeURIComponent(m[1]) : null;
        };

        const when = (iso) => {
            const d = new Date(iso);
            return isNaN(d) ? '' : d.toLocaleString([], { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
        };

        // ── IndexedDB ──────────────────────────────────────────────────────
        let dbPromise = null;

        const openDb = () => {
            if (dbPromise) return dbPromise;

            dbPromise = new Promise((resolve, reject) => {
                if (! ('indexedDB' in window)) return reject(new Error('IndexedDB is not available in this browser.'));

                let req;
                try { req = indexedDB.open(DB_NAME, DB_VERSION); } catch (e) { return reject(e); }

                // An open that never answers must not hold a sale up: give up
                // (basic storage takes over), and close the store if it opens late.
                let late = false;
                const timer = setTimeout(() => { late = true; reject(new Error('The sales store did not open in time.')); }, 4000);

                req.onupgradeneeded = () => {
                    const db = req.result;
                    if (! db.objectStoreNames.contains('outbox')) {
                        const store = db.createObjectStore('outbox', { keyPath: 'uuid' });
                        store.createIndex('owner', 'owner');
                        store.createIndex('tenant', 'tenant');
                        store.createIndex('sold_at', 'sold_at');
                    }
                    if (! db.objectStoreNames.contains('meta')) db.createObjectStore('meta', { keyPath: 'key' });
                };
                req.onsuccess = () => {
                    clearTimeout(timer);
                    const db = req.result;
                    if (late) { db.close(); return; }
                    // Another tab is upgrading the schema: step aside rather than block it.
                    db.onversionchange = () => { db.close(); dbPromise = null; };
                    resolve(db);
                };
                req.onerror = () => { clearTimeout(timer); reject(req.error || new Error('Could not open the sales store.')); };
                req.onblocked = () => { clearTimeout(timer); reject(new Error('The sales store is blocked by another tab.')); };
            });

            // A failed open can be tried again; the rejection still reaches the caller.
            dbPromise.catch(() => { dbPromise = null; });

            return dbPromise;
        };

        /**
         * Runs `work(transaction)` and resolves with whatever its returned
         * getter yields — but only after the transaction has COMMITTED. A
         * request's onsuccess only means it was queued; oncomplete means it is
         * on disk (durability: 'strict' asks the browser to flush first).
         */
        const tx = (stores, mode, work) => openDb().then((db) => new Promise((resolve, reject) => {
            let t;
            try {
                t = mode === 'readwrite'
                    ? db.transaction(stores, mode, { durability: 'strict' })
                    : db.transaction(stores, mode);
            } catch (e) {
                try { t = db.transaction(stores, mode); } catch (e2) { return reject(e2); }
            }

            let getResult = null;
            t.oncomplete = () => resolve(typeof getResult === 'function' ? getResult() : getResult);
            t.onerror = () => reject(t.error);
            t.onabort = () => reject(t.error || new Error('The sales store refused the write.'));

            try {
                getResult = work(t);
            } catch (e) {
                try { t.abort(); } catch (_) {}
                reject(e);
            }
        }));

        // ── basic storage (the fallback) ───────────────────────────────────
        // Used only when IndexedDB will not open in this browser (a damaged
        // profile, a full or locked disk, a locked-down machine). A sale kept
        // here is far better than a sale the cashier cannot ring up at all.
        // The pending list says when it is in use, and as soon as IndexedDB
        // opens the sales are moved across.
        const LS_KEY = 'vellix.outbox.v1.t' + CFG.tenant;

        const lsUsable = () => {
            try {
                localStorage.setItem(LS_KEY + '.probe', '1');
                localStorage.removeItem(LS_KEY + '.probe');
                return true;
            } catch (e) {
                return false;
            }
        };

        const lsRead = () => {
            const raw = localStorage.getItem(LS_KEY);
            const data = raw ? JSON.parse(raw) : null;
            return { entries: (data && data.entries) || {}, seq: (data && data.seq) || {} };
        };

        const lsWrite = (data) => localStorage.setItem(LS_KEY, JSON.stringify(data));

        const lsRows = () => {
            try { return Object.values(lsRead().entries); } catch (e) { return []; }
        };

        // The OFF-… numbers come from whichever store keeps the sale, so the
        // highest number handed out today is also noted here: switching store
        // mid-day must not print the same reference on two receipts.
        const seqFloor = (key) => { try { return Number(localStorage.getItem('vellix.outbox.' + key)) || 0; } catch (e) { return 0; } };
        const seqSeen = (key, n) => { try { if (n > seqFloor(key)) localStorage.setItem('vellix.outbox.' + key, String(n)); } catch (e) {} };

        // The highest receipt numbers the server has already seen for this
        // till ({ 'T32611': 41 }), so numbering carries on from there.
        const seedSequence = (map) => {
            Object.entries(map || {}).forEach(([prefix, n]) => {
                const m = /^(.+)(\d{4})$/.exec(prefix);
                if (m && Number(n) > 0) seqSeen('seq:' + m[1] + ':' + m[2], Number(n));
            });
        };

        const reload = async () => {
            let rows = [];

            if (mode === 'idb') {
                rows = await tx(['outbox'], 'readonly', (t) => {
                    const r = t.objectStore('outbox').index('tenant').getAll(IDBKeyRange.only(CFG.tenant));
                    return () => r.result;
                });
            }

            // Anything still in basic storage (kept while IndexedDB was down).
            const held = new Set(rows.map((r) => r.uuid));
            rows = rows.concat(lsRows().filter((r) => r.tenant === CFG.tenant && ! held.has(r.uuid)));

            entries = rows.filter((r) => r.owner === CFG.owner).sort((a, b) => (a.sold_at < b.sold_at ? -1 : a.sold_at > b.sold_at ? 1 : 0));
            others = rows.length - entries.length;
        };

        // Sales kept in basic storage move into IndexedDB once it opens. They
        // leave basic storage only after IndexedDB has committed them.
        const adoptBasic = async () => {
            const rows = lsRows();
            if (! rows.length) return;

            await tx(['outbox'], 'readwrite', (t) => {
                const store = t.objectStore('outbox');
                rows.forEach((r) => store.put(Object.assign({}, r, { store: 'idb' })));
                return null;
            });

            try {
                const data = lsRead();
                rows.forEach((r) => { delete data.entries[r.uuid]; });
                lsWrite(data);
            } catch (e) {}
        };

        /**
         * Opens somewhere to keep sales: IndexedDB, or basic storage if it will
         * not open. Tried at start-up and again whenever a sale needs it, so a
         * failure while the page loaded (another tab upgrading, a busy disk)
         * does not leave the whole shift unable to sell offline.
         */
        let connecting = null;

        const connect = () => {
            if (mode === 'idb') return Promise.resolve(mode);
            if (connecting) return connecting;

            connecting = (async () => {
                const before = mode;

                try {
                    await openDb();
                    mode = 'idb';
                    storageError = null;
                    try { await adoptBasic(); } catch (e) { console.error('Could not move sales out of basic storage yet.', e); }
                } catch (e) {
                    storageError = e && e.message ? e.message : String(e);
                    mode = lsUsable() ? 'basic' : null;
                    if (mode !== before || before === null) {
                        console.warn(mode
                            ? 'IndexedDB will not open in this browser, so sales are kept in basic storage.'
                            : 'This browser cannot keep sales at all, so checkout has to wait for the server.', e);
                    }
                }

                if (mode !== before) {
                    try { await reload(); } catch (e) { console.error('Could not read waiting sales.', e); }
                    changed(false);
                }

                return mode;
            })().finally(() => { connecting = null; });

            return connecting;
        };

        // Announce a change here and to the other tabs (IndexedDB raises no event of its own).
        const changed = (broadcast = true) => {
            dispatch('vellix-outbox:changed');
            if (broadcast && bc) { try { bc.postMessage('changed'); } catch (_) {} }
        };

        if (bc) {
            bc.onmessage = () => { reload().then(() => changed(false)).catch(() => {}); };
        }

        const setHealth = (next) => {
            if (health === next) return;
            health = next;
            changed(false);
        };

        // ── writes ─────────────────────────────────────────────────────────
        const terminalId = () => {
            try {
                let id = localStorage.getItem('pos.terminalId');
                if (! id) { id = 'T' + Math.random().toString(36).slice(2, 10); localStorage.setItem('pos.terminalId', id); }
                return id;
            } catch (e) { return 'T0'; }
        };

        const yymm = (d = new Date()) => String(d.getFullYear()).slice(2) + String(d.getMonth() + 1).padStart(2, '0');

        /**
         * Keeps a sale. The OFF-… reference is allocated in the SAME transaction
         * as the sale, so a crash can never leave a reference without its sale
         * or hand the same reference out twice. Resolves the saved entry, or
         * null when it could not be committed.
         */
        const enqueue = async (entry) => {
            // Nowhere to keep it yet: try once more. Already on basic storage:
            // try for IndexedDB in the background, but keep this sale now.
            if (mode === null) await connect();
            else if (mode === 'basic') connect();
            if (! mode) return null;

            // Plain data only. The terminal hands over pieces of its Alpine
            // state (the cart, the letterhead), which are reactive Proxies —
            // and IndexedDB's structured clone refuses a Proxy outright
            // (DataCloneError), which would make every commit fail and every
            // sale quietly fall back to waiting for the server. JSON strips
            // them (and anything not storable) so the outbox works whatever it
            // is given.
            let plain;
            try {
                plain = JSON.parse(JSON.stringify(entry));
            } catch (e) {
                storageError = 'The sale could not be prepared for storage: ' + (e && e.message ? e.message : e);
                console.error('Could not prepare the sale for storage.', e);

                return null;
            }

            const base = Object.assign({}, plain, {
                uuid: String(entry.uuid || ulid()).toUpperCase(),
                owner: CFG.owner,
                tenant: CFG.tenant,
                user: CFG.user,
                sold_at: entry.sold_at || new Date().toISOString(),
                created_ms: Date.now(),
                attempts: 0,
                last_error: null,
                state: 'pending',
                // Saved to a file on THIS device: a loaded backup starts over.
                saved_at: null,
            });

            // The receipt number: this till's own, T<till><yymm><nnnnn>, counted
            // per till per month (seeded from the server's highest — see
            // seedSequence — so another PC taking the till over carries on).
            const term = base.till_id ? 'T' + base.till_id : terminalId().slice(0, 5).toUpperCase();
            const month = yymm();
            const key = 'seq:' + term + ':' + month;
            const ref = (n) => base.reference || (term + month + String(n).padStart(5, '0'));

            // A sale that already has its number (loaded from a backup) keeps
            // it and takes no new one — but this till's numbering moves past
            // it, so a new sale here can never be printed with the same number.
            if (base.reference) {
                const m = /^(.+)(\d{4})(\d{5})$/.exec(base.reference);
                if (m) seqSeen('seq:' + m[1] + ':' + m[2], Number(m[3]));
            }

            let saved = null;

            if (mode === 'idb') {
                try {
                    saved = await tx(['outbox', 'meta'], 'readwrite', (t) => {
                        const meta = t.objectStore('meta');
                        const outbox = t.objectStore('outbox');
                        let out = null;

                        const existing = outbox.get(base.uuid);
                        existing.onsuccess = () => {
                            if (existing.result) {
                                out = existing.result;
                                return;
                            }
                            if (base.reference) {
                                out = Object.assign({}, base, { store: 'idb' });
                                outbox.add(out);
                                return;
                            }
                            const get = meta.get(key);
                            get.onsuccess = () => {
                                const n = Math.max(get.result ? get.result.n : 0, seqFloor(key)) + 1;
                                meta.put({ key, n });
                                out = Object.assign({}, base, { store: 'idb', reference: ref(n) });
                                outbox.add(out);
                                seqSeen(key, n);
                            };
                        };

                        return () => out;
                    });
                } catch (e) {
                    storageError = e && e.message ? e.message : String(e);
                    console.error('IndexedDB refused the sale; trying basic storage.', e);
                }
            }

            // IndexedDB is not open, or refused this one write (a full disk,
            // a fault): keep the sale in basic storage rather than lose it.
            if (! saved) {
                try {
                    const data = lsRead();
                    let n = null;
                    if (data.entries[base.uuid]) {
                        saved = data.entries[base.uuid];
                    } else if (base.reference) {
                        saved = Object.assign({}, base, { store: 'basic' });
                    } else {
                        n = Math.max(data.seq[key] || 0, seqFloor(key)) + 1;
                        data.seq[key] = n;
                        saved = Object.assign({}, base, { store: 'basic', reference: ref(n) });
                    }
                    data.entries[saved.uuid] = saved;
                    lsWrite(data);
                    if (n !== null) seqSeen(key, n);
                } catch (e) {
                    saved = null;
                    storageError = e && e.message ? e.message : String(e);
                    console.error('Could not keep the sale on this device.', e);

                    return null;
                }
            }

            entries = entries.filter((e) => e.uuid !== saved.uuid).concat(saved).sort((a, b) => (a.sold_at < b.sold_at ? -1 : 1));
            changed();

            return saved;
        };

        // Basic storage: change or drop one sale, read-modify-write.
        const lsChange = (uuid, fn) => {
            const data = lsRead();
            if (! data.entries[uuid]) return null;
            const out = fn(data.entries[uuid]);
            if (out) data.entries[uuid] = out; else delete data.entries[uuid];
            lsWrite(data);
            return out;
        };

        const update = async (uuid, patch) => {
            try {
                const current = entries.find((e) => e.uuid === uuid);
                const saved = (current && current.store === 'basic') || mode !== 'idb'
                    ? lsChange(uuid, (row) => Object.assign({}, row, patch))
                    : await tx(['outbox'], 'readwrite', (t) => {
                        const store = t.objectStore('outbox');
                        let out = null;
                        const get = store.get(uuid);
                        get.onsuccess = () => {
                            if (! get.result) return;
                            out = Object.assign({}, get.result, patch);
                            store.put(out);
                        };
                        return () => out;
                    });

                if (saved) {
                    entries = entries.map((e) => (e.uuid === uuid ? saved : e));
                    changed();
                }

                return saved;
            } catch (e) {
                console.error('Could not update a waiting sale.', e);

                return null;
            }
        };

        const remove = async (uuid) => {
            try {
                // From wherever it is: a sale moved out of basic storage may
                // still have a copy there if that clean-up was interrupted.
                if (mode === 'idb') {
                    await tx(['outbox'], 'readwrite', (t) => { t.objectStore('outbox').delete(uuid); return null; });
                }
                try { lsChange(uuid, () => null); } catch (e) {}
                entries = entries.filter((e) => e.uuid !== uuid);
                changed();

                return true;
            } catch (e) {
                console.error('Could not remove a sale from this device.', e);

                return false;
            }
        };

        // ── sending ────────────────────────────────────────────────────────
        const headers = () => {
            const h = { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            // The cookie is refreshed on every response, so it is fresher than the page's meta tag.
            const xsrf = readCookie('XSRF-TOKEN');
            if (xsrf) h['X-XSRF-TOKEN'] = xsrf;
            else { const m = document.querySelector('meta[name="csrf-token"]'); if (m) h['X-CSRF-TOKEN'] = m.content; }
            return h;
        };

        const fail = (entry, state, message) => update(entry.uuid, {
            state,
            last_error: message,
            attempts: (entry.attempts || 0) + 1,
            last_attempt_ms: Date.now(),
        });

        // Why the server refused a sale, in its own words when it sends any,
        // and otherwise what the status code means.
        const reasonFor = async (res, fallback) => {
            let said = '';
            try { const body = await res.json(); said = String((body && body.message) || '').trim(); } catch (_) {}
            if (said && said !== 'Server Error') return said;

            return {
                404: 'The server address for sending sales was not found.',
                413: 'This sale is too large for the server to accept.',
                429: 'The server is receiving too many requests.',
                502: 'The server is not responding.',
                503: 'The server is down for maintenance or overloaded.',
                504: 'The server took too long to answer.',
            }[res.status] || fallback;
        };

        const attempt = async (entry) => {
            let res;

            try {
                res = await fetch(SYNC_URL, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: headers(),
                    body: JSON.stringify({
                        sale_id: entry.uuid,
                        reference: entry.reference,
                        branch_id: entry.branch_id,
                        till_id: entry.till_id,
                        pos_session_id: entry.pos_session_id,
                        sold_at: entry.sold_at,
                        expected_total: entry.expected_total,
                        payload: entry.payload,
                        snapshot: entry.snapshot,
                    }),
                });
            } catch (e) {
                await fail(entry, 'pending', 'No connection to the server.');
                setHealth('offline');

                return 'network';
            }

            if (res.status === 401 || res.status === 419) {
                await fail(entry, 'auth', 'You were signed out. Sign in again to send this sale.');
                setHealth('auth');

                return 'auth';
            }

            if (res.status === 403 || res.status === 422) {
                await fail(entry, 'stuck', await reasonFor(res, res.status === 403 ? 'This account is not allowed to send this sale.' : 'The server could not accept this sale.'));

                return 'stuck';
            }

            if (! res.ok) {
                const reason = await reasonFor(res, 'The server had a problem.');
                await fail(entry, 'pending', reason + ' (error ' + res.status + ', trying again)');
                setHealth('offline');

                return 'network';
            }

            let data = null;
            try { data = await res.json(); } catch (_) {}

            if (data && data.stored === true && FINAL.includes(data.status)) {
                await remove(entry.uuid);
                setHealth('ok');
                dispatch('vellix-outbox:result', { uuid: entry.uuid, entry, response: data });

                return 'done';
            }

            if (data && data.stored === true) {
                // Still being posted on the server: ask again shortly.
                await update(entry.uuid, { state: 'pending', last_error: null, last_attempt_ms: Date.now() });
                setHealth('ok');

                return 'kept';
            }

            await fail(entry, 'pending', 'The server gave an unexpected reply. Trying again.');

            return 'network';
        };

        /** One attempt for one sale; concurrent callers share it. */
        const send = (uuid) => {
            const key = String(uuid).toUpperCase();
            if (inflight.has(key)) return inflight.get(key);

            const entry = entries.find((e) => e.uuid === key);
            if (! entry) return Promise.resolve('gone');

            const p = attempt(entry).finally(() => inflight.delete(key));
            inflight.set(key, p);

            return p;
        };

        const flush = async ({ force = false } = {}) => {
            if (flushing || ! entries.length) return;

            const run = async () => {
                flushing = true;

                try {
                    for (const entry of entries.slice()) {
                        if (entry.state === 'stuck' && ! force) continue;

                        const outcome = await send(entry.uuid);

                        // Signed out or offline: the rest would fail the same way.
                        if (outcome === 'auth' || outcome === 'network') break;
                    }
                } finally {
                    flushing = false;
                }
            };

            // One tab at a time; the sale id makes an overlap harmless anyway.
            if (navigator.locks) {
                await navigator.locks.request('vellix-outbox-flush', { ifAvailable: true }, async (lock) => { if (lock) await run(); });
            } else {
                await run();
            }
        };

        // ── provisional receipt ────────────────────────────────────────────
        // `withStyle` bundles the 80mm stylesheet in, so the HTML is complete
        // wherever it lands: the POS modal's preview, or an isolated print frame.
        const renderReceipt = (entry, withStyle = true) => {
            const template = CFG.invoiceTemplate || 'default';
            
            // Render based on template
            if (template === 'template2') {
                return renderReceiptTemplate2(entry, withStyle);
            } else if (template === 'template3') {
                return renderReceiptTemplate3(entry, withStyle);
            } else {
                return renderReceiptDefault(entry, withStyle);
            }
        };

        const renderReceiptDefault = (entry, withStyle = true) => {
            const s = entry.snapshot || {};
            const b = s.business || {};
            const cur = b.currency || 'Rs.';
            const row = (label, value, cls = '') => '<div class="kv ' + cls + '"><span>' + esc(label) + '</span><span>' + esc(value) + '</span></div>';
            const sold = entry.sold_at ? new Date(entry.sold_at) : new Date();
            const dateText = receiptDate(sold);

            let html = '<div class="inv-80">';

            if (b.logo) html += '<img class="logo" src="' + esc(b.logo) + '" alt="" />';
            html += '<p class="c shop">' + esc(b.name || '') + '</p>';
            if (b.description) html += '<p class="c tagline">' + esc(b.description) + '</p>';
            if (b.address) html += '<p class="c small">' + esc(b.address) + '</p>';
            if (b.branch_address) html += '<p class="c small">' + esc(b.branch_address) + '</p>';
            (b.contacts || []).forEach((c) => { html += '<p class="c small">' + esc(c.label) + ': ' + esc(c.value) + '</p>'; });
            (b.registration || []).forEach((c) => { html += '<p class="c small">' + esc(c.label) + ': ' + esc(c.value) + '</p>'; });

            html += '<div class="rule-solid"></div><p class="c b">SALES RECEIPT</p><div class="rule"></div>';
            html += row('Receipt No', entry.reference || '', 'small b');
            if (entry.till_name) html += row('Till', entry.till_name, 'small');
            else if (entry.till_id) html += row('Till', 'T' + entry.till_id, 'small');
            if (CFG.employeeCommissionEnabled && s.employees && s.employees.length > 0) {
                const employeeNames = s.employees.map(e => e.name || e.id).join(', ');
                html += row('Employee(s)', employeeNames, 'small');
            }
            html += row('Date', dateText, 'small');
            if (entry.cashier) html += row('Served by', entry.cashier, 'small');
            if (s.customer && s.customer.name) {
                html += row('Customer', s.customer.name, 'small');
                if (s.customer.phone) html += '<div class="kv small"><span>' + esc(s.customer.phone) + '</span></div>';
            }
            html += '<div class="rule-solid"></div>';

            (s.lines || []).forEach((line) => {
                html += '<div class="item"><p class="item-name">' + esc(line.name) + '</p>';
                html += row(qty(line.qty) + ' x ' + fixed(line.unit_price), fixed(line.gross));
                if (num(line.discount) > 0.001) html += row('Discount', '-' + fixed(line.discount), 'item-sub');
                if (num(line.deal) > 0.001) html += row(line.deal_name ? 'Deal: ' + line.deal_name : 'Deal', '-' + fixed(line.deal), 'item-sub');
                if (num(line.discount) > 0.001 || num(line.deal) > 0.001) html += row('', fixed(line.net), 'b');
                html += '</div>';
            });

            // Discount details section when enabled
            if (CFG.showDiscountDetails && s.lines && s.lines.length > 0) {
                const totalDiscount = num(s.line_discount_total) + num(s.deal_discount_total) + num(s.invoice_discount) + num(s.cart_rule_discount) + num(s.voucher_discount) + num(s.loyalty_discount);
                if (totalDiscount > 0.001) {
                    html += '<div class="rule-solid"></div>';
                    html += '<div style="background:#fff;border:2px solid #000;padding:2mm;width:80%;box-sizing:border-box;margin:2mm auto;">';
                    html += '<p class="c b" style="font-size:8px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</p>';
                    html += '<div style="text-align:center;font-weight:bold;font-size:11px;">-' + fixed(totalDiscount) + '</div>';
                    html += '</div>';
                }
            }

            html += '<div class="rule-solid"></div>';
            html += row('Subtotal', fixed(s.gross_subtotal));
            if (num(s.line_discount_total) > 0.001 && !CFG.showDiscountDetails) html += row('Line discounts', '-' + fixed(s.line_discount_total));
            if (num(s.deal_discount_total) > 0.001) html += row('Deals', '-' + fixed(s.deal_discount_total), 'small');
            if (num(s.invoice_discount) > 0.001) html += row('Discount', '-' + fixed(s.invoice_discount), 'small');
            if (num(s.cart_rule_discount) > 0.001) html += row(s.cart_rule_name || 'Spend & Save', '-' + fixed(s.cart_rule_discount), 'small');
            if (num(s.voucher_discount) > 0.001) html += row('Voucher' + (s.voucher_code ? ' ' + s.voucher_code : ''), '-' + fixed(s.voucher_discount), 'small');
            if (num(s.loyalty_discount) > 0.001) html += row('Points redeemed (' + qty(s.loyalty_points) + ')', '-' + fixed(s.loyalty_discount), 'small');
            if (b.vat_enabled && num(s.vat_total) > 0.001) html += row('VAT', fixed(s.vat_total));

            // `total` is what the invoice comes to (vouchers and points off);
            // older entries only carried net_total.
            const total = s.total !== undefined ? s.total : s.net_total;

            html += '<div class="rule-solid"></div>';
            html += '<div class="kv grand"><span>TOTAL</span><span>' + esc(cur) + ' ' + esc(fixed(total)) + '</span></div>';
            html += '<div class="rule"></div>';

            (s.payments || []).forEach((p) => {
                html += row(p.label || p.method, fixed(p.amount));
                if (p.reference) html += '<p class="item-sub">' + esc(p.reference) + '</p>';
            });
            if (num(s.credit_notes_amount) > 0.001) html += row('Credit note', fixed(s.credit_notes_amount));
            if (num(s.change) > 0.001) {
                html += row('Tendered', fixed(s.tendered), 'b');
                html += row('Change given', fixed(s.change), 'b');
            }
            html += row('Paid', fixed(num(s.paid) + num(s.credit_notes_amount)), 'b');
            if (num(s.balance_due) > 0.001) html += row('Balance due', fixed(s.balance_due), 'b');

            html += '<div class="rule"></div>';

            if (entry.reference) {
                html += '<div class="c" style="margin: 5mm 0 5mm 0; padding: 0;">' +
                    invoiceBarcode(entry.reference) +
                    '</div>';
            }

            if (CFG.invoiceNote) {
                html += '<p class="note c" style="font-weight: 600;">' + esc(CFG.invoiceNote) + '</p>';
            }
            html += '<p class="c small" style="margin-top:3mm">Thank you for your business</p>';
            html += '<p class="c small" style="margin-top:1mm">Come again!</p>';
            html += '<p class="c small b" style="margin-top:1mm">Software by Vellix Global | +94 77 320 8478</p>';
            html += '</div>';

            return (withStyle ? CFG.css : '') + html;
        };

        const renderReceiptTemplate2 = (entry, withStyle = true) => {
            // Modern dark header template
            const s = entry.snapshot || {};
            const b = s.business || {};
            const cur = b.currency || 'Rs.';
            const row = (label, value, cls = '') => '<div class="kv ' + cls + '"><span>' + esc(label) + '</span><span>' + esc(value) + '</span></div>';
            const sold = entry.sold_at ? new Date(entry.sold_at) : new Date();
            const dateText = receiptDate(sold);

            let html = '<div style="width:80mm;margin:0 auto;background:#fff;color:#111;font-family:Helvetica,Arial,sans-serif;font-size:11px;line-height:1.45;box-sizing:border-box;">';

            // Dark header block
            html += '<div style="background:#111;color:#fff;text-align:center;padding:5mm 3mm;">';
            if (b.logo) html += '<img src="' + esc(b.logo) + '" alt="logo" style="max-width:40mm;max-height:15mm;margin-bottom:2mm;"><br>';
            html += '<div style="font-size:16px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;">' + esc(b.name || '') + '</div>';
            if (b.description) html += '<div style="font-size:10px;opacity:.85;">' + esc(b.description) + '</div>';
            if (b.address) html += '<div style="font-size:10px;opacity:.85;">' + esc(b.address) + '</div>';
            if (b.phone) html += '<div style="font-size:10px;opacity:.85;">' + esc(b.phone) + '</div>';
            html += '</div>';

            html += '<div style="padding:3mm;">';
            if (b.branches && b.branches.length > 0) {
                b.branches.forEach((br) => {
                    html += '<div style="font-size:9px;color:#666;margin-bottom:1mm;">@ ' + esc(br.label || '') + ': ' + esc(br.address || '') + '</div>';
                });
            }
            html += '<div style="border-bottom:2px solid #111;margin:3mm 0;"></div>';
            html += '<div style="text-align:center;font-weight:bold;margin:2mm 0;">SALES RECEIPT</div>';
            html += '<div style="border-bottom:1px solid #ddd;margin:2mm 0;"></div>';
            html += row('Receipt No', entry.reference || '', 'small');
            if (entry.till_name) html += row('Till', entry.till_name, 'small');
            else if (entry.till_id) html += row('Till', 'T' + entry.till_id, 'small');
            if (CFG.employeeCommissionEnabled && s.employees && s.employees.length > 0) {
                const employeeNames = s.employees.map(e => e.name || e.id).join(', ');
                html += row('Employee(s)', employeeNames, 'small');
            }
            html += row('Date', dateText, 'small');
            if (entry.cashier) html += row('Served by', entry.cashier, 'small');
            if (s.customer && s.customer.name) {
                html += row('Customer', s.customer.name, 'small');
                if (s.customer.phone) html += '<div style="font-size:9px;color:#666;">' + esc(s.customer.phone) + '</div>';
            }
            html += '<div style="border-bottom:1px solid #ddd;margin:2mm 0;"></div>';

            (s.lines || []).forEach((line) => {
                html += '<div style="margin-bottom:2mm;"><div style="font-weight:bold;">' + esc(line.name) + '</div>';
                html += row(qty(line.qty) + ' x ' + fixed(line.unit_price), fixed(line.gross));
                if (num(line.discount) > 0.001) html += row('Discount', '-' + fixed(line.discount), 'item-sub');
                if (num(line.deal) > 0.001) html += row(line.deal_name ? 'Deal: ' + line.deal_name : 'Deal', '-' + fixed(line.deal), 'item-sub');
                if (num(line.discount) > 0.001 || num(line.deal) > 0.001) html += row('', fixed(line.net), 'b');
                html += '</div>';
            });

            // Discount details section when enabled
            if (CFG.showDiscountDetails && s.lines && s.lines.length > 0) {
                const totalDiscount = num(s.line_discount_total) + num(s.deal_discount_total) + num(s.invoice_discount) + num(s.cart_rule_discount) + num(s.voucher_discount) + num(s.loyalty_discount);
                if (totalDiscount > 0.001) {
                    html += '<div style="border:2px solid #000;padding:2mm;margin:2mm 0;background:#fff;">';
                    html += '<div style="text-align:center;font-weight:bold;font-size:9px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</div>';
                    html += '<div style="text-align:center;font-weight:bold;font-size:12px;">-' + fixed(totalDiscount) + '</div>';
                    html += '</div>';
                }
            }

            html += '<div style="border-bottom:1px solid #ddd;margin:2mm 0;"></div>';
            html += row('Subtotal', fixed(s.gross_subtotal));
            if (num(s.line_discount_total) > 0.001 && !CFG.showDiscountDetails) html += row('Line discounts', '-' + fixed(s.line_discount_total));
            if (num(s.deal_discount_total) > 0.001) html += row('Deals', '-' + fixed(s.deal_discount_total), 'small');
            if (num(s.invoice_discount) > 0.001) html += row('Discount', '-' + fixed(s.invoice_discount), 'small');
            if (num(s.cart_rule_discount) > 0.001) html += row(s.cart_rule_name || 'Spend & Save', '-' + fixed(s.cart_rule_discount), 'small');
            if (num(s.voucher_discount) > 0.001) html += row('Voucher' + (s.voucher_code ? ' ' + s.voucher_code : ''), '-' + fixed(s.voucher_discount), 'small');
            if (num(s.loyalty_discount) > 0.001) html += row('Points redeemed (' + qty(s.loyalty_points) + ')', '-' + fixed(s.loyalty_discount), 'small');
            if (b.vat_enabled && num(s.vat_total) > 0.001) html += row('VAT', fixed(s.vat_total));

            const total = s.total !== undefined ? s.total : s.net_total;

            html += '<div style="border-bottom:2px solid #111;margin:2mm 0;"></div>';
            html += '<div style="display:flex;justify-content:space-between;font-weight:bold;font-size:14px;"><span>TOTAL</span><span>' + esc(cur) + ' ' + esc(fixed(total)) + '</span></div>';
            html += '<div style="border-bottom:1px solid #ddd;margin:2mm 0;"></div>';

            (s.payments || []).forEach((p) => {
                html += row(p.label || p.method, fixed(p.amount));
                if (p.reference) html += '<div style="font-size:9px;color:#666;">' + esc(p.reference) + '</div>';
            });
            if (num(s.credit_notes_amount) > 0.001) html += row('Credit note', fixed(s.credit_notes_amount));
            if (num(s.change) > 0.001) {
                html += row('Tendered', fixed(s.tendered), 'b');
                html += row('Change given', fixed(s.change), 'b');
            }
            html += row('Paid', fixed(num(s.paid) + num(s.credit_notes_amount)), 'b');
            if (num(s.balance_due) > 0.001) html += row('Balance due', fixed(s.balance_due), 'b');

            html += '<div style="border-bottom:1px solid #ddd;margin:2mm 0;"></div>';

            if (entry.reference) {
                html += '<div style="text-align:center;margin: 5mm 0;">' +
                    invoiceBarcode(entry.reference) +
                    '</div>';
            }

            if (CFG.invoiceNote) {
                html += '<p style="text-align:center;font-weight:600;margin-top:2mm;">' + esc(CFG.invoiceNote) + '</p>';
            }
            html += '<p style="text-align:center;font-size:9px;margin-top:3mm">Thank you for your business</p>';
            html += '<p style="text-align:center;font-size:9px;margin-top:1mm">Come again!</p>';
            html += '<p style="text-align:center;font-size:9px;font-weight:bold;margin-top:1mm">Software by Vellix Global | +94 77 320 8478</p>';
            html += '</div></div>';

            return (withStyle ? CFG.css : '') + html;
        };

        const renderReceiptTemplate3 = (entry, withStyle = true) => {
            const s = entry.snapshot || {};
            const b = s.business || {};
            const cur = b.currency || 'Rs.';
            const fmtNum = (v) => num(v).toFixed(2);
            const fmtRs = (v) => cur + ' ' + num(v).toFixed(2);
            const sold = entry.sold_at ? new Date(entry.sold_at) : new Date();
            const dateText = receiptDate(sold);

            // Check if this is Visvams tenant
            const isVisvams = (b.name || '').toLowerCase().includes('visvams');
            const logoStyle = isVisvams ? 'max-width:30mm;max-height:24mm;margin:0 auto;display:block;' : 'max-width:42mm;max-height:34mm;margin:0 auto;display:block;';

            const solid = 'border-top:1px solid #000;';
            const dashed = 'border-top:1px dashed #000;';
            const row = (label, value) => '<div style="display:flex;justify-content:space-between;align-items:baseline;"><span>' + esc(label) + '</span><span>' + esc(value) + '</span></div>';

            let html = '<div style="width:72mm;margin:0 auto;background:#fff;color:#000;font-family:\'DejaVu Sans Mono\',\'Noto Sans Mono\',Consolas,\'Courier New\',monospace;font-size:11px;line-height:1.45;box-sizing:border-box;padding:3mm 1mm;">';

            // Header
            html += '<div style="text-align:center;">';
            if (b.logo) html += '<img src="' + esc(b.logo) + '" alt="logo" style="' + logoStyle + '">';
            html += '<div style="font-family:\'Open Sans\',\'Segoe UI\',Arial,sans-serif;font-size:21px;font-weight:800;line-height:1.15;text-transform:uppercase;margin-top:1mm;">' + esc(b.name || '') + '</div>';
            if (b.address) html += '<div style="margin-top:1mm;font-size:12px;">' + esc(b.address) + '</div>';
            
            // Try multiple phone fields
            const phone = b.phone || (b.contacts && b.contacts.find(c => c.label === 'Phone' || c.label === 'Tel')?.value) || '';
            if (phone) html += '<div style="font-size:12px;">Tel: ' + esc(phone) + '</div>';
            
            if (b.email) html += '<div>' + esc(b.email) + '</div>';
            if (b.website) html += '<div>' + esc(b.website) + '</div>';
            (b.branches || []).forEach((br) => {
                html += '<div style="font-size:10px;">' + esc(br.label || '') + ': ' + esc(br.address || '') + (br.phone ? ' / ' + br.phone : '') + '</div>';
            });
            if (b.registration || b.tin || (b.vat_enabled && b.tax_registration_no)) {
                html += '<div style="font-size:9px;">';
                if (b.registration_no) html += 'Reg: ' + esc(b.registration_no) + ' ';
                if (b.tin) html += 'TIN: ' + esc(b.tin) + ' ';
                if (b.vat_enabled && b.tax_registration_no) html += 'VAT: ' + esc(b.tax_registration_no);
                html += '</div>';
            }
            html += '</div>';

            html += '<div style="' + solid + 'margin-top:2mm;"></div>';

            // Meta
            html += '<style>.template3-meta > div > :last-child { font-weight:600; }</style>';
            html += '<div class="template3-meta" style="font-size:10px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:3mm;row-gap:0.5mm;position:relative;">';
            html += '<span aria-hidden="true" style="position:absolute;top:0;bottom:0;left:50%;border-left:0.3mm solid #000;pointer-events:none;"></span>';
            html += row('No', entry.reference || '');
            if (entry.till_name) html += row('Till', entry.till_name);
            else if (entry.till_id) html += row('Till', 'T' + entry.till_id);
            if (s.branch) html += row('Branch', s.branch);
            if (CFG.employeeCommissionEnabled && s.employees && s.employees.length > 0) {
                const employeeNames = s.employees.map(e => e.name || e.id).join(', ');
                html += row('Employee(s)', employeeNames);
            }
            html += row('Date', dateText);
            if (entry.cashier) html += row('Served by', entry.cashier);
            if (s.customer && s.customer.name) {
                html += '<div style="' + solid + 'margin-top:1.5mm;padding-top:1.5mm;">';
                html += '<div style="font-weight:bold;">' + esc(s.customer.name) + '</div>';
                if (s.customer.address) html += '<div>' + esc(s.customer.address) + '</div>';
                if (s.customer.phone) html += '<div>Tel: ' + esc(s.customer.phone) + '</div>';
                if (s.customer.email) html += '<div>' + esc(s.customer.email) + '</div>';
                html += '</div>';
            }
            html += '</div>';

            // Items
            html += '<div style="' + solid + 'margin-top:1.5mm;"></div>';
            (s.lines || []).forEach((line, idx) => {
                const discountAmount = num(line.discount_amount ?? line.discount) + num(line.deal_discount_amount ?? line.deal);
                const numberWidth = (String(idx + 1).length + 1) * 1.8;
                const productIndent = numberWidth + 0.8;
                const isPercent = String(line.discount_type || '').toLowerCase().includes('percent');
                const discLabel = 'Less Discounts' + (isPercent && num(line.discount_value) > 0 ? '  (' + num(line.discount_value).toFixed(2).replace(/\.?0+$/, '') + '%)' : '');
                html += '<div style="padding:0.8mm 0;' + (idx < s.lines.length - 1 ? 'border-bottom:1px dashed #000;' : '') + '">';
                html += '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:2mm;font-size:11px;line-height:1.2;">';
                html += '<div style="display:flex;flex:1;min-width:0;align-items:baseline;gap:0.8mm;">';
                html += '<span style="flex:none;width:' + numberWidth + 'mm;">' + (idx + 1) + ')</span>';
                html += '<span style="flex:1;min-width:0;overflow-wrap:anywhere;">' + esc(line.name) + '</span>';
                html += '</div>';
                html += '</div>';
                html += '<div style="display:flex;justify-content:space-between;align-items:baseline;font-size:11px;line-height:1.2;padding-left:' + productIndent + 'mm;">';
                html += '<span>' + qty(line.qty) + ' ' + esc(line.unit || 'EACH') + ' × ' + fmtNum(line.unit_price) + '</span>';
                html += '<span>' + fmtNum(line.gross) + '</span>';
                html += '</div>';
                if (discountAmount > 0.001) {
                    html += '<div style="display:flex;justify-content:space-between;align-items:baseline;font-size:9px;line-height:1.15;padding-left:2mm;">';
                    html += '<span>' + esc(discLabel) + '</span>';
                    html += '<span>-' + fmtNum(discountAmount) + '</span>';
                    html += '</div>';
                }
                html += '</div>';
            });

            // Discount Details Section when enabled
            let hasDiscountBox = false;
            if (CFG.showDiscountDetails && s.lines && s.lines.length > 0) {
                const totalDiscount = num(s.line_discount_total) + num(s.invoice_discount_total);
                if (totalDiscount > 0.001) {
                    hasDiscountBox = true;
                    html += '<div style="background:#fff;border:2px solid #000;padding:2mm;margin:2mm 0;">';
                    html += '<div style="text-align:center;font-weight:700;font-size:9px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</div>';
                    html += '<div style="text-align:center;font-weight:700;font-size:13px;">-' + fmtNum(totalDiscount) + '</div>';
                    html += '</div>';
                }
            }

            // Totals
            html += '<div style="' + (hasDiscountBox ? '' : dashed) + 'padding-top:1.5mm;font-size:12px;">';
            html += row('Subtotal', fmtNum(s.gross_subtotal));
            if (num(s.line_discount_total) > 0.001 && !CFG.showDiscountDetails) html += row('Line discounts', '-' + fmtNum(s.line_discount_total));
            if (num(s.invoice_discount_total) > 0.001) html += row('Invoice discount', '-' + fmtNum(s.invoice_discount_total));
            if (b.vat_enabled && num(s.vat_total) > 0.001) html += row('VAT', fmtNum(s.vat_total));
            html += '</div>';
            html += '<div style="' + solid + 'margin-top:1.5mm;"></div>';
            html += '<div style="display:flex;justify-content:space-between;align-items:baseline;font-size:18px;font-weight:bold;padding:1.5mm 0;">';
            html += '<span>TOTAL</span><span>' + fmtRs(s.net_total) + '</span>';
            html += '</div>';
            html += '<div style="' + dashed + '"></div>';

            // Payments
            html += '<div style="padding:1.5mm 0;font-size:12px;">';
            (s.payments || []).forEach((p) => {
                html += row(p.label || p.method, fmtNum(p.amount));
                if (p.reference) html += '<div style="font-size:10px;padding-left:2mm;">' + esc(p.reference) + '</div>';
            });
            html += row('Paid', fmtNum(num(s.paid)));
            if (num(s.change) > 0.001) {
                html += row('Tendered', fmtNum(s.tendered));
                html += row('Change', fmtNum(s.change));
            }
            if (num(s.balance_due) > 0.001) html += row('Balance', fmtNum(s.balance_due));
            html += '</div>';
            html += '<div style="' + dashed + '"></div>';

            if (s.note) {
                html += '<div style="padding:1.5mm 0;font-size:10px;">Note: ' + esc(s.note) + '</div>';
                html += '<div style="' + dashed + '"></div>';
            }

            if (s.loyalty) {
                html += '<div style="padding:1.5mm 0;font-size:10px;">Loyalty: ' + esc(typeof s.loyalty === 'object' ? JSON.stringify(s.loyalty) : s.loyalty) + '</div>';
                html += '<div style="' + dashed + '"></div>';
            }

            // Barcode
            if (entry.reference) {
                html += '<div style="text-align:center;margin:1.5mm 0;line-height:0;">' + invoiceBarcode(entry.reference) + '</div>';
            }

            // Footer note
            if (CFG.invoiceNote) {
                html += '<div style="text-align:center;font-size:11px;padding-bottom:1.5mm;">' + esc(CFG.invoiceNote) + '</div>';
                html += '<div style="' + dashed + '"></div>';
            }

            html += '<div style="text-align:center;font-size:12px;padding:2mm 0 1mm;">';
            html += '<div>Thank you for your business</div>';
            html += '<div>Come again!</div>';
            html += '</div>';
            html += '<div style="text-align:center;font-size:11px;font-weight:bold;">Software by Vellix Global | +94 77 320 8478</div>';
            html += '</div>';

            return (withStyle ? CFG.css : '') + html;
        };

        // ── printing ───────────────────────────────────────────────────────
        const print = (html, paper = 'thermal80') => {
            if (! html) return;

            const frame = document.createElement('iframe');
            frame.setAttribute('aria-hidden', 'true');
            // Kept rendered but far off-screen: a 1px or transparent frame can
            // have no printable layout in Chrome.
            frame.style.cssText = ['position: fixed', 'left: -10000px', 'top: 0', 'width: ' + (paper === 'thermal80' ? '80mm' : '210mm'), 'height: 100vh', 'border: 0'].join(';');

            const page = paper === 'thermal80' ? '@page { size: 80mm auto; margin: 0; }' : '@page { size: A4 portrait; margin: 10mm; }';
            let started = false;
            const cleanup = () => { if (frame.parentNode) frame.remove(); };

            const start = () => {
                if (started) return;
                started = true;
                const w = frame.contentWindow;
                if (! w) { cleanup(); return; }
                w.focus();
                w.print();
                w.addEventListener('afterprint', cleanup, { once: true });
                setTimeout(cleanup, 60000);
            };

            document.body.appendChild(frame);
            const doc = frame.contentDocument;
            if (! doc) { cleanup(); return; }

            // The closing tags are assembled, never written out whole: Livewire
            // injects its styles and scripts by replacing EVERY literal closing
            // head or body tag in the page — including any inside this script's
            // strings or comments, which would break them.
            const close = (name) => '<' + '/' + name + '>';

            doc.open();
            doc.write('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><base href="' + document.baseURI + '">'
                + CFG.css
                + '<style>' + page + ' html,body{margin:0;padding:0;background:#fff} .vxo-break{page-break-after:always;break-after:page} .vxo-break:last-child{page-break-after:auto;break-after:auto}' + close('style')
                + close('head') + '<body>' + html + close('body') + close('html'));
            doc.close();

            Promise.all(Array.from(doc.images || []).map((img) => (img.complete ? Promise.resolve() : new Promise((r) => { img.addEventListener('load', r, { once: true }); img.addEventListener('error', r, { once: true }); }))))
                .then(() => setTimeout(start, 100));
            setTimeout(start, 2000);
        };

        const printAll = () => {
            if (! entries.length) return;

            // The print frame carries the stylesheet once; not once per slip.
            const pages = entries.map((e) => '<div class="vxo-break">' + renderReceipt(e, false) + '</div>').join('');
            print(pages, 'thermal80');
        };

        // ── PDF ────────────────────────────────────────────────────────────
        // A real PDF file, built here and downloaded straight away — no print
        // dialog, no printer, no library, and it works with no connection.
        // (Through the print dialog a "PDF" depends on the cashier finding the
        // "Save as PDF" destination, which they often do not.) One 80 mm page
        // per sale, in the standard Courier font every PDF reader has.
        const PDF_COLS = 42;          // characters per line at 8pt Courier on 80mm
        const PDF_SIZE = 8;           // font size, pt
        const PDF_LEAD = 10;          // line height, pt
        const PDF_MARGIN = 12;        // pt
        const PDF_WIDTH = 226.77;     // 80mm in pt

        // Courier in a PDF speaks Latin-1 only: map the few typographic
        // characters a receipt may carry, and anything else to '?'.
        const pdfSafe = (s) => String(s ?? '')
            .replace(/[    ]/g, ' ')
            .replace(/[—–−]/g, '-').replace(/[‘’]/g, "'").replace(/[“”]/g, '"')
            .replace(/…/g, '...').replace(/[·•]/g, '-').replace(/×/g, 'x')
            .replace(/[^\x20-\x7E -ÿ]/g, '?');

        const wrapText = (text, width = PDF_COLS) => {
            const out = [];
            let line = '';
            pdfSafe(text).split(/\s+/).filter(Boolean).forEach((word) => {
                while (word.length > width) { if (line) { out.push(line); line = ''; } out.push(word.slice(0, width)); word = word.slice(width); }
                if (! line) line = word;
                else if (line.length + 1 + word.length <= width) line += ' ' + word;
                else { out.push(line); line = word; }
            });
            if (line) out.push(line);
            return out.length ? out : [''];
        };

        // The same receipt as renderReceipt(), as lines of fixed-width text.
        const receiptLines = (entry) => {
            const s = entry.snapshot || {};
            const b = s.business || {};
            const cur = b.currency || 'Rs.';
            const lines = [];
            const add = (text, bold = false) => lines.push({ text: pdfSafe(text).slice(0, PDF_COLS), bold });
            const centre = (text, bold = false) => wrapText(text).forEach((t) => add(' '.repeat(Math.max(0, Math.floor((PDF_COLS - t.length) / 2))) + t, bold));
            const kv = (left, right, bold = false) => {
                const r = pdfSafe(right);
                const l = pdfSafe(left).slice(0, Math.max(1, PDF_COLS - r.length - 1));
                add(l + ' '.repeat(Math.max(1, PDF_COLS - l.length - r.length)) + r, bold);
            };
            const rule = (ch) => add(ch.repeat(PDF_COLS));
            const sold = entry.sold_at ? new Date(entry.sold_at) : new Date();
            const total = s.total !== undefined ? s.total : s.net_total;

            centre(b.name || '', true);
            if (b.description) centre(b.description);
            if (b.address) centre(b.address);
            if (b.branch_address) centre(b.branch_address);
            (b.contacts || []).forEach((c) => centre(c.label + ': ' + c.value));
            (b.registration || []).forEach((c) => centre(c.label + ': ' + c.value));
            rule('=');
            centre('SALES RECEIPT', true);
            rule('-');
            kv('Receipt No', entry.reference || '', true);
            kv('Date', receiptDate(sold));
            if (entry.cashier) kv('Served by', entry.cashier);
            if (s.customer && s.customer.name) {
                kv('Customer', s.customer.name);
                if (s.customer.phone) add(s.customer.phone);
            }
            rule('=');

            (s.lines || []).forEach((line) => {
                wrapText(line.name).forEach((t) => add(t, true));
                kv('  ' + qty(line.qty) + ' x ' + fixed(line.unit_price), fixed(line.gross));
                if (num(line.discount) > 0.001) kv('  Discount', '-' + fixed(line.discount));
                if (num(line.deal) > 0.001) kv('  ' + (line.deal_name ? 'Deal: ' + line.deal_name : 'Deal'), '-' + fixed(line.deal));
                if (num(line.discount) > 0.001 || num(line.deal) > 0.001) kv('', fixed(line.net), true);
            });

            rule('=');
            kv('Subtotal', fixed(s.gross_subtotal));
            if (num(s.line_discount_total) > 0.001) kv('Line discounts', '-' + fixed(s.line_discount_total));
            if (num(s.deal_discount_total) > 0.001) kv('Deals', '-' + fixed(s.deal_discount_total));
            if (num(s.invoice_discount) > 0.001) kv('Discount', '-' + fixed(s.invoice_discount));
            if (num(s.cart_rule_discount) > 0.001) kv(s.cart_rule_name || 'Spend & Save', '-' + fixed(s.cart_rule_discount));
            if (num(s.voucher_discount) > 0.001) kv('Voucher' + (s.voucher_code ? ' ' + s.voucher_code : ''), '-' + fixed(s.voucher_discount));
            if (num(s.loyalty_discount) > 0.001) kv('Points redeemed (' + qty(s.loyalty_points) + ')', '-' + fixed(s.loyalty_discount));
            if (b.vat_enabled && num(s.vat_total) > 0.001) kv('VAT', fixed(s.vat_total));
            rule('=');
            kv('TOTAL', cur + ' ' + fixed(total), true);
            rule('-');
            (s.payments || []).forEach((p) => {
                kv(p.label || p.method, fixed(p.amount));
                if (p.reference) add('  ' + p.reference);
            });
            if (num(s.credit_notes_amount) > 0.001) kv('Credit note', fixed(s.credit_notes_amount));
            if (num(s.change) > 0.001) {
                kv('Tendered', fixed(s.tendered), true);
                kv('Change given', fixed(s.change), true);
            }
            kv('Paid', fixed(num(s.paid) + num(s.credit_notes_amount)), true);
            if (num(s.balance_due) > 0.001) kv('Balance due', fixed(s.balance_due), true);
            rule('-');
            if (CFG.invoiceNote) {
                centre(CFG.invoiceNote);
                add('');
            }
            centre('Thank you for your business');
            centre('Come again!');
            centre('Software by Vellix Global | +94 77 320 8478');

            return lines;
        };

        /** A PDF (as a string of bytes) with one page per sale. */
        const buildPdf = (list) => {
            const objects = [];
            const obj = (body) => { objects.push(body); return objects.length; };
            const esc = (t) => t.replace(/[\\()]/g, '\\$&');

            const catalog = obj(null);
            const pages = obj(null);
            const regular = obj('<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>');
            const bold = obj('<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>');
            const kids = [];

            list.forEach((entry) => {
                const lines = receiptLines(entry);
                const height = Math.max(200, PDF_MARGIN * 2 + lines.length * PDF_LEAD);
                let y = height - PDF_MARGIN - PDF_SIZE;
                let stream = '';
                lines.forEach((l) => {
                    stream += 'BT /' + (l.bold ? 'F2' : 'F1') + ' ' + PDF_SIZE + ' Tf 1 0 0 1 ' + PDF_MARGIN + ' ' + y.toFixed(2) + ' Tm (' + esc(l.text) + ') Tj ET\n';
                    y -= PDF_LEAD;
                });
                const content = obj('<< /Length ' + stream.length + ' >>\nstream\n' + stream + 'endstream');
                kids.push(obj('<< /Type /Page /Parent ' + pages + ' 0 R /MediaBox [0 0 ' + PDF_WIDTH + ' ' + height + '] /Resources << /Font << /F1 ' + regular + ' 0 R /F2 ' + bold + ' 0 R >> >> /Contents ' + content + ' 0 R >>'));
            });

            objects[catalog - 1] = '<< /Type /Catalog /Pages ' + pages + ' 0 R >>';
            objects[pages - 1] = '<< /Type /Pages /Kids [' + kids.map((k) => k + ' 0 R').join(' ') + '] /Count ' + kids.length + ' >>';

            let out = '%PDF-1.4\n';
            const offsets = [];
            objects.forEach((body, i) => { offsets.push(out.length); out += (i + 1) + ' 0 obj\n' + body + '\nendobj\n'; });
            const xref = out.length;
            out += 'xref\n0 ' + (objects.length + 1) + '\n0000000000 65535 f \n';
            offsets.forEach((o) => { out += String(o).padStart(10, '0') + ' 00000 n \n'; });
            out += 'trailer\n<< /Size ' + (objects.length + 1) + ' /Root ' + catalog + ' 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';

            return out;
        };

        // Bytes, not text: Latin-1 characters must stay single bytes in the file.
        const pdfBlob = (list) => {
            const text = buildPdf(list);
            const bytes = new Uint8Array(text.length);
            for (let i = 0; i < text.length; i++) bytes[i] = text.charCodeAt(i) & 0xff;
            return new Blob([bytes], { type: 'application/pdf' });
        };

        const stampName = (ext) => {
            const d = new Date();
            return 'unsynced-sales-' + d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0')
                + '-' + String(d.getHours()).padStart(2, '0') + String(d.getMinutes()).padStart(2, '0') + '.' + ext;
        };

        const download = (blob, name) => {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url; a.download = name;
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        };

        // The sales now in a downloaded file may be deleted from this device.
        const markBackedUp = (saved) => {
            try { localStorage.setItem('vellix.outbox.backup.' + CFG.user, String(Date.now())); } catch (_) {}
            changed(false);
            saved.forEach((e) => update(e.uuid, { saved_at: Date.now() }));
        };

        /** Downloads every waiting sale as a PDF, one receipt per page. */
        const savePdf = () => {
            if (! entries.length) return;
            const saved = entries.slice();
            download(pdfBlob(saved), stampName('pdf'));
            markBackedUp(saved);
        };

        // ── backup ─────────────────────────────────────────────────────────
        const exportJson = () => {
            const saved = entries.slice();
            const blob = new Blob([JSON.stringify({ v: 1, exported_at: new Date().toISOString(), tenant: CFG.tenant, entries: saved }, null, 2)], { type: 'application/json' });
            download(blob, stampName('json'));
            markBackedUp(saved);
        };

        /** @returns {Promise<{added: number, skipped: number, error?: string}>} */
        const importJson = async (file) => {
            let data;
            try { data = JSON.parse(await file.text()); } catch (_) { return { added: 0, skipped: 0, error: 'That file is not a sales backup.' }; }

            if (! data || ! Array.isArray(data.entries)) return { added: 0, skipped: 0, error: 'That file is not a sales backup.' };
            if (Number(data.tenant) !== Number(CFG.tenant)) return { added: 0, skipped: 0, error: 'That backup belongs to a different workspace.' };

            let added = 0; let skipped = 0;

            for (const e of data.entries) {
                if (! e || ! e.uuid || ! e.payload || entries.some((x) => x.uuid === e.uuid)) { skipped++; continue; }
                // Re-keyed to whoever loads it: the server posts a sale as the user who sends it.
                const saved = await enqueue(Object.assign({}, e, { imported: true }));
                saved ? added++ : skipped++;
            }

            flush({ force: true });

            return { added, skipped };
        };

        // ── guards ─────────────────────────────────────────────────────────
        // Reloading or closing the tab with sales only on this device asks first.
        // Moving between pages of the app does not: the sales are on disk and
        // this script is on every page, so syncing simply continues.
        window.addEventListener('beforeunload', (e) => {
            if (allowUnload || ! entries.length) return;
            e.preventDefault();
            e.returnValue = '';
        });

        const leaving = () => { allowUnload = true; setTimeout(() => { allowUnload = false; }, 1500); };

        document.addEventListener('click', (e) => {
            const a = e.target.closest && e.target.closest('a[href]');
            if (! a || a.target === '_blank' || e.defaultPrevented) return;
            try { if (new URL(a.href, location.href).origin === location.origin) leaving(); } catch (_) {}
        }, true);

        // Signing out would leave the sales on a PC nobody is watching.
        document.addEventListener('submit', (e) => {
            const form = e.target;
            const action = form && form.getAttribute ? (form.getAttribute('action') || '') : '';

            if (/\/logout(\?|$)/.test(action) && entries.length) {
                e.preventDefault();
                e.stopPropagation();
                dispatch('vellix-outbox:open', { reason: 'logout' });
            } else if (form && form.method && form.method.toLowerCase() === 'post' && action) {
                leaving();
            }
        }, true);

        // ── start ──────────────────────────────────────────────────────────
        const ready = (async () => {
            await connect();

            // Read whatever is waiting even if nothing new can be kept: a sale
            // left in basic storage still has to be sent.
            try { await reload(); } catch (e) { console.error('Could not read waiting sales.', e); }

            changed(false);
            flush();

            // Not awaited: some browsers ask the user before granting
            // persistent storage, and the till must not wait on that answer.
            (async () => {
                try {
                    if (navigator.storage && navigator.storage.persisted) {
                        persisted = await navigator.storage.persisted();
                        if (! persisted && navigator.storage.persist) persisted = await navigator.storage.persist();
                    }
                    if (navigator.storage && navigator.storage.estimate) {
                        const { quota, usage } = await navigator.storage.estimate();
                        lowSpace = quota && usage ? (quota - usage) < 20 * 1024 * 1024 : false;
                    }
                    changed(false);
                } catch (_) {}
            })();

            return { available: mode !== null };
        })();

        // Why sales are not kept the proper way here, in words for the
        // cashier — or '' when IndexedDB is working.
        const problem = () => {
            const detail = storageError ? ' (' + storageError + ')' : '';
            if (mode === null) return 'This browser will not let the till keep sales on this computer' + detail + ', so every sale has to wait for the server.';
            if (mode === 'basic') return 'This browser\'s main sales store will not open' + detail + ', so sales are kept in its basic storage instead. They are still saved and will sync; restart the browser, or use another one, to get the main store back.';
            if (entries.some((e) => e.store === 'basic')) return 'Some sales are in basic storage after the main store refused them' + detail + '. They are saved and will sync.';
            return '';
        };

        setInterval(() => { if (entries.length) flush(); }, RETRY_MS);
        window.addEventListener('online', () => { setHealth('ok'); flush({ force: true }); });
        window.addEventListener('focus', () => flush());
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') flush(); });

        return {
            ready,
            connect,
            available: () => mode !== null,
            mode: () => mode,
            problem,
            count: () => entries.length,
            entries: () => entries.slice(),
            otherCount: () => others,
            health: () => health,
            persisted: () => persisted,
            lowSpace: () => lowSpace,
            storageError: () => storageError,
            backupAgeMs: () => { try { const t = Number(localStorage.getItem('vellix.outbox.backup.' + CFG.user)); return t ? Date.now() - t : null; } catch (_) { return null; } },
            oldestAgeMs: () => (entries.length ? Date.now() - Math.min(...entries.map((e) => e.created_ms || Date.now())) : 0),
            BACKUP_NUDGE_MS,
            enqueue, send, flush, remove, ulid, renderReceipt, print, printAll, savePdf, buildPdf, exportJson, importJson, seedSequence,
            reload: () => reload().then(() => changed(false)),
            when,
            openModal: (reason = 'info') => dispatch('vellix-outbox:open', { reason }),
        };
    })();

    // The list, opened from the badge, a blocked sign-out or a blocked till close.
    window.vellixOutboxModal = () => ({
        open: false,
        reason: 'info',
        expanded: {},
        tick: 0,
        working: false,
        message: '',

        init() {
            window.addEventListener('vellix-outbox:changed', () => { this.tick++; });
        },

        show(detail) {
            this.reason = (detail && detail.reason) || 'info';
            this.message = '';
            this.open = true;
        },

        get entries() { this.tick; return window.VellixOutbox.entries(); },
        get others() { this.tick; return window.VellixOutbox.otherCount(); },
        get health() { this.tick; return window.VellixOutbox.health(); },

        get banner() {
            const n = this.entries.length;
            if (this.reason === 'logout') return 'You cannot sign out yet. ' + n + ' sale' + (n === 1 ? ' is' : 's are') + ' only on this device and have not reached the server. Signing out would leave them on this PC. Wait for them to send, or save a backup first.';
            if (this.reason === 'amend') return 'Exchange / Fix works on the last sale the server has. ' + n + ' sale' + (n === 1 ? ' is' : 's are') + ' still only on this device, so the last sale the server has is not the one you mean. Wait for ' + (n === 1 ? 'it' : 'them') + ' to send, then try again.';
            if (this.reason === 'till') return 'The till cannot be closed yet. ' + n + ' sale' + (n === 1 ? ' is' : 's are') + ' only on this device, so the drawer would be counted without ' + (n === 1 ? 'it' : 'them') + '. Wait for them to send, or save a backup.';
            return '';
        },

        get needsBackup() {
            const o = window.VellixOutbox;
            this.tick;
            if (! this.entries.length || o.oldestAgeMs() < o.BACKUP_NUDGE_MS) return false;
            const last = o.backupAgeMs();
            return last === null || last > o.BACKUP_NUDGE_MS;
        },

        get storageNote() {
            const o = window.VellixOutbox;
            this.tick;
            if (o.problem()) return o.problem();
            if (o.lowSpace()) return 'This device is running low on storage space.';
            return o.persisted() ? 'Saved on this device and protected from being cleared by the browser.' : 'Saved on this device. The browser has not promised to keep it if the disk fills up, so save a backup if this takes long.';
        },

        healthText() {
            return { ok: 'Connected', offline: 'No connection — retrying every 15 seconds', auth: 'Signed out — sign in again to send' }[this.health] || '';
        },

        total(e) { return Number((e.snapshot && e.snapshot.net_total) ?? e.expected_total ?? 0).toFixed(2); },
        toggle(uuid) { this.expanded[uuid] = ! this.expanded[uuid]; },
        money(v) { return Number(v || 0).toFixed(2); },
        qty(v) { const n = Number(v) || 0; return Number.isInteger(n) ? String(n) : String(+n.toFixed(3)); },
        when(iso) { return window.VellixOutbox.when(iso); },

        stateLabel(e) {
            return { pending: e.attempts ? 'Waiting to retry' : 'Sending…', sending: 'Sending…', auth: 'Sign in again', stuck: 'Needs attention' }[e.state] || e.state;
        },

        async retryAll() {
            this.working = true;
            await window.VellixOutbox.flush({ force: true });
            this.working = false;
        },

        async retry(uuid) {
            this.working = true;
            await window.VellixOutbox.send(uuid);
            this.working = false;
        },

        async discard(e) {
            const sale = 'sale ' + e.reference + ' (' + this.total(e) + ')';
            if (! window.confirm('Delete ' + sale + ' from this device?\n\nIf the server has not received it, it will never be recorded: no invoice and no stock change. Check that the file you saved opens before you continue.')) return;
            this.message = await window.VellixOutbox.remove(e.uuid)
                ? 'Deleted ' + sale + ' from this device.'
                : 'Could not delete ' + sale + '. Try again.';
        },

        printOne(e) { window.VellixOutbox.print(window.VellixOutbox.renderReceipt(e, false), 'thermal80'); },
        printAll() { window.VellixOutbox.printAll(); },
        savePdf() { window.VellixOutbox.savePdf(); this.tick++; },
        backup() { window.VellixOutbox.exportJson(); this.tick++; },

        async restore(event) {
            const file = event.target.files && event.target.files[0];
            event.target.value = '';
            if (! file) return;
            const r = await window.VellixOutbox.importJson(file);
            this.message = r.error ? r.error : (r.added + ' sale' + (r.added === 1 ? '' : 's') + ' loaded from the backup' + (r.skipped ? ', ' + r.skipped + ' skipped (already here or not valid)' : '') + '.');
        },
    });
</script>

<style>
    .vxo-backdrop { position: fixed; inset: 0; z-index: 100; display: flex; align-items: center; justify-content: center; padding: 1rem; background: rgba(17, 24, 39, .6); backdrop-filter: blur(2px); }
    .vxo-modal { display: flex; flex-direction: column; width: 100%; max-width: 54rem; max-height: 90vh; overflow: hidden; border-radius: .75rem; background: #fff; color: #111827; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, .35); font-size: .875rem; }
    .dark .vxo-modal { background: #111827; color: #f3f4f6; }
    .vxo-head { display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: 1rem 1.25rem; border-bottom: 1px solid #e5e7eb; }
    .dark .vxo-head, .dark .vxo-foot { border-color: rgba(255, 255, 255, .1); }
    .vxo-head h3 { margin: 0; font-size: 1rem; font-weight: 600; }
    .vxo-body { flex: 1; min-height: 0; overflow: auto; padding: 1rem 1.25rem; display: flex; flex-direction: column; gap: .75rem; }
    .vxo-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .5rem; padding: .75rem 1.25rem; border-top: 1px solid #e5e7eb; }
    .vxo-note { padding: .625rem .75rem; border-radius: .5rem; font-size: .8125rem; line-height: 1.4; }
    .vxo-note.warn { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .vxo-note.bad { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .vxo-note.info { background: #f3f4f6; color: #374151; border: 1px solid #e5e7eb; }
    .dark .vxo-note.warn { background: rgba(245, 158, 11, .12); color: #fcd34d; border-color: rgba(245, 158, 11, .35); }
    .dark .vxo-note.bad { background: rgba(239, 68, 68, .12); color: #fca5a5; border-color: rgba(239, 68, 68, .35); }
    .dark .vxo-note.info { background: rgba(255, 255, 255, .05); color: #d1d5db; border-color: rgba(255, 255, 255, .1); }
    .vxo-row { border: 1px solid #e5e7eb; border-radius: .5rem; overflow: hidden; }
    .dark .vxo-row { border-color: rgba(255, 255, 255, .1); }
    .vxo-row-head { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; padding: .625rem .75rem; }
    .vxo-ref { font-family: ui-monospace, Consolas, monospace; font-weight: 600; }
    .vxo-muted { color: #6b7280; }
    .dark .vxo-muted { color: #9ca3af; }
    .vxo-grow { flex: 1; min-width: 8rem; }
    .vxo-pill { display: inline-block; padding: .125rem .5rem; border-radius: 9999px; font-size: .6875rem; font-weight: 600; background: #fef3c7; color: #92400e; }
    .vxo-pill.bad { background: #fee2e2; color: #991b1b; }
    .vxo-btn { cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #111827; border-radius: .375rem; padding: .3125rem .625rem; font-size: .8125rem; font-weight: 500; }
    .vxo-btn:hover { background: #f3f4f6; }
    .vxo-btn:disabled { opacity: .5; cursor: default; }
    .vxo-btn.primary { background: #d97706; border-color: #d97706; color: #fff; }
    .vxo-btn.primary:hover { background: #b45309; }
    .dark .vxo-btn { background: rgba(255, 255, 255, .06); border-color: rgba(255, 255, 255, .15); color: #f3f4f6; }
    .dark .vxo-btn:hover { background: rgba(255, 255, 255, .12); }
    .vxo-detail { padding: .75rem; border-top: 1px solid #e5e7eb; background: #f9fafb; }
    .dark .vxo-detail { border-color: rgba(255, 255, 255, .1); background: rgba(255, 255, 255, .03); }
    .vxo-table { width: 100%; border-collapse: collapse; font-size: .8125rem; }
    .vxo-table th { text-align: left; font-weight: 500; color: #6b7280; padding: .25rem .5rem; border-bottom: 1px solid #e5e7eb; }
    .vxo-table td { padding: .25rem .5rem; border-bottom: 1px solid #f3f4f6; }
    .dark .vxo-table th, .dark .vxo-table td { border-color: rgba(255, 255, 255, .08); }
    .vxo-table .r { text-align: right; font-variant-numeric: tabular-nums; }
    .vxo-err { color: #b91c1c; font-size: .75rem; overflow-wrap: anywhere; }
    .dark .vxo-err { color: #fca5a5; }
    .vxo-btn.danger { color: #b91c1c; border-color: #fca5a5; }
    .dark .vxo-btn.danger { color: #fca5a5; border-color: rgba(239, 68, 68, .45); }
    .vxo-x { cursor: pointer; border: 0; background: transparent; font-size: 1.25rem; line-height: 1; color: #6b7280; padding: .25rem .5rem; }
    .vxo-file { display: none; }

    .vxo-badge { display: inline-flex; align-items: center; gap: .25rem; margin: 0 .5rem; }
    .vxo-badge button { cursor: pointer; display: inline-flex; align-items: center; gap: .3rem; border: 1px solid #f59e0b; background: #fef3c7; color: #92400e; border-radius: .375rem; padding: .25rem .5rem; font-size: .75rem; font-weight: 600; line-height: 1.2; }
    .vxo-badge button:hover { background: #fde68a; }
    .vxo-badge.bad button { border-color: #ef4444; background: #fee2e2; color: #991b1b; }
    .vxo-badge.pulse button { animation: vxo-pulse 1.6s ease-in-out infinite; }
    .dark .vxo-badge button { background: rgba(245, 158, 11, .15); color: #fcd34d; }
    .dark .vxo-badge.bad button { background: rgba(239, 68, 68, .15); color: #fca5a5; }
    @keyframes vxo-pulse { 50% { box-shadow: 0 0 0 4px rgba(245, 158, 11, .35); } }
</style>

<div
    x-data="vellixOutboxModal()"
    x-on:vellix-outbox:open.window="show($event.detail)"
    x-on:keydown.escape.window="open = false"
>
    {{-- click.self, not click.outside on the box: a download clicks a link in the body, which must not close the list. --}}
    <div class="vxo-backdrop" x-show="open" x-cloak x-transition.opacity x-on:click.self="open = false">
        <div class="vxo-modal" role="dialog" aria-modal="true" aria-labelledby="vxo-title">
            <div class="vxo-head">
                <h3 id="vxo-title" x-text="'Sales waiting to sync (' + entries.length + ')'"></h3>
                <button type="button" class="vxo-x" x-on:click="open = false" aria-label="Close">&times;</button>
            </div>

            <div class="vxo-body">
                <div class="vxo-note bad" x-show="banner" x-text="banner"></div>

                <div class="vxo-note info">
                    These sales were taken and paid at the till, and are kept on this device until the server confirms it has them.
                    Do not clear browser data or switch off this PC until the list is empty.
                    To delete a sale from this list, first use Save as PDF or Download backup.
                    <div style="margin-top:.25rem"><strong x-text="healthText()"></strong> · <span x-text="storageNote"></span></div>
                </div>

                <div class="vxo-note warn" x-show="needsBackup">
                    Some sales have been waiting more than 10 minutes. Save a backup now, in case this PC is switched off before they send.
                </div>

                <div class="vxo-note info" x-show="others > 0" x-text="others + ' sale' + (others === 1 ? '' : 's') + ' from another cashier on this device will send when they sign in.'"></div>

                <div class="vxo-note info" x-show="message" x-text="message"></div>

                <template x-if="entries.length === 0">
                    <p class="vxo-muted" style="text-align:center;padding:1.5rem 0">Every sale has reached the server.</p>
                </template>

                <template x-for="e in entries" :key="e.uuid">
                    <div class="vxo-row">
                        <div class="vxo-row-head">
                            <span class="vxo-ref" x-text="e.reference"></span>
                            <span class="vxo-muted" x-text="when(e.sold_at)"></span>
                            <span class="vxo-grow vxo-muted" x-text="e.cashier || ''"></span>
                            <strong x-text="total(e)"></strong>
                            <span class="vxo-pill" :class="(e.state === 'stuck' || e.state === 'auth') && 'bad'" x-text="stateLabel(e)"></span>
                            <button type="button" class="vxo-btn" x-on:click="toggle(e.uuid)" x-text="expanded[e.uuid] ? 'Hide' : 'Details'"></button>
                            <button type="button" class="vxo-btn" x-on:click="printOne(e)">Print copy</button>
                            <button type="button" class="vxo-btn" x-on:click="retry(e.uuid)" :disabled="working">Retry</button>
                            <button type="button" class="vxo-btn danger" x-show="e.saved_at" x-on:click="discard(e)" :disabled="working">Delete</button>
                        </div>
                        <div class="vxo-err" style="padding:0 .75rem .5rem" x-show="e.last_error" x-text="e.last_error"></div>

                        <div class="vxo-detail" x-show="expanded[e.uuid]" x-cloak>
                            <table class="vxo-table">
                                <thead><tr><th>Item</th><th class="r">Qty</th><th class="r">Price</th><th class="r">Net</th></tr></thead>
                                <tbody>
                                    <template x-for="(line, i) in ((e.snapshot && e.snapshot.lines) || [])" :key="i">
                                        <tr>
                                            <td x-text="line.name"></td>
                                            <td class="r" x-text="qty(line.qty)"></td>
                                            <td class="r" x-text="money(line.unit_price)"></td>
                                            <td class="r" x-text="money(line.net)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                            <table class="vxo-table" style="margin-top:.5rem" x-show="e.snapshot">
                                <tbody>
                                    <tr><td>Subtotal</td><td class="r" x-text="money(e.snapshot && e.snapshot.gross_subtotal)"></td></tr>
                                    <tr x-show="e.snapshot && Number(e.snapshot.line_discount_total) + Number(e.snapshot.deal_discount_total) + Number(e.snapshot.invoice_discount) + Number(e.snapshot.cart_rule_discount) > 0.001">
                                        <td>Discounts</td>
                                        <td class="r" x-text="'-' + money(Number(e.snapshot.line_discount_total) + Number(e.snapshot.deal_discount_total) + Number(e.snapshot.invoice_discount) + Number(e.snapshot.cart_rule_discount))"></td>
                                    </tr>
                                    <tr x-show="e.snapshot && Number(e.snapshot.vat_total) > 0.001"><td>VAT</td><td class="r" x-text="money(e.snapshot && e.snapshot.vat_total)"></td></tr>
                                    <tr><td><strong>Total</strong></td><td class="r"><strong x-text="money(e.snapshot && e.snapshot.net_total)"></strong></td></tr>
                                    <template x-for="(p, i) in ((e.snapshot && e.snapshot.payments) || [])" :key="'p' + i">
                                        <tr>
                                            <td x-text="(p.label || p.method) + (p.reference ? ' — ' + p.reference : '')"></td>
                                            <td class="r" x-text="money(p.amount)"></td>
                                        </tr>
                                    </template>
                                    <tr x-show="e.snapshot && Number(e.snapshot.change) > 0.001">
                                        <td>Tendered / change given</td>
                                        <td class="r" x-text="money(e.snapshot && e.snapshot.tendered) + ' / ' + money(e.snapshot && e.snapshot.change)"></td>
                                    </tr>
                                </tbody>
                            </table>
                            <p class="vxo-muted" style="margin:.5rem 0 0" x-show="e.snapshot && e.snapshot.customer && e.snapshot.customer.name" x-text="'Customer: ' + (e.snapshot && e.snapshot.customer && e.snapshot.customer.name)"></p>
                            <p class="vxo-muted" style="margin:.25rem 0 0" x-text="'Attempts: ' + (e.attempts || 0)"></p>
                        </div>
                    </div>
                </template>
            </div>

            <div class="vxo-foot">
                <input type="file" accept="application/json,.json" class="vxo-file" x-ref="file" x-on:change="restore($event)">
                <button type="button" class="vxo-btn" x-on:click="$refs.file.click()">Load a backup…</button>
                <button type="button" class="vxo-btn" x-on:click="backup()" :disabled="entries.length === 0">Download backup</button>
                <button type="button" class="vxo-btn" x-on:click="savePdf()" :disabled="entries.length === 0" title="Downloads every sale above as a PDF file, one receipt per page">Save as PDF</button>
                <button type="button" class="vxo-btn" x-on:click="printAll()" :disabled="entries.length === 0" title="Prints every sale above on the receipt printer">Print all</button>
                <button type="button" class="vxo-btn primary" x-on:click="retryAll()" :disabled="working || entries.length === 0">Send now</button>
                <button type="button" class="vxo-btn" x-on:click="open = false">Close</button>
            </div>
        </div>
    </div>
</div>
