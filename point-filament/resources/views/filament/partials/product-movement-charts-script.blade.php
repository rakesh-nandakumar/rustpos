<script>
    window.pmCharts = window.pmCharts || {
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

        levelColor: {
            'High Stock': '#22c55e',
            'Medium Stock': '#3b82f6',
            'Low Stock': '#f59e0b',
            'No Stock': '#ef4444',
        },

        num(v, compact = false) {
            return new Intl.NumberFormat(undefined, {
                notation: compact ? 'compact' : 'standard',
                maximumFractionDigits: compact ? 1 : 0,
            }).format(v);
        },

        render(canvas, id, data) {
            this.load().then(() => {
                const existing = Chart.getChart(canvas);
                if (existing) existing.destroy();

                const self = this;
                const dark = document.documentElement.classList.contains('dark');
                const text = dark ? '#9ca3af' : '#6b7280';
                const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                const surface = dark ? '#111827' : '#ffffff';
                const strong = dark ? '#f9fafb' : '#111827';
                const values = (data.values || []).map(Number);
                const labels = data.labels || [];
                const total = values.reduce((a, b) => a + b, 0);

                const categoryTick = function (value) { return this.getLabelForValue(value); };
                const numTick = (v) => self.num(v, true);

                const tooltip = {
                    backgroundColor: surface, titleColor: strong, bodyColor: text,
                    borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                    callbacks: {
                        title: (c) => {
                            if (id === 'stockAgingChart') {
                                const count = c[0].raw;
                                const label = c[0].label;
                                if (label.includes('No Stock')) return `${self.num(count)} products out of stock`;
                                if (label.includes('Low Stock')) return `${self.num(count)} products with low stock`;
                                if (label.includes('Medium Stock')) return `${self.num(count)} products with medium stock`;
                                if (label.includes('High Stock')) return `${self.num(count)} products with high stock`;
                            }
                            return c[0].label;
                        },
                        label: (c) => {
                            const v = c.raw;
                            if (id === 'stockAgingChart') {
                                if (total > 0) {
                                    return `  (${((v / total) * 100).toFixed(1)}%)`;
                                }
                                return '';
                            }
                            return ' ' + self.num(v) + (total ? `  (${((v / total) * 100).toFixed(1)}%)` : '');
                        },
                    },
                };

                const common = {
                    responsive: true, maintainAspectRatio: false,
                    animation: { duration: 600, easing: 'easeOutQuart' },
                };

                const horizontal = (colors) => ({
                    type: 'bar',
                    data: {
                        labels,
                        datasets: [{ data: values, backgroundColor: colors, borderRadius: 8, borderSkipped: false, maxBarThickness: 24 }],
                    },
                    options: {
                        ...common, indexAxis: 'y',
                        plugins: { legend: { display: false }, tooltip },
                        scales: {
                            x: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, maxTicksLimit: 6, callback: numTick } },
                            y: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                        },
                    },
                });

                let config;

                if (id === 'topSellingChart') {
                    const colors = values.map((_, i) => `rgba(59,130,246,${Math.max(0.3, 1 - i * 0.075)})`);
                    config = horizontal(colors);
                } else if (id === 'productSalesTrendChart') {
                    config = {
                        type: 'line',
                        data: {
                            labels: data.labels,
                            datasets: data.datasets.map(ds => ({
                                label: ds.label,
                                data: ds.data,
                                borderColor: ds.borderColor,
                                backgroundColor: ds.backgroundColor,
                                tension: 0.3,
                                fill: false,
                            })),
                        },
                        options: {
                            ...common,
                            plugins: {
                                legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip,
                            },
                            scales: {
                                x: { grid: { display: false }, border: { display: false }, ticks: { color: text } },
                                y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: function(value) { return Number.isInteger(value) ? value : value.toFixed(1); } } },
                            },
                        },
                    };
                } else if (id === 'fastMovingChart' || id === 'slowMovingChart') {
                    config = {
                        type: 'pie',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: self.palette.slice(0, 5),
                                borderColor: surface, borderWidth: 2, spacing: 2, borderRadius: 6, hoverOffset: 8,
                            }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            plugins: {
                                legend: { display: false },
                                tooltip,
                            },
                        },
                        plugins: [{
                            id: 'pieLabels',
                            afterDraw(chart) {
                                const { ctx, chartArea: { left, right, top, bottom } } = chart;
                                const centerX = (left + right) / 2;
                                const centerY = (top + bottom) / 2;
                                const outerRadius = 80;

                                ctx.save();

                                chart.data.labels.forEach((label, i) => {
                                    const meta = chart.getDatasetMeta(0);
                                    const arc = meta.data[i];
                                    if (!arc) return;

                                    const midAngle = arc.startAngle + (arc.endAngle - arc.startAngle) / 2;
                                    const pct = data.percentages?.[i] ?? 0;

                                    const labelRadius = outerRadius + 55;
                                    const x = centerX + Math.cos(midAngle) * labelRadius;
                                    const y = centerY + Math.sin(midAngle) * labelRadius;

                                    const lineStartRadius = outerRadius + 5;
                                    const lineStartX = centerX + Math.cos(midAngle) * lineStartRadius;
                                    const lineStartY = centerY + Math.sin(midAngle) * lineStartRadius;

                                    ctx.beginPath();
                                    ctx.moveTo(lineStartX, lineStartY);
                                    ctx.lineTo(x, y);
                                    ctx.strokeStyle = text;
                                    ctx.lineWidth = 1;
                                    ctx.stroke();

                                    const align = midAngle > Math.PI / 2 && midAngle < 3 * Math.PI / 2 ? 'right' : 'left';
                                    ctx.textAlign = align;
                                    ctx.textBaseline = 'middle';
                                    ctx.fillStyle = '#ffffff';
                                    ctx.font = 'bold 12px sans-serif';
                                    ctx.fillText(`${pct}%`, x, y - 7);
                                    ctx.font = '10px sans-serif';
                                    ctx.fillText(label, x, y + 7);
                                });

                                ctx.restore();
                            },
                        }],
                    };
                } else if (id === 'categoryDistributionChart') {
                    config = {
                        type: 'pie',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: self.palette,
                                borderColor: surface, borderWidth: 2, spacing: 2, borderRadius: 6, hoverOffset: 8,
                            }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            plugins: {
                                legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip,
                            },
                        },
                    };
                } else if (id === 'inventoryValueChart') {
                    config = horizontal(values.map((_, i) => self.palette[i % self.palette.length]));
                } else if (id === 'movementTypeChart') {
                    config = {
                        type: 'doughnut',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: labels.map((l, i) => self.levelColor[l] || self.palette[i % self.palette.length]),
                                borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                            }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false, cutout: '70%',
                            plugins: {
                                legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                tooltip,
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
                                ctx.fillText('Products', cx, cy - 12);
                                ctx.fillStyle = strong; ctx.font = '700 18px sans-serif';
                                ctx.fillText(self.num(total, true), cx, cy + 10);
                                ctx.restore();
                            },
                        }],
                    };
                } else {
                    config = {
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: labels.map((l, i) => {
                                    if (l.includes('No Stock')) return '#ef4444';
                                    if (l.includes('Low Stock')) return '#f59e0b';
                                    if (l.includes('Medium Stock')) return '#3b82f6';
                                    if (l.includes('High Stock')) return '#22c55e';
                                    return self.palette[i % self.palette.length];
                                }),
                                borderRadius: 10, borderSkipped: false, maxBarThickness: 56,
                            }],
                        },
                        options: {
                            ...common,
                            plugins: { legend: { display: false }, tooltip },
                            scales: {
                                x: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                                y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, precision: 0, callback: numTick } },
                            },
                        },
                    };
                }

                new Chart(canvas.getContext('2d'), config);
            });
        },
    };
</script>
