import { TableView } from '../table/Table';
import type { WidgetView } from '../types';
import { cn } from '../ui/cn';
import { Html } from '../ui/Html';
import { widgetColumn } from '../ui/layout';
import { ChartWidget } from './Chart';
import { StatsWidget } from './Stats';

export function Widget({ view }: { view: WidgetView }) {
    if (view.kind === 'stats') return <StatsWidget view={view} />;
    if (view.kind === 'chart') return <ChartWidget view={view} />;
    const place = widgetColumn(view.columnSpan ?? 'full');
    return (
        <div
            className={cn(place.className, 'fi-wi-widget', view.kind === 'table' && 'fi-wi-table')}
            style={place.style}
        >
            {view.table ? <TableView table={view.table} /> : <Html html={view.html ?? ''} />}
        </div>
    );
}
