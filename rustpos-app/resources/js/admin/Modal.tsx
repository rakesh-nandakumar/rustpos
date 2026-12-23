/** Filament's modal, and the modals that a screen's actions have open. */
import { type ReactNode, useEffect, useRef } from 'react';
import { ActionView } from './actions';
import { useLoading, useStore } from './runtime/context';
import { ContainerPath } from './schema/context';
import { Schema } from './schema/Schema';
import type { Modal as ModalNode } from './types';
import { Button, IconButton } from './ui/Button';
import { cn } from './ui/cn';
import { colorClasses } from './ui/colors';
import { Html } from './ui/Html';
import { Icon, LoadingIndicator } from './ui/Icon';

interface ShellProps {
    modal: ModalNode;
    children?: ReactNode;
    footer?: ReactNode;
    onClose: () => void;
    onSubmit?: () => void;
    topmost: boolean;
}

export function ModalShell({ modal, children, footer, onClose, onSubmit, topmost }: ShellProps) {
    const root = useRef<HTMLDivElement>(null);
    const slideOver = Boolean(modal.slideOver);
    const alignment = modal.alignment ?? (modal.icon ? 'center' : 'start');
    const clickAway = modal.closeByClickingAway !== false;
    const hasContent = Boolean(modal.contentHtml || modal.form?.length || children);

    useEffect(() => {
        const element = root.current;
        if (!element) return;
        const before = document.activeElement as HTMLElement | null;
        element.classList.add('fi-modal-open');
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const first = element.querySelector<HTMLElement>(
            '.fi-modal-content input:not([type=hidden]), .fi-modal-content select, .fi-modal-content textarea, .fi-modal-footer-actions button',
        );
        (first ?? element).focus();
        return () => {
            document.body.style.overflow = overflow;
            before?.focus?.();
        };
    }, []);

    useEffect(() => {
        if (!topmost) return;
        const escape = (event: KeyboardEvent) => event.key === 'Escape' && !event.defaultPrevented && onClose();
        const trap = (event: KeyboardEvent) => {
            if (event.key !== 'Tab' || !root.current) return;
            const items = [
                ...root.current.querySelectorAll<HTMLElement>(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex="0"]',
                ),
            ].filter((item) => item.offsetParent !== null && item.tabIndex >= 0);
            if (!items.length) return;
            const edge = event.shiftKey ? items[0] : items[items.length - 1];
            if (document.activeElement === edge || !root.current.contains(document.activeElement)) {
                event.preventDefault();
                (event.shiftKey ? items[items.length - 1] : items[0]).focus();
            }
        };
        window.addEventListener('keydown', escape);
        window.addEventListener('keydown', trap);
        return () => {
            window.removeEventListener('keydown', escape);
            window.removeEventListener('keydown', trap);
        };
    }, [topmost, onClose]);

    return (
        <div
            ref={root}
            role={modal.icon && !hasContent ? 'alertdialog' : 'dialog'}
            aria-modal="true"
            aria-label={modal.heading}
            tabIndex={-1}
            className={cn(
                'fi-modal fi-absolute-positioning-context',
                slideOver &&
                    'fi-modal-slide-over fi-modal-slide-over-from-end fi-modal-has-sticky-header fi-modal-has-sticky-footer',
            )}
        >
            <div aria-hidden="true" className="fi-modal-close-overlay" />
            <div
                className={cn('fi-modal-window-ctn', clickAway && 'fi-clickable')}
                onMouseDown={(event) => clickAway && event.target === event.currentTarget && onClose()}
            >
                <form
                    className={cn(
                        'fi-modal-window fi-modal-window-has-close-btn',
                        hasContent && 'fi-modal-window-has-content',
                        Boolean(footer) && 'fi-modal-window-has-footer',
                        modal.icon && 'fi-modal-window-has-icon',
                        `fi-align-${alignment}`,
                        `fi-width-${modal.width ?? '4xl'}`,
                    )}
                    onSubmit={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        onSubmit?.();
                    }}
                    noValidate={false}
                >
                    {(modal.heading || modal.description || modal.icon) && (
                        <div className="fi-modal-header">
                            <IconButton
                                className="fi-modal-close-btn"
                                icon="heroicon-o-x-mark"
                                iconSize="lg"
                                label="Close"
                                color="gray"
                                onClick={onClose}
                                attributes={{ tabIndex: -1 }}
                            />
                            {modal.icon && (
                                <div className="fi-modal-icon-ctn">
                                    <div
                                        className={cn(
                                            'fi-modal-icon-bg',
                                            colorClasses('plain', modal.iconColor ?? 'primary'),
                                        )}
                                    >
                                        <Icon name={modal.icon} size="lg" />
                                    </div>
                                </div>
                            )}
                            <div>
                                {modal.heading && <h2 className="fi-modal-heading">{modal.heading}</h2>}
                                {modal.description && <p className="fi-modal-description">{modal.description}</p>}
                            </div>
                        </div>
                    )}
                    {hasContent && (
                        <div className="fi-modal-content">
                            {modal.contentHtml && <Html html={modal.contentHtml} />}
                            {children}
                        </div>
                    )}
                    {footer && (
                        <div className={cn('fi-modal-footer', `fi-align-${alignment}`)}>
                            <div className="fi-modal-footer-actions">{footer}</div>
                        </div>
                    )}
                </form>
            </div>
        </div>
    );
}

function ActionModal({ modal, index, topmost }: { modal: ModalNode; index: number; topmost: boolean }) {
    const store = useStore();
    const running = useLoading('callMountedAction');
    const close = () => void store.call('unmountAction', [false]);
    const submit = modal.submit;
    const submitButton = submit && (
        <button
            key="submit"
            type="submit"
            disabled={running}
            className={cn(
                'fi-ac-btn-action fi-btn fi-size-md',
                colorClasses('button', submit.color ?? 'primary'),
                running && 'fi-processing',
            )}
        >
            <LoadingIndicator loading={running} />
            {/* Filament has a second one, for uploads in progress. */}
            <LoadingIndicator loading={false} />
            <span data-hidden={running ? '' : undefined}>{submit.label}</span>
            <span data-hidden={running ? undefined : ''}>Processing...</span>
        </button>
    );
    const cancel = modal.cancel && (
        <Button key="cancel" className="fi-ac-btn-action" color="gray" label={modal.cancel.label} onClick={close} />
    );
    // A confirmation puts Cancel first; a form, the action.
    const buttons =
        modal.alignment === 'center' || (!modal.alignment && modal.icon)
            ? [cancel, submitButton]
            : [submitButton, cancel];
    const extra = modal.footerActions?.map((action, at) => <ActionView key={`${action.name}:${at}`} action={action} />);
    const footer = submit || modal.cancel || extra?.length ? [...buttons, ...(extra ?? [])] : undefined;

    return (
        <ModalShell
            modal={modal}
            topmost={topmost}
            onClose={close}
            onSubmit={() => void store.call('callMountedAction', [{}])}
            footer={footer}
        >
            {modal.form?.length ? (
                <ContainerPath.Provider value={`mountedActions.${index}.data`}>
                    <Schema nodes={modal.form} columns={modal.columns} />
                </ContainerPath.Provider>
            ) : null}
        </ModalShell>
    );
}

export function Modals({ modals }: { modals: ModalNode[] | undefined }) {
    return (
        <div style={{ height: 0 }}>
            {modals?.map((modal, index) => (
                <ActionModal
                    key={`${index}:${modal.name}`}
                    modal={modal}
                    index={index}
                    topmost={index === modals.length - 1}
                />
            ))}
        </div>
    );
}
