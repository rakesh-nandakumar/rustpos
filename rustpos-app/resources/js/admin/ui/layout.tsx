/** Grids, sections and input wrappers, which many screens share. */
import { type CSSProperties, type HTMLAttributes, type ReactNode, useState } from 'react';
import type { Breakpoint, Color, Columns } from '../types';
import { IconButton } from './Button';
import { cn } from './cn';
import { colorClasses } from './colors';
import { Icon, LoadingIndicator } from './Icon';

const BREAKPOINTS: Breakpoint[] = ['default', 'sm', 'md', 'lg', 'xl', '2xl'];

/** `->columns()`: a number is the count from `lg`, with one column below. */
export function grid(
    columns: Columns | undefined,
    gap = true,
    down = false,
): { className: string; style: CSSProperties } {
    const at = typeof columns === 'object' ? columns : { lg: columns ?? 1 };
    const classes: string[] = [];
    const style: Record<string, string> = {};
    for (const breakpoint of BREAKPOINTS) {
        const count = breakpoint === 'default' ? (at.default ?? 1) : at[breakpoint];
        if (count === undefined || (breakpoint !== 'default' && count === 1)) continue;
        // Items that run down the columns take the count itself.
        style[`--cols-${breakpoint}`] = down ? String(count) : `repeat(${count}, minmax(0, 1fr))`;
        if (breakpoint !== 'default') classes.push(`${breakpoint}:fi-grid-cols`);
    }
    return { className: cn('fi-grid', ...classes, gap && 'fi-sc fi-sc-has-gap') as string, style };
}

const span = (value: number | 'full' | 'hidden') =>
    value === 'full' ? '1 / -1' : value === 'hidden' ? 'span hidden / span hidden' : `span ${value} / span ${value}`;

/** `->columnSpan()` and `->columnStart()` of one cell of a grid. */
export function gridColumn(columnSpan?: Columns | 'full', columnStart?: Columns) {
    const spans: Partial<Record<Breakpoint, number | 'full' | 'hidden'>> =
        typeof columnSpan === 'object' ? columnSpan : columnSpan === 'full' ? { default: 'full' } : { lg: columnSpan };
    const starts = typeof columnStart === 'object' ? columnStart : { lg: columnStart };
    const classes = ['fi-grid-col'];
    const style: Record<string, string> = { '--col-span-default': span(spans.default ?? 1) };
    for (const breakpoint of BREAKPOINTS) {
        const value = spans[breakpoint];
        if (breakpoint !== 'default' && value !== undefined) {
            style[`--col-span-${breakpoint}`] = span(value);
            classes.push(`${breakpoint}:fi-grid-col-span`);
        }
        const start = starts[breakpoint];
        if (start !== undefined) {
            style[`--col-start-${breakpoint}`] = String(start);
            classes.push(breakpoint === 'default' ? 'fi-grid-col-start' : `${breakpoint}:fi-grid-col-start`);
        }
    }
    return { className: classes.join(' '), style: style as CSSProperties };
}

/** A widget's cell, which has no span below the breakpoint it names. */
export function widgetColumn(columnSpan: Columns | 'full') {
    const place = gridColumn(columnSpan === 'full' ? { lg: 'full' } : columnSpan);
    const style = { ...place.style } as Record<string, string>;
    if (typeof columnSpan !== 'object' || columnSpan.default === undefined) {
        delete style['--col-span-default'];
    }
    return { className: place.className, style: style as CSSProperties };
}

export interface InputWrapperProps {
    className?: string;
    disabled?: boolean;
    invalid?: boolean;
    prefix?: ReactNode;
    prefixIcon?: string | null;
    prefixIconColor?: Color;
    prefixActions?: ReactNode[];
    suffix?: ReactNode;
    suffixIcon?: string | null;
    suffixIconColor?: Color;
    suffixActions?: ReactNode[];
    inlinePrefix?: boolean;
    inlineSuffix?: boolean;
    contentClassName?: string;
    /** Set where a request runs on change: the prefix then holds a loading indicator. */
    loading?: boolean;
    children: ReactNode;
    attributes?: HTMLAttributes<HTMLDivElement>;
}

