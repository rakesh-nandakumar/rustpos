/** `Filament\Livewire\Topbar`. */
import { memo } from 'react';
import { sidebar } from '../runtime/sidebar';
import type { Shell } from '../types';
import { IconButton } from '../ui/Button';
import { Html } from '../ui/Html';
import { DatabaseNotifications } from './DatabaseNotifications';
import { Logo } from './Logo';
import { useSidebar } from './Sidebar';
import { UserMenu } from './UserMenu';

function SidebarButton({ name, icon, open, shown }: { name: string; icon: string; open: boolean; shown: boolean }) {
    return (
        <span style={{ display: 'contents' }} data-hidden={shown ? undefined : ''}>
            <IconButton
                className={`fi-topbar-${name}-btn`}
                icon={icon}
                iconSize="lg"
                label={open ? 'Expand sidebar' : 'Collapse sidebar'}
                color="gray"
                onClick={() => sidebar.setOpen(open)}
                attributes={{ 'aria-controls': 'fi-main-sidebar' }}
            />
        </span>
    );
}

export const Topbar = memo(function Topbar({ shell }: { shell: Shell }) {
    const { open } = useSidebar();

    return (
        <div className="fi-topbar-ctn">
            <nav aria-label="Topbar" className="fi-topbar">
                {shell.hooks?.topbarStart && <Html html={shell.hooks.topbarStart} />}
                <SidebarButton name="open-sidebar" icon="heroicon-o-bars-3" open shown={!open} />
                <SidebarButton name="close-sidebar" icon="heroicon-o-x-mark" open={false} shown={open} />
                <div className="fi-topbar-start">
                    <div className="fi-topbar-collapse-sidebar-btn-ctn">
                        <SidebarButton
                            name="open-collapse-sidebar"
                            icon="heroicon-o-chevron-right"
                            open
                            shown={!open}
                        />
                        <SidebarButton
                            name="close-collapse-sidebar"
                            icon="heroicon-o-chevron-left"
                            open={false}
                            shown={open}
                        />
                    </div>
                    <Logo brand={shell.brand} url={shell.url} />
                </div>
                <div className="fi-topbar-end">
                    {shell.hooks?.globalSearchBefore && <Html html={shell.hooks.globalSearchBefore} />}
                    {shell.hooks?.globalSearchAfter && <Html html={shell.hooks.globalSearchAfter} />}
                    {shell.hooks?.userMenuBefore && <Html html={shell.hooks.userMenuBefore} />}
                    {shell.notificationsUrl && <DatabaseNotifications url={shell.notificationsUrl} />}
                    {shell.user && <UserMenu user={shell.user} />}
                    {shell.hooks?.userMenuAfter && <Html html={shell.hooks.userMenuAfter} />}
                </div>
                {shell.hooks?.topbarEnd && <Html html={shell.hooks.topbarEnd} />}
            </nav>
        </div>
    );
});
