<script>
    window.spCharts = window.spCharts || {
        _loading: null,

        load() {
            if (window.Chart) return Promise.resolve();
            if (this._loading) return this._loading;
            this._loading = new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js';
                s.onload = resolve;
                s.onerror = reject;
                document.head.appendChild(s);
            });
            return this._loading;
        },

        palette: ['#3b82f6', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#14b8a6', '#ec4899', '#64748b'],

        money(v, currency, compact = false) {
            try {
                return new Intl.NumberFormat(undefined, {
                    style: 'currency', currency,
                    notation: compact ? 'compact' : 'standard',
                    maximumFractionDigits: compact ? 1 : 0,
                }).format(v);
            } catch (e) {
                return currency + ' ' + Number(v).toLocaleString();
            }
        },

        render(canvas, id, type, data, currency) {
            this.load().then(() => {
                const existing = Chart.getChart(canvas);
                if (existing) existing.destroy();

                const dark = document.documentElement.classList.contains('dark');
                const text = dark ? '#9ca3af' : '#6b7280';
                const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                const surface = dark ? '#111827' : '#ffffff';
                const strong = dark ? '#f9fafb' : '#111827';
                const self = this;
                const values = (data.values || []).map(Number);
                const labels = data.labels || [];
                const max = values.length ? Math.max(...values) : 0;
                const total = values.reduce((a, b) => a + b, 0);

                const categoryTick = function (value) { return this.getLabelForValue(value); };
                const moneyTick = (v) => self.money(v, currency, true);

                const tooltip = (horizontal = false) => ({
                    backgroundColor: surface, titleColor: strong, bodyColor: text,
                    borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                    callbacks: {
                        label: (c) => ' ' + self.money(horizontal ? c.parsed.x : (c.parsed.y ?? c.parsed), currency),
                    },
                });

                const baseScales = (horizontal = false) => ({
                    x: {
                        grid: { display: horizontal, color: grid },
                        border: { display: false },
                        ticks: {
                            color: text, maxRotation: 0, autoSkip: true,
                            maxTicksLimit: horizontal ? 6 : 12,
                            callback: horizontal ? moneyTick : categoryTick,
                        },
                    },
                    y: {
                        beginAtZero: true,
                        grid: { display: !horizontal, color: grid },
                        border: { display: false },
                        ticks: {
                            color: text,
                            callback: horizontal ? categoryTick : moneyTick,
                        },
                    },
                });

                const common = {
                    responsive: true, maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    animation: { duration: 600, easing: 'easeOutQuart' },
                };

                const rankedBars = (rgb, lbls, vals) => ({
                    type: 'bar',
                    data: {
                        labels: lbls,
                        datasets: [{
                            data: vals,
                            backgroundColor: vals.map((_, i) => `rgba(${rgb},${Math.max(0.3, 1 - i * 0.075)})`),
                            borderRadius: 8, borderSkipped: false, maxBarThickness: 22,
                        }],
                    },
                    options: { ...common, indexAxis: 'y', plugins: { legend: { display: false }, tooltip: tooltip(true) }, scales: baseScales(true) },
                });

                const highlightBars = (rgb, maxThickness = 40) => ({
                    type: 'bar',
                    data: {
                        labels,
                        datasets: [{
                            data: values,
                            backgroundColor: values.map(v => v === max ? `rgb(${rgb})` : `rgba(${rgb},.35)`),
                            hoverBackgroundColor: `rgb(${rgb})`, borderRadius: 8, borderSkipped: false, maxBarThickness: maxThickness,
                        }],
                    },
                    options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                });

                const gradientLine = (hex, rgb, label) => ({
                    type: 'line',
                    data: {
                        labels,
                        datasets: [{
                            label, data: values, borderColor: hex, borderWidth: 3, tension: 0.4, fill: true,
                            pointRadius: values.length > 45 ? 0 : 3, pointHoverRadius: 6,
                            pointBackgroundColor: surface, pointBorderColor: hex, pointBorderWidth: 2,
                            backgroundColor: (ctx) => {
                                const { ctx: c, chartArea } = ctx.chart;
                                if (!chartArea) return null;
                                const g = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
                                g.addColorStop(0, `rgba(${rgb},.35)`);
                                g.addColorStop(1, `rgba(${rgb},0)`);
                                return g;
                            },
                        }],
                    },
                    options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                });

                let config;

                if (id === 'peakSalesHoursChart') {
                    config = rankedBars('239,68,68', labels, values);
                } else if (id === 'salesVelocityChart') {
                    config = gradientLine('#06b6d4', '6,182,212', 'Velocity');
                } else if (type === 'line') {
                    config = gradientLine('#3b82f6', '59,130,246', 'Sales');
                } else if (type === 'doughnut') {
                    config = {
                        type: 'doughnut',
                        data: {
                            labels,
                            datasets: [{
                                data: values, backgroundColor: data.colors || self.palette,
                                borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                            }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false, cutout: '70%',
                            plugins: {
                                legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip: { ...tooltip(), callbacks: { label: (c) => ` ${self.money(c.parsed, currency)}  (${total ? ((c.parsed / total) * 100).toFixed(1) : 0}%)` } },
                            },
                        },
                        plugins: [{
                            id: 'centerText',
                            afterDraw(chart) {
                                const { ctx, chartArea: { left, right, top, bottom } } = chart;
                                const cx = (left + right) / 2, cy = (top + bottom) / 2;
                                ctx.save();
                                ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                                ctx.fillStyle = text; ctx.font = '500 12px sans-serif';
                                ctx.fillText('Total', cx, cy - 12);
                                ctx.fillStyle = strong; ctx.font = '700 18px sans-serif';
                                ctx.fillText(self.money(total, currency, true), cx, cy + 10);
                                ctx.restore();
                            },
                        }],
                    };
                } else if (id === 'hourlySalesChart') {
                    config = highlightBars('245,158,11', 36);
                } else if (id === 'salesByDayOfWeekChart') {
                    config = highlightBars('20,184,166', 48);
                } else if (id === 'quarterlySalesChart') {
                    config = highlightBars('236,72,153', 64);
                } else {
                    config = {
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{ data: values, backgroundColor: data.colors || self.palette, borderRadius: 10, borderSkipped: false, maxBarThickness: 56 }],
                        },
                        options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                    };
                }

                new Chart(canvas, config);
            });
        }
    };
</script>
