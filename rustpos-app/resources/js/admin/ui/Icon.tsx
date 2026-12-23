import type { CSSProperties } from 'react';
import { icons } from '../generated/icons';
import { cn } from './cn';

interface IconProps {
    name: string;
    size?: string;
    className?: string;
    style?: CSSProperties;
    /** Attributes for Alpine. */
    extra?: Record<string, string>;
}

const camel = (name: string) => name.replace(/-(\w)/g, (_, letter: string) => letter.toUpperCase());

/** `generate_icon_html()`: a heroicon by its Blade name, or an image by its URL. */
export function Icon({ name, size = 'md', className, style, extra }: IconProps) {
    const classes = cn('fi-icon', `fi-size-${size}`, className);
    if (name.includes('/')) return <img className={classes} src={name} style={style} alt="" {...extra} />;

    const found = icons[name.replace(/^heroicon-/, '')];
    if (!found) return <span className={classes} style={style} data-missing-icon={name} {...extra} />;

    const attributes = Object.fromEntries(
        Object.entries(found[0]).map(([key, value]) => [
            key.startsWith('data-') || key.startsWith('aria-') ? key : camel(key),
            value,
        ]),
    );

    return (
        <svg
            className={classes}
            style={style}
            {...attributes}
            {...extra}
            dangerouslySetInnerHTML={{ __html: found[1] }}
        />
    );
}

/** Shown while its request runs: `wire:loading`. */
export function LoadingIndicator({ loading, size = 'md' }: { loading: boolean; size?: string }) {
    return (
        <svg
            fill="none"
            viewBox="0 0 24 24"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
            className={cn('fi-icon', 'fi-loading-indicator', `fi-size-${size}`)}
            data-hidden={loading ? undefined : ''}
        >
            <path
                clipRule="evenodd"
                d="M12 19C15.866 19 19 15.866 19 12C19 8.13401 15.866 5 12 5C8.13401 5 5 8.13401 5 12C5 15.866 8.13401 19 12 19ZM12 22C17.5228 22 22 17.5228 22 12C22 6.47715 17.5228 2 12 2C6.47715 2 2 6.47715 2 12C2 17.5228 6.47715 22 12 22Z"
                fillRule="evenodd"
                fill="currentColor"
                opacity="0.2"
            />
            <path d="M2 12C2 6.47715 6.47715 2 12 2V5C8.13401 5 5 8.13401 5 12H2Z" fill="currentColor" />
        </svg>
    );
}
