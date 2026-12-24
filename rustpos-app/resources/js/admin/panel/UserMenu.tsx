/** The topbar's user menu, with the theme switcher. */
import { useState } from 'react';
import { DropdownItem } from '../actions';
import { csrfToken } from '../host';
import { applyTheme, currentTheme, type Theme } from '../runtime/sidebar';
import type { Action, Shell } from '../types';
import { tooltipProps } from '../ui/Button';
import { cn } from '../ui/cn';
import { Dropdown } from '../ui/Dropdown';
import { Icon } from '../ui/Icon';

const THEMES: [Theme, string][] = [
    ['light', 'heroicon-m-sun'],
    ['dark', 'heroicon-m-moon'],
    ['system', 'heroicon-m-computer-desktop'],
];

function ThemeSwitcher({ close }: { close: () => void }) {
    const [theme, setTheme] = useState(currentTheme);

    return (
        <div role="group" aria-label="Theme" className="fi-theme-switcher">
            {THEMES.map(([name, icon]) => (
                <button
                    key={name}
                    type="button"
                    aria-label={`Enable ${name} theme`}
                    aria-pressed={theme === name}
                    {...tooltipProps(`Enable ${name} theme`)}
                    className={cn('fi-theme-switcher-btn', theme === name && 'fi-active')}
                    onClick={() => {
                        setTheme(name);
                        applyTheme(name);
                        close();
                    }}
                >
                    <Icon name={icon} />
                </button>
            ))}
        </div>
    );
}

/** Signing out is a form that posts, as Filament's menu has it. */
function SignOut({ action }: { action: Action }) {
    return (
        <div className="fi-dropdown-list">
            <form action={action.url ?? ''} method="post">
                <input type="hidden" name="_token" value={csrfToken()} readOnly />
                <button type="submit" className="fi-dropdown-list-item">
                    {action.icon && <Icon name={action.icon} />}
                    <span className="fi-dropdown-list-item-label">{action.label}</span>
                </button>
            </form>
        </div>
    );
}

export function UserMenu({ user }: { user: NonNullable<Shell['user']> }) {
    const [closes, setCloses] = useState(0);
    const signOut = user.menu?.find((action) => action.name === 'logout');
    const links = user.menu?.filter((action) => action !== signOut) ?? [];

    return (
        <Dropdown
            key={closes}
            className="fi-user-menu"
            placement="bottom-end"
            closeOnClick={false}
            trigger={(toggle) => (
                <button type="button" aria-label="User menu" className="fi-user-menu-trigger" onClick={toggle}>
                    {user.avatar && (
                        <img
                            alt={`Avatar of ${user.name}`}
                            src={user.avatar}
                            className="fi-avatar fi-circular fi-size-md fi-user-avatar"
                            loading="lazy"
                        />
                    )}
                </button>
            )}
        >
            {links.length > 0 && (
                <div className="fi-dropdown-list">
                    {/* The menu is outside any screen: its items are links, not actions of one. */}
                    {links.map((action, index) => (
                        <DropdownItem
                            key={`${action.name}:${index}`}
                            className="fi-ac-grouped-action"
                            label={action.label}
                            icon={action.icon}
                            url={action.url}
                            newTab={action.newTab}
                        />
                    ))}
                </div>
            )}
            <div className="fi-dropdown-list">
                <ThemeSwitcher close={() => setCloses(closes + 1)} />
            </div>
            {signOut && <SignOut action={signOut} />}
        </Dropdown>
    );
}
