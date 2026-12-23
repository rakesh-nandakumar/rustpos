/** What a table's cell and an infolist's entry show: `toEmbeddedHtml()` of the columns. */
import type { MouseEvent, ReactNode } from 'react';
import type { Cell, CellItem } from '../types';
import { tooltipProps } from './Button';
import { cn } from './cn';
import { colorClasses } from './colors';
import { Html } from './Html';
import { Icon } from './Icon';

type Prefix = 'fi-ta' | 'fi-in';

const ICON_SIZES: Record<string, string> = { md: 'md', lg: 'md' };

function copy(event: MouseEvent, value: string) {
    event.preventDefault();
    event.stopPropagation();
    void navigator.clipboard?.writeText(value);
}

function TextValue({ cell, item, prefix }: { cell: Cell; item: CellItem; prefix: Prefix }) {
    const icon = item.icon && (
        <Icon
            name={item.icon}
            size={ICON_SIZES[cell.size ?? ''] ?? 'sm'}
            className={colorClasses('plain', item.iconColor)}
        />
    );
    const value = item.html ? (
        <Html as="span" html={item.html} className={`${prefix}-html`} />
    ) : (
        `${cell.prefix ?? ''}${item.text ?? ''}${cell.suffix ?? ''}`
    );
    const content = (
        <>
            {icon}
            {cell.url && prefix === 'fi-ta' && cell.items && cell.items.length > 1 ? (
                <a href={cell.url}>{value}</a>
            ) : (
                value
            )}
        </>
    );
    if (!cell.badge && !item.copy && !cell.tooltip) return content;
    const copyable = item.copy !== null && item.copy !== undefined;

    return (
        <span
            {...tooltipProps(cell.tooltip)}
            onClick={copyable ? (event) => copy(event, item.copy as string) : undefined}
            className={cn(
                { 'fi-copyable': copyable, 'fi-badge': cell.badge },
                cell.badge && `fi-size-${cell.size ?? 'sm'}`,
                cell.badge && colorClasses('badge', item.color ?? 'primary'),
            )}
        >
            {content}
        </span>
    );
}

const itemClasses = (cell: Cell, item: CellItem, prefix: Prefix) =>
    cn(
        `${prefix}-text-item`,
        cell.font && `fi-font-${cell.font}`,
        !cell.badge &&
            [`fi-size-${cell.size ?? 'sm'}`, cell.weight && `fi-font-${cell.weight}`].filter(Boolean).join(' '),
        !cell.badge && colorClasses('entryText', item.color),
    );

const alignment = (cell: Cell) => cell.alignment && cell.alignment !== 'start' && `fi-align-${cell.alignment}`;

const lineClamp = (cell: Cell) =>
    cell.lineClamp ? ({ '--line-clamp': cell.lineClamp } as Record<string, number>) : undefined;

