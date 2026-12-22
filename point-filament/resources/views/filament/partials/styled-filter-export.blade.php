<div wire:ignore data-styled-filter-export>
    <style>
        /* Style native Filament export buttons to match styled filter button look */
        .fi-header-actions .fi-action-button,
        .fi-header-actions button:has(.fi-action-label),
        .fi-header-actions button:has(.fi-h-icon) {
            background: rgba(59, 130, 246, 0.12) !important;
            border: 1px solid rgba(59, 130, 246, 0.35) !important;
            color: #60a5fa !important;
        }
        .fi-header-actions .fi-action-button:hover,
        .fi-header-actions button:has(.fi-action-label):hover,
        .fi-header-actions button:has(.fi-h-icon):hover {
            background: rgba(59, 130, 246, 0.24) !important;
        }

        /* Style native-styled-export-btn class with full filter button styles */
        .native-styled-export-btn {
            display: inline-flex !important;
            flex-direction: row !important;
            align-items: center;
            justify-content: center;
            gap: 0.5rem !important;
            width: auto !important;
            height: 2.5rem !important;
            min-width: 0;
            padding: 0 1rem !important;
            border-radius: 0.5rem !important;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.2s;
            background: rgba(59, 130, 246, 0.12) !important;
            border: 1px solid rgba(59, 130, 246, 0.35) !important;
            color: #60a5fa !important;
        }
        .native-styled-export-btn:hover {
            background: rgba(59, 130, 246, 0.24) !important;
        }
        .native-styled-export-btn svg {
            width: 1.25rem !important;
            height: 1.25rem !important;
            flex-shrink: 0;
            margin: 0 !important;
            order: -1;
        }

        /* Hide the custom styled export button wrapper on all pages EXCEPT invoices */
        /* This is handled in the JavaScript below */

        /* ── Shared look for the Filter button ── */
        button[aria-label="Filter"],
        button[title="Filter"],
        .report-export-btn {
            display: inline-flex !important;
            flex-direction: row !important;
            align-items: center;
            justify-content: center;
            gap: 0.5rem !important;
            width: auto !important;
            height: 2.5rem !important;
            min-width: 0;
            padding: 0 1rem !important;
            border-radius: 0.5rem !important;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.2s;
            background: rgba(59, 130, 246, 0.12) !important;
            border: 1px solid rgba(59, 130, 246, 0.35) !important;
            color: #60a5fa !important;
        }
        button[aria-label="Filter"]:hover,
        button[title="Filter"]:hover,
        .report-export-btn:hover,
        .report-export-btn.is-active {
            background: rgba(59, 130, 246, 0.24) !important;
        }

        /* Same icon size on both buttons */
        button[aria-label="Filter"] svg,
        button[title="Filter"] svg,
        .report-export-btn svg {
            width: 1.25rem !important;
            height: 1.25rem !important;
            flex-shrink: 0;
            margin: 0 !important;
        }

        /* Both buttons: icon FIRST (order -1), then the text */
        button[aria-label="Filter"] svg,
        button[title="Filter"] svg,
        .report-export-btn svg {
            order: -1;
        }
        button[aria-label="Filter"]::before,
        button[title="Filter"]::before {
            content: attr(data-filter-label);
            order: 0;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1;
        }
        /* fallback before JS runs */
        button[aria-label="Filter"]:not([data-filter-label])::before,
        button[title="Filter"]:not([data-filter-label])::before {
            content: 'Open Filter';
        }

        /* Space between Filter and Export so the "0" badge doesn't overlap */
        .report-export-wrap {
            display: inline-flex;
            align-items: center;
            margin-inline-start: 1rem;
        }

        /* ── Export panel: sits in the SAME place as the filter panel ── */
        .report-export-panel {
            padding: 1.25rem 1.5rem 1.5rem;
            border-bottom: 1px solid rgba(156, 163, 175, 0.2);
        }
        .report-export-title {
            font-size: 0.9375rem;
            font-weight: 600;
            margin-bottom: 0.875rem;
        }
        .report-export-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
        }

        /* Option buttons: identical to Filter & Export/Print (all blue) */
        .report-export-item {
            display: inline-flex;
            flex-direction: row;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            height: 2.5rem;
            padding: 0 1rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.2s;
            color: #60a5fa;
            background: rgba(59, 130, 246, 0.12);
            border: 1px solid rgba(59, 130, 246, 0.35);
        }
        .report-export-item svg {
            width: 1.25rem;
            height: 1.25rem;
            flex-shrink: 0;
            order: -1;
        }
        .report-export-item:hover {
            background: rgba(59, 130, 246, 0.24);
        }
        .report-export-item:active { transform: translateY(1px); }

        /* ── Hide Filament's default export buttons ── */
        .hide-filament-export {
            display: none !important;
        }
    </style>

    {{-- Export/Print BUTTON (moved next to the Filter button by the script below) --}}
    <div wire:ignore
         data-export-wrapper
         class="report-export-wrap"
         x-data="{ open: false }"
         x-on:click.stop
         x-on:report-export-open.window="open = true"
         x-on:report-export-close.window="open = false"
         style="display: inline-flex !important;">
        <button type="button"
                class="report-export-btn"
                :class="{ 'is-active': open }"
                :aria-expanded="open"
                data-export-trigger>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" />
            </svg>
            Export/Print
        </button>
    </div>

    {{-- Export/Print OPTIONS PANEL (moved to the filter panel's position by the script below) --}}
    <div wire:ignore
         data-export-panel
         class="report-export-panel"
         x-data="{ open: false }"
         x-show="open"
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 -translate-y-1"
         x-transition:enter-end="opacity-100 translate-y-0"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="opacity-100 translate-y-0"
         x-transition:leave-end="opacity-0 -translate-y-1"
         x-on:report-export-open.window="open = true"
         x-on:report-export-close.window="open = false"
         style="display: none;">
        <div class="report-export-title">Export / Print</div>

        <div class="report-export-actions">
            <button type="button" class="report-export-item pdf" x-on:click="window.dispatchEvent(new CustomEvent('report-export-done')); $wire.exportPdf()">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                Export PDF
            </button>
            <button type="button" class="report-export-item csv" x-on:click="window.dispatchEvent(new CustomEvent('report-export-done')); $wire.exportCsv()">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg>
                Export CSV
            </button>
            <button type="button" class="report-export-item xlsx" x-on:click="window.dispatchEvent(new CustomEvent('report-export-done')); $wire.exportXlsx()">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.375 19.5h17.25m-17.25 0a1.125 1.125 0 01-1.125-1.125M3.375 19.5h7.5c.621 0 1.125-.504 1.125-1.125m-9.75 0V5.625m0 12.75v-1.5c0-.621.504-1.125 1.125-1.125m18.375 2.625V5.625m0 12.75c0 .621-.504 1.125-1.125 1.125m1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125m0 3.75h-7.5A1.125 1.125 0 0112 18.375m9.75-12.75c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125m19.5 0v1.5c0 .621-.504 1.125 1.125 1.125M2.25 5.625v1.5c0 .621.504 1.125 1.125 1.125m0 0h17.25m-17.25 0h7.5c.621 0 1.125-.504 1.125 1.125M3.375 8.25c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125m17.25-3.75h-7.5c-.621 0-1.125.504-1.125 1.125m8.625-1.125c.621 0 1.125.504 1.125 1.125v1.5c0 .621-.504 1.125-1.125 1.125m-17.25 0h7.5M12 10.875v-1.5m0 1.5c0 .621-.504 1.125-1.125 1.125M12 10.875c0 .621.504 1.125 1.125 1.125m-2.25 0c.621 0 1.125-.504 1.125 1.125M13.125 12h7.5m-7.5 0c-.621 0-1.125.504-1.125 1.125M20.625 12c.621 0 1.125.504 1.125 1.125v1.5c0 .621-.504 1.125-1.125 1.125m-17.25 0h7.5M12 14.625v-1.5m0 1.5c0 .621-.504 1.125-1.125 1.125M12 14.625c0 .621.504 1.125 1.125 1.125m-2.25 0c.621 0 1.125-.504 1.125 1.125m0 1.5v-1.5m0 0c0-.621.504-1.125 1.125-1.125m0 0h7.5" /></svg>
                Export XLSX
            </button>
            <button type="button" class="report-export-item json" x-on:click="window.dispatchEvent(new CustomEvent('report-export-done')); $wire.exportJson()">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 6.75L22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3l-4.5 16.5" /></svg>
                Export JSON
            </button>
            <button type="button" class="report-export-item print" x-on:click="window.dispatchEvent(new CustomEvent('report-export-done')); $wire.printReceipt()">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z" /></svg>
                Print
            </button>
        </div>
    </div>

    <script>
    (function () {
        const area = document.body;
        if (!area) return;

        // Hide the custom styled export button wrapper on ALL pages
        const exportWrapper = area.querySelector('[data-export-wrapper]');
        const exportPanel = area.querySelector('[data-export-panel]');
        if (exportWrapper) exportWrapper.style.display = 'none';
        if (exportPanel) exportPanel.style.display = 'none';
        
        // Hide print button on ReturnBox page
        const path = window.location.pathname;
        const isReturnBox = path.match(/\/return-box/);
        if (isReturnBox) {
            const buttons = area.querySelectorAll('.native-styled-export-btn');
            buttons.forEach(btn => btn.style.display = 'none');
        }
        
        return;

        // Keep our own references: Livewire may remove these nodes during a re-render
        const wrapperEl = area.querySelector('[data-export-wrapper]');
        const panelEl   = area.querySelector('[data-export-panel]');

        const FILTER_BTN = 'button[aria-label="Filter"], button[title="Filter"]';
        let userClosed = false;
        let exportOpen = false;

        function openFilters() {
            if (filtersVisible()) return; // already open
            const btn = area.querySelector(FILTER_BTN);
            if (btn) btn.click();
        }

        const filtersEl = () => area.querySelector('.fi-ta-filters');

        const tableData = () => {
            const t = area.querySelector('.fi-ta');
            if (!t || !window.Alpine) return null;
            try { return Alpine.$data(t); } catch (e) { return null; }
        };

        // Is the filter panel actually visible on screen?
        function filtersVisible() {
            const f = filtersEl();
            return !!(f && f.offsetParent !== null && f.getBoundingClientRect().height > 0);
        }

        function closeFilters() {
            if (filtersVisible()) {
                const btn = area.querySelector(FILTER_BTN);
                if (btn) btn.click();
            }
        }

        function updateFilterButtonText() {
            const btn = area.querySelector(FILTER_BTN);
            if (!btn) return;
            const label = filtersVisible() ? 'Close Filter' : 'Open Filter';
            if (btn.getAttribute('data-filter-label') !== label) {
                btn.setAttribute('data-filter-label', label);
            }
        }

        function setExport(open) {
            exportOpen = open;
            if (!open) userClosed = false;
            window.dispatchEvent(new CustomEvent(open ? 'report-export-open' : 'report-export-close'));
            setTimeout(updateFilterButtonText, 120);
        }

        // Put the Export button next to Filter, and the export panel where the filter panel is
        function place() {
            const wrapper = wrapperEl;
            const panel   = panelEl;
            if (!wrapper || !panel) return;

            const fBtn = area.querySelector(FILTER_BTN);

            if (fBtn) {
                const anchor = fBtn.closest('.fi-dropdown') || fBtn;
                if (!wrapper.isConnected || anchor.nextElementSibling !== wrapper) {
                    anchor.after(wrapper);
                }
                const eBtn = wrapper.querySelector('.report-export-btn');
                if (eBtn) {
                    wrapper.style.transform = '';
                    const delta = fBtn.getBoundingClientRect().top - eBtn.getBoundingClientRect().top;
                    if (Math.abs(delta) > 0.5) {
                        wrapper.style.transform = 'translateY(' + delta + 'px)';
                    }
                }
            } else if (!wrapper.isConnected) {
                // AboveContent layout: no filter button, place in filter area
                const f = filtersEl();
                if (f) {
                    const filterSection = f.closest('.fi-section');
                    if (filterSection) {
                        if (!filterSection.contains(wrapper)) {
                            filterSection.appendChild(wrapper);
                        }
                    }
                }
            }

            const f = filtersEl();
            if (f) {
                const anchor = f.closest('[x-show]') || f;
                if (!panel.isConnected || anchor.previousElementSibling !== panel) {
                    anchor.before(panel);
                }
            }
        }

        // Hide Filament's own export buttons - but not on Invoices (we want native buttons there)
        function hideFilamentExportButtons() {
            const path = window.location.pathname;
            if (path.match(/\/invoices/)) return; // don't hide on invoices
            
            document.querySelectorAll('button').forEach(btn => {
                if (btn.closest('[data-export-wrapper]') || btn.closest('[data-export-panel]')) return;
                if ((btn.textContent || '').toLowerCase().includes('export')) {
                    btn.classList.add('hide-filament-export');
                }
            });
        }

        let queued = false;
        function schedule() {
            if (queued) return;
            queued = true;
            requestAnimationFrame(() => {
                queued = false;
                place();
                updateFilterButtonText();
                hideFilamentExportButtons();
            });
        }

        function whenReady(cb) {
            if (document.querySelector('.fi-ta')) cb();
            else setTimeout(() => whenReady(cb), 50);
        }

        whenReady(() => {
            schedule();
            setTimeout(schedule, 100);
            setTimeout(schedule, 500);
        });

        new MutationObserver(schedule).observe(area, { childList: true, subtree: true });

        // Clicks
        area.addEventListener('click', function (e) {
            // Export button
            if (e.target.closest('[data-export-trigger]')) {
                e.stopPropagation();
                if (exportOpen) {
                    setExport(false);
                } else {
                    userClosed = true;
                    closeFilters();
                    setExport(true);
                }
                return;
            }

            // Filter button clicked by the user
            const fBtn = e.target.closest(FILTER_BTN);
            if (fBtn && !fBtn.closest('[data-export-wrapper]') && e.isTrusted) {
                userClosed = filtersVisible() && !exportOpen;
                if (exportOpen) setExport(false);
            }

            setTimeout(updateFilterButtonText, 120);
        }, true);

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && exportOpen) setExport(false);
        });

        document.addEventListener('DOMContentLoaded', schedule);
        document.addEventListener('livewire:navigated', schedule);
        window.addEventListener('resize', schedule);
        window.addEventListener('report-export-done', () => setExport(false));

        // Open filters on page load and after navigation
        setTimeout(openFilters, 500);
        document.addEventListener('livewire:navigated', () => setTimeout(openFilters, 500));

        setInterval(() => {
            if (wrapperEl) wrapperEl.style.display = 'inline-flex';
            schedule();
        }, 200);
    })();
    </script>
</div>
