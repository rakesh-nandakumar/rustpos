<x-filament-panels::page>
    @php
        $c = $vm['customer'];
        $k = $vm['kpi'];
        $cr = $vm['credit'];
        $ly = $vm['loyalty'];
        $delayTone = is_null($cr['delay']) ? 'gray' : ($cr['delay'] <= 15 ? 'success' : ($cr['delay'] <= 45 ? 'warning' : 'danger'));
        $usageTone = ! $cr['allowed']
            ? 'gray'
            : (is_null($cr['usage']) ? 'success' : ($cr['usage'] >= 100 ? 'danger' : ($cr['usage'] >= 80 ? 'warning' : 'success')));
        $tabs = [
            ['timeline', 'Timeline', 'heroicon-o-queue-list', $vm['timeline_count']],
            ['orders', 'Orders', 'heroicon-o-shopping-cart', count($vm['invoices'])],
            ['payments', 'Payments', 'heroicon-o-banknotes', count($vm['payments'])],
            ['returns', 'Returns', 'heroicon-o-arrow-uturn-left', count($vm['returns'])],
            ['notes', 'Credit notes', 'heroicon-o-receipt-refund', count($vm['credit_notes'])],
        ];
        if ($ly) {
            $tabs[] = ['loyalty', 'Loyalty', 'heroicon-o-star', count($vm['loyalty_txns'])];
        }
    @endphp

    <style>
        .cv {
            --bg: #fff;
            --bg2: var(--gray-50);
            --bd: var(--gray-200);
            --tx: var(--gray-950);
            --mu: var(--gray-500);
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
            color: var(--tx);
        }

        .dark .cv {
            --bg: var(--gray-900);
            --bg2: rgba(255, 255, 255, .04);
            --bd: rgba(255, 255, 255, .1);
            --tx: #fff;
            --mu: var(--gray-400);
        }

        .cv * { box-sizing: border-box; }
        .cv-ico { width: 1.15rem; height: 1.15rem; flex: none; }
        .cv-ico-sm { width: .95rem; height: .95rem; flex: none; }
        .cv-card { background: var(--bg); border: 1px solid var(--bd); border-radius: 1rem; overflow: hidden; }
        .cv-pad { padding: 1.25rem; }
        .cv-tone { --c: var(--primary-500); }
        .cv-tone.success { --c: var(--success-500); }
        .cv-tone.danger { --c: var(--danger-500); }
        .cv-tone.warning { --c: var(--warning-500); }
        .cv-tone.info { --c: var(--info-500); }
        .cv-tone.gray { --c: var(--gray-500); }
        .cv-tint { background: color-mix(in srgb, var(--c) 14%, transparent); color: var(--c); }

        /* Hero */
        .cv-hero {
            position: relative;
            border-radius: 1.25rem;
            padding: 1.75rem;
            color: #fff;
            overflow: hidden;
            background: linear-gradient(135deg, var(--primary-700), var(--primary-500) 60%, var(--primary-400));
        }

        .cv-hero::before, .cv-hero::after {
            content: "";
            position: absolute;
            border-radius: 50%;
            background: rgba(255, 255, 255, .08);
        }

        .cv-hero::before { width: 320px; height: 320px; right: -80px; top: -140px; }
        .cv-hero::after { width: 200px; height: 200px; right: 140px; bottom: -120px; }
        .cv-hero-top { position: relative; z-index: 1; display: flex; gap: 1.25rem; align-items: center; flex-wrap: wrap; }
        .cv-avatar {
            width: 84px;
            height: 84px;
            border-radius: 1.25rem;
            background: rgba(255, 255, 255, .18);
            border: 2px solid rgba(255, 255, 255, .35);
            display: grid;
            place-items: center;
            font-size: 2rem;
            font-weight: 800;
            backdrop-filter: blur(6px);
        }

        .cv-name { font-size: 1.9rem; font-weight: 800; line-height: 1.15; letter-spacing: -.02em; }
        .cv-pills { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .6rem; }
        .cv-pill {
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            padding: .25rem .7rem;
            border-radius: 999px;
            font-size: .78rem;
            font-weight: 600;
            background: rgba(255, 255, 255, .18);
            border: 1px solid rgba(255, 255, 255, .25);
        }

        .cv-dot { width: .5rem; height: .5rem; border-radius: 50%; background: #4ade80; box-shadow: 0 0 0 3px rgba(74, 222, 128, .3); }
        .cv-dot.off { background: #fca5a5; box-shadow: 0 0 0 3px rgba(252, 165, 165, .3); }
        .cv-hero-meta { position: relative; z-index: 1; display: flex; gap: 1.75rem; flex-wrap: wrap; margin-top: 1.4rem; font-size: .9rem; }
        .cv-hero-meta span { display: inline-flex; align-items: center; gap: .5rem; opacity: .95; }

        /* Alert */
        .cv-alert {
            display: flex;
            gap: .8rem;
            align-items: center;
            padding: .9rem 1.1rem;
            border-radius: .9rem;
            font-size: .9rem;
            font-weight: 500;
            background: color-mix(in srgb, var(--c) 10%, transparent);
            border: 1px solid color-mix(in srgb, var(--c) 35%, transparent);
            color: var(--c);
        }

        .cv-alert b { font-weight: 700; }

        /* KPIs */
        .cv-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1rem; }
        .cv-kpi { position: relative; padding: 1.15rem 1.25rem; }
        .cv-kpi::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--c); }
        .cv-kpi-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            color: var(--mu);
            font-size: .8rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .05em;
        }

        .cv-kpi-ico { width: 2.2rem; height: 2.2rem; border-radius: .7rem; display: grid; place-items: center; }
        .cv-kpi-val { font-size: 1.65rem; font-weight: 800; letter-spacing: -.02em; margin-top: .55rem; line-height: 1.15; }
        .cv-kpi-sub { font-size: .82rem; color: var(--mu); margin-top: .3rem; }
        .cv-bar { height: 7px; border-radius: 99px; background: var(--bg2); overflow: hidden; margin-top: .75rem; border: 1px solid var(--bd); }
        .cv-bar > i { display: block; height: 100%; border-radius: 99px; background: var(--c); }

        /* Layout */
        .cv-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 1.25rem; align-items: stretch; }
        @media (max-width: 1100px) { .cv-grid { grid-template-columns: 1fr; } }
        .cv-side { display: flex; flex-direction: column; gap: 1.25rem; }
        .cv-h { display: flex; align-items: center; gap: .6rem; font-weight: 700; font-size: .95rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--bd); }
        .cv-row { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .7rem 1.25rem; font-size: .88rem; border-bottom: 1px solid var(--bd); }
        .cv-row:last-child { border-bottom: 0; }
        .cv-row .l { display: flex; align-items: center; gap: .55rem; color: var(--mu); }
        .cv-row .v { font-weight: 600; text-align: right; word-break: break-word; }

        /* Tabs */
        .cv-tabs { display: flex; flex-wrap: wrap; gap: .35rem; padding: .6rem; border-bottom: 1px solid var(--bd); background: var(--bg2); }
        .cv-tab {
            display: inline-flex;
            align-items: center;
            gap: .5rem;
            padding: .55rem .9rem;
            border-radius: .65rem;
            font-size: .86rem;
            font-weight: 600;
            color: var(--mu);
            cursor: pointer;
            white-space: nowrap;
            border: 0;
            background: transparent;
            transition: .15s;
        }

        .cv-tab:hover { color: var(--tx); }
        .cv-tab.on { background: var(--bg); color: var(--primary-600); box-shadow: 0 1px 3px rgba(0, 0, 0, .12); }
        .dark .cv-tab.on { color: var(--primary-400); }
        .cv-count { font-size: .7rem; padding: .05rem .45rem; border-radius: 99px; background: var(--bg2); border: 1px solid var(--bd); color: var(--mu); }
        .cv-tab.on .cv-count { background: var(--primary-500); border-color: transparent; color: #fff; }

        /* Tables */
        .cv-scroll { overflow-x: auto; }
        .cv-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        .cv-table th { text-align: left; padding: .75rem 1.1rem; font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; color: var(--mu); background: var(--bg2); white-space: nowrap; }
        .cv-table td { padding: .85rem 1.1rem; border-top: 1px solid var(--bd); white-space: nowrap; }
        .cv-table tr:hover td { background: var(--bg2); }
        .cv-r { text-align: right !important; }
        .cv-strong { font-weight: 700; }
        .cv-money-ok { color: var(--success-600); }
        .cv-money-bad { color: var(--danger-600); font-weight: 700; }
        .cv-money-warn { color: var(--warning-600); }
        .dark .cv-money-ok { color: var(--success-400); }
        .dark .cv-money-bad { color: var(--danger-400); }
        .dark .cv-money-warn { color: var(--warning-400); }

        /* Timeline */
        .cv-tl { padding: 1.25rem 1.5rem; }
        .cv-month { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--mu); margin: .2rem 0 .9rem; }
        .cv-ev { position: relative; display: flex; gap: 1rem; padding-bottom: 1.15rem; }
        .cv-ev::before { content: ""; position: absolute; left: 1.1rem; top: 2.4rem; bottom: 0; width: 2px; background: var(--bd); }
        .cv-ev:last-child::before { display: none; }
        .cv-ev-ico { width: 2.25rem; height: 2.25rem; border-radius: 50%; display: grid; place-items: center; flex: none; z-index: 1; }
        .cv-ev-body { flex: 1; display: flex; justify-content: space-between; gap: 1rem; align-items: flex-start; }
        .cv-ev-t { font-weight: 600; font-size: .9rem; }
        .cv-ev-d { font-size: .78rem; color: var(--mu); margin-top: .15rem; }
        .cv-ev-a { font-weight: 700; white-space: nowrap; font-size: .9rem; }
        .cv-empty { padding: 3rem 1rem; text-align: center; color: var(--mu); font-size: .9rem; }
        .cv-empty .cv-ico { width: 2rem; height: 2rem; margin: 0 auto .5rem; opacity: .5; display: block; }

        /* Loyalty */
        .cv-loy { background: linear-gradient(145deg, var(--gray-900), var(--gray-800)); color: #fff; border-radius: 1rem; padding: 1.35rem; position: relative; overflow: hidden; }
        .cv-loy::after { content: ""; position: absolute; right: -50px; top: -50px; width: 170px; height: 170px; border-radius: 50%; background: radial-gradient(var(--warning-400), transparent 70%); opacity: .35; }
        .cv-loy small { opacity: .7; font-size: .72rem; text-transform: uppercase; letter-spacing: .08em; }
        .cv-loy .pts { font-size: 2.3rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.1; margin: .25rem 0 1rem; }
        .cv-loy .mini { display: flex; gap: 1.5rem; font-size: .82rem; }
        .cv-loy .mini b { display: block; font-size: 1rem; }
    </style>

    <div class="cv" x-data="{ tab: 'timeline' }">
        <div class="cv-hero">
            <div class="cv-hero-top">
                <div class="cv-avatar">{{ $c['initials'] }}</div>
                <div>
                    <div class="cv-name">{{ $c['name'] }}</div>
                    <div class="cv-pills">
                        <span class="cv-pill"><i class="cv-dot {{ $c['active'] ? '' : 'off' }}"></i>{{ $c['active'] ? 'Active' : 'Inactive' }}</span>
                        <span class="cv-pill">
                            <x-filament::icon icon="heroicon-o-credit-card" class="cv-ico-sm" />
                            {{ $c['allow_credit'] ? 'Credit customer' : 'Cash only' }}
                        </span>
                        @if ($ly && $ly['tier'])
                            <span class="cv-pill"><x-filament::icon icon="heroicon-s-star" class="cv-ico-sm" />{{ $ly['tier'] }} tier</span>
                        @endif
                    </div>
                </div>
            </div>
            <div class="cv-hero-meta">
                @if ($c['phone']) <span><x-filament::icon icon="heroicon-o-phone" class="cv-ico" />{{ $c['phone'] }}</span> @endif
                @if ($c['email']) <span><x-filament::icon icon="heroicon-o-envelope" class="cv-ico" />{{ $c['email'] }}</span> @endif
                @if ($c['city']) <span><x-filament::icon icon="heroicon-o-map-pin" class="cv-ico" />{{ $c['city'] }}</span> @endif
                @if ($c['assigned']) <span><x-filament::icon icon="heroicon-o-user" class="cv-ico" />Managed by {{ $c['assigned'] }}</span> @endif
            </div>
        </div>

        @if ($k['outstanding_raw'] > 0)
            <div class="cv-alert cv-tone {{ ($cr['usage'] ?? 0) >= 100 ? 'danger' : 'warning' }}">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="cv-ico" />
                <div>
                    <b>{{ $k['outstanding'] }}</b> outstanding across
                    <b>{{ $k['unpaid_count'] }}</b> unpaid {{ \Illuminate\Support\Str::plural('invoice', $k['unpaid_count']) }}.
                    @if (($cr['usage'] ?? 0) >= 100) Credit limit exceeded. @endif
                </div>
            </div>
        @endif

        <div class="cv-kpis">
            <div class="cv-card cv-kpi cv-tone {{ $k['outstanding_raw'] > 0 ? 'danger' : 'success' }}">
                <div class="cv-kpi-head">Outstanding
                    <span class="cv-kpi-ico cv-tint"><x-filament::icon icon="heroicon-o-exclamation-circle" class="cv-ico" /></span>
                </div>
                <div class="cv-kpi-val">{{ $k['outstanding'] }}</div>
                <div class="cv-kpi-sub">{{ $k['outstanding_raw'] > 0 ? 'Awaiting collection' : 'Fully settled' }}</div>
            </div>
            <div class="cv-card cv-kpi cv-tone {{ $usageTone }}">
                <div class="cv-kpi-head">Available credit
                    <span class="cv-kpi-ico cv-tint"><x-filament::icon icon="heroicon-o-wallet" class="cv-ico" /></span>
                </div>
                <div class="cv-kpi-val">{{ $k['available'] }}</div>
                @if (! is_null($cr['usage']))
                    <div class="cv-bar"><i style="width: {{ min(100, $cr['usage']) }}%"></i></div>
                    <div class="cv-kpi-sub">{{ $cr['usage'] }}% of {{ $cr['limit'] }} used</div>
                @else
                    <div class="cv-kpi-sub">{{ $cr['allowed'] ? 'No limit configured' : 'Credit disabled' }}</div>
                @endif
            </div>
            <div class="cv-card cv-kpi cv-tone">
                <div class="cv-kpi-head">Total invoiced
                    <span class="cv-kpi-ico cv-tint"><x-filament::icon icon="heroicon-o-document-text" class="cv-ico" /></span>
                </div>
                <div class="cv-kpi-val">{{ $k['invoiced'] }}</div>
                <div class="cv-kpi-sub">{{ $k['orders'] }} {{ \Illuminate\Support\Str::plural('order', $k['orders']) }}</div>
            </div>
            <div class="cv-card cv-kpi cv-tone success">
                <div class="cv-kpi-head">Total paid
                    <span class="cv-kpi-ico cv-tint"><x-filament::icon icon="heroicon-o-banknotes" class="cv-ico" /></span>
                </div>
                <div class="cv-kpi-val">{{ $k['paid'] }}</div>
                @if (! is_null($k['collection']))
                    <div class="cv-bar"><i style="width: {{ $k['collection'] }}%"></i></div>
                    <div class="cv-kpi-sub">{{ $k['collection'] }}% collected</div>
                @else
                    <div class="cv-kpi-sub">No invoices yet</div>
                @endif
            </div>
        </div>

        <div class="cv-grid">
            <div class="cv-card">
                <div class="cv-tabs">
                    @foreach ($tabs as [$key, $label, $icon, $count])
                        <button type="button" class="cv-tab" :class="{ 'on': tab === '{{ $key }}' }" @click="tab = '{{ $key }}'">
                            <x-filament::icon :icon="$icon" class="cv-ico-sm" />{{ $label }}
                            <span class="cv-count">{{ $count }}</span>
                        </button>
                    @endforeach
                </div>

                <div x-show="tab === 'timeline'" class="cv-tl">
                    @forelse ($vm['timeline'] as $month => $events)
                        <div class="cv-month">{{ $month }}</div>
                        @foreach ($events as $e)
                            <div class="cv-ev cv-tone {{ $e['tone'] }}">
                                <div class="cv-ev-ico cv-tint"><x-filament::icon :icon="$e['icon']" class="cv-ico-sm" /></div>
                                <div class="cv-ev-body">
                                    <div>
                                        <div class="cv-ev-t">{{ $e['label'] }}</div>
                                        <div class="cv-ev-d">{{ $e['date'] ? \Illuminate\Support\Carbon::parse($e['date'])->format('D, d M Y') : '—' }}</div>
                                    </div>
                                    <div class="cv-ev-a" style="color: var(--c)">{{ $e['type'] === 'payment' ? '+' : '' }}{{ $e['amount_fmt'] }}</div>
                                </div>
                            </div>
                        @endforeach
                    @empty
                        <div class="cv-empty"><x-filament::icon icon="heroicon-o-clock" class="cv-ico" />No activity yet</div>
                    @endforelse
                </div>

                <div x-show="tab === 'orders'" x-cloak class="cv-scroll">
                    @if (count($vm['invoices']))
                        <table class="cv-table">
                            <thead><tr><th>Invoice</th><th>Date</th><th class="cv-r">Total</th><th class="cv-r">Paid</th><th class="cv-r">Balance</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($vm['invoices'] as $r)
                                    <tr>
                                        <td class="cv-strong">{{ $r['number'] }}</td><td>{{ $r['date'] }}</td>
                                        <td class="cv-r">{{ $r['total'] }}</td><td class="cv-r cv-money-ok">{{ $r['paid'] }}</td>
                                        <td class="cv-r {{ $r['owing'] ? 'cv-money-bad' : '' }}">{{ $r['balance'] }}</td>
                                        <td><x-filament::badge :color="$r['color']">{{ $r['status'] }}</x-filament::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <div class="cv-empty"><x-filament::icon icon="heroicon-o-shopping-cart" class="cv-ico" />No invoices yet</div>
                    @endif
                </div>

                <div x-show="tab === 'payments'" x-cloak class="cv-scroll">
                    @if (count($vm['payments']))
                        <table class="cv-table">
                            <thead><tr><th>Transaction</th><th>Date</th><th class="cv-r">Amount</th><th class="cv-r">Used</th><th>Method</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($vm['payments'] as $r)
                                    <tr>
                                        <td class="cv-strong">{{ $r['number'] }}</td><td>{{ $r['date'] }}</td>
                                        <td class="cv-r cv-money-ok">{{ $r['amount'] }}</td><td class="cv-r">{{ $r['used'] }}</td>
                                        <td>{{ $r['method'] ?? '—' }}</td>
                                        <td><x-filament::badge :color="$r['color']">{{ $r['status'] }}</x-filament::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <div class="cv-empty"><x-filament::icon icon="heroicon-o-banknotes" class="cv-ico" />No payments recorded</div>
                    @endif
                </div>

                <div x-show="tab === 'returns'" x-cloak class="cv-scroll">
                    @if (count($vm['returns']))
                        <table class="cv-table">
                            <thead><tr><th>Return</th><th>Date</th><th class="cv-r">Total</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($vm['returns'] as $r)
                                    <tr>
                                        <td class="cv-strong">{{ $r['number'] }}</td><td>{{ $r['date'] }}</td>
                                        <td class="cv-r cv-money-warn">{{ $r['total'] }}</td>
                                        <td><x-filament::badge :color="$r['color']">{{ $r['status'] }}</x-filament::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <div class="cv-empty"><x-filament::icon icon="heroicon-o-arrow-uturn-left" class="cv-ico" />No returns</div>
                    @endif
                </div>

                <div x-show="tab === 'notes'" x-cloak class="cv-scroll">
                    @if (count($vm['credit_notes']))
                        <table class="cv-table">
                            <thead><tr><th>Credit note</th><th class="cv-r">Amount</th><th>Issued</th><th>Claimed</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($vm['credit_notes'] as $r)
                                    <tr>
                                        <td class="cv-strong">{{ $r['number'] }}</td><td class="cv-r">{{ $r['amount'] }}</td>
                                        <td>{{ $r['issued'] ?? '—' }}</td><td>{{ $r['claimed'] ?? 'Not claimed' }}</td>
                                        <td><x-filament::badge :color="$r['color']">{{ $r['status'] }}</x-filament::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <div class="cv-empty"><x-filament::icon icon="heroicon-o-receipt-refund" class="cv-ico" />No credit notes</div>
                    @endif
                </div>

                @if ($ly)
                    <div x-show="tab === 'loyalty'" x-cloak class="cv-scroll">
                        @if (count($vm['loyalty_txns']))
                            <table class="cv-table">
                                <thead><tr><th>Date</th><th>Type</th><th class="cv-r">Points</th><th class="cv-r">Balance</th><th>Expires</th><th>Note</th></tr></thead>
                                <tbody>
                                    @foreach ($vm['loyalty_txns'] as $r)
                                        <tr>
                                            <td>{{ $r['date'] }}</td>
                                            <td><x-filament::badge :color="$r['color']">{{ $r['type'] }}</x-filament::badge></td>
                                            <td class="cv-r cv-strong {{ $r['points'] >= 0 ? 'cv-money-ok' : 'cv-money-bad' }}">{{ $r['points'] > 0 ? '+' : '' }}{{ number_format($r['points'], 2) }}</td>
                                            <td class="cv-r">{{ $r['balance_after'] }}</td><td>{{ $r['expires'] ?? '—' }}</td>
                                            <td>{{ \Illuminate\Support\Str::limit($r['description'] ?? '—', 40) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @else
                            <div class="cv-empty"><x-filament::icon icon="heroicon-o-star" class="cv-ico" />No loyalty activity</div>
                        @endif
                    </div>
                @endif
            </div>

            <div class="cv-side">
                @if ($ly)
                    <div class="cv-loy">
                        <small>Loyalty points</small>
                        <div class="pts">{{ $ly['points'] }}</div>
                        <div class="mini">
                            <div><small>Tier</small><b>{{ $ly['tier'] ?? '—' }}</b></div>
                            <div><small>Lifetime</small><b>{{ $ly['lifetime'] }}</b></div>
                            <div><small>Expiring 30d</small><b>{{ number_format($ly['expiring'], 2) }}</b></div>
                        </div>
                    </div>
                @endif

                <div class="cv-card">
                    <div class="cv-h"><x-filament::icon icon="heroicon-o-chart-bar" class="cv-ico" />Account health</div>
                    <div class="cv-row">
                        <span class="l"><x-filament::icon icon="heroicon-o-clock" class="cv-ico-sm" />Avg. payment delay</span>
                        <span class="v">@if (is_null($cr['delay'])) — @else <x-filament::badge :color="$delayTone">{{ $cr['delay'] }} days</x-filament::badge> @endif</span>
                    </div>
                    <div class="cv-row">
                        <span class="l"><x-filament::icon icon="heroicon-o-credit-card" class="cv-ico-sm" />Credit limit</span>
                        <span class="v">{{ $cr['allowed'] ? ($cr['limit'] ?? 'Unlimited') : 'Not allowed' }}</span>
                    </div>
                    <div class="cv-row"><span class="l"><x-filament::icon icon="heroicon-o-arrow-uturn-left" class="cv-ico-sm" />Total returns</span><span class="v">{{ $cr['returns'] }}</span></div>
                    <div class="cv-row"><span class="l"><x-filament::icon icon="heroicon-o-receipt-refund" class="cv-ico-sm" />Credit notes</span><span class="v">{{ $cr['credit_notes'] }}</span></div>
                    <div class="cv-row"><span class="l"><x-filament::icon icon="heroicon-o-gift" class="cv-ico-sm" />Credit balance</span><span class="v">{{ $cr['credit_balance'] }}</span></div>
                    @if ($ly)
                        <div class="cv-row"><span class="l"><x-filament::icon icon="heroicon-o-sparkles" class="cv-ico-sm" />Store credit</span><span class="v">{{ $ly['store_credit'] }}</span></div>
                    @endif
                </div>

                <div class="cv-card">
                    <div class="cv-h"><x-filament::icon icon="heroicon-o-identification" class="cv-ico" />Details</div>
                    <div class="cv-row"><span class="l">Phone</span><span class="v">{{ $c['phone'] ?: '—' }}</span></div>
                    <div class="cv-row"><span class="l">Email</span><span class="v">{{ $c['email'] ?: '—' }}</span></div>
                    <div class="cv-row"><span class="l">NIC</span><span class="v">{{ $c['nic'] ?: '—' }}</span></div>
                    <div class="cv-row"><span class="l">City</span><span class="v">{{ $c['city'] ?: '—' }}</span></div>
                    <div class="cv-row"><span class="l">Assigned to</span><span class="v">{{ $c['assigned'] ?: '—' }}</span></div>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
