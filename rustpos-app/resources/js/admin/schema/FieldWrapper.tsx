/** The app's override of Filament's field wrapper view. */
import { type ReactNode, useContext, useState, useSyncExternalStore } from 'react';
import { useErrors, useStore } from '../runtime/context';
import { evaluate } from '../runtime/expressions';
import type { ComponentNode } from '../types';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { Icon } from '../ui/Icon';
import { ContainerPath } from './context';
import { Inline } from './Schema';

export const fieldId = (node: ComponentNode) => node.props?.id ?? node.key;

/** The label, which a field may leave to the browser: `->label(JsContent::make(..))`. */
function useLabel(node: ComponentNode): string | undefined {
    const store = useStore();
    const container = useContext(ContainerPath);
    const { labelJs } = node.props ?? {};
    const label = () => {
        if (!labelJs) return node.label;
        const own = node.path ? node.path.split('.').slice(0, -1).join('.') : container;
        return String(evaluate(labelJs, store, own, node.path) ?? '');
    };

    return useSyncExternalStore(store.subscribe, label, label);
}

export function HelperText({ text }: { text: string }) {
    return <Inline align="none">{[<span className="fi-sc-text">{text}</span>]}</Inline>;
}

export function FieldWrapper({
    node,
    className,
    labelTag = 'label',
    labelPrefix,
    tabIndex,
    children,
}: {
    node: ComponentNode;
    className?: string;
    labelTag?: 'label' | 'div';
    /** The checkbox or toggle that sits inside the label. */
    labelPrefix?: ReactNode;
    tabIndex?: number;
    children?: ReactNode;
}) {
    const props = node.props ?? {};
    const errors = useErrors(node.path);
    const [open, setOpen] = useState(false);
    const [clicked, setClicked] = useState(false);
    const id = fieldId(node);
    const label = useLabel(node);
    const hidden = props.hiddenLabel;
    const Label = labelTag;
    const labelProps = labelTag === 'label' ? { htmlFor: id } : { id: `${id}-label` };
    const helper = props.helperText;
    const hint = props.hint || props.hintIcon || node.actions?.hint;
    const content = Boolean(children) || Boolean(errors?.length) || Boolean(helper);

    return (
        <div
            data-field-wrapper=""
            {...(props.extraFieldWrapperAttributes as object)}
            tabIndex={tabIndex}
            className={cn('fi-fo-field', className, {
                'fi-fo-field-has-inline-label': props.inlineLabel,
                'fi-fo-field-has-helper-text': helper,
            })}
        >
            {label && hidden && (
                <Label {...labelProps} className="fi-fo-field-label fi-sr-only">
                    {label}
                </Label>
            )}
            {((label && !hidden) || props.inlineLabel || labelPrefix || hint) && (
                <div className={cn('fi-fo-field-label-col', props.inlineLabel && 'fi-vertical-align-start')}>
                    <div className={cn('fi-fo-field-label-ctn', helper && 'flex items-center gap-2')}>
                        {((label && !hidden) || labelPrefix) && (
                            <Label
                                {...labelProps}
                                className={cn('fi-fo-field-label', helper && 'flex items-center gap-2')}
                            >
                                {labelPrefix}
                                {label && !hidden && (
                                    <span className="fi-fo-field-label-content">
                                        {label}
                                        {(props.markAsRequired ?? node.required) && !node.disabled && (
                                            <sup className="fi-fo-field-label-required-mark">*</sup>
                                        )}
                                    </span>
                                )}
                                {helper && (
                                    <div
                                        role="button"
                                        tabIndex={0}
                                        aria-label={`${label ?? ''} help`}
                                        aria-expanded={open}
                                        className="shrink-0 p-1 rounded text-gray-400 hover:text-primary-600 dark:hover:text-primary-400 transition-colors cursor-pointer select-none fi-fo-helper-info"
                                        onMouseEnter={() => setOpen(true)}
                                        onMouseLeave={() => !clicked && setOpen(false)}
                                        onClick={(event) => {
                                            event.preventDefault();
                                            event.stopPropagation();
                                            setClicked(!clicked);
                                            setOpen(!clicked);
                                        }}
                                        onKeyDown={(event) => {
                                            if (event.key !== 'Enter' && event.key !== ' ') return;
                                            event.preventDefault();
                                            setClicked(!clicked);
                                            setOpen(!clicked);
                                        }}
                                    >
                                        <Icon name="heroicon-m-information-circle" className="h-4 w-4 shrink-0" />
                                        <span className="fi-sr-only">{open ? 'Hide help' : 'Show help'}</span>
                                    </div>
                                )}
                            </Label>
                        )}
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
            {content && (
                <div className="fi-fo-field-content-col">
                    {children}
                    {helper && (
                        <div
                            className="mt-1.5 text-xs text-gray-500 dark:text-gray-400 leading-relaxed fi-fo-helper-text"
                            data-hidden={open ? undefined : ''}
                        >
                            <HelperText text={helper} />
                        </div>
                    )}
                    {errors?.length ? (
                        <p data-validation-error="" className="fi-fo-field-wrp-error-message">
                            {errors[0]}
                        </p>
                    ) : null}
                </div>
            )}
        </div>
    );
}
