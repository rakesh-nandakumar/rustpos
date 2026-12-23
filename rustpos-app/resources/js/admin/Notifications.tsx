/** The notifications in the corner, as `toEmbeddedHtml()` draws them. */
import { memo, useEffect, useState, useSyncExternalStore } from 'react';
import { notifications, type Shown } from './runtime/notifications';
import { IconButton, Link } from './ui/Button';
import { cn } from './ui/cn';
import { colorClasses } from './ui/colors';
import { Icon } from './ui/Icon';

const ICONS: Record<string, string> = {
    success: 'heroicon-o-check-circle',
    warning: 'heroicon-o-exclamation-circle',
    danger: 'heroicon-o-x-circle',
    info: 'heroicon-o-information-circle',
};

export function NotificationCard({ notification }: { notification: Shown }) {
    const color = notification.color ?? notification.status;
    const icon = notification.icon ?? (notification.status ? ICONS[notification.status] : null);

    return (
        <div
            className={cn(
                'fi-no-notification',
                notification.status && `fi-status-${notification.status}`,
                notification.color && colorClasses('plain', notification.color),
            )}
        >
            {icon && <Icon name={icon} className={cn('fi-no-notification-icon', colorClasses('plain', color))} />}
            <div className="fi-no-notification-main">
                <div className="fi-no-notification-text">
                    {notification.title && <h3 className="fi-no-notification-title">{notification.title}</h3>}
                    {notification.body && (
                        <div
                            className="fi-no-notification-body"
                            dangerouslySetInnerHTML={{ __html: notification.body }}
                        />
                    )}
                </div>
                {notification.actions && notification.actions.length > 0 && (
                    <div className="fi-ac fi-no-notification-actions">
                        {notification.actions.map((action) => (
                            <Link
                                key={action.label}
                                className="fi-ac-link-action"
                                label={action.label}
                                url={action.url}
                                newTab={action.newTab}
                                size="sm"
                                color="primary"
                            />
                        ))}
                    </div>
                )}
            </div>
            <IconButton
                className="fi-no-notification-close-btn"
                size=""
                icon="heroicon-m-x-mark"
                label="Close notification"
                color="gray"
                onClick={() => notifications.close(notification.id)}
            />
        </div>
    );
}

const Timed = memo(function Timed({ notification }: { notification: Shown }) {
    const [held, setHeld] = useState(false);
    const duration = notification.duration ?? 6000;

    useEffect(() => {
        if (duration === 'persistent' || held) return;
        const timer = setTimeout(() => notifications.close(notification.id), duration);
        return () => clearTimeout(timer);
    }, [duration, held, notification]);

    return (
        <div onMouseEnter={() => setHeld(true)} onMouseLeave={() => setHeld(false)} style={{ display: 'contents' }}>
            <NotificationCard notification={notification} />
        </div>
    );
});

const none: Shown[] = [];

export function Notifications() {
    const shown = useSyncExternalStore(
        notifications.subscribe,
        () => notifications.get(),
        () => none,
    );
    return (
        <div className="fi-no fi-align-right fi-vertical-align-start" role="status">
            {shown.map((notification) => (
                <Timed key={notification.id} notification={notification} />
            ))}
        </div>
    );
}