function TextCell({ cell, prefix }: { cell: Cell; prefix: Prefix }) {
    const items = cell.items ?? [];
    const root = cn(`${prefix}-text`, alignment(cell));
    if (items.length === 0) {
        return (
            <div {...(cell.attributes as object)} className={root}>
                {cell.placeholder && <p className={`${prefix}-placeholder`}>{cell.placeholder}</p>}
            </div>
        );
    }
    const many = items.length > 1;
    const list = many && (cell.listWithLineBreaks || cell.bulleted || cell.badge);
    // Several plain values read as one, separated by commas.
    const shown = many && !list ? [{ ...items[0], text: items.map((item) => item.text ?? '').join(', ') }] : items;
    const shell = cn(root, {
        [`${prefix}-text-has-badges`]: cell.badge,
        'fi-wrapped': cell.wrap,
        'fi-bulleted': list && cell.bulleted,
        [`${prefix}-text-has-line-breaks`]: list && (cell.listWithLineBreaks || cell.bulleted),
    });
    const described = Boolean(cell.description || cell.descriptionAbove);
    const value = (item: CellItem) => <TextValue cell={cell} item={item} prefix={prefix} />;

    if (!list && !described && !cell.lineClamp) {
        return (
            <div {...(cell.attributes as object)} className={cn(shell, itemClasses(cell, shown[0], prefix))}>
                {value(shown[0])}
            </div>
        );
    }
    const listItems = shown.map((item, index) => (
        <li key={index} className={itemClasses(cell, item, prefix)} style={lineClamp(cell)}>
            {value(item)}
        </li>
    ));
    if (described) {
        return (
            <div {...(cell.attributes as object)} className={cn(shell, `${prefix}-text-has-descriptions`)}>
                {cell.descriptionAbove && <p className={`${prefix}-text-description`}>{cell.descriptionAbove}</p>}
                {list ? (
                    <ul>{listItems}</ul>
                ) : (
                    <p className={itemClasses(cell, shown[0], prefix)} style={lineClamp(cell)}>
                        {value(shown[0])}
                    </p>
                )}
                {cell.description && <p className={`${prefix}-text-description`}>{cell.description}</p>}
            </div>
        );
    }
    if (!list) {
        return (
            <div
                {...(cell.attributes as object)}
                className={cn(shell, itemClasses(cell, shown[0], prefix))}
                style={lineClamp(cell)}
            >
                {value(shown[0])}
            </div>
        );
    }
    return (
        <ul {...(cell.attributes as object)} className={shell}>
            {listItems}
        </ul>
    );
}

/** What a screen reader hears for a yes-or-no icon. */
const iconText = (item: CellItem) =>
    item.text ?? (item.icon?.includes('check') ? 'Yes' : item.icon?.includes('x-') ? 'No' : null);

function IconCell({ cell, prefix }: { cell: Cell; prefix: Prefix }) {
    const items = cell.items ?? [];
    return (
        <div className={cn(`${prefix}-icon`, alignment(cell), cell.wrap && 'fi-wrapped')}>
            {items.length === 0 && cell.placeholder && <p className={`${prefix}-placeholder`}>{cell.placeholder}</p>}
            {items.map((item, index) => (
                <ItemParts key={index} item={item} size={cell.size ?? 'lg'} />
            ))}
        </div>
    );
}

function ItemParts({ item, size }: { item: CellItem; size: string }): ReactNode {
    const color = item.color ?? item.iconColor;
    return (
        <>
            {item.icon && <Icon name={item.icon} size={size} className={colorClasses('iconColumn', color)} />}
            {iconText(item) && <span className="fi-sr-only">{iconText(item)}</span>}
        </>
    );
}

function ImageCell({ cell, prefix }: { cell: Cell; prefix: Prefix }) {
    const items = cell.items ?? [];
    return (
        <div className={cn(`${prefix}-image`, alignment(cell))}>
            {items.length === 0 && cell.placeholder && <p className={`${prefix}-placeholder`}>{cell.placeholder}</p>}
            {items.map((item, index) => (
                <img key={index} src={item.text ?? ''} alt="" style={{ height: '2.5rem' }} />
            ))}
        </div>
    );
}

function ColorCell({ cell, prefix }: { cell: Cell; prefix: Prefix }) {
    return (
        <div className={cn(`${prefix}-color`, alignment(cell))}>
            {(cell.items ?? []).map((item, index) => (
                <div
                    key={index}
                    className={`${prefix}-color-item`}
                    style={{ backgroundColor: item.text ?? undefined }}
                />
            ))}
        </div>
    );
}

/** A column or an entry that only shows: text, icons, images, colors or a view. */
export function CellContent({ cell, prefix }: { cell: Cell; prefix: Prefix }) {
    if (cell.html !== null && cell.html !== undefined) return <Html html={cell.html} />;
    if (cell.type.startsWith('Icon')) return <IconCell cell={cell} prefix={prefix} />;
    if (cell.type.startsWith('Image')) return <ImageCell cell={cell} prefix={prefix} />;
    if (cell.type.startsWith('Color')) return <ColorCell cell={cell} prefix={prefix} />;
    return <TextCell cell={cell} prefix={prefix} />;
}
