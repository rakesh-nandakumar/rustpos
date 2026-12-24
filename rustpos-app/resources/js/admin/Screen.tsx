/** One screen with its own state and requests: a page, a widget or a relation manager. */
import { useContext, useEffect, useRef, useState } from 'react';
import { ModalShell, Modals } from './Modal';
import { Page } from './page/Page';
import { registerScreen } from './runtime/alpine';
import { ScreenContext, useSnapshot, useStore } from './runtime/context';
import { HostContext } from './runtime/host';
import { ScreenStore } from './runtime/store';
import { Schema } from './schema/Schema';
import type { ScreenData } from './types';
import { Button } from './ui/Button';
import { LoadingIndicator } from './ui/Icon';
import { Widget } from './widgets/Widget';

/** Livewire's dialog for a snapshot that no longer holds, and for a request that failed. */
function Problems() {
    const store = useStore();
    const expired = useSnapshot((snapshot) => snapshot.expired);
    const failure = useSnapshot((snapshot) => snapshot.failure);
    const [dismissed, setDismissed] = useState(false);

    if (expired && !dismissed) {
        return (
            <ModalShell
                modal={{
                    name: 'expired',
                    heading: 'This page has expired.',
                    description: 'Would you like to refresh the page?',
                    width: 'md',
                    alignment: 'center',
                }}
                topmost
                onClose={() => setDismissed(true)}
                footer={
                    <>
                        <Button color="gray" label="Cancel" onClick={() => setDismissed(true)} />
                        <Button color="primary" label="Refresh" onClick={() => window.location.reload()} />
                    </>
                }
            />
        );
    }
    if (!failure) return null;
    return (
        <ModalShell
            modal={{ name: 'failure', heading: 'Something went wrong', width: '4xl' }}
            topmost
            onClose={() => store.clearFailure()}
        >
            <iframe title="Error" sandbox="" srcDoc={failure} style={{ width: '100%', height: '60vh' }} />
        </ModalShell>
    );
}

function Body({ unsavedAlerts }: { unsavedAlerts?: boolean }) {
    const view = useSnapshot((snapshot) => snapshot.view);
    if (!view) {
        return (
            <div className="fi-loading-section">
                <LoadingIndicator loading size="lg" />
            </div>
        );
    }
    if (view.type === 'page') return <Page view={view} unsavedAlerts={unsavedAlerts} />;
    return (
        <>
            {view.type === 'relationManager' ? <Schema nodes={view.content} /> : <Widget view={view} />}
            {view.modals?.length ? <Modals modals={view.modals} /> : null}
        </>
    );
}

export function ScreenView({ data, unsavedAlerts }: { data: ScreenData; unsavedAlerts?: boolean }) {
    const host = useContext(HostContext);
    const [store] = useState(() => new ScreenStore(data, host));
    const root = useRef<HTMLDivElement>(null);
    const received = useRef(data);

    // The same component may get another screen, or a fresh answer from a parent's request.
    useEffect(() => {
        if (received.current === data) return;
        received.current = data;
        if (data.view) store.receive(data);
    }, [data, store]);

    useEffect(() => {
        if (root.current) registerScreen(root.current, store);
        if (data.effects) store.receive(data);
        // A lazy screen asks for itself.
        if (!store.snapshot().view) void store.commit();
        const view = store.snapshot().view;
        const poll = view?.type === 'widget' ? view.poll : view?.content?.[0]?.table?.poll;
        const seconds = poll ? parseFloat(poll) * (poll.endsWith('ms') ? 1 : 1000) : 0;
        if (!seconds) return;
        const timer = setInterval(() => document.visibilityState === 'visible' && void store.call('$refresh'), seconds);
        return () => clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [store]);

    return (
        <ScreenContext.Provider value={store}>
            <div ref={root} style={{ display: 'contents' }} data-screen="">
                <Body unsavedAlerts={unsavedAlerts} />
                <Problems />
            </div>
        </ScreenContext.Provider>
    );
}
