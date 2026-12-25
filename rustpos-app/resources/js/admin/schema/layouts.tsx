/** Layout components: sections, grids, tabs, callouts, texts and what's embedded. */
import { type ComponentType, useState } from 'react';
import { ActionView, Actions } from '../actions';
import { ScreenView } from '../Screen';
import { TableView } from '../table/Table';
import type { ComponentNode, Kind } from '../types';
import { Badge } from '../ui/Button';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { Html } from '../ui/Html';
import { Icon } from '../ui/Icon';
import { grid, Section } from '../ui/layout';
import { Cells, Component, Inline, Schema, useHiddenJs } from './Schema';

type Layout = ComponentType<{ node: ComponentNode }>;

function SectionComponent({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const content = grid(props.columns);
    const header = node.actions?.header;
    const footer = node.actions?.footer;

    return (
        <div className="fi-sc-section">
            <Section
                heading={props.heading}
                description={props.description}
                icon={props.icon}
                iconColor={props.iconColor}
                collapsible={props.collapsible}
                collapsed={props.collapsed}
                compact={props.compact}
                secondary={props.secondary}
                afterHeader={header && <Inline actions={header} />}
                footer={footer && <Inline align="start" actions={footer} />}
                contentClassName={content.className}
                contentStyle={content.style}
            >
                <Cells nodes={node.children} />
            </Section>
        </div>
    );
}

function GridComponent({ node }: { node: ComponentNode }) {
    return (
        <div {...(node.props?.extraAttributes as object)}>
            <Schema nodes={node.children} columns={node.props?.columns} />
        </div>
    );
}

function Fieldset({ node }: { node: ComponentNode }) {
    const { columns, contained, extraAttributes, hiddenLabel, label } = node.props ?? {};

    return (
        <fieldset
            {...(extraAttributes as object)}
            className={cn(
                'fi-fieldset fi-sc-fieldset',
                hiddenLabel && 'fi-fieldset-label-hidden',
                contained === false && 'fi-fieldset-not-contained',
            )}
        >
            {label && <legend>{label}</legend>}
            <Schema nodes={node.children} columns={columns} />
        </fieldset>
    );
}

function Flex({ node }: { node: ComponentNode }) {
    const { alignment, dense, extraAttributes, from, verticalAlignment } = node.props ?? {};

    return (
        <div
            {...(extraAttributes as object)}
            className={cn(
                'fi-sc-flex',
                dense && 'fi-dense',
                `fi-from-${from ?? 'default'}`,
                verticalAlignment && `fi-vertical-align-${verticalAlignment}`,
                alignment && `fi-align-${alignment}`,
            )}
        >
            {node.children?.map((child) => (
                <FlexItem key={child.key} node={child} />
            ))}
        </div>
    );
}

function FlexItem({ node }: { node: ComponentNode }) {
    const hidden = useHiddenJs(node);

    return (
        <div className={cn(node.props?.grow !== false && 'fi-growable', hidden && 'fi-hidden')}>
            <Component node={node} />
        </div>
    );
}

function Tabs({ node }: { node: ComponentNode }) {
    const tabs = node.children ?? [];
    const [chosen, setActive] = useState(tabs[0]?.key);
    const active = tabs.some((tab) => tab.key === chosen) ? chosen : tabs[0]?.key;

    return (
        <div className="fi-contained fi-sc-tabs">
            <nav className="fi-contained fi-tabs" aria-label={node.props?.label ?? 'Tabs'} role="tablist">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        type="button"
                        role="tab"
                        aria-selected={tab.key === active}
                        className={cn('fi-tabs-item', tab.key === active && 'fi-active')}
                        onClick={() => setActive(tab.key)}
                    >
                        {tab.props?.icon && <Icon name={tab.props.icon} />}
                        <span className="fi-tabs-item-label">{tab.props?.label ?? tab.label}</span>
                        {tab.props?.badge !== undefined && (
                            <Badge size="sm" color={tab.props.badgeColor ?? 'primary'}>
                                {String(tab.props.badge)}
                            </Badge>
                        )}
                    </button>
                ))}
            </nav>
            {tabs.map((tab) => (
                <div key={tab.key} className={cn('fi-sc-tabs-tab', tab.key === active && 'fi-active')} role="tabpanel">
                    <Schema nodes={tab.children} columns={tab.props?.columns} />
                </div>
            ))}
        </div>
    );
}

