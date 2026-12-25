/** Infolist entries, and the placeholder that looks like one. */
import type { ReactNode } from 'react';
import type { ComponentNode } from '../types';
import { CellContent } from '../ui/cell';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { Html } from '../ui/Html';
import { Icon } from '../ui/Icon';
import { followLink } from '../ui/link';
import { grid } from '../ui/layout';
import { ContainerPath } from './context';
import { HelperText } from './FieldWrapper';
import { Inline, Schema } from './Schema';

function EntryWrapper({ node, children }: { node: ComponentNode; children: ReactNode }) {
    const props = node.props ?? {};
    const url = node.cell?.url ?? props.url;
    const newTab = node.cell?.newTab ?? props.openUrlInNewTab;
    const hint = props.hint || props.hintIcon || node.actions?.hint;
    const label = node.label && (
        <div className={cn('fi-in-entry-label', props.hiddenLabel && 'fi-sr-only')} role="term">
            {node.label}
        </div>
    );

    return (
        <div className={cn('fi-in-entry', props.inlineLabel && 'fi-in-entry-has-inline-label')}>
            {props.hiddenLabel ? (
                label
            ) : (
                <div className="fi-in-entry-label-col">
                    <div className="fi-in-entry-label-ctn">
                        {label}
                        {hint && (
                            <Inline actions={node.actions?.hint}>
                                {[
                                    props.hint && (
                                        <span className={cn('fi-sc-text', colorClasses('text', props.hintColor))}>
                                            {props.hint}
                                        </span>
                                    ),
                                    props.hintIcon && (
                                        <Icon
                                            name={props.hintIcon}
                                            className={cn('fi-sc-icon', colorClasses('plain', props.hintColor))}
                                        />
                                    ),
                                ]}
                            </Inline>
                        )}
                    </div>
                </div>
            )}
            <div className="fi-in-entry-content-col">
                <div className="fi-in-entry-content-ctn" role="definition">
                    {url ? (
                        <a
                            className="fi-in-entry-content"
                            href={url}
                            target={newTab ? '_blank' : undefined}
                            onClick={(event) => followLink(event, url, newTab)}
                        >
                            {children}
                        </a>
                    ) : (
                        <div className="fi-in-entry-content">{children}</div>
                    )}
                </div>
                {props.helperText && <HelperText text={props.helperText} />}
            </div>
        </div>
    );
}

export function ViewHtml({ html }: { html: string }) {
    return <Html html={html} />;
}

export function Placeholder({ node }: { node: ComponentNode }) {
    const html = node.html ?? node.cell?.html;
    const content = node.props?.content;
    return (
        <EntryWrapper node={node}>
            {node.cell && !html ? (
                <CellContent cell={node.cell} prefix="fi-in" />
            ) : html ? (
                <Html html={html} className="fi-in-text fi-in-text-item fi-size-sm fi-wrapped" />
            ) : (
                <div className="fi-in-text fi-in-text-item fi-size-sm fi-wrapped">{content}</div>
            )}
        </EntryWrapper>
    );
}

function KeyValue({ node }: { node: ComponentNode }) {
    const pairs = Array.isArray(node.pairs) ? node.pairs : Object.entries(node.pairs ?? {});
    return (
        <table className="fi-in-key-value">
            <thead>
                <tr>
                    <th scope="col">Key</th>
                    <th scope="col">Value</th>
                </tr>
            </thead>
            <tbody>
                {pairs.map(([key, value]) => (
                    <tr key={key}>
                        <th scope="row">{key}</th>
                        <td>{value}</td>
                    </tr>
                ))}
                {pairs.length === 0 && (
                    <tr>
                        <td colSpan={2} className="fi-in-placeholder">
                            {node.props?.placeholder ?? 'No entries'}
                        </td>
                    </tr>
                )}
            </tbody>
        </table>
    );
}

function Repeatable({ node }: { node: ComponentNode }) {
    const rows = node.rows ?? [];
    const layout = grid({ default: 1 }, false);
    const columns = typeof node.props?.columns === 'number' ? node.props.columns : undefined;
    if (rows.length === 0) {
        return (
            <div className="fi-in-text">
                <p className="fi-in-placeholder">{node.props?.placeholder}</p>
            </div>
        );
    }
    return (
        <ul className={cn('fi-in-repeatable fi-contained', layout.className)} style={layout.style}>
            {rows.map((row) => (
                <li key={row.key} className="fi-in-repeatable-item">
                    <ContainerPath.Provider value={row.path}>
                        <Schema nodes={row.children} columns={columns} />
                    </ContainerPath.Provider>
                </li>
            ))}
        </ul>
    );
}

export function Entry({ node }: { node: ComponentNode }) {
    // An entry's own view takes the place of all of it, its label too.
    if (node.html !== undefined) return <Html html={node.html} />;
    return (
        <EntryWrapper node={node}>
            {node.type === 'KeyValueEntry' ? (
                <KeyValue node={node} />
            ) : node.type === 'RepeatableEntry' ? (
                <Repeatable node={node} />
            ) : node.cell ? (
                <CellContent cell={node.cell} prefix="fi-in" />
            ) : null}
        </EntryWrapper>
    );
}
