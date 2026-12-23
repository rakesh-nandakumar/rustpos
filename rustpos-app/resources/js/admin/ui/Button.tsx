/** `filament/support`'s button, icon button, link and badge views. */
import type { AnchorHTMLAttributes, ButtonHTMLAttributes, MouseEvent, ReactNode } from 'react';
import type { Color } from '../types';
import { cn } from './cn';
import { colorClasses } from './colors';
import { Icon, LoadingIndicator } from './Icon';
import { followLink } from './link';

export type ElementProps = Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'color'> & {
    [key: `data-${string}`]: string | undefined;
    [key: `x-${string}`]: string | undefined;
};

export interface ButtonProps {
    label?: ReactNode;
    color?: Color;
    size?: string;
    icon?: string | null;
    iconAfter?: boolean;
    outlined?: boolean;
    disabled?: boolean;
    tooltip?: string | null;
    badge?: ReactNode;
    badgeColor?: Color;
    url?: string | null;
    newTab?: boolean;
    type?: 'button' | 'submit';
    /** Set when a request runs on click: there's then a loading indicator. */
    loading?: boolean;
    className?: string;
    onClick?: (event: MouseEvent) => void;
    attributes?: ElementProps;
}

export const tooltipProps = (tooltip: string | null | undefined) =>
    tooltip ? { 'x-data': '{}', 'x-tooltip': `{ content: ${JSON.stringify(tooltip)}, theme: $store.theme }` } : {};

interface ElementShape extends Pick<
    ButtonProps,
    'url' | 'newTab' | 'type' | 'disabled' | 'onClick' | 'tooltip' | 'attributes'
> {
    className: string | undefined;
    label?: string;
    title?: string;
    children: ReactNode;
}

function Element({
    url,
    newTab,
    type,
    disabled,
    onClick,
    tooltip,
    attributes,
    className,
    label,
    title,
    children,
}: ElementShape) {
    const shared = {
        ...attributes,
        ...tooltipProps(tooltip),
        className,
        'aria-label': attributes && 'aria-label' in attributes ? undefined : label,
        title,
        'aria-disabled': disabled ? (true as const) : undefined,
    };
    if (url && !disabled) {
        return (
            <a
                {...(shared as AnchorHTMLAttributes<HTMLAnchorElement>)}
                href={url}
                target={newTab ? '_blank' : undefined}
                onClick={(event) => {
                    onClick?.(event);
                    followLink(event, url, newTab);
                }}
            >
                {children}
            </a>
        );
    }
    return (
        <button
            {...shared}
            type={type ?? 'button'}
            disabled={disabled && !tooltip}
            onClick={disabled ? undefined : onClick}
        >
            {children}
        </button>
    );
}

export function Button(props: ButtonProps) {
    const size = props.size ?? 'md';
    const icon = props.icon ? <Icon name={props.icon} size={size === 'xs' || size === 'sm' ? 'sm' : 'md'} /> : null;
    const spinner =
        props.loading === undefined ? null : (
            <LoadingIndicator loading={props.loading} size={size === 'sm' ? 'sm' : 'md'} />
        );

    return (
        <Element
            {...props}
            label={undefined}
            className={cn(
                props.className,
                'fi-btn',
                { 'fi-disabled': props.disabled, 'fi-outlined': props.outlined },
                `fi-size-${size}`,
                colorClasses(props.outlined ? 'outlinedButton' : 'button', props.color),
            )}
        >
            {props.iconAfter ? null : icon}
            {props.iconAfter ? null : spinner}
            {props.label}
            {props.iconAfter ? icon : null}
            {props.iconAfter ? spinner : null}
            {props.badge !== undefined && props.badge !== null && (
                <div className="fi-btn-badge-ctn">
                    <span className={cn(colorClasses('badge', props.badgeColor ?? 'primary'), 'fi-badge fi-size-xs')}>
                        {props.badge}
                    </span>
                </div>
            )}
        </Element>
    );
}