function Affix({
    side,
    label,
    icon,
    color,
    actions,
    inline,
    loading,
}: {
    loading?: boolean;
    side: 'prefix' | 'suffix';
    label?: ReactNode;
    icon?: string | null;
    color?: Color;
    actions?: ReactNode[];
    inline?: boolean;
}) {
    const hasLabel = label !== undefined && label !== null && label !== '';
    const hasActions = (actions?.length ?? 0) > 0;
    const has = hasLabel || Boolean(icon) || hasActions;
    if (!has && loading === undefined) return null;
    const actionList = hasActions && <div className="fi-input-wrp-actions">{actions}</div>;
    const iconElement = icon && <Icon name={icon} className={cn(colorClasses('plain', color))} />;
    const labelElement = hasLabel && <span className="fi-input-wrp-label">{label}</span>;

    return (
        <div
            className={cn(`fi-input-wrp-${side}`, {
                // Filament marks only the prefix.
                [`fi-input-wrp-${side}-has-content`]: side === 'prefix' && has,
                'fi-inline': inline,
                [`fi-input-wrp-${side}-has-label`]: hasLabel,
            })}
        >
            {side === 'prefix' ? actionList : labelElement}
            {iconElement}
            {loading !== undefined && <LoadingIndicator loading={loading} />}
            {side === 'prefix' ? labelElement : actionList}
        </div>
    );
}

export function InputWrapper(props: InputWrapperProps) {
    return (
        <div
            {...props.attributes}
            className={cn(props.className, 'fi-input-wrp', {
                'fi-disabled': props.disabled,
                'fi-invalid': props.invalid,
            })}
        >
            <Affix
                side="prefix"
                loading={props.loading}
                label={props.prefix}
                icon={props.prefixIcon}
                color={props.prefixIconColor}
                actions={props.prefixActions}
                inline={props.inlinePrefix}
            />
            <div
                className={cn('fi-input-wrp-content-ctn', props.contentClassName, {
                    'fi-input-wrp-content-ctn-ps':
                        props.loading !== undefined && props.inlinePrefix && !props.prefix && !props.prefixIcon,
                })}
            >
                {props.children}
            </div>
            <Affix
                side="suffix"
                label={props.suffix}
                icon={props.suffixIcon}
                color={props.suffixIconColor}
                actions={props.suffixActions}
                inline={props.inlineSuffix}
            />
        </div>
    );
}

export interface SectionProps {
    heading?: ReactNode;
    description?: ReactNode;
    icon?: string | null;
    iconColor?: Color;
    afterHeader?: ReactNode;
    footer?: ReactNode;
    collapsible?: boolean;
    collapsed?: boolean;
    compact?: boolean;
    secondary?: boolean;
    contained?: boolean;
    contentClassName?: string;
    contentStyle?: CSSProperties;
    children: ReactNode;
}

export function Section(props: SectionProps) {
    const collapsible = props.collapsible || props.collapsed;
    const [collapsed, setCollapsed] = useState(props.collapsed ?? false);
    const hasHeader = Boolean(props.heading || props.description || props.icon || props.afterHeader);

    return (
        <section
            className={cn('fi-section', {
                'fi-section-not-contained': props.contained === false,
                'fi-section-has-header': hasHeader,
                'fi-secondary': props.secondary,
                'fi-compact': props.compact,
                'fi-collapsible': collapsible,
                'fi-collapsed': collapsed,
            })}
        >
            {hasHeader && (
                <header
                    className="fi-section-header"
                    onClick={collapsible ? () => setCollapsed((on) => !on) : undefined}
                >
                    {props.icon && (
                        <Icon name={props.icon} size="lg" className={cn(colorClasses('plain', props.iconColor))} />
                    )}
                    {(props.heading || props.description) && (
                        <div className="fi-section-header-text-ctn">
                            {props.heading && <h2 className="fi-section-header-heading">{props.heading}</h2>}
                            {props.description && <p className="fi-section-header-description">{props.description}</p>}
                        </div>
                    )}
                    {props.afterHeader && (
                        <div className="fi-section-header-after-ctn" onClick={(event) => event.stopPropagation()}>
                            {props.afterHeader}
                        </div>
                    )}
                    {collapsible && (
                        <IconButton
                            className="fi-section-collapse-btn"
                            icon="heroicon-m-chevron-up"
                            label={collapsed ? 'Expand section' : 'Collapse section'}
                            color="gray"
                            onClick={(event) => {
                                event.stopPropagation();
                                setCollapsed((on) => !on);
                            }}
                            attributes={{ title: undefined }}
                        />
                    )}
                </header>
            )}
            <div className="fi-section-content-ctn">
                <div className={cn(props.contentClassName, 'fi-section-content')} style={props.contentStyle}>
                    {props.children}
                </div>
                {props.footer && <footer className="fi-section-footer">{props.footer}</footer>}
            </div>
        </section>
    );
}
