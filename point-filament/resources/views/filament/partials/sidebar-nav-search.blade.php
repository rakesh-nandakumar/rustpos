{{--
    Filters the sidebar's own navigation items client-side. Rendered at the
    SIDEBAR_NAV_START render hook, right above <ul class="fi-sidebar-nav-groups">
    (see vendor/filament/filament/resources/views/livewire/sidebar.blade.php).

    Replaces the topbar's global-search box (removed via ->globalSearch(false)
    on both panels): with this many navigation items, finding a menu by typing
    its name beats scanning collapsed groups. This searches LABELS only, not
    record data — an entirely different, much simpler feature than the global
    search it replaces.

    Plain DOM filtering rather than a Livewire/Alpine store rewrite of the nav
    itself: `.fi-sidebar-item` (label) and its wrapping `.fi-sidebar-group`
    (heading) carry no reactive state of their own in Filament's markup — only
    a group's `.fi-sidebar-group-items` <ul> does (the collapse/expand
    animation, via the `sidebar` Alpine store). Hiding/showing items and group
    <li>s directly is therefore safe; a matching item inside a group the user
    had collapsed is expanded through that same store (and re-collapsed when
    the search is cleared) so a hit is never hidden behind a closed group.

    x-show below hides this box on the desktop-collapsed (icon-only) rail,
    same as every other wide element in the sidebar — the logo text and each
    item's label are hidden the same way, off the same `$store.sidebar.isOpen`
    flag (see vendor/filament/filament/resources/views/livewire/sidebar.blade.php
    and .../components/sidebar/item.blade.php). Without it, this was the only
    thing in the rail NOT hiding: a bare `<input>` has no icon-sized content to
    shrink to, so with it always visible it alone forced the whole (auto-width)
    rail to stay exactly as wide as the search box even while "collapsed" —
    the "closes but the search bar keeps it wide" bug. Only an enter transition
    is defined (fade in, delayed to start once the rail is nearly done
    widening) — collapsing hides it instantly, matching the item-label
    convention, so the search box's own fade-out never competes with the
    rail's own width transition (see theme.css).

    Keyboard: Ctrl+K from anywhere on a page jumps to the box (not a bare /: a
    scanner types whatever the barcode holds, and Code 39 / 128 hold slashes); typing
    narrows the menu and marks the first match; ↑ ↓ walk the matches (or, with
    nothing typed, every visible item), Enter opens the marked one, Esc clears
    the box and then leaves it. From a menu item itself ↑ ↓ keep walking the
    menu, and ↑ from the first goes back up to the box.
--}}
@php
    $isSidebarCollapsibleOnDesktop = filament()->isSidebarCollapsibleOnDesktop();
    $isSidebarFullyCollapsibleOnDesktop = filament()->isSidebarFullyCollapsibleOnDesktop();
@endphp
<div
    @if ($isSidebarCollapsibleOnDesktop || $isSidebarFullyCollapsibleOnDesktop)
        x-show="$store.sidebar.isOpen"
        x-transition:enter="transition ease-out duration-150 delay-100"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
    @endif
    class="fi-sidebar-nav-search-ctn"
    style="padding: 0.75rem 0.75rem 0.25rem;"
