/** `ChartWidget`, drawn by Filament's chart component (Chart.js). */
import { str } from '../runtime/state';
import { useLoading, useStore, useValue } from '../runtime/context';
import type { WidgetView } from '../types';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { widgetColumn, InputWrapper, Section } from '../ui/layout';

export function ChartWidget({ view }: { view: WidgetView }) {
    const store = useStore();
    const filter = str(useValue('filter'));
    const loading = useLoading('*');
    const place = widgetColumn(view.columnSpan ?? 1);
    const color = view.color ?? 'primary';
    const settings = JSON.stringify({
        cachedData: view.data ?? {},
        options: view.options ?? [],
        type: view.chartType ?? 'line',
        maxHeight: view.maxHeight ?? null,
    });
    const data = `chart({ ...${settings.replace(/</g, '\\u003c')} })`;
    const label = [view.heading, view.description].filter(Boolean).join('. ');

    return (
        <div className={cn(place.className, 'fi-wi-widget fi-wi-chart')} style={place.style}>
            <Section
                heading={view.heading}
                description={view.description}
                afterHeader={
                    view.filters && (
                        <InputWrapper className="fi-wi-chart-filter" loading={loading} inlinePrefix>
                            <select
                                className="fi-select-input fi-select-input-has-inline-prefix"
                                aria-label="Filter chart data"
                                value={filter}
                                onChange={(event) => store.set('filter', event.target.value, 'change')}
                            >
                                {view.filters.map(([value, text]) => (
                                    <option key={value} value={value}>
                                        {text}
                                    </option>
                                ))}
                            </select>
                        </InputWrapper>
                    )
                }
            >
                <div>
                    <div
                        key={settings}
                        {...{ 'x-load': '', 'x-load-src': '/js/filament/widgets/components/chart.js', 'x-data': data }}
                        className={cn('fi-wi-chart-canvas-ctn fi-wi-chart-frame', colorClasses('plain', color))}
                    >
                        <canvas
                            x-ref="canvas"
                            role="img"
                            aria-label={label}
                            style={{ height: '100%', maxHeight: view.maxHeight ?? '100%', width: '100%' }}
                        />
                        <span x-ref="backgroundColorElement" className="fi-wi-chart-bg-color" />
                        <span x-ref="borderColorElement" className="fi-wi-chart-border-color" />
                        <span x-ref="gridColorElement" className="fi-wi-chart-grid-color" />
                        <span x-ref="textColorElement" className="fi-wi-chart-text-color" />
                    </div>
                </div>
            </Section>
        </div>
    );
}
