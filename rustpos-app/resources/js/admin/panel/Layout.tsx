/** `filament-panels`' layout: topbar, sidebar and the page. */
import { type ReactNode, useEffect } from 'react';
import { Notifications } from '../Notifications';
import { applyTheme, sidebar } from '../runtime/sidebar';
import type { Shell } from '../types';
import { cn } from '../ui/cn';
import { Html } from '../ui/Html';
import { Sidebar, useSidebar } from './Sidebar';
import { Topbar } from './Topbar';

const BODY = [
    'fi-body',
    'fi-body-has-navigation',
    'fi-body-has-sidebar-collapsible-on-desktop',
    'fi-body-has-sidebar-fully-collapsible-on-desktop',
    'fi-body-has-topbar',
];

export function Layout({ shell, children }: { shell: Shell; children: ReactNode }) {
    const { open } = useSidebar();

    useEffect(() => {
        const classes = [...BODY, `fi-panel-${shell.id}`];
        document.documentElement.classList.add('fi');
        document.body.classList.add(...classes);
        applyTheme();
        sidebar.load(shell.navigation.filter((group) => group.collapsed).map((group) => group.label ?? ''));
        return () => document.body.classList.remove(...classes);
    }, [shell.id, shell.navigation]);

    return (
        <>
            {shell.hooks?.bodyStart && <Html html={shell.hooks.bodyStart} />}
            {shell.hooks?.topbarBefore && <Html html={shell.hooks.topbarBefore} />}
            <Topbar shell={shell} />
            {shell.hooks?.topbarAfter && <Html html={shell.hooks.topbarAfter} />}
            <div className="fi-layout">
                <div
                    aria-hidden="true"
                    className="fi-sidebar-close-overlay"
                    data-hidden={open ? undefined : ''}
                    onClick={() => sidebar.setOpen(false)}
                />
                <Sidebar shell={shell} />
                <div
                    className={cn('fi-main-ctn', open && 'fi-main-ctn-sidebar-open')}
                    style={{ display: 'flex', opacity: 1 }}
                >
                    <main className="fi-main fi-width-7xl" id="fi-main-content">
                        {shell.hooks?.contentStart && <Html html={shell.hooks.contentStart} />}
                        {children}
                        {shell.hooks?.contentEnd && <Html html={shell.hooks.contentEnd} />}
                    </main>
                    {shell.hooks?.footer && <Html html={shell.hooks.footer} />}
                </div>
            </div>
            <Notifications />
            {shell.hooks?.bodyEnd && <Html html={shell.hooks.bodyEnd} />}
        </>
    );
}
