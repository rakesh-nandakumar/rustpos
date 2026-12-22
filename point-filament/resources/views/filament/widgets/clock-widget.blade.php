{{--
"Full-fledged" dashboard clock. Same tenant-timezone resolution
(App\Services\CurrentContext::timezone()) as the topbar clock, so the two never disagree.
--}}
@php
    $context = app(\App\Services\CurrentContext::class);
    $timezone = $context->timezone();
    $localeTag = $context->localeTag();
@endphp
<x-filament-widgets::widget>
    <div
        x-data="{
            tz: @js($timezone),
            locale: @js($localeTag),
            now: new Date(),
            fmt(options) {
                try {
                    return new Intl.DateTimeFormat(this.locale, { timeZone: this.tz, ...options }).format(this.now);
                } catch (e) {
                    return new Intl.DateTimeFormat(undefined, options).format(this.now);
                }
            },
            parts() {
                const o = { hour: '2-digit', minute: '2-digit', second: '2-digit' };
                let p;
                try {
                    p = new Intl.DateTimeFormat(this.locale, { timeZone: this.tz, ...o }).formatToParts(this.now);
                } catch (e) {
                    p = new Intl.DateTimeFormat(undefined, o).formatToParts(this.now);
                }
                const get = (t) => p.find((x) => x.type === t)?.value ?? '';
                return { h: get('hour'), m: get('minute'), s: get('second'), ap: get('dayPeriod') };
            },
            progress() {
                const p = new Intl.DateTimeFormat('en-GB', { timeZone: this.tz, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).formatToParts(this.now);
                const g = (t) => parseInt(p.find((x) => x.type === t)?.value ?? '0', 10) % 24;
                return ((g('hour') * 3600 + g('minute') * 60 + g('second')) / 86400) * 100;
            },
            offset() {
                try {
                    const parts = new Intl.DateTimeFormat('en-US', { timeZone: this.tz, timeZoneName: 'shortOffset' }).formatToParts(this.now);
                    return parts.find((p) => p.type === 'timeZoneName')?.value ?? '';
                } catch (e) {
                    return '';
                }
            },
        }"
        x-init="setInterval(() => (now = new Date()), 1000)"
        class="vx-clock"
    >
        <span class="vx-clock-orb vx-clock-orb-1"></span>
        <span class="vx-clock-orb vx-clock-orb-2"></span>

        <div class="vx-clock-main">
            <div>
                <p class="vx-clock-date" x-text="fmt({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })"></p>

                <div class="vx-clock-digits" aria-live="off">
                    <span class="vx-clock-box" x-text="parts().h"></span>
                    <span class="vx-clock-colon">:</span>
                    <span class="vx-clock-box" x-text="parts().m"></span>
                    <span class="vx-clock-colon">:</span>
                    <span class="vx-clock-box vx-clock-box-sec" x-text="parts().s"></span>
                    <span class="vx-clock-ampm" x-show="parts().ap" x-text="parts().ap"></span>
                </div>
            </div>

            <div class="vx-clock-tz">
                <span class="vx-clock-chip">
                    <x-filament::icon icon="heroicon-m-globe-alt" class="vx-clock-ico" />
                    <span x-text="tz"></span>
                </span>
                <span class="vx-clock-offset" x-text="offset()"></span>
            </div>
        </div>

        <div class="vx-clock-day">
            <div class="vx-clock-day-label">
                <span>Day progress</span>
                <span x-text="Math.round(progress()) + '%'"></span>
            </div>
            <div class="vx-clock-track">
                <div class="vx-clock-fill" :style="`width:${progress()}%`"></div>
            </div>
        </div>
    </div>

    <style>
        .vx-clock {
            --clk-blue: #3b82f6;
            position: relative; overflow: hidden; color: #fff;
            padding: 1.6rem 1.9rem; border-radius: 1.25rem;
            background-color: #1e3a8a;
            background: linear-gradient(135deg, #1e3a8a 0%, #1d4ed8 100%);
            border: 1px solid rgb(255 255 255 / .12);
            box-shadow: 0 1px 2px rgb(0 0 0 / .06);
        }
        .vx-clock-orb { position: absolute; border-radius: 999px; pointer-events: none; background: #fff; }
        .vx-clock-orb-1 { width: 15rem; height: 15rem; right: -4rem; top: -7rem; opacity: .06; }
        .vx-clock-orb-2 { width: 10rem; height: 10rem; left: 30%; bottom: -6rem; opacity: .04; }

        .vx-clock-main {
            position: relative; z-index: 1;
            display: flex; flex-wrap: wrap; gap: 1.25rem;
            align-items: center; justify-content: space-between;
        }
        .vx-clock-date { font-size: .85rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #bfdbfe; }

        .vx-clock-digits { display: flex; align-items: center; gap: .4rem; margin-top: .6rem; }
        .vx-clock-box {
            min-width: 3.6rem; padding: .35rem .5rem; text-align: center;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 2.6rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums;
            border-radius: .8rem; background: rgb(255 255 255 / .08);
            border: 1px solid rgb(255 255 255 / .14); backdrop-filter: blur(8px);
        }
        .vx-clock-box-sec { color: #bfdbfe; }
        .vx-clock-colon { font-size: 2rem; font-weight: 700; opacity: .6; animation: vx-blink 1s steps(2, start) infinite; }
        .vx-clock-ampm {
            align-self: flex-start; margin: .5rem 0 0 .4rem; padding: .2rem .6rem;
            font-size: .75rem; font-weight: 700; border-radius: 999px; background: #fff; color: #1e40af;
        }

        .vx-clock-tz { display: flex; flex-direction: column; align-items: flex-end; gap: .4rem; }
        .vx-clock-chip {
            display: inline-flex; align-items: center; gap: .45rem; padding: .45rem .85rem;
            font-size: .82rem; font-weight: 600; border-radius: .75rem;
            background: rgb(255 255 255 / .1); border: 1px solid rgb(255 255 255 / .22);
        }
        .vx-clock-ico { width: 1.05rem; height: 1.05rem; color: #bfdbfe; }
        .vx-clock-offset { font-size: .78rem; font-weight: 600; color: #bfdbfe; }

        .vx-clock-day { position: relative; z-index: 1; margin-top: 1.3rem; }
        .vx-clock-day-label { display: flex; justify-content: space-between; margin-bottom: .35rem; font-size: .72rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; opacity: .75; }
        .vx-clock-track { height: .4rem; border-radius: 999px; background: rgb(255 255 255 / .14); overflow: hidden; }
        .vx-clock-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #93c5fd, #60a5fa); transition: width 1s linear; }

        /* Dark mode: flat translucent panel, matching the stat cards and account banner */
        .dark .vx-clock {
            background: rgb(255 255 255 / .03);
            border-color: rgb(255 255 255 / .08);
            box-shadow: none;
        }
        .dark .vx-clock-orb { background: var(--clk-blue); }
        .dark .vx-clock-orb-1 { opacity: .08; }
        .dark .vx-clock-orb-2 { opacity: .05; }
        .dark .vx-clock-date { color: rgb(156 163 175); }
        .dark .vx-clock-box { color: rgb(243 244 246); background: rgb(255 255 255 / .04); border-color: rgb(255 255 255 / .1); }
        .dark .vx-clock-box-sec { color: #93c5fd; }
        .dark .vx-clock-chip { color: rgb(229 231 235); background: rgb(255 255 255 / .05); border-color: rgb(255 255 255 / .12); }
        .dark .vx-clock-ico, .dark .vx-clock-offset { color: #93c5fd; }
        .dark .vx-clock-ampm { background: var(--clk-blue); color: #fff; }
        .dark .vx-clock-day-label { color: rgb(156 163 175); opacity: 1; }
        .dark .vx-clock-track { background: rgb(255 255 255 / .08); }
        .dark .vx-clock-fill { background: var(--clk-blue); }

        @keyframes vx-blink { 50% { opacity: .15; } }
        @media (max-width: 640px) {
            .vx-clock { padding: 1.2rem; }
            .vx-clock-box { min-width: 2.7rem; font-size: 1.9rem; }
            .vx-clock-tz { align-items: flex-start; }
        }
        @media (prefers-reduced-motion: reduce) {
            .vx-clock-colon { animation: none; }
            .vx-clock-fill { transition: none; }
        }
    </style>
</x-filament-widgets::widget>