const STATUS_ICONS: Record<string, string> = {
    success: 'heroicon-o-check-circle',
    warning: 'heroicon-o-exclamation-circle',
    danger: 'heroicon-o-x-circle',
    info: 'heroicon-o-information-circle',
};

function Callout({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const color = props.color ?? props.status;
    const icon = props.icon ?? (props.status ? STATUS_ICONS[props.status] : undefined);
    const footer = node.actions?.footer;

    return (
        <div className={cn('fi-callout fi-sc-callout', colorClasses('plain', color))}>
            {icon && (
                <Icon
                    name={icon}
                    size="lg"
                    className={cn('fi-callout-icon', colorClasses('plain', props.iconColor ?? color))}
                />
            )}
            <div className="fi-callout-main">
                <div className="fi-callout-text">
                    {props.heading && (
                        <h4 className="fi-callout-heading">
                            {props.status && (
                                <span className="fi-sr-only">
                                    {props.status[0].toUpperCase() + props.status.slice(1)}:
                                </span>
                            )}
                            {props.heading}
                        </h4>
                    )}
                    {props.description && <p className="fi-callout-description">{props.description}</p>}
                </div>
                {footer && <Actions actions={footer} className="fi-callout-footer" />}
            </div>
        </div>
    );
}

function TextComponent({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    if (props.badge) {
        return (
            <span
                className={cn(
                    'fi-badge fi-sc-text',
                    `fi-size-${props.size ?? 'md'}`,
                    colorClasses('badge', props.color),
                )}
            >
                <span className="fi-badge-label-ctn">
                    <span className="fi-badge-label">{props.content}</span>
                </span>
            </span>
        );
    }
    return (
        <span
            className={cn(
                'fi-sc-text',
                props.size && `fi-size-${props.size}`,
                props.weight && `fi-font-${props.weight}`,
                props.fontFamily && `fi-font-${props.fontFamily}`,
                colorClasses('text', props.color),
            )}
        >
            {node.html !== undefined ? <Html as="span" html={node.html} /> : props.content}
        </span>
    );
}

function ActionsComponent({ node }: { node: ComponentNode }) {
    const align = node.props?.alignment;
    return (
        <div className="fi-sc-actions">
            <Actions actions={node.actions?.items ?? []} className={align && `fi-align-${align}`} />
        </div>
    );
}

function FormComponent({ node }: { node: ComponentNode }) {
    return (
        <form className="fi-sc-form" onSubmit={(event) => event.preventDefault()}>
            <Schema nodes={node.children} columns={node.props?.columns} />
            {node.actions?.footer && (
                <div className="fi-sc-actions">
                    {node.actions.footer.map((action) => (
                        <ActionView key={action.name} action={action} />
                    ))}
                </div>
            )}
        </form>
    );
}

export const layouts: Partial<Record<Kind, Layout>> = {
    Actions: ActionsComponent,
    Callout,
    Fieldset,
    Flex,
    Form: FormComponent,
    Grid: GridComponent,
    Group: GridComponent,
    Section: SectionComponent,
    Tabs,
    Tab: GridComponent,
    Text: TextComponent,
    View: ({ node }) => <Html html={node.html ?? ''} />,
    EmbeddedTable: ({ node }) => (node.table ? <TableView table={node.table} /> : null),
    Embedded: ({ node }) => (node.screen ? <ScreenView data={node.screen} /> : null),
};
