{{--
    POS customer-facing display — the outward screen of a dual-screen till.

    A bare, standalone document (see the `pos.customer-display` route): no
    Filament shell, no navigation, no app CSS. It is opened by the terminal
    into its own window, dragged onto the second monitor and left there for the
    shift, so it carries its own styling and its own small runtime rather than
    depending on anything the panel loads.

    It queries NOTHING. Every figure on it is pushed by the POS terminal over a
    same-origin BroadcastChannel keyed to that terminal's id (?t=), so two lanes
    running on one machine never cross-talk, and a display can be closed and
    reopened mid-sale without losing a line — it asks for the current state on
    connect and the terminal answers.

    The keypad is the only thing that talks back: the shopper types their
    loyalty-registered phone number, the TERMINAL resolves it against the
    customer list it already holds and attaches the customer to the sale, and
    the answer arrives here as ordinary state. This screen therefore never sees
    a customer record it was not handed, and never performs a lookup of its own.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $businessName }} — Customer Display</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <style>
        /* ── Tokens ─────────────────────────────────────────────────────── */
        :root {
            --ink:        #f5f7ff;
            --ink-soft:   #a9b2d0;
            --ink-faint:  #6f78a0;
            --bg:         #05060d;
            --panel:      rgba(255, 255, 255, 0.045);
            --panel-line: rgba(255, 255, 255, 0.09);
            --accent:     #7c8cff;
            --accent-2:   #35e6d0;
            --gold:       #ffcf6b;
            --danger:     #ff6b81;
            --ok:         #46e08a;
            --r-lg: 26px;
            --r-md: 18px;
            --pad: clamp(14px, 1.6vw, 30px);
        }

        * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }

        html, body {
            height: 100%;
            margin: 0;
            overflow: hidden;
            background: var(--bg);
            color: var(--ink);
            font-family: "Inter", "Segoe UI Variable Display", "Segoe UI", system-ui, -apple-system, "Helvetica Neue", Arial, sans-serif;
            font-variant-numeric: tabular-nums;
            -webkit-font-smoothing: antialiased;
            user-select: none;
        }

        /* ── Ambient backdrop: three slow aurora blobs over a deep field.
              This is what plays when no welcome clip is configured, and it
              also sits BEHIND the clip, so a video that fails to load leaves a
              living screen rather than a black rectangle. ─────────────────── */
        .cd-bg { position: fixed; inset: 0; overflow: hidden;
            background: radial-gradient(120% 90% at 50% -10%, #131a3d 0%, #080a17 45%, #05060d 100%); }
        .cd-blob { position: absolute; border-radius: 50%; filter: blur(70px); opacity: .5; will-change: transform; }
        .cd-blob.a { width: 46vw; height: 46vw; left: -8vw;  top: -12vw;   background: #4b3fd6; animation: drift-a 26s ease-in-out infinite; }
        .cd-blob.b { width: 38vw; height: 38vw; right: -6vw; top: 18vh;    background: #0e8f9d; animation: drift-b 32s ease-in-out infinite; }
        .cd-blob.c { width: 42vw; height: 42vw; left: 22vw;  bottom: -20vw; background: #8b3fb0; animation: drift-c 38s ease-in-out infinite; }
        @keyframes drift-a { 0%,100% { transform: translate3d(0,0,0) scale(1); }    50% { transform: translate3d(8vw, 6vh, 0) scale(1.14); } }
        @keyframes drift-b { 0%,100% { transform: translate3d(0,0,0) scale(1.05); } 50% { transform: translate3d(-7vw, 10vh, 0) scale(.9); } }
        @keyframes drift-c { 0%,100% { transform: translate3d(0,0,0) scale(.95); }  50% { transform: translate3d(6vw, -8vh, 0) scale(1.2); } }

        /* Fine grain, so the big flat gradients never band on a cheap panel. */
        .cd-grain { position: fixed; inset: -50%; opacity: .035; pointer-events: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='140' height='140'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='3'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
            animation: grain 6s steps(6) infinite; }
        @keyframes grain { 0%,100% { transform: translate(0,0) } 20% { transform: translate(-4%,3%) } 40% { transform: translate(3%,-5%) } 60% { transform: translate(-2%,-3%) } 80% { transform: translate(5%,2%) } }

        #particles { position: fixed; inset: 0; pointer-events: none; opacity: .55; }

        /* ── Shell ──────────────────────────────────────────────────────── */
        .cd-shell { position: relative; height: 100%; display: flex; flex-direction: column; }
        .cd-top { display: flex; align-items: center; gap: 16px; padding: var(--pad) var(--pad) 0; }
        .cd-brand { display: flex; align-items: baseline; gap: 12px; min-width: 0; }
        .cd-brand-name {
            font-size: clamp(19px, 2.1vw, 34px); font-weight: 800; letter-spacing: -.02em;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            background: linear-gradient(96deg, #fff 10%, var(--accent) 55%, var(--accent-2) 95%);
            -webkit-background-clip: text; background-clip: text; color: transparent;
        }
        .cd-brand-branch { font-size: clamp(11px, 1vw, 15px); color: var(--ink-faint); font-weight: 600; white-space: nowrap; }
        .cd-top-right { margin-inline-start: auto; display: flex; align-items: center; gap: 14px; }
        .cd-clock { text-align: end; line-height: 1.15; }
        .cd-clock b { display: block; font-size: clamp(16px, 1.6vw, 26px); font-weight: 700; }
        .cd-clock span { font-size: clamp(10px, .85vw, 13px); color: var(--ink-faint); font-weight: 600; letter-spacing: .04em; text-transform: uppercase; }

        .cd-link { display: flex; align-items: center; gap: 7px; font-size: 11px; font-weight: 700;
            color: var(--ink-faint); letter-spacing: .08em; text-transform: uppercase; }
        .cd-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--ok); animation: pulse 2.4s infinite; }
        .cd-link.off .cd-dot { background: var(--danger); animation: none; }
        @keyframes pulse { 0% { box-shadow: 0 0 0 0 rgba(70,224,138,.5) } 70% { box-shadow: 0 0 0 11px rgba(70,224,138,0) } 100% { box-shadow: 0 0 0 0 rgba(70,224,138,0) } }

        .cd-body { flex: 1; min-height: 0; padding: var(--pad); display: flex; gap: var(--pad); }

        .glass {
            background: var(--panel);
            border: 1px solid var(--panel-line);
            border-radius: var(--r-lg);
            backdrop-filter: blur(22px) saturate(150%);
            -webkit-backdrop-filter: blur(22px) saturate(150%);
        }

        /* ── Scene switching ────────────────────────────────────────────── */
        .scene { display: none; }
        .scene.on { display: flex; }
        .fade-up { animation: fadeUp .5s cubic-bezier(.2,.8,.25,1) both; }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(16px) } to { opacity: 1; transform: none } }

        /* ── IDLE ───────────────────────────────────────────────────────── */
        #scene-idle { flex: 1; min-height: 0; gap: var(--pad); }
        .idle-hero { flex: 1; min-width: 0; position: relative; overflow: hidden; display: flex;
            flex-direction: column; justify-content: flex-end; padding: clamp(22px, 3vw, 54px); }
        .idle-media { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: .55; }
        .idle-hero::after { content: ''; position: absolute; inset: 0;
            background: linear-gradient(180deg, rgba(5,6,13,.15) 0%, rgba(5,6,13,.55) 55%, rgba(5,6,13,.92) 100%); }
        .idle-hero > *:not(.idle-media) { position: relative; z-index: 1; }
        .idle-eyebrow { font-size: clamp(11px, 1vw, 15px); font-weight: 800; letter-spacing: .34em;
            text-transform: uppercase; color: var(--accent-2); margin-bottom: 12px; }
        .idle-line { font-size: clamp(30px, 4.6vw, 78px); font-weight: 800; line-height: 1.02; letter-spacing: -.03em; margin: 0; }
        .idle-sub { margin-top: 14px; font-size: clamp(13px, 1.35vw, 22px); color: var(--ink-soft); font-weight: 500; max-width: 30ch; }
        .rotator { display: block; animation: swap 6s ease-in-out infinite; }
        @keyframes swap { 0%,88% { opacity: 1; transform: none } 94% { opacity: 0; transform: translateY(-12px) } 95% { opacity: 0; transform: translateY(12px) } 100% { opacity: 1; transform: none } }

        .idle-marks { display: flex; gap: 10px; margin-top: clamp(18px, 2.4vw, 34px); flex-wrap: wrap; }
        .mark { display: flex; align-items: center; gap: 9px; padding: 10px 16px; border-radius: 999px;
            background: rgba(255,255,255,.06); border: 1px solid var(--panel-line);
            font-size: clamp(11px, 1vw, 14px); font-weight: 600; color: var(--ink-soft); }
        .mark svg { width: 17px; height: 17px; flex: none; color: var(--accent-2); }

        /* ── Keypad ─────────────────────────────────────────────────────── */
        .pad { width: clamp(300px, 30vw, 460px); flex: none; display: flex; flex-direction: column;
            padding: clamp(16px, 1.6vw, 26px); gap: clamp(10px, 1.1vw, 18px); }
        .pad[hidden] { display: none; }
        .pad-title { font-size: clamp(14px, 1.25vw, 20px); font-weight: 700; letter-spacing: -.01em; }
        .pad-note { font-size: clamp(11px, .95vw, 14px); color: var(--ink-faint); margin-top: 3px; line-height: 1.45; }
        .pad-screen { border-radius: var(--r-md); background: rgba(0,0,0,.35); border: 1px solid var(--panel-line);
            padding: clamp(12px, 1.2vw, 20px); text-align: center; }
        .pad-digits { font-size: clamp(24px, 2.7vw, 44px); font-weight: 800; letter-spacing: .1em; min-height: 1.25em; }
        .pad-digits .ph { color: rgba(255,255,255,.16); letter-spacing: .16em; }
        .pad-caret { display: inline-block; width: 2px; height: .95em; vertical-align: -.1em; margin-inline-start: 4px;
            background: var(--accent-2); animation: blink 1.05s steps(1) infinite; }
        @keyframes blink { 50% { opacity: 0 } }
        .pad-msg { margin-top: 8px; font-size: clamp(11px, 1vw, 15px); font-weight: 600; min-height: 1.4em; color: var(--ink-faint); }
        .pad-msg.bad { color: var(--danger); }
        .pad-msg.busy { color: var(--accent-2); }

        .pad-keys { display: grid; grid-template-columns: repeat(3, 1fr); gap: clamp(7px, .75vw, 13px); flex: 1; min-height: 0; }
        .key { border: 1px solid var(--panel-line); border-radius: var(--r-md); background: rgba(255,255,255,.055);
            color: var(--ink); font: inherit; font-size: clamp(19px, 1.9vw, 30px); font-weight: 700;
            display: flex; align-items: center; justify-content: center; cursor: pointer;
            transition: transform .09s ease, background .16s ease, border-color .16s ease;
            min-height: clamp(42px, 5.4vh, 74px); }
        .key:hover { background: rgba(255,255,255,.1); }
        .key:active { transform: scale(.955); background: rgba(124,140,255,.3); border-color: var(--accent); }
        .key.ghost { font-size: clamp(12px, 1.05vw, 16px); font-weight: 700; color: var(--ink-soft); letter-spacing: .04em; }
        .key.go { grid-column: span 3; background: linear-gradient(100deg, var(--accent) 0%, #5f6df0 45%, var(--accent-2) 130%);
            border-color: transparent; color: #050814; font-size: clamp(14px, 1.3vw, 20px); letter-spacing: .1em; text-transform: uppercase; }
        .key.go[disabled] { opacity: .35; pointer-events: none; }
        .key svg { width: 1.1em; height: 1.1em; }

        /* ── GREETING ───────────────────────────────────────────────────── */
        #scene-greet { flex: 1; align-items: center; justify-content: center; text-align: center; flex-direction: column; }
        .greet-ring { width: clamp(90px, 9vw, 150px); height: clamp(90px, 9vw, 150px); border-radius: 50%;
            display: grid; place-items: center; font-size: clamp(34px, 3.6vw, 58px); font-weight: 800; color: #050814;
            background: linear-gradient(135deg, var(--accent-2), var(--accent) 70%, var(--gold));
            box-shadow: 0 0 0 12px rgba(124,140,255,.1), 0 0 90px rgba(53,230,208,.35);
            animation: pop .7s cubic-bezier(.2,1.5,.4,1) both; }
        @keyframes pop { from { transform: scale(.3); opacity: 0 } to { transform: none; opacity: 1 } }
        .greet-hi { margin: clamp(18px,2vw,32px) 0 0; font-size: clamp(34px, 5.4vw, 92px); font-weight: 800; letter-spacing: -.035em; line-height: 1.02; }
        .greet-hi em { font-style: normal; background: linear-gradient(96deg, var(--accent-2), var(--accent) 60%, var(--gold));
            -webkit-background-clip: text; background-clip: text; color: transparent; }
        .greet-sub { margin-top: 12px; font-size: clamp(14px, 1.6vw, 26px); color: var(--ink-soft); font-weight: 500; }
        .greet-stats { display: flex; gap: clamp(10px, 1.4vw, 22px); margin-top: clamp(20px, 2.4vw, 38px); flex-wrap: wrap; justify-content: center; }
        .stat { padding: clamp(12px,1.3vw,20px) clamp(18px,2vw,34px); border-radius: var(--r-md);
            background: rgba(255,255,255,.055); border: 1px solid var(--panel-line); min-width: clamp(130px, 13vw, 210px); }
        .stat b { display: block; font-size: clamp(20px, 2.4vw, 40px); font-weight: 800; letter-spacing: -.02em; }
        .stat span { display: block; margin-top: 5px; font-size: clamp(10px, .85vw, 13px); font-weight: 700;
            letter-spacing: .16em; text-transform: uppercase; color: var(--ink-faint); }
        .stat.tier b { color: var(--gold); }

        /* ── SALE ───────────────────────────────────────────────────────── */
        #scene-sale { flex: 1; min-height: 0; gap: var(--pad); }
        .sale-main { flex: 1; min-width: 0; display: flex; flex-direction: column; overflow: hidden; }
        .sale-head { display: flex; align-items: center; gap: 12px;
            padding: clamp(13px,1.3vw,20px) clamp(16px,1.6vw,26px); border-bottom: 1px solid var(--panel-line); }
        .sale-head h2 { margin: 0; font-size: clamp(13px, 1.15vw, 18px); font-weight: 800;
            letter-spacing: .16em; text-transform: uppercase; color: var(--ink-soft); }
        .pill { margin-inline-start: auto; padding: 6px 13px; border-radius: 999px; background: rgba(124,140,255,.16);
            border: 1px solid rgba(124,140,255,.34); font-size: clamp(11px, .95vw, 14px); font-weight: 700; color: #c6ccff; }

        .lines { flex: 1; min-height: 0; overflow-y: auto; scrollbar-width: none; padding: 6px clamp(10px,1.1vw,16px); }
        .lines::-webkit-scrollbar { display: none; }
        .line { display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: clamp(10px,1.1vw,18px);
            padding: clamp(9px,1vw,15px) clamp(6px,.7vw,12px); border-bottom: 1px solid rgba(255,255,255,.045); }
        .line:last-child { border-bottom: 0; }
        .line.fresh { animation: freshIn .65s cubic-bezier(.2,.9,.25,1) both; }
        @keyframes freshIn {
            0%   { background: rgba(53,230,208,.22); transform: translateX(-14px); opacity: 0; }
            35%  { opacity: 1; transform: none; }
            100% { background: transparent; }
        }
        .line-qty { min-width: clamp(46px, 4.4vw, 70px); height: clamp(38px, 3.8vw, 58px); padding: 0 8px; border-radius: 14px;
            display: grid; place-items: center; font-size: clamp(15px, 1.5vw, 24px); font-weight: 800;
            background: rgba(255,255,255,.07); border: 1px solid var(--panel-line); }
        .line-name { font-size: clamp(14px, 1.45vw, 24px); font-weight: 600; line-height: 1.25; overflow: hidden;
            text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
        .line-meta { margin-top: 4px; font-size: clamp(10px, .9vw, 14px); color: var(--ink-faint);
            display: flex; gap: 9px; flex-wrap: wrap; align-items: center; }
        .tag { padding: 2px 9px; border-radius: 999px; font-weight: 700; font-size: .95em;
            background: rgba(53,230,208,.14); color: var(--accent-2); border: 1px solid rgba(53,230,208,.3); }
        .tag.deal { background: rgba(255,207,107,.14); color: var(--gold); border-color: rgba(255,207,107,.3); }
        .line-amt { text-align: end; }
        .line-amt b { font-size: clamp(15px, 1.55vw, 26px); font-weight: 800; letter-spacing: -.01em; }
        .line-amt s { display: block; font-size: clamp(10px, .9vw, 14px); color: var(--ink-faint); }

        .empty-cart { height: 100%; display: grid; place-content: center; justify-items: center; gap: 14px;
            color: var(--ink-faint); text-align: center; }
        .empty-cart svg { width: clamp(46px, 5vw, 78px); height: clamp(46px, 5vw, 78px); opacity: .3; }
        .empty-cart p { margin: 0; font-size: clamp(13px, 1.2vw, 19px); font-weight: 600; }

        .totals { border-top: 1px solid var(--panel-line); padding: clamp(12px,1.2vw,20px) clamp(16px,1.6vw,26px);
            background: rgba(0,0,0,.22); }
        .trow { display: flex; justify-content: space-between; align-items: baseline; gap: 16px;
            font-size: clamp(12px, 1.1vw, 17px); color: var(--ink-soft); padding: 3px 0; font-weight: 500; }
        .trow b { font-weight: 700; color: var(--ink); }
        .trow.save, .trow.save b { color: var(--accent-2); font-weight: 700; }
        .grand { display: flex; justify-content: space-between; align-items: center; gap: 16px;
            margin-top: clamp(8px,.9vw,14px); padding-top: clamp(10px,1vw,16px); border-top: 1px dashed rgba(255,255,255,.14); }
        .grand span { font-size: clamp(13px, 1.25vw, 20px); font-weight: 800; letter-spacing: .16em;
            text-transform: uppercase; color: var(--ink-soft); }
        .grand b { font-size: clamp(30px, 4.2vw, 68px); font-weight: 800; letter-spacing: -.035em; line-height: 1;
            background: linear-gradient(96deg, #fff 5%, var(--accent) 60%, var(--accent-2) 110%);
            -webkit-background-clip: text; background-clip: text; color: transparent; }
        .grand b.bump { animation: bump .38s cubic-bezier(.2,1.4,.4,1); }
        @keyframes bump { 50% { transform: scale(1.055) } }

        /* Sale-side rail: media, savings, loyalty, keypad */
        .rail { width: clamp(250px, 26vw, 400px); flex: none; display: flex; flex-direction: column; gap: var(--pad); min-height: 0; }
        .rail-media { flex: 1; min-height: clamp(110px, 16vh, 240px); border-radius: var(--r-lg); overflow: hidden;
            position: relative; border: 1px solid var(--panel-line); background: rgba(255,255,255,.03); }
        .rail-media video { width: 100%; height: 100%; object-fit: cover; opacity: .8; }
        .rail-card { padding: clamp(14px,1.4vw,22px); }
        .rail-label { font-size: clamp(10px, .85vw, 13px); font-weight: 800; letter-spacing: .18em;
            text-transform: uppercase; color: var(--ink-faint); }
        .rail-value { margin-top: 7px; font-size: clamp(21px, 2.2vw, 36px); font-weight: 800; letter-spacing: -.025em; display: block; }
        .rail-value.save { color: var(--accent-2); }
        .rail-foot { margin-top: 5px; font-size: clamp(11px, .95vw, 14px); color: var(--ink-faint); font-weight: 500; }
        .who { display: flex; align-items: center; gap: 12px; }
        .who-ring { width: clamp(38px,3.6vw,54px); height: clamp(38px,3.6vw,54px); border-radius: 50%; flex: none;
            display: grid; place-items: center; font-weight: 800; font-size: clamp(15px,1.5vw,22px); color: #050814;
            background: linear-gradient(135deg, var(--accent-2), var(--accent)); }
        .who-name { font-size: clamp(14px,1.35vw,21px); font-weight: 700; line-height: 1.2;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .who-sub { font-size: clamp(10px,.9vw,13px); color: var(--ink-faint); font-weight: 600; margin-top: 2px; }
        .pad.compact { width: auto; flex: none; }
        .pad.compact .pad-keys { flex: none; }
        .pad.compact .key { min-height: clamp(34px, 4.2vh, 54px); }

        /* ── PAYMENT ────────────────────────────────────────────────────── */
        #scene-pay { flex: 1; min-height: 0; gap: var(--pad); }
        .pay-main { flex: 1.35; display: flex; flex-direction: column; align-items: center; justify-content: center;
            gap: clamp(10px,1.2vw,20px); padding: clamp(20px,2.4vw,44px); text-align: center; }
        .pay-label { font-size: clamp(12px, 1.15vw, 18px); font-weight: 800; letter-spacing: .28em;
            text-transform: uppercase; color: var(--ink-faint); }
        .pay-amount { font-size: clamp(46px, 8.4vw, 150px); font-weight: 800; letter-spacing: -.045em; line-height: .95;
            background: linear-gradient(96deg, #fff 5%, var(--accent) 55%, var(--accent-2) 105%);
            -webkit-background-clip: text; background-clip: text; color: transparent; }
        .pay-grid { display: flex; gap: clamp(10px,1.2vw,20px); flex-wrap: wrap; justify-content: center; margin-top: clamp(8px,1vw,18px); }
        .pay-side { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: var(--pad); }
        .change { background: linear-gradient(135deg, rgba(70,224,138,.16), rgba(53,230,208,.08)); border-color: rgba(70,224,138,.35); }
        .change .rail-value { color: var(--ok); }

        /* ── THANK YOU ──────────────────────────────────────────────────── */
        #scene-done { flex: 1; align-items: center; justify-content: center; flex-direction: column;
            text-align: center; gap: clamp(10px,1.2vw,20px); }
        .tick { width: clamp(74px, 7.4vw, 124px); height: clamp(74px, 7.4vw, 124px); border-radius: 50%;
            display: grid; place-items: center; background: linear-gradient(135deg, var(--ok), var(--accent-2));
            box-shadow: 0 0 0 14px rgba(70,224,138,.09), 0 0 80px rgba(70,224,138,.3);
            animation: pop .6s cubic-bezier(.2,1.5,.4,1) both; }
        .tick svg { width: 55%; height: 55%; color: #04140b; }
        .done-title { margin: clamp(12px,1.4vw,24px) 0 0; font-size: clamp(30px, 5vw, 82px); font-weight: 800; letter-spacing: -.035em; }
        .done-sub { font-size: clamp(13px, 1.35vw, 21px); color: var(--ink-soft); font-weight: 500; }

        /* ── Waiting for the till ───────────────────────────────────────── */
        #scene-wait { flex: 1; align-items: center; justify-content: center; flex-direction: column; gap: 20px; text-align: center; }
        .spinner { width: 46px; height: 46px; border-radius: 50%; border: 3px solid rgba(255,255,255,.12);
            border-top-color: var(--accent-2); animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg) } }

        /* ── Fullscreen affordance: fades away and only returns on a mouse
              move, so it is never furniture on a screen the public sees. ─── */
        #fs { position: fixed; inset-block-end: 14px; inset-inline-end: 14px; z-index: 40;
            width: 42px; height: 42px; border-radius: 12px; display: grid; place-items: center; cursor: pointer;
            background: rgba(255,255,255,.07); border: 1px solid var(--panel-line); color: var(--ink-soft);
            opacity: 0; transition: opacity .45s ease; }
        #fs.show { opacity: .75; }
        #fs svg { width: 19px; height: 19px; }

        @media (prefers-reduced-motion: reduce) {
            *, *::after, *::before { animation-duration: .001ms !important; animation-iteration-count: 1 !important; transition-duration: .001ms !important; }
        }

        /* Portrait or small second monitors: stack instead of squeezing. */
        @media (max-aspect-ratio: 9/10), (max-width: 860px) {
            .cd-body { flex-direction: column; }
            #scene-idle, #scene-sale, #scene-pay { flex-direction: column; }
            .pad, .rail { width: auto; }
            .rail { flex-direction: row; flex-wrap: wrap; }
            .rail > * { flex: 1 1 40%; }
            .rail-media { display: none; }
        }
    </style>
</head>
<body>
    <div class="cd-bg" aria-hidden="true">
        <div class="cd-blob a"></div>
        <div class="cd-blob b"></div>
        <div class="cd-blob c"></div>
    </div>
    <canvas id="particles" aria-hidden="true"></canvas>
    <div class="cd-grain" aria-hidden="true"></div>

    <div class="cd-shell">
        <header class="cd-top">
            <div class="cd-brand">
                <div class="cd-brand-name">{{ $businessName }}</div>
                <div class="cd-brand-branch" id="branch"></div>
            </div>
            <div class="cd-top-right">
                <div class="cd-link" id="link"><i class="cd-dot"></i><span id="link-text">Connected</span></div>
                <div class="cd-clock"><b id="clock">--:--</b><span id="today"></span></div>
            </div>
        </header>

        <main class="cd-body">
            {{-- Waiting: the display is open but the terminal has not spoken yet. --}}
            <section class="scene on" id="scene-wait">
                <div class="spinner"></div>
                <div>
                    <div class="idle-eyebrow">Please wait</div>
                    <div class="done-sub">Connecting to the till…</div>
                </div>
            </section>

            {{-- Idle: attract loop, plus the loyalty keypad when it is switched on. --}}
            <section class="scene" id="scene-idle">
                <div class="idle-hero glass">
                    <video class="idle-media" id="hero-video" muted loop playsinline autoplay preload="auto"></video>
                    <div class="idle-eyebrow">Welcome to {{ $businessName }}</div>
                    <h1 class="idle-line"><span class="rotator" id="rotator">Welcome in.</span></h1>
                    <p class="idle-sub" id="idle-sub">Your items will appear here as they are scanned.</p>
                    <div class="idle-marks">
                        <div class="mark">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                            Every price shown live
                        </div>
                        <div class="mark">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 2 2.6 6.6L22 9.3l-5 4.8 1.3 7L12 17.8 5.7 21l1.3-7-5-4.8 7.4-.7z"/></svg>
                            Points on every purchase
                        </div>
                        <div class="mark">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M7 12h10M10 18h4"/></svg>
                            Discounts applied automatically
                        </div>
                    </div>
                </div>
                <aside class="pad glass" id="pad-idle" hidden></aside>
            </section>

            {{-- Greeting: the moment a loyalty number resolves to a name. --}}
            <section class="scene" id="scene-greet">
                <div class="greet-ring" id="greet-initial">·</div>
                <h1 class="greet-hi">Hi, <em id="greet-name">there</em>!</h1>
                <p class="greet-sub" id="greet-sub">Lovely to see you again.</p>
                <div class="greet-stats" id="greet-stats"></div>
            </section>

            {{-- Sale: the live basket. --}}
            <section class="scene" id="scene-sale">
                <div class="sale-main glass">
                    <div class="sale-head">
                        <h2>Your basket</h2>
                        <div class="pill" id="sale-count">0 items</div>
                    </div>
                    <div class="lines" id="lines"></div>
                    <div class="totals" id="totals"></div>
                </div>
                <aside class="rail" id="rail"></aside>
            </section>

            {{-- Payment: what is owed, what was tendered, what comes back. --}}
            <section class="scene" id="scene-pay">
                <div class="pay-main glass">
                    <div class="pay-label" id="pay-label">Amount due</div>
                    <div class="pay-amount" id="pay-amount">—</div>
                    <div class="pay-grid" id="pay-grid"></div>
                </div>
                <div class="pay-side" id="pay-side"></div>
            </section>

            {{-- Thank you. --}}
            <section class="scene" id="scene-done">
                <div class="tick">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                </div>
                <h1 class="done-title">Thank you!</h1>
                <p class="done-sub" id="done-sub"></p>
                <div class="greet-stats" id="done-stats"></div>
            </section>
        </main>
    </div>

    <button id="fs" type="button" title="Fullscreen" aria-label="Fullscreen">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3m8 0h3a2 2 0 0 0 2-2v-3"/></svg>
    </button>

    <script>
    (function () {
        'use strict';

        // Configuration handed over by the route. `numpad` is the SERVER's
        // answer, not the opener's — but the terminal's own live reading has
        // to agree before a keypad is drawn (see padAllowed), so a display
        // left open after the switch was turned off stops offering one.
        var CFG = {
            numpad:   @js((bool) $numpadEnabled),
            media:    @js($mediaUrl),
            currency: @js($currencySymbol ?: 'Rs.'),
        };

        // The terminal id travels in the URL so two lanes sharing one machine
        // (and therefore one BroadcastChannel origin) never see each other's
        // baskets.
        var TERMINAL = new URLSearchParams(location.search).get('t') || 'default';
        var CHANNEL = 'pos-customer-display:' + TERMINAL;

        // ── Transport. BroadcastChannel where it exists; a localStorage
        //    ping where it does not (older shop-floor browsers). Both windows
        //    are same-origin by construction, so the two behave identically
        //    for our purposes.
        function link(name, onMessage) {
            if ('BroadcastChannel' in window) {
                var bc = new BroadcastChannel(name);
                bc.onmessage = function (e) { onMessage(e.data); };
                return { post: function (m) { bc.postMessage(m); }, close: function () { bc.close(); } };
            }
            var KEY = 'bc:' + name;
            function onStorage(e) {
                if (e.key !== KEY || !e.newValue) return;
                try { onMessage(JSON.parse(e.newValue).m); } catch (err) {}
            }
            window.addEventListener('storage', onStorage);
            return {
                post: function (m) {
                    try { localStorage.setItem(KEY, JSON.stringify({ n: Math.random(), m: m })); } catch (err) {}
                },
                close: function () { window.removeEventListener('storage', onStorage); },
            };
        }

        var el = function (id) { return document.getElementById(id); };

        var state = null;      // last snapshot from the terminal
        var prevLines = {};    // key -> qty, to spot what just changed
        var prevTotal = null;
        var lastSeen = 0;      // ms of the last message, for the link light
        var greetUntil = 0;    // the greeting holds the screen until this time
        var typed = '';        // keypad buffer
        var lookup = { status: 'idle', message: '' };

        // ── Formatting. One money formatter, the tenant's own symbol: the
        //    shopper's screen must read exactly like the receipt they get.
        var CURRENCY = CFG.currency;
        function money(v) {
            var n = Number(v) || 0;
            return CURRENCY + ' ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function qty(v) {
            var n = Number(v) || 0;
            return Number.isInteger(n) ? String(n) : String(Math.round(n * 1000) / 1000);
        }
        function esc(s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
        function initialOf(name) {
            var t = String(name || '').trim();
            return t ? t.charAt(0).toUpperCase() : '·';
        }
        // Kindest reading of a name: "Perera Stores (Pvt) Ltd" greets better
        // as "Perera".
        function firstName(name) {
            var t = String(name || '').trim().replace(/\s*\(.*?\)\s*/g, ' ').trim();
            return t.split(/\s+/)[0] || t;
        }

        // ── Clock ───────────────────────────────────────────────────────
        function tickClock() {
            var now = new Date();
            el('clock').textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            el('today').textContent = now.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });
        }
        tickClock();
        setInterval(tickClock, 10000);

        // ── Rotating idle greeting ──────────────────────────────────────
        var GREETINGS = ['Welcome in.', 'Good to see you.', 'Take your time.', 'Happy shopping.', 'How can we help?'];
        var gi = 0;
        setInterval(function () {
            if (el('scene-idle').classList.contains('on')) {
                gi = (gi + 1) % GREETINGS.length;
                el('rotator').textContent = GREETINGS[gi];
            }
        }, 6000);

        // ── Attract-loop clip. Only attached when the tenant configured one;
        //    on any load error it is hidden so the ambient backdrop shows
        //    through instead of a dead black rectangle.
        function mountVideo(node) {
            if (!CFG.media || !node) return;
            node.src = CFG.media;
            node.addEventListener('error', function () { node.style.display = 'none'; });
            var p = node.play();
            if (p && p.catch) p.catch(function () {});
        }
        mountVideo(el('hero-video'));

        // ── Ambient particle field. Cheap: a few dozen dots, no collisions,
        //    and parked entirely while the window is hidden, so an idle lane
        //    costs nothing.
        (function particles() {
            var c = el('particles'), ctx = c.getContext('2d'), dots = [], raf = null;
            var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            function size() {
                c.width = window.innerWidth; c.height = window.innerHeight;
                dots = [];
                var n = reduce ? 0 : Math.min(70, Math.round(window.innerWidth / 26));
                for (var i = 0; i < n; i++) {
                    dots.push({
                        x: Math.random() * c.width, y: Math.random() * c.height,
                        r: Math.random() * 1.8 + 0.5,
                        vx: (Math.random() - 0.5) * 0.16, vy: -(Math.random() * 0.24 + 0.05),
                        a: Math.random() * 0.4 + 0.12,
                    });
                }
            }
            function frame() {
                ctx.clearRect(0, 0, c.width, c.height);
                for (var i = 0; i < dots.length; i++) {
                    var d = dots[i];
                    d.x += d.vx; d.y += d.vy;
                    if (d.y < -8) { d.y = c.height + 8; d.x = Math.random() * c.width; }
                    if (d.x < -8) d.x = c.width + 8;
                    if (d.x > c.width + 8) d.x = -8;
                    ctx.beginPath();
                    ctx.arc(d.x, d.y, d.r, 0, Math.PI * 2);
                    ctx.fillStyle = 'rgba(180,205,255,' + d.a + ')';
                    ctx.fill();
                }
                raf = requestAnimationFrame(frame);
            }
            size();
            window.addEventListener('resize', size);
            document.addEventListener('visibilitychange', function () {
                if (document.hidden) { cancelAnimationFrame(raf); raf = null; }
                else if (!raf && !reduce) frame();
            });
            if (!reduce) frame();
        })();

        // ── Fullscreen affordance ───────────────────────────────────────
        var fsTimer = null;
        document.addEventListener('mousemove', function () {
            el('fs').classList.add('show');
            clearTimeout(fsTimer);
            fsTimer = setTimeout(function () { el('fs').classList.remove('show'); }, 2600);
        }, { passive: true });
        el('fs').addEventListener('click', function () {
            if (document.fullscreenElement) document.exitFullscreen();
            else if (document.documentElement.requestFullscreen) document.documentElement.requestFullscreen();
        });

        // ── Scenes ──────────────────────────────────────────────────────
        var SCENES = ['wait', 'idle', 'greet', 'sale', 'pay', 'done'];
        var currentScene = 'wait';
        function scene(name) {
            if (currentScene === name) return;
            currentScene = name;
            SCENES.forEach(function (s) {
                var node = el('scene-' + s);
                node.classList.toggle('on', s === name);
                if (s === name) {
                    node.classList.remove('fade-up');
                    void node.offsetWidth;
                    node.classList.add('fade-up');
                }
            });
        }

        // ── Keypad ──────────────────────────────────────────────────────
        // Both ends must agree before one is drawn: the server rendered this
        // screen with the keypad on AND the terminal's live reading says so.
        function padAllowed() {
            return CFG.numpad && !!(state && state.numpad);
        }

        function padHost() {
            if (!padAllowed()) return null;
            if (currentScene === 'idle') return el('pad-idle');
            if (currentScene === 'sale') return el('pad-sale');
            return null;
        }

        var KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'back'];
        var BACK_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 5H9l-6 7 6 7h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1zM17 9l-5 6M12 9l5 6"/></svg>';

        function renderPad() {
            var idle = el('pad-idle');
            if (idle) idle.hidden = true;

            var host = padHost();
            if (!host) return;
            host.hidden = false;

            if (state && state.customer) {
                host.innerHTML =
                    '<div><div class="pad-title">You are signed in</div>' +
                    '<div class="pad-note">Points for this purchase are added to your account automatically.</div></div>' +
                    '<div class="who">' +
                        '<div class="who-ring">' + esc(initialOf(state.customer.name)) + '</div>' +
                        '<div style="min-width:0"><div class="who-name">' + esc(state.customer.name) + '</div>' +
                        '<div class="who-sub">' + esc(state.customer.tier || 'Member') + ' · ' + qty(state.customer.points) + ' pts</div></div>' +
                    '</div>' +
                    '<button class="key ghost" type="button" data-act="not-me" style="margin-top:auto">Not you? Start over</button>';
                return;
            }

            var digits = typed
                ? esc(typed).replace(/(\d{3})(?=\d)/g, '$1 ') + '<i class="pad-caret"></i>'
                : '<span class="ph">0 7 X X X X X X X</span>';

            var msgClass = lookup.status === 'notfound' ? ' bad' : (lookup.status === 'searching' ? ' busy' : '');
            var msg = lookup.message || 'Points are added to your account automatically.';

            var keys = KEYS.map(function (k) {
                if (k === 'clear') return '<button class="key ghost" type="button" data-key="clear">CLR</button>';
                if (k === 'back') return '<button class="key ghost" type="button" data-key="back">' + BACK_ICON + '</button>';
                return '<button class="key" type="button" data-key="' + k + '">' + k + '</button>';
            }).join('');

            host.innerHTML =
                '<div><div class="pad-title">Member? Enter your phone number</div>' +
                '<div class="pad-note">The number registered with your loyalty account.</div></div>' +
                '<div class="pad-screen"><div class="pad-digits">' + digits + '</div>' +
                '<div class="pad-msg' + msgClass + '">' + esc(msg) + '</div></div>' +
                '<div class="pad-keys">' + keys +
                '<button class="key go" type="button" data-key="go"' + (typed.length >= 7 ? '' : ' disabled') + '>Continue</button></div>';
        }

        function padPress(key) {
            if (!padAllowed()) return;
            if (key === 'clear') {
                typed = '';
                lookup = { status: 'idle', message: '' };
            } else if (key === 'back') {
                typed = typed.slice(0, -1);
                lookup = { status: 'idle', message: '' };
            } else if (key === 'go') {
                if (typed.length < 7) return;
                lookup = { status: 'searching', message: 'Looking you up…' };
                send({ type: 'lookup', phone: typed });
            } else if (/^\d$/.test(key)) {
                if (typed.length >= 15) return;
                typed += key;
                if (lookup.status !== 'idle') lookup = { status: 'idle', message: '' };
            }
            renderPad();
        }

        document.addEventListener('click', function (e) {
            var keyBtn = e.target.closest('[data-key]');
            if (keyBtn) { padPress(keyBtn.getAttribute('data-key')); return; }
            if (e.target.closest('[data-act="not-me"]')) {
                typed = '';
                lookup = { status: 'idle', message: '' };
                send({ type: 'clear-customer' });
            }
        });

        // Lane hardware often has a physical keypad that types into whatever
        // window has focus — accept it exactly as taps.
        document.addEventListener('keydown', function (e) {
            if (!padAllowed()) return;
            if (/^\d$/.test(e.key)) padPress(e.key);
            else if (e.key === 'Backspace') { e.preventDefault(); padPress('back'); }
            else if (e.key === 'Enter') padPress('go');
            else if (e.key === 'Escape' || e.key === 'Delete') padPress('clear');
        });

        // ── Rendering ───────────────────────────────────────────────────
        function renderLines(s) {
            var host = el('lines');

            if (!s.lines.length) {
                host.innerHTML =
                    '<div class="empty-cart">' +
                    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' +
                    '<path d="M3 3h2l2.6 12.4a2 2 0 0 0 2 1.6h8.7a2 2 0 0 0 2-1.6L22 7H6"/><circle cx="10" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/></svg>' +
                    '<p>Your items will appear here</p></div>';
                prevLines = {};
                return;
            }

            // Whatever the cashier just touched — a new line, or a quantity
            // that moved — gets the sweep-in highlight. Showing the shopper
            // the thing that just changed is the whole job of this screen.
            var grew = s.lines.length > Object.keys(prevLines).length;

            host.innerHTML = s.lines.map(function (l) {
                var was = prevLines[l.k];
                var fresh = was === undefined || Number(was) !== Number(l.qty);
                var meta = [];
                meta.push('<span>' + esc(qty(l.qty)) + (l.unit ? ' ' + esc(l.unit) : '') + ' × ' + money(l.price) + '</span>');
                if (l.deal) meta.push('<span class="tag deal">' + esc(l.deal) + '</span>');
                if (l.discount > 0.004) meta.push('<span class="tag">−' + money(l.discount) + '</span>');

                return '<div class="line' + (fresh ? ' fresh' : '') + '">' +
                    '<div class="line-qty">' + esc(qty(l.qty)) + '</div>' +
                    '<div style="min-width:0"><div class="line-name">' + esc(l.name) + '</div>' +
                    '<div class="line-meta">' + meta.join('') + '</div></div>' +
                    '<div class="line-amt"><b>' + money(l.net) + '</b>' +
                    (l.discount > 0.004 ? '<s>' + money(l.gross) + '</s>' : '') + '</div>' +
                    '</div>';
            }).join('');

            var next = {};
            s.lines.forEach(function (l) { next[l.k] = l.qty; });
            prevLines = next;

            // Follow the tail: a basket longer than the panel must not push
            // the item just scanned out of sight.
            if (grew) host.scrollTop = host.scrollHeight;
        }

        function renderTotals(s) {
            var t = s.totals;
            var rows = '';
            function row(label, value, cls) {
                rows += '<div class="trow' + (cls ? ' ' + cls : '') + '"><span>' + esc(label) + '</span><b>' + value + '</b></div>';
            }

            row('Subtotal', money(t.gross));
            if (t.savings > 0.004) row('You save', '−' + money(t.savings), 'save');
            if (t.vat > 0.004) row('VAT', money(t.vat));

            el('totals').innerHTML = rows +
                '<div class="grand"><span>Total</span><b id="grand-value">' + money(t.payable) + '</b></div>';

            // A total that moved should catch the eye without shouting.
            if (prevTotal !== null && Math.abs(prevTotal - t.payable) > 0.004) {
                var g = el('grand-value');
                if (g) { g.classList.add('bump'); setTimeout(function () { g.classList.remove('bump'); }, 400); }
            }
            prevTotal = t.payable;
        }

        function renderRail(s) {
            var cards = '';

            if (CFG.media) {
                cards += '<div class="rail-media"><video id="rail-video" muted loop playsinline autoplay preload="auto"></video></div>';
            }

            if (s.customer) {
                cards += '<div class="rail-card glass"><div class="who">' +
                    '<div class="who-ring">' + esc(initialOf(s.customer.name)) + '</div>' +
                    '<div style="min-width:0"><div class="who-name">' + esc(s.customer.name) + '</div>' +
                    '<div class="who-sub">' + esc(s.customer.tier || 'Member') + ' · ' + qty(s.customer.points) + ' points</div>' +
                    '</div></div></div>';
            }

            if (s.totals.savings > 0.004) {
                cards += '<div class="rail-card glass">' +
                    '<div class="rail-label">Saved on this bill</div>' +
                    '<span class="rail-value save">' + money(s.totals.savings) + '</span>' +
                    (s.cartRuleLabel ? '<div class="rail-foot">' + esc(s.cartRuleLabel) + '</div>' : '') +
                    '</div>';
            }

            // The keypad only takes rail space while nobody is identified —
            // once they are, the customer card above says everything.
            if (padAllowed() && !s.customer) {
                cards += '<aside class="pad compact glass" id="pad-sale"></aside>';
            }

            el('rail').innerHTML = cards;
            mountVideo(el('rail-video'));
        }

        function renderPay(s) {
            var p = s.payment || { tendered: 0, remaining: s.totals.payable, change: 0, methodLabel: '' };
            var settled = p.remaining <= 0.004 && p.tendered > 0.004;

            el('pay-label').textContent = settled ? 'Change due' : 'Amount due';
            el('pay-amount').textContent = money(settled ? p.change : p.remaining);

            var tiles = '';
            function tile(label, value, cls) {
                tiles += '<div class="stat glass' + (cls ? ' ' + cls : '') + '"><b>' + value + '</b><span>' + esc(label) + '</span></div>';
            }
            tile('Bill total', money(s.totals.payable));
            if (p.tendered > 0.004) tile('Tendered' + (p.methodLabel ? ' · ' + p.methodLabel : ''), money(p.tendered));
            if (s.totals.savings > 0.004) tile('You saved', money(s.totals.savings));
            el('pay-grid').innerHTML = tiles;

            var side = '<div class="rail-card glass"><div class="rail-label">Items</div>' +
                '<span class="rail-value">' + qty(s.count) + '</span>' +
                '<div class="rail-foot">' + s.lines.length + ' line' + (s.lines.length === 1 ? '' : 's') + ' in this basket</div></div>';

            if (s.customer) {
                side += '<div class="rail-card glass"><div class="who">' +
                    '<div class="who-ring">' + esc(initialOf(s.customer.name)) + '</div>' +
                    '<div style="min-width:0"><div class="who-name">' + esc(s.customer.name) + '</div>' +
                    '<div class="who-sub">' + qty(s.customer.points) + ' points before this purchase</div></div></div></div>';
            }

            if (settled && p.change > 0.004) {
                side += '<div class="rail-card glass change"><div class="rail-label">Please collect</div>' +
                    '<span class="rail-value">' + money(p.change) + '</span></div>';
            }

            el('pay-side').innerHTML = side;
        }

        function renderDone(s) {
            var d = s.done || {};
            el('done-sub').textContent = d.invoice
                ? 'Your receipt ' + d.invoice + ' is on its way.'
                : 'Please collect your receipt.';

            var tiles = '';
            function tile(label, value, cls) {
                tiles += '<div class="stat glass' + (cls ? ' ' + cls : '') + '"><b>' + value + '</b><span>' + esc(label) + '</span></div>';
            }
            if (d.total != null) tile('Paid', money(d.total));
            if (d.change > 0.004) tile('Your change', money(d.change), 'tier');
            if (d.savings > 0.004) tile('You saved today', money(d.savings));
            if (d.earned > 0.004) tile('Points earned', qty(d.earned), 'tier');
            if (d.earned > 0.004 && d.balance != null) tile('Points balance', qty(d.balance));
            el('done-stats').innerHTML = tiles;
        }

        function renderGreet(s) {
            var c = s.customer || {};
            el('greet-initial').textContent = initialOf(c.name);
            el('greet-name').textContent = firstName(c.name) || 'there';
            el('greet-sub').textContent = c.tier
                ? 'Welcome back — you are a ' + c.tier + ' member.'
                : 'Lovely to see you again.';

            var tiles = '';
            function tile(label, value, cls) {
                tiles += '<div class="stat' + (cls ? ' ' + cls : '') + '"><b>' + value + '</b><span>' + esc(label) + '</span></div>';
            }
            tile('Points available', qty(c.points || 0));
            if (c.tier) tile('Membership', esc(c.tier), 'tier');
            if (c.lifetime) tile('Lifetime points', qty(c.lifetime));
            el('greet-stats').innerHTML = tiles;
        }

        // Which screen the current snapshot calls for. The greeting wins for a
        // few seconds after an identification, then hands back to whatever the
        // sale is actually doing.
        function decideScene(s) {
            if (Date.now() < greetUntil) return 'greet';
            if (s.phase === 'complete') return 'done';
            if (s.phase === 'payment') return 'pay';
            if (s.lines.length) return 'sale';
            return 'idle';
        }

        function render() {
            var s = state;
            if (!s) { scene('wait'); return; }

            el('branch').textContent = s.shop.branch ? '· ' + s.shop.branch : '';
            if (s.shop.currency) CURRENCY = s.shop.currency;

            var want = decideScene(s);
            scene(want);

            if (want === 'sale') {
                el('sale-count').textContent = qty(s.count) + (Number(s.count) === 1 ? ' item' : ' items');
                renderLines(s);
                renderTotals(s);
                renderRail(s);
                renderPad();
            } else if (want === 'pay') {
                renderPay(s);
            } else if (want === 'done') {
                renderDone(s);
            } else if (want === 'greet') {
                renderGreet(s);
            } else {
                el('idle-sub').textContent = s.customer
                    ? 'Signed in as ' + s.customer.name + '. Your items will appear here.'
                    : 'Your items will appear here as they are scanned.';
                renderPad();
            }
        }

        // ── Wire ────────────────────────────────────────────────────────
        var chan = link(CHANNEL, function (msg) {
            if (!msg || typeof msg !== 'object') return;
            lastSeen = Date.now();

            if (msg.type === 'bye') {
                state = null;
                render();
                return;
            }

            if (msg.type !== 'state') return;

            var prev = state;
            state = msg.payload;

            // Somebody who was not there a moment ago has just been
            // identified — hold the greeting for a beat before the basket
            // takes the screen back.
            var was = prev && prev.customer ? String(prev.customer.id) : null;
            var now = state.customer ? String(state.customer.id) : null;
            if (now && now !== was) {
                greetUntil = Date.now() + 4200;
                typed = '';
                lookup = { status: 'idle', message: '' };
                setTimeout(render, 4300);
            }

            var incoming = state.lookup || null;
            if (incoming && incoming.status === 'notfound') {
                lookup = { status: 'notfound', message: incoming.message || 'We could not find that number.' };
                if (incoming.phone) typed = incoming.phone;
            } else if (lookup.status === 'searching' && (!incoming || incoming.status !== 'searching')) {
                lookup = { status: 'idle', message: '' };
            }

            render();
        });

        function send(msg) {
            msg.from = 'display';
            chan.post(msg);
        }

        // Ask for the current picture: a display opened mid-sale, or reopened
        // after being closed, must not sit blank until the next scan.
        send({ type: 'hello' });
        var helloTimer = setInterval(function () { if (!state) send({ type: 'hello' }); }, 1500);
        setTimeout(function () { clearInterval(helloTimer); }, 30000);

        // Link light. The terminal heartbeats, so silence means the till
        // window was closed or the machine went to sleep.
        setInterval(function () {
            var alive = lastSeen > 0 && (Date.now() - lastSeen) < 12000;
            el('link').classList.toggle('off', !alive);
            el('link-text').textContent = alive ? 'Connected' : 'Reconnecting';

            // Presence, both ways. Without this the till hears nothing after
            // the opening handshake and greys out its own toolbar light on a
            // display that is working perfectly. A silent till gets a fresh
            // "hello" instead, which is also how the display recovers its
            // state after the terminal reloads.
            send({ type: alive ? 'ping' : 'hello' });
        }, 3000);

        window.addEventListener('beforeunload', function () {
            send({ type: 'goodbye' });
            chan.close();
        });

        render();
    })();
    </script>
</body>
</html>
