<style>
    /* ---- Business snapshot: calm cards, one muted colour per card ---- */
    .vx-stat {
        --vx-accent: #5b8def;
        --vx-attn: var(--vx-accent);
        position: relative;
        overflow: hidden;
        background:
            radial-gradient(120% 90% at 100% 0%, color-mix(in srgb, var(--vx-attn) 7%, transparent), transparent 60%),
            #fff !important;
        border: 1px solid rgb(17 24 39 / 0.08) !important;
        border-radius: 0.875rem !important;
        box-shadow: 0 1px 2px rgb(0 0 0 / 0.03) !important;
        transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
    }

    /* one muted colour per card */
    .vx-sales       { --vx-accent: #4f9d86; } /* sage green  */
    .vx-collected   { --vx-accent: #4a86c8; } /* steel blue  */
    .vx-outstanding { --vx-accent: #c99a4a; } /* sand amber  */
    .vx-damage      { --vx-accent: #c0646e; } /* dusty rose  */
    .vx-invoices    { --vx-accent: #6c78c4; } /* indigo      */
    .vx-returns     { --vx-accent: #8a74b5; } /* soft violet */

    /* attention states override the card colour */
    .vx-warn  { --vx-attn: #d4a24c; }
    .vx-alert { --vx-attn: #c9646b; }

    /* accent line: left edge, grows on hover */
    .vx-stat::before {
        content: "";
        position: absolute;
        top: 0; left: 1.25rem;
        width: 2rem; height: 2px;
        border-radius: 0 0 2px 2px;
        background: var(--vx-attn);
        transition: width .3s ease;
    }
    .vx-stat::after { display: none !important; }

    /* hover */
    .vx-stat:hover {
        transform: translateY(-2px);
        border-color: color-mix(in srgb, var(--vx-attn) 38%, transparent) !important;
        box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--vx-attn) 45%, transparent) !important;
    }
    .vx-stat:hover::before { width: calc(100% - 2.5rem); }

    /* label: tinted with the card colour */
    .vx-stat .fi-wi-stats-overview-stat-label {
        color: color-mix(in srgb, var(--vx-attn) 65%, rgb(107 114 128)) !important;
        font-size: 0.7rem;
        font-weight: 600;
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    /* value: neutral so the numbers stay easy to read */
    .vx-stat .fi-wi-stats-overview-stat-value {
        color: rgb(17 24 39) !important;
        font-weight: 700;
        letter-spacing: -0.01em;
    }

    /* description: grey text, coloured icon */
    .vx-stat .fi-wi-stats-overview-stat-description {
        color: rgb(107 114 128) !important;
        font-size: 0.78rem;
    }
    .vx-stat .fi-wi-stats-overview-stat-description svg {
        color: var(--vx-attn) !important;
    }

    /* sparkline */
    .vx-stat canvas { opacity: 0.45; transition: opacity .25s ease; }
    .vx-stat:hover canvas { opacity: 0.75; }

    /* ---- Dark mode ---- */
    .dark .vx-stat {
        background:
            radial-gradient(120% 90% at 100% 0%, color-mix(in srgb, var(--vx-attn) 12%, transparent), transparent 60%),
            rgb(255 255 255 / 0.03) !important;
        border-color: rgb(255 255 255 / 0.08) !important;
        box-shadow: none !important;
    }
    .dark .vx-stat:hover {
        border-color: color-mix(in srgb, var(--vx-attn) 45%, transparent) !important;
        box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--vx-attn) 50%, transparent) !important;
    }
    .dark .vx-stat .fi-wi-stats-overview-stat-label {
        color: color-mix(in srgb, var(--vx-attn) 70%, rgb(156 163 175)) !important;
    }
    .dark .vx-stat .fi-wi-stats-overview-stat-value { color: rgb(243 244 246) !important; }
    .dark .vx-stat .fi-wi-stats-overview-stat-description { color: rgb(156 163 175) !important; }

    @media (prefers-reduced-motion: reduce) {
        .vx-stat, .vx-stat::before, .vx-stat canvas { transition: none; }
        .vx-stat:hover { transform: none; }
    }

    /* ---------- Low stock table ---------- */
    .fi-ta-row.vx-row > td:first-child { position: relative; }
    .fi-ta-row.vx-row > td:first-child::before {
        content: ""; position: absolute; inset: 0 auto 0 0; width: 4px;
        background: var(--vx-edge, #f59e0b);
    }
    .fi-ta-row.vx-row-low  { --vx-edge: #f59e0b; background: rgb(245 158 11 / .05); }
    .fi-ta-row.vx-row-crit { --vx-edge: #f97316; background: rgb(249 115 22 / .07); }
    .fi-ta-row.vx-row-out  { --vx-edge: #f43f5e; background: rgb(244 63 94 / .08); }
    .fi-ta-row.vx-row:hover { background: color-mix(in srgb, var(--primary-500) 10%, transparent); }

    /* ---------- Low stock table chrome ---------- */
    .vx-th-wrap { display: inline-flex; align-items: center; gap: .65rem; }
    .vx-th-icon {
        display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: .6rem; color: #fff;
        background: linear-gradient(135deg, #f59e0b, #f43f5e);
        box-shadow: 0 8px 16px -8px rgb(244 63 94 / .7);
    }

    .vx-pills { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .35rem; }
    .vx-pill { padding: .15rem .65rem; font-size: .72rem; font-weight: 700; border-radius: 999px; border: 1px solid transparent; }
    .vx-pill-warn { color: #d97706; background: rgb(245 158 11 / .14); border-color: rgb(245 158 11 / .3); }
    .vx-pill-out  { color: #e11d48; background: rgb(244 63 94 / .14);  border-color: rgb(244 63 94 / .3); }
    .vx-pill-mute { color: rgb(100 116 139); background: rgb(148 163 184 / .14); border-color: rgb(148 163 184 / .25); }

    /* Column headers: small, muted, uppercase, evenly padded */
    .fi-ta-header-cell { padding-block: .8rem; background: rgb(148 163 184 / .08); }
    .fi-ta-header-cell-label,
    .fi-ta-header-cell .fi-ta-header-cell-sort-btn {
        font-size: .68rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase;
        color: rgb(100 116 139);
    }
    .dark .fi-ta-header-cell-label { color: rgb(148 163 184); }

    /* Body cells get a little more breathing room */
    .fi-ta-row.vx-row > td { padding-block: .85rem; }

    /* Tighten the search row so it doesn't float in empty space */
    .fi-ta-header-toolbar { padding-block: .6rem; }
</style>
