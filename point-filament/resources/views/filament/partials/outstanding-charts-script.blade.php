<script>
    window.oaCharts = window.oaCharts || {
        _loading: null,
        instances: {},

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
                const self = this;

                if (self.instances[id]) {
                    self.instances[id].destroy();
                    delete self.instances[id];
                }
                const existing = Chart.getChart(canvas);
                if (existing) existing.destroy();

                const dark = document.documentElement.classList.contains('dark');
                const text = dark ? '#9ca3af' : '#6b7280';
                const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                const surface = dark ? '#111827' : '#ffffff';
                const strong = dark ? '#f9fafb' : '#111827';

                const labels = data.labels || [];
                const values = (data.values || []).map(Number);
                const datasets = data.datasets || [];
                const isRound = type === 'doughnut' || type === 'pie';
                const isPercent = id === 'paymentTimelinessChart';
                const horizontal = id === 'outstandingByCustomerChart' || id === 'topHighValueOutstandingChart';
                const total = values.reduce((a, b) => a + b, 0);

                const fmt = (v) => isPercent ? Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 }) + '%' : self.money(v, currency);
                const categoryTick = function (value) { return this.getLabelForValue(value); };
                const moneyTick = (v) => isPercent ? v + '%' : self.money(v, currency, true);

                const tooltip = {
                    backgroundColor: surface, titleColor: strong, bodyColor: text,
                    borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                    callbacks: {
                        label: (c) => {
                            const v = horizontal ? c.parsed.x : (c.parsed.y ?? c.parsed);
                            const name = c.dataset.label ? c.dataset.label + ': ' : ' ';
                            const share = isRound && total ? `  (${((v / total) * 100).toFixed(1)}%)` : '';
                            return name + fmt(v) + share;
                        },
                    },
                };

                const common = {
                    responsive: true, maintainAspectRatio: false,
                    animation: { duration: 600, easing: 'easeOutQuart' },
                };

                let config;

                if (isRound) {
                    config = {
                        type,
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: self.palette.slice(0, values.length),
                                borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                            }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false, cutout: type === 'doughnut' ? '68%' : 0,
                            plugins: {
                                legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip,
                            },
                        },
                        plugins: type === 'doughnut' && !isPercent ? [{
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
                        }] : [],
                    };
                } else if (datasets.length > 0) {
                    config = {
                        type,
                        data: {
                            labels,
                            datasets: datasets.map((ds, i) => {
                                const color = self.palette[i % self.palette.length];
                                return {
                                    ...ds,
                                    borderColor: color,
                                    backgroundColor: type === 'line' ? color + '22' : color,
                                    borderWidth: type === 'line' ? 3 : 0,
                                    tension: 0.4,
                                    fill: type === 'line',
                                    pointRadius: type === 'line' ? 3 : 0,
                                    pointHoverRadius: 6,
                                    pointBackgroundColor: surface,
                                    pointBorderColor: color,
                                    pointBorderWidth: 2,
                                    borderRadius: type === 'bar' ? 8 : 0,
                                    borderSkipped: false,
                                    maxBarThickness: 40,
                                };
                            }),
                        },
                        options: {
                            ...common,
                            interaction: { mode: 'index', intersect: false },
                            plugins: {
                                legend: { display: datasets.length > 1, position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip,
                            },
                            scales: {
                                x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxRotation: 0, autoSkip: true, callback: categoryTick } },
                                y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: moneyTick } },
                            },
                        },
                    };
                } else if (horizontal) {
                    config = {
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: values.map((_, i) => `rgba(239,68,68,${Math.max(0.3, 1 - i * 0.075)})`),
                                borderRadius: 8, borderSkipped: false, maxBarThickness: 22,
                            }],
                        },
                        options: {
                            ...common, indexAxis: 'y',
                            plugins: { legend: { display: false }, tooltip },
                            scales: {
                                x: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, maxTicksLimit: 6, callback: moneyTick } },
                                y: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                            },
                        },
                    };
                } else {
                    const isLine = type === 'line';
                    config = {
                        type,
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                borderColor: '#3b82f6',
                                borderWidth: isLine ? 3 : 0,
                                tension: 0.4,
                                fill: isLine,
                                backgroundColor: isLine
                                    ? 'rgba(59,130,246,.18)'
                                    : values.map((_, i) => self.palette[i % self.palette.length]),
                                pointRadius: isLine ? 3 : 0,
                                pointHoverRadius: 6,
                                pointBackgroundColor: surface,
                                pointBorderColor: '#3b82f6',
                                pointBorderWidth: 2,
                                borderRadius: 10, borderSkipped: false, maxBarThickness: 52,
                            }],
                        },
                        options: {
                            ...common,
                            plugins: { legend: { display: false }, tooltip },
                            scales: {
                                x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxRotation: 0, autoSkip: true, callback: categoryTick } },
                                y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: moneyTick } },
                            },
                        },
                    };
                }

                self.instances[id] = new Chart(canvas.getContext('2d'), config);
            });
        },
    };
</script>