export function IconButton(props: Omit<ButtonProps, 'label'> & { label: string; icon: string; iconSize?: string }) {
    const size = props.size ?? 'md';
    const iconSize = props.iconSize ?? (size === 'xs' ? 'sm' : 'md');

    return (
        <Element
            {...props}
            label={props.label}
            title={props.tooltip || (props.attributes && 'title' in props.attributes) ? undefined : props.label}
            className={cn(
                props.className,
                'fi-icon-btn',
                { 'fi-disabled': props.disabled },
                size && `fi-size-${size}`,
                colorClasses('iconButton', props.color),
            )}
        >
            <Icon name={props.icon} size={iconSize} />
            {props.loading !== undefined && <LoadingIndicator loading={props.loading} size={iconSize} />}
            {props.badge !== undefined && props.badge !== null && (
                <div className="fi-icon-btn-badge-ctn">
                    <span className={cn(colorClasses('badge', props.badgeColor ?? 'primary'), 'fi-badge fi-size-xs')}>
                        {props.badge}
                    </span>
                </div>
            )}
        </Element>
    );
}

export function Link(props: ButtonProps) {
    const size = props.size ?? 'md';
    const iconSize = size === 'xs' || size === 'sm' ? 'sm' : 'md';
    const icon = props.icon ? <Icon name={props.icon} size={iconSize} /> : null;

    return (
        <Element
            {...props}
            label={undefined}
            className={cn(
                props.className,
                'fi-link',
                { 'fi-disabled': props.disabled },
                `fi-size-${size}`,
                colorClasses('link', props.color),
            )}
        >
            {props.iconAfter ? null : icon}
            {!props.iconAfter && props.loading !== undefined && (
                <LoadingIndicator loading={props.loading} size={iconSize} />
            )}
            <span className="fi-link-label">{props.label}</span>
            {props.iconAfter ? icon : null}
            {props.iconAfter && props.loading !== undefined && (
                <LoadingIndicator loading={props.loading} size={iconSize} />
            )}
            {props.badge !== undefined && props.badge !== null && (
                <div className="fi-link-badge-ctn">
                    <span className={cn(colorClasses('badge', props.badgeColor ?? 'primary'), 'fi-badge fi-size-xs')}>
                        {props.badge}
                    </span>
                </div>
            )}
        </Element>
    );
}

export interface BadgeProps extends Omit<ButtonProps, 'badge' | 'badgeColor' | 'outlined' | 'label'> {
    children: ReactNode;
    onDelete?: () => void;
    deleteLabel?: string;
}

export function Badge(props: BadgeProps) {
    const size = props.size ?? 'md';
    const icon = props.icon ? <Icon name={props.icon} size="sm" /> : null;
    const spinner = props.loading === undefined ? null : <LoadingIndicator loading={props.loading} size="sm" />;
    const className = cn(
        props.className,
        'fi-badge',
        { 'fi-disabled': props.disabled },
        size && `fi-size-${size}`,
        colorClasses('badge', props.color === undefined ? 'primary' : props.color),
    );
    const content = (
        <>
            {props.iconAfter ? null : icon}
            {props.iconAfter ? null : spinner}
            <span className="fi-badge-label-ctn">
                <span className="fi-badge-label">{props.children}</span>
            </span>
            {props.onDelete && (
                <button type="button" className="fi-badge-delete-btn" onClick={props.onDelete}>
                    <Icon name="heroicon-c-x-mark" size="xs" />
                    <LoadingIndicator loading={false} size="xs" />
                    <span className="fi-sr-only">{props.deleteLabel ?? 'Remove'}</span>
                </button>
            )}
            {props.iconAfter && !props.onDelete ? icon : null}
        </>
    );
    if (props.url || props.onClick) {
        return (
            <Element {...props} label={undefined} className={className}>
                {content}
            </Element>
        );
    }
    return (
        <span {...tooltipProps(props.tooltip)} className={className}>
            {content}
        </span>
    );
}
