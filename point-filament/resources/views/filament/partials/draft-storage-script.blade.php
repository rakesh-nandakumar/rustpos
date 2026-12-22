{{--
    Unsaved-work drafts in localStorage, shared by the POS terminal, the Sales
    Order create terminal and the GRN create form. Rendered into every tenant
    page from TenantPanelProvider, exactly like catalog-search-script, so all
    three keep and restore work the same way instead of each growing its own.

    WHY THIS EXISTS
    A terminal's cart lives only in the page (Alpine), and a Livewire form's
    rows only in the component: a refresh, a crash, a dropped tab or a stray
    back-button threw all of it away. The longer the cart or the delivery, the
    more that costs — a 300-line GRN lost to one F5. So the work in progress is
    mirrored here as it changes and put back on the next load.

    WHAT IT IS NOT
    Not a save. A draft lives in this browser only (never synced, never seen by
    another device or user), expires, and is dropped the moment the real record
    is saved. The server stays the only source of truth: a restored terminal
    cart is re-checked against the live catalogue before it is shown.

    KEYS
    Built server-side by App\Support\DraftKey (tenant + user [+ branch]) — see
    there for why each part is in it.

    window.VellixDraft
      read(key, maxAgeMs)        → { data, savedAt } | null (expired/corrupt drafts are deleted)
      schedule(key, snapshot)    → debounced save; snapshot() returns the data, or null to clear
      clear(key)                 → delete now and cancel any pending save
      discard(key)               → clear + refuse further saves for this page's lifetime
                                    (for "throw the draft away" followed by a reload)
      flush()                    → write everything pending immediately
      ago(savedAt)               → "5 min ago"

    window.vellixFormDraft(config) — Alpine component that keeps a Livewire
    form's whole `data` state as a draft and shows a "restored — discard"
    strip. Used as x-data on a Filament schema View at the top of the form.
      config.key, config.ttl                 the draft key and its lifetime (ms)
      config.skipRestore                     true when the page was opened pre-filled: keep
                                              saving, but do not restore over it
      config.itemsPath, config.itemField     a draft is only worth keeping once at
                                              least one row of data[itemsPath] has
                                              itemField filled — an untouched form
                                              is not a draft
      config.revision, config.upgrade        optional: when a field changes meaning, raise
                                              the revision; a draft kept under another one
                                              goes through upgrade(data) before it is restored
--}}
<script>
    window.VellixDraft = (() => {
        const VERSION = 1;
        // How long a burst of changes waits before touching storage. Typing a
        // quantity or holding a scanner fires a change per keystroke / per
        // scan; serialising a long cart for each would be the slowest thing on
        // the screen.
        const DEBOUNCE_MS = 400;

        const pending = new Map();
        const suspended = new Set();
        let warnedQuota = false;

        // Storage can be absent (blocked cookies, some private modes), so every
        // touch goes through here and a missing store simply means "no drafts".
        const store = () => {
            try {
                return window.localStorage;
            } catch (e) {
                return null;
            }
        };

        const isQuota = (e) => e && (e.name === 'QuotaExceededError' || e.name === 'NS_ERROR_DOM_QUOTA_REACHED' || e.code === 22 || e.code === 1014);

        const read = (key, maxAgeMs) => {
            const ls = store();
            if (! ls || ! key) return null;

            try {
                const raw = ls.getItem(key);
                if (! raw) return null;

                const draft = JSON.parse(raw);
                const valid = draft && draft.v === VERSION && typeof draft.savedAt === 'number' && draft.data !== undefined;
                const fresh = ! maxAgeMs || (Date.now() - draft.savedAt) <= maxAgeMs;

                if (valid && fresh) return draft;

                ls.removeItem(key);
            } catch (e) {
                try { ls.removeItem(key); } catch (err) {}
            }

            return null;
        };

        const clear = (key) => {
            const entry = pending.get(key);
            if (entry) {
                clearTimeout(entry.timer);
                pending.delete(key);
            }

            const ls = store();
            if (! ls || ! key) return;

            try { ls.removeItem(key); } catch (e) {}
        };

        const write = (key, data) => {
            const ls = store();
            if (! ls) return false;

            try {
                ls.setItem(key, JSON.stringify({ v: VERSION, savedAt: Date.now(), data }));

                return true;
            } catch (e) {
                if (! isQuota(e)) return false;

                // The write that failed left the PREVIOUS, smaller draft in
                // place. Restoring that would silently bring back an older
                // version with lines missing — worse than restoring nothing.
                try { ls.removeItem(key); } catch (err) {}

                if (! warnedQuota && window.FilamentNotification) {
                    warnedQuota = true;
                    new FilamentNotification()
                        .title('Draft could not be kept')
                        .body('This browser\'s storage is full, so unsaved work will not survive a refresh. Finish and save this one soon.')
                        .warning()
                        .send();
                }

                return false;
            }
        };

        const run = (key) => {
            const entry = pending.get(key);
            if (! entry) return;

            clearTimeout(entry.timer);
            pending.delete(key);

            if (suspended.has(key)) return;

            let data;
            try {
                data = entry.snapshot();
            } catch (e) {
                return;
            }

            if (data === null || data === undefined) {
                clear(key);
            } else {
                write(key, data);
            }
        };

        const schedule = (key, snapshot) => {
            if (! key || suspended.has(key)) return;

            const entry = pending.get(key);
            if (entry) clearTimeout(entry.timer);

            pending.set(key, { snapshot, timer: setTimeout(() => run(key), DEBOUNCE_MS) });
        };

        const flush = () => {
            for (const key of [...pending.keys()]) run(key);
        };

        // The debounce must never cost the last edit: a refresh inside the
        // window would otherwise drop exactly the change that made the user
        // reach for F5. pagehide covers reload / close / navigate;
        // visibilitychange covers mobile browsers that skip it when a tab is
        // discarded in the background.
        window.addEventListener('pagehide', flush);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') flush();
        });

        return {
            read,
            schedule,
            flush,
            clear,

            discard(key) {
                clear(key);
                suspended.add(key);
            },

            ago(savedAt) {
                const minutes = Math.max(0, Math.round((Date.now() - savedAt) / 60000));

                if (minutes < 1) return 'just now';
                if (minutes < 60) return minutes + ' min ago';
                if (minutes < 60 * 48) return Math.round(minutes / 60) + ' h ago';

                return Math.round(minutes / 1440) + ' d ago';
            },
        };
    })();

    window.vellixFormDraft = (config) => {
        const sanitizeItems = (data) => {
            const rows = data ? data[config.itemsPath] : null;
            if (! rows || typeof rows !== 'object') {
                return {};
            }

            return Object.fromEntries(Object.entries(rows).filter(([_, row]) => {
                return row && row[config.itemField] !== undefined && row[config.itemField] !== null && row[config.itemField] !== '';
            }));
        };

        // The initial repeater row is already mounted and its select is
        // entangled to its UUID. Keep mounted keys when restoring: $wire.$set
        // changes client state before Livewire replaces the old DOM.
        const restoreItems = (current, saved) => {
            const currentRows = current?.[config.itemsPath] ?? {};
            const currentKeys = Object.keys(currentRows);
            const reserved = new Set(currentKeys);
            const used = new Set();

            return Object.fromEntries(Object.entries(sanitizeItems(saved)).map(([savedKey, row], index) => {
                let key = currentKeys[index] ?? savedKey;
                if (used.has(key) || (index >= currentKeys.length && reserved.has(key))) {
                    let suffix = 1;
                    while (used.has(`${savedKey}-restored-${suffix}`) || reserved.has(`${savedKey}-restored-${suffix}`)) suffix++;
                    key = `${savedKey}-restored-${suffix}`;
                }
                used.add(key);

                return [key, { ...(currentRows[key] ?? {}), ...row }];
            }));
        };

        return {
            // { count, savedAt } while the "restored" strip is showing, else null.
            restored: null,

            rows(data) {
                return Object.values(sanitizeItems(data));
            },

            get label() {
                if (! this.restored) return '';

                const { count, savedAt } = this.restored;

                return 'Unsaved draft restored — ' + count + ' item' + (count === 1 ? '' : 's')
                    + ', saved ' + window.VellixDraft.ago(savedAt) + '. It is kept only in this browser until you save.';
            },

            async init() {
                const saved = window.VellixDraft.read(config.key, config.ttl);
                if (saved && config.revision) {
                    const { _revision, ...data } = saved.data;
                    saved.data = _revision === config.revision ? data : config.upgrade(data);
                }

                // A form opened pre-filled on purpose (e.g. an AI hand-off link)
                // must not be overwritten by whatever was left over from before.
                if (saved && ! config.skipRestore) {
                    const validSaved = {
                        ...saved.data,
                        [config.itemsPath]: sanitizeItems(saved.data),
                    };

                    if (this.rows(validSaved).length) {
                        try {
                            // Over the live state rather than in place of it, so a field
                            // added to the form since the draft was written keeps its
                            // default instead of vanishing. Setting `data` as a whole
                            // fires no field's afterStateUpdated hook (Filament only
                            // calls hooks on the exact path or a child of it) — the
                            // restored purchase order is not reset by the supplier's.
                            const current = JSON.parse(JSON.stringify(this.$wire.data ?? {}));

                            await this.$wire.$set('data', {
                                ...current,
                                ...validSaved,
                                [config.itemsPath]: restoreItems(current, validSaved),
                            });
                            this.restored = { count: this.rows(validSaved).length, savedAt: saved.savedAt };
                        } catch (e) {
                            console.error('Could not restore the saved draft.', e);
                        }
                    }
                }

                // Only after the restore: watching earlier would re-save the
                // half-empty default form over the very draft being restored.
                this.$wire.$watch('data', () => this.queue());
            },

            queue() {
                window.VellixDraft.schedule(config.key, () => {
                    const data = this.$wire.data;
                    const items = sanitizeItems(data);

                    if (! Object.keys(items).length) return null;

                    return { ...data, [config.itemsPath]: items, ...(config.revision ? { _revision: config.revision } : {}) };
                });
            },

            discard() {
                window.VellixDraft.discard(config.key);
                window.location.reload();
            },
        };
    };

    @foreach (\App\Support\DraftKey::pullCleared() as $draftKey)
        window.VellixDraft.clear(@js($draftKey));
    @endforeach
</script>
