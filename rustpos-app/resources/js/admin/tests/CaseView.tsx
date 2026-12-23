/** Draws one case, for the gallery and for the DOM test. */
import { useState } from 'react';
import { ActionView } from '../actions';
import { Modals } from '../Modal';
import { NotificationCard } from '../Notifications';
import { Breadcrumbs, PageHeader } from '../page/Page';
import { Sidebar } from '../panel/Sidebar';
import { Topbar } from '../panel/Topbar';
import { ScreenContext } from '../runtime/context';
import { inert } from '../runtime/host';
import { ScreenStore } from '../runtime/store';
import { Schema } from '../schema/Schema';
import { TableView } from '../table/Table';
import { Widget } from '../widgets/Widget';
import type { Case } from './cases';

function body(item: Case) {
    if ('schema' in item) return <Schema nodes={item.schema} />;
    if ('table' in item) return <TableView table={item.table} />;
    if ('actions' in item) {
        return item.actions.map((action) => <ActionView key={action.name} action={action} />);
    }
    if ('modals' in item) return <Modals modals={item.modals} />;
    if ('widget' in item) return <Widget view={item.widget} />;
    if ('notification' in item) {
        return <NotificationCard notification={{ ...item.notification, id: item.name }} />;
    }
    if ('shell' in item) {
        // Livewire wraps the sidebar in an element of its own.
        return item.shell === 'sidebar' ? (
            <div>
                <Sidebar shell={item.panel} />
            </div>
        ) : (
            <Topbar shell={item.panel} />
        );
    }
    if ('breadcrumbs' in item) return <Breadcrumbs items={item.breadcrumbs} />;
    const { headerActions, ...header } = item.header;
    return <PageHeader {...header} actions={headerActions} />;
}

export function CaseView({ item }: { item: Case }) {
    const [store] = useState(
        () =>
            new ScreenStore(
                {
                    snapshot: JSON.stringify({ state: item.state ?? {} }),
                    checksum: '',
                    errors: item.errors ?? {},
                },
                inert,
            ),
    );
    return <ScreenContext.Provider value={store}>{body(item)}</ScreenContext.Provider>;
}
