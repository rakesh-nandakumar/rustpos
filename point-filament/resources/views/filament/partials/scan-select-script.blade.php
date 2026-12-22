{{--
    Scan-to-select for Filament's searchable dropdowns.

    THE PROBLEM
    Every "pick a product" / "pick the original invoice" field outside the two
    POS-style terminals is a Filament searchable <select> (see
    App\Filament\Support\ProductSelect and RelationSelect). A scanner types the
    code into the dropdown's search box exactly like a keyboard and then sends
    Enter — but Filament debounces the search and runs it against the server,
    so at the instant Enter lands the results have not arrived yet. Filament's
    own Enter handler sees `isSearching` and returns; the operator is left
    looking at the one row the scan found and has to click it by hand. Worse,
    the page-wide scan capture swallows that Enter first (it must, or the same
    scan gets handled twice), so on a Returns line nothing happens at all.

    WHAT THIS DOES
    Registers a priority handler with window.VellixScan: when a scan arrives
    while a Filament select's search box has focus, this owns it end to end —

      1. puts the scanned code in the box on its own (a scan is a fresh
         lookup, never an append to whatever was half-typed there),
      2. runs the search immediately, with the debounce skipped, and waits for
         the results instead of racing them,
      3. picks the row: an exact hit on the option's own label or value wins;
         otherwise a search that narrowed to exactly one row IS the exact hit
         a scanner produces, so it is taken too,
      4. says so when it cannot: "no match" and "several matches" are both
         reported, because a scan that quietly does nothing is the bug this
         replaces.

    Nothing here changes what a HUMAN typing gets. A typed query never trips
    the scan-speed heuristic in scan-capture-script, so Filament's own Enter
    handling still applies to it, untouched.

    A SECOND, SIMPLER BRIDGE LIVES HERE TOO
    scan-capture-script's snapshot/restore guard (see that file) exists to
    stop a scan from leaking into a quantity, price or note field — but it
    protects EVERY field that way, including a table's own search box and a
    filter's text input, which have nothing to leak into and nowhere to send
    the scan once swallowed: neither is a `data-scan-ignore` surface (they
    own no custom Enter handling of their own) nor a Filament select (the
    bridge above). Before this existed, a scan into the products table's
    search box — or any other resource's plain text filter — was captured,
    reverted, and then silently dropped on Enter, because dispatch() had
    nowhere registered to send it.
    searchFieldInFocus()/handlePlainSearch() below close that gap: a plain
    input living in Filament's own `.fi-ta-search-field` (the table search
    box every resource list renders) or `.fi-ta-filters` (a Filter's own
    schema, e.g. ProductResource's SKU/Name filters) gets the scanned code
    written in and a real `input` event fired, exactly what restoreSnapshot()
    already does elsewhere in this app — Livewire's own wire:model.live
    debounce on that field takes it from there, precisely as if it had been
    typed and then paused on. The search box additionally gets the Enter
    keyup its own template listens for (search-field.blade.php), so the
    result lands immediately instead of after the debounce.
    Explicitly excludes anything inside `.fi-select-input`: a select's search
    box is a plain `<input>` too (and a SelectFilter's lives inside
    `.fi-ta-filters`), so without that guard the two bridges would race for
    the same box. The select bridge above is the more specific one and always
    wins there.
--}}
@if (auth('web')->check())
    <script>
        (() => {
            if (window.__vellixScanSelect) {
                return;
            }

            window.__vellixScanSelect = true;

            // How long to wait for a debounced server search to come back
            // before giving up and telling the operator. Generous: a slow
            // query is still worth waiting for, a scan is not worth losing.
            const SEARCH_TIMEOUT_MS = 6000;
            const POLL_INTERVAL_MS = 25;

            function notify(status, title, body) {
                if (! window.FilamentNotification) {
                    return;
                }

                const notification = new window.FilamentNotification()
                    .title(title)
                    .status(status);

                if (body) {
                    notification.body(body);
                }

                notification.send();
            }

            /**
             * The search box of an open Filament select, or null. Filament
             * builds the dropdown inside the component's own `.fi-select-input`
             * root (see vendor/filament/forms/src/Components/Select.php), so
             * containment is all it takes to recognise one.
             */
            function searchInputInFocus() {
                const active = document.activeElement;

                if (! active || active.tagName !== 'INPUT') {
                    return null;
                }

                if (! active.closest('.fi-select-input-search-ctn')) {
                    return null;
                }

                return active.closest('.fi-select-input') ? active : null;
            }

            /**
             * The Select instance driving that box. It lives on the Alpine
             * component mounted on `.fi-select-input` — reaching for it there
             * rather than reimplementing the search/selection machinery is
             * what keeps this a bridge instead of a fork.
             */
            function selectInstanceFor(input) {
                const root = input.closest('.fi-select-input');

                if (! root || ! window.Alpine) {
                    return null;
                }

                try {
                    return window.Alpine.$data(root)?.select ?? null;
                } catch (e) {
                    return null;
                }
            }

            /** Options the operator could actually click right now. */
            function selectableOptions(select) {
                return select.getVisibleOptions().filter((option) => {
                    return option.getAttribute('aria-disabled') !== 'true'
                        && ! option.classList.contains('fi-disabled')
                        && option.getAttribute('data-value') !== null;
                });
            }

            function labelOf(option) {
                return (option.textContent || '').trim();
            }

            /**
             * Runs the select's own search for the code with the debounce
             * skipped, then resolves once it has settled.
             *
             * Local (non-server) searches settle inside handleSearch() itself,
             * so the first poll already sees them done.
             */
            async function runSearch(select, input, code) {
                input.value = code;

                if (select.searchTimeout) {
                    clearTimeout(select.searchTimeout);
                    select.searchTimeout = null;
                }

                const debounce = select.searchDebounce;
                select.searchDebounce = 0;

                try {
                    select.handleSearch({ target: input });
                } finally {
                    select.searchDebounce = debounce;
                }

                const deadline = Date.now() + SEARCH_TIMEOUT_MS;

                while (select.isSearching || select.searchTimeout) {
                    if (Date.now() > deadline) {
                        return false;
                    }

                    await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
                }

                return true;
            }

            async function handle(input, code) {
                const select = selectInstanceFor(input);

                if (! select || select.isDisabled) {
                    return;
                }

                if (! await runSearch(select, input, code)) {
                    notify('warning', 'Search timed out', 'Could not look up "' + code + '" — try again.');

                    return;
                }

                const options = selectableOptions(select);

                if (options.length === 0) {
                    notify('danger', 'No match', 'Nothing on this list matches "' + code + '".');

                    return;
                }

                // An exact hit on what the row actually says (an invoice
                // number, a product named by its code) beats position in the
                // list. Failing that, a search narrowed to a single row is the
                // exact hit — a scanned barcode or SKU is not in the visible
                // label, so "one row came back" is the only way to see it.
                const needle = code.trim().toLowerCase();
                const exact = options.find((option) => labelOf(option).toLowerCase() === needle
                    || (option.getAttribute('data-value') || '').toLowerCase() === needle);

                if (! exact && options.length > 1) {
                    notify(
                        'warning',
                        options.length + ' matches',
                        '"' + code + '" matches more than one row — pick the right one.',
                    );

                    return;
                }

                const chosen = exact ?? options[0];

                select.selectOption(chosen.getAttribute('data-value'));

                // A multi-select stays open for the next scan, so clear the
                // box the way a fresh dropdown would be. A single select has
                // already closed itself and moved focus to the button.
                if (select.isMultiple && select.searchInput) {
                    select.searchInput.value = '';
                    select.handleSearch({ target: select.searchInput });
                    select.searchInput.focus();
                }
            }

            if (window.VellixScan?.registerPriority) {
                window.VellixScan.registerPriority((code) => {
                    const input = searchInputInFocus();

                    if (! input) {
                        return false;
                    }

                    // Claimed synchronously; resolved asynchronously. The scan
                    // must never fall through to a surface handler behind the
                    // open dropdown while this is still waiting on the server.
                    handle(input, code);

                    return true;
                });
            }

            /**
             * A plain (non-select) search/filter text input: a resource
             * table's own search box, or a text filter in its filters panel.
             * Both are already wired to search on `input` — nothing here
             * needs picking from a list — so a scan just needs to land in the
             * box, unlike every OTHER field on the page (a quantity, a price,
             * a note) that scan-capture-script must keep a scan out of.
             *
             * Excludes anything inside `.fi-select-input`: a select's own
             * search box (including a SelectFilter's, which also lives inside
             * `.fi-ta-filters`) is the searchInputInFocus() bridge's job, not
             * this one.
             */
            function searchFieldInFocus() {
                const active = document.activeElement;

                if (! active || active.tagName !== 'INPUT') {
                    return null;
                }

                if (active.closest('.fi-select-input')) {
                    return null;
                }

                if (active.closest('.fi-ta-search-field') || active.closest('.fi-ta-filters')) {
                    return active;
                }

                return null;
            }

            /**
             * Writes the scanned code in and fires the same `input` event
             * typing would — the field's own wire:model.live debounce takes
             * it from there. The table's own search box additionally gets
             * the Enter keyup its template listens for directly (see
             * vendor/filament/tables/resources/views/components/search-field.blade.php's
             * `x-on:keyup="if ($event.key === 'Enter') { $wire.$refresh() }"`),
             * so the result lands immediately instead of after the debounce.
             */
            function handlePlainSearch(input, code) {
                input.value = code;
                input.dispatchEvent(new Event('input', { bubbles: true }));

                if (input.closest('.fi-ta-search-field')) {
                    input.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter', bubbles: true }));
                }
            }

            if (window.VellixScan?.registerPriority) {
                window.VellixScan.registerPriority((code) => {
                    const input = searchFieldInFocus();

                    if (! input) {
                        return false;
                    }

                    handlePlainSearch(input, code);

                    return true;
                });
            }
        })();
    </script>
@endif
