/** The bell with the unread notifications, in a slide-over. */
import { useCallback, useEffect, useState } from 'react';
import { ModalShell } from '../Modal';
import type { Shown } from '../runtime/notifications';
import { NotificationCard } from '../Notifications';
import { IconButton } from '../ui/Button';

interface Inbox {
    unread: number;
    notifications: Shown[];
}

/** KIT.md says nothing of what `notificationsUrl` answers; this takes the list and a count. */
function inbox(body: unknown): Inbox {
    const value = (body ?? {}) as Partial<Inbox>;
    const notifications = Array.isArray(value.notifications) ? value.notifications : [];
    return { notifications, unread: typeof value.unread === 'number' ? value.unread : notifications.length };
}

export function DatabaseNotifications({ url }: { url: string }) {
    const [data, setData] = useState<Inbox>({ unread: 0, notifications: [] });
    const [open, setOpen] = useState(false);

    const load = useCallback(async () => {
        const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (response.ok) setData(inbox(await response.json()));
    }, [url]);

    useEffect(() => {
        const refresh = () => {
            if (document.visibilityState === 'visible') void load().catch(() => {});
        };
        refresh();
        const timer = setInterval(refresh, 30_000);
        return () => clearInterval(timer);
    }, [load]);

    const close = useCallback(() => setOpen(false), []);

    return (
        <>
            <IconButton
                className="fi-topbar-database-notifications-btn"
                icon="heroicon-o-bell"
                iconSize="lg"
                label="Open notifications"
                color="gray"
                badge={data.unread || undefined}
                onClick={() => setOpen(true)}
            />
            {open && (
                <ModalShell
                    modal={{ name: 'database-notifications', heading: 'Notifications', width: 'md', slideOver: true }}
                    topmost
                    onClose={close}
                >
                    {data.notifications.length ? (
                        data.notifications.map((notification) => (
                            <NotificationCard key={notification.id} notification={notification} />
                        ))
                    ) : (
                        <p className="fi-modal-description">No notifications</p>
                    )}
                </ModalShell>
            )}
        </>
    );
}
