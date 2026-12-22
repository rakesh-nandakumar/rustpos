{{--
    Page-wide barcode-scanner capture.

    A USB HID scanner is, to the browser, a keyboard: it types the code
    character by character wherever the cursor happens to be, then sends
    Enter. This listens for that pattern on the whole document — not inside
    any one component — so a scan is never lost because focus was somewhere
    else (a card, a button, nothing at all) when it arrived.

    Consumers register a handler for the surface they own:

        window.VellixScan?.register(this.$root, (code) => {
            this.handleScan(code);
            return true;
        });

    `el` is used only to decide WHICH registered handler a scan belongs to
    when more than one is on the page — see resolve() below. A handler that
    declines a scan (a modal is open, the surface is disabled) should still
    return true: it has genuinely handled the scan by choosing to do nothing
    with it, which is different from "no handler exists at all" and stops
    the scan being tried against some unrelated, wrong surface.

    A second kind of consumer registers with registerPriority(): a handler
    that is not tied to one surface but to whatever the operator is typing
    INTO — the Filament searchable-select scan bridge (see
    scan-select-script.blade.php) is the only one. It is asked first, and
    claims the scan by returning true; returning false hands the scan back to
    the surface handlers below, unchanged. That ordering matters: a select
    dropdown open over the POS terminal must consume the scan itself rather
    than let the cart behind it swallow the code.

    An element that already owns its own Enter handling (the POS/Sales Order
    search boxes, the order-form grid header) carries `data-scan-ignore` so
    this listener steps aside entirely while it has focus — otherwise a scan
    typed into that box would be handled twice.

    EVERY OTHER FIELD: a scan must never land in one, full stop. A scanner is
    a keyboard, so if the cursor is sitting in a quantity box, a price box, a
    note — anything not marked `data-scan-ignore` — the digits type into it
    exactly as a human's would, and if the operator does not notice and
    clicks away, that field's `change` handler commits a barcode as a
    quantity or a price. That is corruption, not a display glitch, and it is
    exactly the "forget the cursor and move on fast" scenario this guards
    against.
    The fix does not try to tell a scan from typing on the first keystroke —
    it cannot, nothing distinguishes them yet. Instead it snapshots the field
    the moment a fresh sequence starts, keeps that snapshot live while the
    sequence still looks like ordinary typing, and the instant it crosses
    MIN_LENGTH keys inside the gap window — something no human reaches, see
    MAX_INTER_KEY_GAP_MS — it puts the field back exactly as it was and
    swallows every further keystroke up to the terminating Enter. At most
    MIN_LENGTH-1 characters ever touch the DOM, for under 70ms, and none of
    them survive to a blur.
--}}
@if (auth('web')->check())
    <script>
        (() => {
            if (window.__vellixScanCapture) {
                return;
            }

            window.__vellixScanCapture = true;

            // A human cannot type this fast. A scanner sends its whole code in
            // well under 100ms; MIN_LENGTH keeps a single accidental fast
            // keystroke (or a scan that never left the label prefix) from being
            // treated as a code by itself.
            const MAX_INTER_KEY_GAP_MS = 35;
            const MAX_TOTAL_DURATION_MS = 150;
            const MIN_LENGTH = 3;

            // A USB HID scanner reports an uppercase character exactly as a
            // keyboard would: Shift down, the letter, Shift up — so the
            // browser fires a genuine `keydown` for "Shift" itself before
            // every capital letter, same as CapsLock/Control/etc. would for
            // their own key. These must never be treated as the "operator
            // switched to typing something else" signal below, or a code
            // with more than one capital letter — every code this app itself
            // prints starts with several (LBL-, INV-, GRN-, a SKU) — loses
            // everything before its last Shift transition. See the reset()
            // on `event.key.length !== 1` further down.
            const MODIFIER_KEYS = new Set([
                'Shift', 'Control', 'Alt', 'AltGraph', 'Meta',
                'CapsLock', 'NumLock', 'ScrollLock', 'Fn', 'FnLock',
                'Hyper', 'Super', 'Symbol', 'SymbolLock',
            ]);

            const handlers = [];
            const priorityHandlers = [];

            function register(el, fn) {
                const entry = { el, fn };
                handlers.push(entry);

                return () => {
                    const i = handlers.indexOf(entry);
                    if (i !== -1) {
                        handlers.splice(i, 1);
                    }
                };
            }

            // A handler that decides from the focused element alone whether a
            // scan is its business. Returns true to claim the scan, anything
            // else to pass. Consulted before the surface handlers.
            function registerPriority(fn) {
                priorityHandlers.push(fn);

                return () => {
                    const i = priorityHandlers.indexOf(fn);
                    if (i !== -1) {
                        priorityHandlers.splice(i, 1);
                    }
                };
            }

            function resolve() {
                const active = document.activeElement;

                for (let i = handlers.length - 1; i >= 0; i--) {
                    if (handlers[i].el && active && handlers[i].el.contains(active)) {
                        return handlers[i].fn;
                    }
                }

                if (handlers.length === 0) {
                    return null;
                }

                return handlers[handlers.length - 1].fn;
            }

            function dispatch(code) {
                for (let i = priorityHandlers.length - 1; i >= 0; i--) {
                    try {
                        if (priorityHandlers[i](code) === true) {
                            return;
                        }
                    } catch (e) {
                        // A broken bridge must never eat the scan.
                        console.error('Scan priority handler failed:', e);
                    }
                }

                const fn = resolve();
                if (fn) {
                    fn(code);
                }
            }

            window.VellixScan = { register, registerPriority, dispatch };

            let buffer = '';
            let bufferStartedAt = 0;
            let lastKeyAt = 0;

            // Whichever field the current sequence started in, and what it
            // held right before the first keystroke — restored the instant
            // the sequence is confirmed as a scan (see below), and left
            // alone (never even read again) once a sequence turns out to be
            // ordinary typing.
            let snapshot = null;

            // Flips true the moment a buffered sequence looks unmistakably
            // like a scan — see the confirmation check below. From that
            // point every further keystroke of this sequence is swallowed
            // before the browser can insert it anywhere.
            let scanConfirmed = false;

            function reset() {
                buffer = '';
                bufferStartedAt = 0;
                snapshot = null;
                scanConfirmed = false;
            }

            function ownsItsOwnInput(target) {
                return !! (target && target.closest && target.closest('[data-scan-ignore]'));
            }

            function isTextEntryField(el) {
                if (! el) {
                    return false;
                }

                return el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable === true;
            }

            // Selection range access throws on input types that don't
            // support it (number, email, date, …) rather than returning
            // null — caught here so capturing/restoring it is never what
            // breaks the actual value restore.
            function selectionOf(el) {
                try {
                    return { start: el.selectionStart, end: el.selectionEnd };
                } catch (e) {
                    return { start: null, end: null };
                }
            }

            function captureSnapshot(target) {
                if (! isTextEntryField(target)) {
                    return null;
                }

                const range = selectionOf(target);

                return {
                    target,
                    value: target.isContentEditable ? target.textContent : target.value,
                    selectionStart: range.start,
                    selectionEnd: range.end,
                };
            }

            // Puts the field a confirmed scan started in back exactly as it
            // was, and fires a real `input` event so whatever framework is
            // bound to it (Alpine's x-on:input, in every case in this app)
            // sees the revert and drops any scratch state it derived from
            // the leaked keystrokes — see e.g. the POS/Sales Order cart's
            // `line._qtyText`.
            function restoreSnapshot() {
                if (! snapshot || ! document.contains(snapshot.target)) {
                    return;
                }

                const target = snapshot.target;
                const value = snapshot.value;

                if (target.isContentEditable) {
                    target.textContent = value;
                } else {
                    target.value = value;

                    try {
                        if (snapshot.selectionStart !== null && snapshot.selectionEnd !== null) {
                            target.setSelectionRange(snapshot.selectionStart, snapshot.selectionEnd);
                        }
                    } catch (e) {
                        // Restoring the cursor position is a nicety; the
                        // value above is the part that actually matters, and
                        // it is already fixed regardless of this outcome.
                    }
                }

                target.dispatchEvent(new Event('input', { bubbles: true }));
            }

            document.addEventListener(
                'keydown',
                (event) => {
                    // A bare modifier keydown carries no character and is not
                    // "the operator started doing something else" — it is
                    // metadata about the very next keystroke. Left completely
                    // untouched: no reset, no buffer write, no timing update,
                    // so the character it is shifting for continues whatever
                    // sequence was already in progress exactly as if this
                    // event had never fired.
                    if (MODIFIER_KEYS.has(event.key)) {
                        return;
                    }

                    if (event.ctrlKey || event.metaKey || event.altKey) {
                        reset();
                        return;
                    }

                    if (ownsItsOwnInput(event.target)) {
                        reset();
                        return;
                    }

                    const now = Date.now();
                    const gap = now - lastKeyAt;

                    if (buffer !== '' && gap > MAX_INTER_KEY_GAP_MS) {
                        reset();
                    }

                    if (event.key === 'Enter' || event.key === 'Tab') {
                        const elapsed = bufferStartedAt ? now - bufferStartedAt : 0;
                        const code = buffer;
                        reset();
                        lastKeyAt = now;

                        if (code.length >= MIN_LENGTH && elapsed <= MAX_TOTAL_DURATION_MS) {
                            event.preventDefault();
                            event.stopPropagation();
                            // Idempotent by this point in the ordinary case
                            // (confirmation already restored the field while
                            // buffering — see below); kept here too as the
                            // backstop for a code exactly MIN_LENGTH long,
                            // where Enter is the very next keystroke after
                            // the one that confirmed it.
                            restoreSnapshot();
                            dispatch(code);
                        }

                        return;
                    }

                    // A key that is not a single printable character (a bare
                    // modifier is already handled above — this is Backspace,
                    // an arrow key, Delete, …) never appears mid-scan — a real
                    // scanner sends nothing but the code and the terminator.
                    // Treat it as the human-typing signal it is.
                    if (event.key.length !== 1) {
                        reset();
                        lastKeyAt = now;
                        return;
                    }

                    if (buffer === '') {
                        bufferStartedAt = now;
                        // Snapshot whatever field this fresh sequence is
                        // landing in, before its first character is
                        // inserted. Ordinary typing takes this path on every
                        // first keystroke too — captured, then simply never
                        // acted on again, since scanConfirmed never flips
                        // for it (see MAX_INTER_KEY_GAP_MS: no sustained
                        // human typing is fast enough to reach MIN_LENGTH
                        // inside this window).
                        snapshot = captureSnapshot(event.target);
                    }

                    buffer += event.key;

                    if (! scanConfirmed && buffer.length >= MIN_LENGTH && (now - bufferStartedAt) <= MAX_TOTAL_DURATION_MS) {
                        scanConfirmed = true;
                        // Undoes whatever this sequence has leaked into the
                        // field so far (at most MIN_LENGTH-1 characters —
                        // this one is blocked below, before it ever reaches
                        // the DOM).
                        restoreSnapshot();
                    }

                    if (scanConfirmed) {
                        event.preventDefault();
                        event.stopPropagation();
                    }

                    lastKeyAt = now;
                },
                { capture: true },
            );
        })();
    </script>
@endif