>
    <div
        class="relative"
        x-data="{
            q: '',
            cursor: -1,
            autoExpanded: [],
            // The menu items that can be reached now: not filtered out, not in a collapsed group.
            links() {
                const root = document.getElementById('fi-main-sidebar');
                if (! root) return [];

                return [...root.querySelectorAll('.fi-sidebar-item:not([hidden]) a[href]')]
                    .filter((a) => a.offsetParent !== null && ! a.closest('[hidden]'));
            },
            mark(index) {
                const links = this.links();
                document.querySelectorAll('.fi-sidebar-item[data-nav-active]').forEach((li) => li.removeAttribute('data-nav-active'));
                this.cursor = links.length ? Math.max(-1, Math.min(links.length - 1, index)) : -1;
                if (this.cursor < 0) return;

                const link = links[this.cursor];
                link.closest('.fi-sidebar-item')?.setAttribute('data-nav-active', '');
                link.scrollIntoView({ block: 'nearest' });
            },
            step(direction) {
                this.mark(this.cursor < 0 ? (direction > 0 ? 0 : this.links().length - 1) : Math.max(0, this.cursor + direction));
            },
            async open() {
                // The filter runs on a short delay after typing: finish it first.
                this.run();
                await this.$nextTick();

                const links = this.links();
                const link = links[this.cursor >= 0 ? this.cursor : (this.q.trim() !== '' ? 0 : -1)];
                if (link) link.click();
            },
            clearOrLeave() {
                if (this.q !== '') {
                    this.q = '';
                    this.run();
                    this.mark(-1);
                    return;
                }
                this.mark(-1);
                this.$refs.search.blur();
            },
            focusSearch() {
                const reveal = () => { this.$refs.search.focus(); this.$refs.search.select(); };
                // On the icon-only rail the box is hidden: open the rail first.
                if (this.$refs.search.offsetParent === null && window.Alpine?.store('sidebar')?.open) {
                    Alpine.store('sidebar').open();
                    this.$nextTick(() => setTimeout(reveal, 160));
                    return;
                }
                reveal();
            },
            // ↑ ↓ on a menu item go to the next / previous one; ↑ from the first goes back to the box.
            walk(event) {
                if (! ['ArrowDown', 'ArrowUp'].includes(event.key) || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) return;

                const link = event.target.closest?.('.fi-sidebar-item a[href]');
                if (! link) return;

                const links = this.links();
                const at = links.indexOf(link);
                if (at < 0) return;

                event.preventDefault();
                if (event.key === 'ArrowUp' && at === 0) {
                    this.focusSearch();
                    return;
                }
                links[Math.max(0, Math.min(links.length - 1, at + (event.key === 'ArrowDown' ? 1 : -1)))].focus();
            },
            run() {
                const root = document.getElementById('fi-main-sidebar');
                if (! root) return;

                const query = this.q.trim().toLowerCase();
                const groups = root.querySelectorAll('.fi-sidebar-group');

                if (query === '') {
                    root.querySelectorAll('.fi-sidebar-item').forEach((li) => { li.hidden = false; });
                    groups.forEach((li) => { li.hidden = false; });

                    this.autoExpanded.forEach((label) => {
                        if (! Alpine.store('sidebar').groupIsCollapsed(label)) {
                            Alpine.store('sidebar').toggleCollapsedGroup(label);
                        }
                    });
                    this.autoExpanded = [];

                    return;
                }

                groups.forEach((groupLi) => {
                    let anyVisible = false;

                    groupLi.querySelectorAll('.fi-sidebar-item').forEach((itemLi) => {
                        const label = itemLi.querySelector('.fi-sidebar-item-label')?.textContent ?? '';
                        const matches = label.toLowerCase().includes(query);
                        itemLi.hidden = ! matches;
                        anyVisible = anyVisible || matches;
                    });

                    groupLi.hidden = ! anyVisible;

                    if (! anyVisible) return;

                    const label = groupLi.dataset.groupLabel;
                    if (! label) return;

                    if (Alpine.store('sidebar').groupIsCollapsed(label)) {
                        Alpine.store('sidebar').toggleCollapsedGroup(label);
                        this.autoExpanded.push(label);
                    }
                });
            },
        }"
        x-init="
            // Plain DOM listener: the menu is rendered by Filament, outside this component.
            document.getElementById('fi-main-sidebar')?.addEventListener('keydown', (event) => walk(event));
        "
        x-on:keydown.window="
            if ($event.defaultPrevented || $event.isComposing) return;
            if (($event.key === 'k' || $event.key === 'K') && ($event.ctrlKey || $event.metaKey) && ! $event.altKey && ! $event.shiftKey) {
                $event.preventDefault();
                focusSearch();
            }
        "
    >
        <svg class="pointer-events-none absolute inset-y-0 start-2.5 my-auto h-4 w-4 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
        </svg>
        <input
            type="search"
            x-ref="search"
            x-model="q"
            x-on:input.debounce.150ms="run(); $nextTick(() => mark(q.trim() === '' ? -1 : 0))"
            x-on:keydown.arrow-down.prevent="run(); step(1)"
            x-on:keydown.arrow-up.prevent="run(); step(-1)"
            x-on:keydown.enter.prevent="open()"
            x-on:keydown.escape.prevent="clearOrLeave()"
            placeholder="Search menu…  (Ctrl+K)"
            aria-label="Search navigation menu"
            class="fi-input block w-full rounded-lg border-none bg-gray-50 py-1.5 ps-8 pe-3 text-sm text-gray-900 shadow-sm ring-1 ring-gray-200 focus:ring-2 focus:ring-primary-600 dark:bg-white/5 dark:text-white dark:ring-white/10"
        >
    </div>
</div>

<style>
    /* The menu item ↑ ↓ / Enter in the search box will open. */
    .fi-sidebar-item[data-nav-active] > a {
        outline: 2px solid var(--primary-500, #6366f1);
        outline-offset: -2px;
        border-radius: 0.5rem;
    }
</style>
