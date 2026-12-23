/** `StatsOverviewWidget` and its `Stat`. */
import { useEffect, useRef } from 'react';
import type { Stat, WidgetView } from '../types';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { followLink } from '../ui/link';
import { Icon } from '../ui/Icon';
import { grid, gridColumn, widgetColumn, Section } from '../ui/layout';

function Sparkline({ values, color }: { values: number[]; color?: string | null }) {
    const root = useRef<HTMLDivElement>(null);
    const data = JSON.stringify(values);
    useEffect(() => {
        const element = root.current;
        if (!element) return;
        element.setAttribute('x-load', '');
        element.setAttribute('x-load-src', '/js/filament/widgets/components/stats-overview/stat/chart.js');
        element.setAttribute('x-data', `statsOverviewStatChart({ labels: ${data}, values: ${data} })`);
    }, [data]);

    return (
        <div>
            <div key={data} ref={root} className={cn('fi-wi-stats-overview-stat-chart', colorClasses('plain', color))}>
                <canvas x-ref="canvas" aria-hidden="true" />
                <span x-ref="backgroundColorElement" className="fi-wi-stats-overview-stat-chart-bg-color" />
                <span x-ref="borderColorElement" className="fi-wi-stats-overview-stat-chart-border-color" />
            </div>
        </div>
    );
}

function StatCard({ stat }: { stat: Stat }) {
    const Tag = stat.url ? 'a' : 'div';
    const descriptionColor = stat.descriptionColor ?? stat.color;

    return (
        <Tag
            {...(stat.extraAttributes as object)}
            className="fi-wi-stats-overview-stat"
            href={stat.url ?? undefined}
            target={stat.url && stat.openUrlInNewTab ? '_blank' : undefined}
            onClick={stat.url ? (event) => followLink(event, stat.url as string, stat.openUrlInNewTab) : undefined}
        >
            <div className="fi-wi-stats-overview-stat-content">
                <div className="fi-wi-stats-overview-stat-label-ctn">
                    {stat.icon && <Icon name={stat.icon} />}
                    <span className="fi-wi-stats-overview-stat-label">{stat.label}</span>
                </div>
                <div className="fi-wi-stats-overview-stat-value">{stat.value}</div>
                {stat.description && (
                    <div
                        className={cn(
                            'fi-wi-stats-overview-stat-description',
                            colorClasses('statDescription', descriptionColor),
                        )}
                    >
                        <span>{stat.description}</span>
                        {stat.descriptionIcon && <Icon name={stat.descriptionIcon} />}
                    </div>
                )}
            </div>
            {stat.chart && stat.chart.length > 0 && (
                <Sparkline values={stat.chart} color={stat.chartColor ?? stat.color} />
            )}
        </Tag>
    );
}

export function StatsWidget({ view }: { view: WidgetView }) {
    const stats = view.stats ?? [];
    const count =
        typeof view.columns === 'number' ? view.columns : stats.length < 3 ? 3 : stats.length % 3 === 1 ? 4 : 3;
    const place = widgetColumn(view.columnSpan ?? 'full');
    const container = grid({ default: 1 });
    // Filament sizes the cards by the widget's own width, not the window's.
    const content = {
        '--cols-default': 'repeat(1, minmax(0, 1fr))',
        '--cols-cxl': `repeat(${count}, minmax(0, 1fr))`,
        '--cols-nclg': `repeat(${count}, minmax(0, 1fr))`,
    } as Record<string, string>;

    return (
        <div className={cn(place.className, 'fi-wi-widget fi-wi-stats-overview')} style={place.style}>
            <div className={container.className} style={container.style}>
                <div className="fi-grid-col" style={gridColumn().style}>
                    <div className="fi-sc-component fi-grid-ctn">
                        <div className="fi-sc-section">
                            <Section
                                heading={view.heading}
                                description={view.description}
                                contained={false}
                                contentClassName="fi-grid fi-sc fi-sc-has-gap @xl:fi-grid-cols !@lg:fi-grid-cols"
                                contentStyle={content}
                            >
                                {stats.map((stat, index) => (
                                    <div key={index} className="fi-grid-col" style={gridColumn().style}>
                                        <div className="fi-sc-component">
                                            <StatCard stat={stat} />
                                        </div>
                                    </div>
                                ))}
                            </Section>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
