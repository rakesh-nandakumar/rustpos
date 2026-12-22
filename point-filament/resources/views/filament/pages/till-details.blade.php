<x-filament-panels::page>
    @if (\App\Filament\Resources\TAInvoiceResource\Pages\TillDetails::canViewTillDetails())
    <span wire:poll.5s="refreshDashboard" class="hidden" aria-hidden="true"></span>

    {{-- Scoped styles: work without rebuilding a Filament theme --}}
    <style>
        .td { --card:#fff; --line:#dbe3ea; --ink:#0f2233; --muted:#5b6b7a; --soft:#f3f6f9; display:flex; flex-direction:column; gap:1.5rem; color:var(--ink); }
        .dark .td { --card:#14202b; --line:#263746; --ink:#eef4f8; --muted:#94a7b8; --soft:#1a2a37; }
        .td dd, .td-num { font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
        .td h2 { font-size:1.15rem; font-weight:700; margin-bottom:.9rem; }
        .td-tills { display:grid; grid-template-columns:repeat(auto-fill,minmax(min(100%,22rem),1fr)); gap:1.25rem; }
        .td-till { display:flex; flex-direction:column; background:var(--card); border:1px solid var(--line); border-radius:1rem; overflow:hidden; }
        .td-head { padding:1.1rem 1.25rem; background:var(--soft); }
        .td-head h3 { font-weight:700; font-size:1.05rem; }
        .td-meta { font-size:.82rem; color:var(--muted); }
        .td-badge { display:inline-block; margin-top:.5rem; padding:.2rem .65rem; border-radius:99px; font-size:.75rem; font-weight:600; background:#d1fae5; color:#065f46; }
        .td-badge.is-waiting { background:#fef3c7; color:#92400e; }
        .td-ledger { padding:.5rem 1.25rem; }
        .td-row { display:flex; justify-content:space-between; gap:1rem; padding:.55rem 0; border-bottom:1px solid var(--line); font-size:.92rem; }
        .td-row:last-child { border:0; }
        .td-invoice-splits { display:grid; gap:.75rem; padding:0 1.25rem 1rem; }
        .td-invoice-split { padding:.8rem; border:1px solid var(--line); border-radius:.75rem; background:var(--soft); }
        .td-invoice-split h4 { margin-bottom:.6rem; font-size:.9rem; font-weight:700; }
        .td-invoice-metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.5rem; }
        .td-invoice-metrics dt { font-size:.72rem; color:var(--muted); }
        .td-invoice-metrics dd { margin-top:.2rem; font-size:.88rem; font-weight:600; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
        .td-row dt { color:var(--muted); }
        .td-total { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:.75rem; margin-top:auto; padding:1rem 1.25rem; border-top:1px solid var(--line); }
        .td-total dd { font-size:1.4rem; font-weight:700; }
        .td-total dd[data-till-expected] { font-size:1rem; font-weight:600; }
        .td-strip { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr)); gap:1rem; }
        .td-card { --tone:#4f46e5; position:relative; overflow:hidden; padding:1.4rem 1.5rem; border-radius:1.25rem;
            background:linear-gradient(135deg,color-mix(in srgb,var(--tone) 14%,var(--card)),var(--card) 70%);
            border:1px solid color-mix(in srgb,var(--tone) 22%,var(--line)); box-shadow:0 10px 25px -15px color-mix(in srgb,var(--tone) 55%,transparent); }
        .td-card.is-invoiced { --tone:#059669; }
        .td-card.is-due { --tone:#ea580c; }
        .td-card dt { font-size:.9rem; font-weight:500; color:var(--muted); padding-right:3.5rem; }
        .td-card dd { margin-top:.6rem; font-size:1.9rem; font-weight:700; letter-spacing:-.02em; }
        .td-icon { position:absolute; top:1.1rem; right:1.1rem; display:grid; place-items:center; width:2.75rem; height:2.75rem;
            border-radius:.85rem; background:var(--tone); color:#fff; }
        .td-icon svg { width:1.4rem; height:1.4rem; }
        .td-bar { height:.5rem; margin-top:.9rem; border-radius:99px; background:var(--line); overflow:hidden; }
        .td-bar span { display:block; height:100%; border-radius:99px; background:var(--tone); }
        .td-till-breakdown { margin-top:.75rem; padding-top:.75rem; border-top:1px solid color-mix(in srgb,var(--line) 50%,var(--card)); }
        .td-till-item { display:flex; justify-content:space-between; font-size:.78rem; color:var(--muted); padding:.3rem 0; }
        .td-till-item span:first-child { font-weight:500; }
        .td-till-item span:last-child { font-variant-numeric:tabular-nums; font-weight:600; color:var(--ink); }
        .td-empty { padding:2.5rem; text-align:center; border:1px solid var(--line); border-radius:1rem; color:var(--muted); }
        .td-card, .td-till { transition:transform .2s ease, box-shadow .2s ease, border-color .2s ease; }
        .td-icon { transition:transform .2s ease; }
        @media (hover:hover) {
            .td-card:hover { transform:translateY(-5px); border-color:var(--tone); box-shadow:0 18px 32px -14px color-mix(in srgb,var(--tone) 60%,transparent); }
            .td-card:hover .td-icon { transform:scale(1.12) rotate(-6deg); }
            .td-till:hover { transform:translateY(-3px); box-shadow:0 16px 30px -18px rgba(15,34,51,.45); }
        }
        @media (prefers-reduced-motion:reduce) { .td-card, .td-till, .td-icon { transition:none; } .td-card:hover, .td-till:hover, .td-card:hover .td-icon { transform:none; } }
        /* iPad mini specific: force cards into single row */
        @media only screen and (min-width: 768px) and (max-width: 1024px) {
            .td-strip { grid-template-columns: repeat(3, 1fr) !important; }
        }
        .td-cap { --c1:#6366f1; --c2:#a78bfa; --glow:rgba(99,102,241,.45); position:relative; padding:1.1rem 1.4rem 1.25rem; border-radius:1.25rem;
            background:linear-gradient(135deg,color-mix(in srgb,var(--c1) 10%,var(--card)),var(--card) 65%);
            border:1px solid color-mix(in srgb,var(--c1) 25%,var(--line)); box-shadow:0 12px 28px -18px var(--glow); }
        .td-cap.is-warn { --c1:#f59e0b; --c2:#fcd34d; --glow:rgba(245,158,11,.45); }
        .td-cap.is-over { --c1:#ef4444; --c2:#fb7185; --glow:rgba(239,68,68,.5); }

        .td-cap-top { display:flex; align-items:center; justify-content:space-between; gap:.75rem; }
        .td-cap-title { display:flex; align-items:center; gap:.7rem; min-width:0; }
        .td-cap-chip { display:grid; place-items:center; flex:none; width:2.1rem; height:2.1rem; border-radius:.65rem; color:#fff;
            background:linear-gradient(135deg,var(--c1),var(--c2)); box-shadow:0 6px 14px -6px var(--glow); }
        .td-cap-chip svg { width:1.1rem; height:1.1rem; }
        .td-cap-title h3 { font-size:.95rem; font-weight:700; line-height:1.2; }
        .td-cap-title p { font-size:.75rem; color:var(--muted); }
        .td-cap-pill { display:inline-flex; align-items:center; gap:.4rem; padding:.25rem .7rem; border-radius:99px; font-size:.78rem; font-weight:700;
            font-variant-numeric:tabular-nums; white-space:nowrap; color:var(--c1);
            background:color-mix(in srgb,var(--c1) 13%,transparent); border:1px solid color-mix(in srgb,var(--c1) 28%,transparent); }
        .td-cap-pill i { width:.45rem; height:.45rem; border-radius:50%; background:var(--c1); animation:td-cap-pulse 1.8s ease-in-out infinite; }
        @keyframes td-cap-pulse { 50% { box-shadow:0 0 0 .3rem color-mix(in srgb,var(--c1) 0%,transparent); opacity:.5; } 0%,100% { box-shadow:0 0 0 0 color-mix(in srgb,var(--c1) 45%,transparent); } }

        .td-cap-rail { position:relative; margin-top:2rem; }

        /* recessed glass track */
        .td-cap-track { position:relative; height:.9rem; border-radius:99px; background:color-mix(in srgb,var(--ink) 7%,var(--soft));
            box-shadow:inset 0 2px 4px rgba(0,0,0,.28), inset 0 0 0 1px var(--line), 0 1px 0 rgba(255,255,255,.05); }

        /* fill: rich gradient + gloss + moving sheen + glow */
        .td-cap-fill { position:absolute; inset:0 auto 0 0; border-radius:99px; overflow:hidden; min-width:.9rem;
            background:linear-gradient(90deg,#6366f1 0%,#8b5cf6 55%,#d946ef 100%);
            box-shadow:0 0 14px -2px rgba(139,92,246,.7), inset 0 -2px 3px rgba(0,0,0,.18);
            transition:width .9s cubic-bezier(.22,1,.36,1); }
        .td-cap.is-warn .td-cap-fill { background:linear-gradient(90deg,#f59e0b,#fbbf24 70%,#fde68a); box-shadow:0 0 14px -2px rgba(245,158,11,.7), inset 0 -2px 3px rgba(0,0,0,.15); }
        .td-cap.is-over .td-cap-fill { background:linear-gradient(90deg,#10b981 0%,#f59e0b 70%,#f97316 100%); box-shadow:0 0 14px -2px rgba(249,115,22,.65), inset 0 -2px 3px rgba(0,0,0,.15); border-radius:99px 0 0 99px; }
        .td-cap-fill.has-over { border-radius:99px 0 0 99px; }
        .td-cap-fill::before { content:""; position:absolute; inset:0 0 45% 0; border-radius:inherit;
            background:linear-gradient(180deg,rgba(255,255,255,.45),rgba(255,255,255,0)); }
        .td-cap-fill::after { content:""; position:absolute; inset:0; transform:translateX(-100%); animation:td-cap-shine 2.8s ease-in-out infinite;
            background:linear-gradient(100deg,transparent 30%,rgba(255,255,255,.5) 50%,transparent 70%); }
        @keyframes td-cap-shine { to { transform:translateX(100%); } }

        /* glowing end knob */
        .td-cap-knob { position:absolute; top:50%; right:.2rem; width:.5rem; height:.5rem; border-radius:50%; transform:translateY(-50%);
            background:#fff; box-shadow:0 0 0 2px rgba(255,255,255,.35), 0 0 8px 2px rgba(255,255,255,.8); }

        /* overflow section: animated hazard stripes with glow */
        .td-cap-over { position:absolute; top:0; bottom:0; border-radius:0 99px 99px 0; overflow:hidden;
            background:repeating-linear-gradient(-45deg,#dc2626 0 .5rem,#ef4444 .5rem 1rem); background-size:200% 100%;
            box-shadow:0 0 16px -2px rgba(239,68,68,.8), inset 0 -2px 3px rgba(0,0,0,.2);
            animation:td-cap-march 1s linear infinite; transition:left .9s cubic-bezier(.22,1,.36,1), width .9s cubic-bezier(.22,1,.36,1); }
        .td-cap-over::before { content:""; position:absolute; inset:0 0 45% 0; background:linear-gradient(180deg,rgba(255,255,255,.35),rgba(255,255,255,0)); }
        @keyframes td-cap-march { to { background-position:1.41rem 0; } }

        /* cap marker: line + diamond, sits over the bar */
        .td-cap-mark { position:absolute; top:50%; width:2px; height:1.5rem; transform:translate(-50%,-50%); border-radius:2px;
            background:var(--ink); box-shadow:0 0 0 2px var(--card); z-index:2; }
        .td-cap-flag { position:absolute; top:-1.65rem; transform:translateX(-50%); padding:.1rem .5rem; border-radius:.4rem; z-index:2;
            font-size:.66rem; font-weight:800; letter-spacing:.06em; text-transform:uppercase; white-space:nowrap; color:var(--card); background:var(--ink); }
        .td-cap-flag::after { content:""; position:absolute; left:50%; top:100%; width:.45rem; height:.45rem; transform:translate(-50%,-50%) rotate(45deg); background:var(--ink); }
        .td-cap-flag.is-end { transform:translateX(-100%); }
        .td-cap-flag.is-end::after { left:auto; right:.35rem; transform:translate(0,-50%) rotate(45deg); }

        .td-cap-scale { display:flex; justify-content:space-between; margin-top:.35rem; font-size:.68rem; color:var(--muted); font-variant-numeric:tabular-nums; }

        .td-cap-tiles { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr)); gap:.7rem; margin-top:.9rem; }
        .td-cap-tile { padding:.55rem .85rem; border-radius:.85rem; background:var(--soft); border:1px solid var(--line); }
        .td-cap-tile span { display:flex; align-items:center; gap:.4rem; font-size:.72rem; color:var(--muted); }
        .td-cap-tile span::before { content:""; width:.45rem; height:.45rem; border-radius:50%; background:var(--dot,var(--muted)); }
        .td-cap-tile strong { display:block; margin-top:.15rem; font-size:1.1rem; font-weight:700; font-variant-numeric:tabular-nums; }
        .td-cap-tile.is-bad { --dot:#ef4444; background:color-mix(in srgb,#ef4444 9%,var(--soft)); border-color:color-mix(in srgb,#ef4444 30%,var(--line)); }
        .td-cap-tile.is-bad strong { color:#ef4444; }

        @media (prefers-reduced-motion:reduce) { .td-cap-fill, .td-cap-over { transition:none; animation:none; } .td-cap-fill::after, .td-cap-pill i { animation:none; } }
    </style>

    <div class="td">
        @php($invoiceSummary = $this->invoiceSummary())
        @php($tills = collect($this->tills()))
        @php($taCapProgress = $this->taCapProgress())
        @php($selectedDate = $this->selectedDate)

        <div style="display: flex; align-items: center; gap: 1rem; margin-bottom: 1.5rem;">
            <h2 style="margin: 0; margin-bottom: 0;">{{ $selectedDate ? 'Till Data for ' . \Carbon\Carbon::parse($selectedDate)->format('d M Y') : static::$title }}</h2>
            <div style="display: flex; align-items: center; gap: 0.5rem; margin-left: auto;">
                <span style="font-size: 1.1rem; font-weight: 600; color: var(--muted);">Date:</span>
                <div style="position: relative;">
                    <select wire:model="dateFilterType" style="padding: 0.75rem 1rem; border: 1px solid var(--line); border-radius: 0.5rem; background: var(--card); color: var(--ink); font-size: 1.1rem; font-weight: 600; cursor: pointer; appearance: none; padding-right: 2.5rem;">
                        <option value="">Today</option>
                        <option value="yesterday">Yesterday</option>
                        <option value="custom">Custom date</option>
                    </select>
                    <svg style="position: absolute; right: 0.75rem; top: 50%; transform: translateY(-50%); width: 1rem; height: 1rem; pointer-events: none;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                </div>
                @if ($dateFilterType === 'custom')
                    <input type="date" wire:model.live="selectedDate" style="padding: 0.75rem 1rem; border: 1px solid var(--line); border-radius: 0.5rem; background: var(--card); color: var(--ink); font-size: 1.1rem; font-weight: 600; cursor: pointer; z-index: 1;">
                @endif
                @if ($selectedDate)
                    <button type="button" wire:click="$wire.resetToToday()" style="display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1.25rem; border: 1px solid var(--line); border-radius: 0.5rem; background: var(--card); color: var(--ink); font-size: 1.1rem; font-weight: 600; cursor: pointer;">
                        Clear
                    </button>
                @endif
            </div>
        </div>

        @if ($selectedDate)
            <div style="display: flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; background: var(--soft); border: 1px solid var(--line); border-radius: 0.75rem; margin-bottom: 1.5rem;">
                <span style="font-weight: 600; font-size: 0.9rem; color: var(--muted);">Viewing data from:</span>
                <span style="font-weight: 700; font-size: 0.95rem; color: var(--ink);">{{ \Carbon\Carbon::parse($selectedDate)->format('d M Y') }}</span>
            </div>
        @endif

        @php($quarantined = $this->isQuarantined())

        @foreach (($quarantined ? ['normal' => 'Normal invoices'] : ['all' => 'All invoices', 'ta' => 'Archived invoices', 'normal' => 'Normal invoices']) as $key => $title)
            @php($summary = $invoiceSummary[$key])
            @php($paid = $summary['invoiced'] > 0 ? max(0, min(100, ($summary['invoiced'] - $summary['outstanding']) / $summary['invoiced'] * 100)) : 0)
            <section>
                <h2>{{ $title }}</h2>
                <dl class="td-strip">
                    <div class="td-card">
                        <span class="td-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-document-text" /></span>
                        <dt>Total invoices</dt>
                        <dd>{{ number_format($summary['count']) }}</dd>
                    </div>
                    <div class="td-card is-invoiced">
                        <span class="td-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-banknotes" /></span>
                        <dt>Total invoiced</dt>
                        <dd>{{ number_format($summary['invoiced'], 2) }}</dd>
                        <div class="td-bar" aria-hidden="true"><span style="width:{{ $paid }}%"></span></div>
                        <p class="td-meta">{{ number_format($paid, 1) }}% settled</p>
                        @if ($tills->isNotEmpty())
                            <div class="td-till-breakdown">
                                @foreach ($tills as $till)
                                    @php($tillTotal = ($till['invoice_totals'][$key]['invoiced'] ?? 0))
                                    @if ($tillTotal > 0)
                                    <div class="td-till-item">
                                        <span>{{ $till['till'] }}:</span>
                                        <span>{{ number_format($tillTotal, 2) }}</span>
                                    </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                        <div class="td-till-breakdown" style="margin-top: 0.5rem; padding-top: 0.5rem; border-top: 1px dashed var(--line);">
                            <div class="td-till-item">
                                <span>Cash:</span>
                                <span>{{ number_format($summary['cash'] ?? 0, 2) }}</span>
                            </div>
                            <div class="td-till-item">
                                <span>Card:</span>
                                <span>{{ number_format($summary['card'] ?? 0, 2) }}</span>
                            </div>
                            @if (!empty($summary['card_machines']))
                                @foreach ($summary['card_machines'] as $machine)
                                    <div class="td-till-item" style="padding-left: 0.5rem; color: var(--muted);">
                                        <span>{{ $machine['name'] }}:</span>
                                        <span>{{ number_format($machine['amount'], 2) }}</span>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    </div>
                    <div class="td-card is-due">
                        <span class="td-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-clock" /></span>
                        <dt>Total outstanding</dt>
                        <dd>{{ number_format($summary['outstanding'], 2) }}</dd>
                    </div>
                </dl>
            </section>
        @endforeach

        @if ($taCapProgress['cap'] > 0)
            @php($cap = (float) $taCapProgress['cap'])
            @php($sales = (float) $taCapProgress['normal_sales'])
            @php($isOver = (bool) $taCapProgress['exceeded'])
            @php($scaleMax = max($cap, $sales))
            @php($capPos = $scaleMax > 0 ? $cap / $scaleMax * 100 : 100)
            @php($fillW = $scaleMax > 0 ? min($sales, $cap) / $scaleMax * 100 : 0)
            @php($overW = $isOver && $scaleMax > 0 ? ($sales - $cap) / $scaleMax * 100 : 0)
            @php($state = $isOver ? 'is-over' : ($taCapProgress['percentage'] >= 80 ? 'is-warn' : ''))
            @php($label = $isOver ? 'Cap exceeded' : ($taCapProgress['percentage'] >= 80 ? 'Nearing cap' : 'On track'))

            <div class="td-cap {{ $state }}">
                <div class="td-cap-top">
                    <div class="td-cap-title">
                        <span class="td-cap-chip" aria-hidden="true"><x-filament::icon icon="heroicon-o-chart-bar" /></span>
                        <div>
                            <h3>TA Daily Cap</h3>
                            <p>Normal sales against today's limit</p>
                        </div>
                    </div>
                    <span class="td-cap-pill"><i></i>{{ $label }} · {{ number_format($taCapProgress['percentage'], 1) }}%</span>
                </div>

                <div class="td-cap-rail">
                    <div class="td-cap-track" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $cap }}"
                         aria-valuenow="{{ min($sales, $cap) }}" aria-label="TA daily cap progress">
                        <span class="td-cap-fill {{ $isOver ? 'has-over' : '' }}" style="width:{{ $fillW }}%">
                            @unless ($isOver)<b class="td-cap-knob"></b>@endunless
                        </span>
                        @if ($isOver)
                            <span class="td-cap-over" style="left:{{ $capPos }}%;width:{{ $overW }}%"></span>
                        @endif
                        <span class="td-cap-mark" style="left:{{ $capPos }}%"></span>
                    </div>
                    <span class="td-cap-flag {{ $capPos > 90 ? 'is-end' : '' }}" style="left:{{ $capPos }}%">Cap</span>
                </div>
                <div class="td-cap-scale"><span>0</span><span>{{ number_format($scaleMax, 0) }}</span></div>

                <div class="td-cap-tiles">
                    <div class="td-cap-tile" style="--dot:#6366f1"><span>Normal sales</span><strong>{{ number_format($sales, 2) }}</strong></div>
                    <div class="td-cap-tile" style="--dot:#0f2233"><span>Daily cap</span><strong>{{ number_format($cap, 2) }}</strong></div>
                    @if ($isOver)
                        <div class="td-cap-tile is-bad"><span>Exceeded by</span><strong>{{ number_format($taCapProgress['exceeded_amount'], 2) }}</strong></div>
                    @else
                        <div class="td-cap-tile" style="--dot:#10b981"><span>Remaining</span><strong>{{ number_format(max(0, $cap - $sales), 2) }}</strong></div>
                    @endif
                </div>
            </div>
        @endif

        <section>
            <h2>{{ 'Till activity for ' . \Carbon\Carbon::parse($selectedDate ?? now()->toDateString())->format('d M Y') }}</h2>
            @if ($tills->isEmpty())
                <div class="td-empty">No till activity recorded for this date.</div>
            @else
                <div class="td-tills">
                    @foreach ($tills as $till)
                        <article class="td-till" wire:key="till-{{ $till['id'] }}">
                            <div class="td-head">
                                <h3>{{ $till['till'] }}{{ $till['branch'] ? ' · '.$till['branch'] : '' }}</h3>
                                <p class="td-meta">Opened {{ $till['opened_at'] }} by {{ $till['opened_by'] ?? '—' }}</p>
                                @if (!$till['opened_at'])
                                    <p class="td-meta">No session opened today</p>
                                @endif
                                @if ($till['closed_at'])
                                    <span class="td-badge">Closed {{ $till['closed_at'] }}</span>
                                @elseif ($till['cashier_closed_at'])
                                    <span class="td-badge is-waiting">Cashier closed {{ $till['cashier_closed_at'] }}; awaiting manager close</span>
                                @elseif (!$till['print_session_id'])
                                    <span class="td-badge is-waiting">Awaiting opening</span>
                                @else
                                    <span class="td-badge">Open</span>
                                @endif
                            </div>
                            <dl class="td-ledger">
                                @foreach (['Opening' => 'opening_balance', 'Cash sales' => 'sales_cash', 'Cash in' => 'cash_in', 'Cash out' => 'cash_out', 'Refunds' => 'refunds'] as $label => $field)
                                    <div class="td-row">
                                        <dt>{{ $label }}</dt>
                                        <dd>{{ number_format($till[$field], 2) }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                            <div class="td-invoice-splits">
                                @foreach (($quarantined ? ['normal' => 'Normal invoices'] : ['normal' => 'Normal invoices', 'ta' => 'Archived invoices']) as $type => $title)
                                    @php($invoiceTotals = $till['invoice_totals'][$type])
                                    <section class="td-invoice-split">
                                        <h4>{{ $title }}</h4>
                                        <dl class="td-invoice-metrics">
                                            <div><dt>Total invoices</dt><dd>{{ number_format($invoiceTotals['count']) }}</dd></div>
                                            <div><dt>Total invoiced</dt><dd>{{ number_format($invoiceTotals['invoiced'], 2) }}</dd></div>
                                            <div><dt>Cash</dt><dd>{{ number_format($invoiceTotals['cash'], 2) }}</dd></div>
                                            <div><dt>Card</dt><dd>{{ number_format($invoiceTotals['card'], 2) }}</dd></div>
                                            <div><dt>Outstanding</dt><dd>{{ number_format($invoiceTotals['outstanding'], 2) }}</dd></div>
                                        </dl>
                                        @if (!empty($invoiceTotals['card_machines']))
                                            <div style="margin-top: 0.5rem; padding-top: 0.5rem; border-top: 1px dashed var(--line);">
                                                <div style="font-size: 0.72rem; color: var(--muted); margin-bottom: 0.25rem;">Card machines:</div>
                                                @foreach ($invoiceTotals['card_machines'] as $machine)
                                                    <div style="font-size: 0.78rem; color: var(--ink); display: flex; justify-content: space-between; gap: 0.5rem;">
                                                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $machine['name'] }}</span>
                                                        <span style="flex-shrink: 0;">{{ number_format($machine['amount'], 2) }}</span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif
                                    </section>
                                @endforeach
                            </div>
                            <div class="td-total">
                                <dl>
                                    <dt class="td-meta">Expected cash</dt>
                                    <dd data-till-expected>{{ number_format($till['expected'], 2) }}</dd>
                                </dl>
                                @if ($till['print_session_id'])
                                <div style="display: flex; gap: 0.5rem; align-items: center;">
                                    <button type="button" wire:click="printActualReport({{ $till['print_session_id'] }})" style="display: inline-flex; align-items: center; gap: 0.375rem; padding: 0.5rem 0.75rem; border: none; border-radius: 0.375rem; background: #10b981; color: #fff; font-size: 0.8rem; font-weight: 600; cursor: pointer;">
                                        <x-filament::icon icon="heroicon-o-printer" style="width: 0.875rem; height: 0.875rem;" />
                                        Print Total
                                    </button>
                                    <button type="button" wire:click="printTaReport({{ $till['print_session_id'] }})" style="display: inline-flex; align-items: center; gap: 0.375rem; padding: 0.5rem 0.75rem; border: none; border-radius: 0.375rem; background: #8b5cf6; color: #fff; font-size: 0.8rem; font-weight: 600; cursor: pointer;">
                                        <x-filament::icon icon="heroicon-o-printer" style="width: 0.875rem; height: 0.875rem;" />
                                        Print Normal
                                    </button>
                                </div>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Daily Summary with Archive Difference --}}
        <div style="display: flex; align-items: center; gap: 1rem; padding: 1rem 1.25rem; background: var(--soft); border: 1px solid var(--line); border-radius: 0.75rem; margin-top: 1.5rem;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 700;">Daily Summary</h3>
            <span style="font-size: 0.85rem; color: var(--muted); font-weight: 600; margin-left: auto; margin-right: auto;">
                Archive Difference:
                @if (!empty($this->archiveDifferences['tills']))
                    @foreach ($this->archiveDifferences['tills'] as $till)
                        {{ $till['till_name'] }}: <span style="color: {{ $till['difference'] >= 0 ? '#10b981' : '#ef4444' }}; font-weight: 600;">{{ number_format($till['difference'], 2) }}</span>
                        @if (!$loop->last) | @endif
                    @endforeach
                    (Overall: <span style="color: {{ $this->archiveDifferences['overall_difference'] >= 0 ? '#10b981' : '#ef4444' }}; font-weight: 600;">{{ number_format($this->archiveDifferences['overall_difference'], 2) }}</span>)
                @else
                    No data
                @endif
            </span>
            <div style="display: flex; gap: 0.75rem;">
                <button type="button" wire:click="printDailyActualReport" style="display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.6rem 1rem; border: none; border-radius: 0.5rem; background: #10b981; color: #fff; font-size: 0.9rem; font-weight: 600; cursor: pointer;">
                    <x-filament::icon icon="heroicon-o-printer" style="width: 1rem; height: 1rem;" />
                    Print Total
                </button>
                <button type="button" wire:click="printDailyTaReport" style="display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.6rem 1rem; border: none; border-radius: 0.5rem; background: #8b5cf6; color: #fff; font-size: 0.9rem; font-weight: 600; cursor: pointer;">
                    <x-filament::icon icon="heroicon-o-printer" style="width: 1rem; height: 1rem;" />
                    Print Normal
                </button>
            </div>
        </div>

    </div>
    @else
        <div class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-gray-300">
            You do not have permission to view till details. Use the archived invoices view to browse invoices.
        </div>
    @endif

    @if ($closeReceiptHtml && \App\Filament\Resources\TAInvoiceResource\Pages\TillDetails::canViewTillDetails())
        <div style="position:fixed;inset:0;z-index:70;display:flex;align-items:center;justify-content:center;padding:1rem;background:rgba(17,24,39,.6)" role="dialog" aria-modal="true" x-data x-on:keydown.escape.window="$wire.dismissCloseReceipt()">
            <div class="flex w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900" style="max-height:90vh;width:100%;max-width:28rem">
                <h2 class="border-b px-5 py-4 text-lg font-semibold">Till closing report</h2>
                <div class="overflow-auto bg-gray-100 p-4" style="overflow:auto;min-height:0">
                    <div class="mx-auto bg-white shadow" style="width:80mm;margin-inline:auto;background:#fff;color:#000">{!! $closeReceiptHtml !!}</div>
                </div>
                <div class="flex justify-end gap-2 border-t px-5 py-4">
                    <x-filament::button color="gray" wire:click="dismissCloseReceipt">Close</x-filament::button>
                    <x-filament::button icon="heroicon-m-printer" x-on:click="
                        const frame = document.createElement('iframe');
                        frame.style.cssText = 'position:fixed;left:-10000px;width:80mm;height:100mm';
                        document.body.appendChild(frame);
                        frame.contentDocument.open();
                        frame.contentDocument.write(@js($closeReceiptHtml));
                        frame.contentDocument.close();
                        frame.contentWindow.focus();
                        frame.contentWindow.print();
                        setTimeout(() => frame.remove(), 1000);
                    ">Print 80mm</x-filament::button>
                </div>
            </div>
        </div>
    @endif

    @if ($actualReportHtml && \App\Filament\Resources\TAInvoiceResource\Pages\TillDetails::canViewTillDetails())
        <div style="position:fixed;inset:0;z-index:70;display:flex;align-items:center;justify-content:center;padding:1rem;background:rgba(17,24,39,.6)" role="dialog" aria-modal="true" x-data x-on:keydown.escape.window="$wire.dismissActualReport()">
            <div class="flex w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900" style="max-height:90vh;width:100%;max-width:28rem">
                <h2 class="border-b px-5 py-4 text-lg font-semibold">Actual Report</h2>
                <div class="overflow-auto bg-gray-100 p-4" style="overflow:auto;min-height:0">
                    <div class="mx-auto bg-white shadow" style="width:80mm;margin-inline:auto;background:#fff;color:#000">{!! $actualReportHtml !!}</div>
                </div>
                <div class="flex justify-end gap-2 border-t px-5 py-4">
                    <x-filament::button color="gray" wire:click="dismissActualReport">Close</x-filament::button>
                    <x-filament::button icon="heroicon-m-printer" wire:click="doPrintActual">Print 80mm</x-filament::button>
                </div>
            </div>
        </div>
    @endif

    @if ($taReportHtml && \App\Filament\Resources\TAInvoiceResource\Pages\TillDetails::canViewTillDetails())
        <div style="position:fixed;inset:0;z-index:70;display:flex;align-items:center;justify-content:center;padding:1rem;background:rgba(17,24,39,.6)" role="dialog" aria-modal="true" x-data x-on:keydown.escape.window="$wire.dismissTaReport()">
            <div class="flex w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900" style="max-height:90vh;width:100%;max-width:28rem">
                <h2 class="border-b px-5 py-4 text-lg font-semibold">Normal Report</h2>
                <div class="overflow-auto bg-gray-100 p-4" style="overflow:auto;min-height:0">
                    <div class="mx-auto bg-white shadow" style="width:80mm;margin-inline:auto;background:#fff;color:#000">{!! $taReportHtml !!}</div>
                </div>
                <div class="flex justify-end gap-2 border-t px-5 py-4">
                    <x-filament::button color="gray" wire:click="dismissTaReport">Close</x-filament::button>
                    <x-filament::button icon="heroicon-m-printer" wire:click="doPrintTa">Print 80mm</x-filament::button>
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>
