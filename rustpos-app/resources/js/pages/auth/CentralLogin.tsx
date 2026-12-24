/** Filament's sign-in for Master Control: the password and, for who has one, the authenticator app. */
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { Notifications } from '../../admin/Notifications';
import { LOGO_STYLE } from '../../admin/panel/Logo';
import { bootAlpine } from '../../admin/runtime/alpine';
import { notifications } from '../../admin/runtime/notifications';
import { applyTheme } from '../../admin/runtime/sidebar';
import { PanelStyles } from '../../admin/styles';
import type { Notification } from '../../admin/types';
import { Button, IconButton, Link } from '../../admin/ui/Button';
import { setPalettesFromCss } from '../../admin/ui/colors';
import { Html } from '../../admin/ui/Html';
import { InputWrapper } from '../../admin/ui/layout';
import { OneTimeCode } from '../../admin/ui/OneTimeCode';

interface Props {
    action: string;
    look: {
        brand: { name: string; logo: string };
        css: string;
        head: string;
        hooks: Partial<Record<'formAfter' | 'footer' | 'bodyEnd', string>>;
    };
}

function Field({
    id,
    label,
    required,
    error,
    below,
    children,
}: {
    id: string;
    label: string;
    required?: boolean;
    error?: string;
    below?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="fi-fo-field">
            <div className="fi-fo-field-label-col">
                <div className="fi-fo-field-label-ctn">
                    <label htmlFor={id} className="fi-fo-field-label">
                        <span className="fi-fo-field-label-content">
                            {label}
                            {required && <sup className="fi-fo-field-label-required-mark">*</sup>}
                        </span>
                    </label>
                </div>
            </div>
            <div className="fi-fo-field-content-col">
                {children}
                {below}
                {error && (
                    <p data-validation-error="" className="fi-fo-field-wrp-error-message">
                        {error}
                    </p>
                )}
            </div>
        </div>
    );
}

function PasswordInput({
    id,
    value,
    onChange,
    autoComplete,
    invalid,
    required,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    autoComplete: string;
    invalid: boolean;
    required?: boolean;
}) {
    const [revealed, setRevealed] = useState(false);

    return (
        <InputWrapper
            className="fi-fo-text-input"
            invalid={invalid}
            suffixActions={[
                <IconButton
                    key="reveal"
                    className="fi-ac-icon-btn-action"
                    size="sm"
                    icon={revealed ? 'heroicon-m-eye-slash' : 'heroicon-m-eye'}
                    label={revealed ? 'Hide password' : 'Show password'}
                    onClick={() => setRevealed(!revealed)}
                />,
            ]}
        >
            <input
                id={id}
                type={revealed ? 'text' : 'password'}
                className="fi-input fi-revealable"
                autoComplete={autoComplete}
                required={required}
                value={value}
                onChange={(event) => onChange(event.target.value)}
            />
        </InputWrapper>
    );
}

export default function CentralLogin({ action, look }: Props) {
    const form = useForm({
        email: '',
        password: '',
        remember: false,
        challenge: false,
        code: '',
        use_recovery_code: false,
        recovery_code: '',
    });
    const { data, errors, setData } = form;
    useMemo(() => setPalettesFromCss(look.css), [look.css]);
    useEffect(() => {
        const classes = ['fi-body', 'fi-panel-admin'];
        document.documentElement.classList.add('fi');
        document.body.classList.add(...classes);
        applyTheme();
        void bootAlpine();
        return () => document.body.classList.remove(...classes);
    }, []);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(action, {
            // The second step sends the password again.
            preserveState: true,
            onSuccess: ({ flash }) => {
                if (flash.challenge) setData('challenge', true);
                if (flash.notification) notifications.send(flash.notification as Notification);
            },
            onError: (refused) => {
                if (refused.email || refused.password) setData('challenge', false);
            },
        });
    };
    const heading = data.challenge ? 'Verify your identity' : 'Sign in';

    return (
        <>
            <Head title={`${heading} - ${look.brand.name}`} />
            <PanelStyles css={look.css + LOGO_STYLE} favicon={look.brand.logo} head={look.head} />
            <div className="fi-simple-layout">
                <div className="fi-simple-main-ctn">
                    <main className="fi-simple-main fi-width-lg">
                        <div className="fi-simple-page">
                            <div className="fi-simple-page-content">
                                <header className="fi-simple-header">
                                    <div className="fi-logo-with-name">
                                        <img
                                            alt={`${look.brand.name} logo`}
                                            src={look.brand.logo}
                                            className="fi-logo"
                                            style={{ height: '1.5rem' }}
                                        />
                                        <span className="fi-logo-with-name-text">{look.brand.name}</span>
                                    </div>
                                    <h1 className="fi-simple-header-heading">{heading}</h1>
                                    {data.challenge && (
                                        <p className="fi-simple-header-subheading">
                                            To continue signing in, you need to verify your identity.
                                        </p>
                                    )}
                                </header>
                                <form onSubmit={submit} className="fi-sc-form">
                                    <div className="fi-grid fi-sc fi-sc-has-gap">
                                        {data.challenge ? (
                                            <>
                                                <Field
                                                    id="code"
                                                    label="Enter the 6-digit code from the authenticator app"
                                                    required={!data.use_recovery_code || !data.recovery_code}
                                                    error={errors.code}
                                                    below={
                                                        !data.use_recovery_code && (
                                                            <Link
                                                                className="fi-ac-link-action"
                                                                size="sm"
                                                                color="primary"
                                                                label="Use a recovery code instead"
                                                                onClick={() => setData('use_recovery_code', true)}
                                                            />
                                                        )
                                                    }
                                                >
                                                    <OneTimeCode
                                                        id="code"
                                                        autoFocus
                                                        required={!data.use_recovery_code || !data.recovery_code}
                                                        value={data.code}
                                                        onChange={(value) => setData('code', value)}
                                                    />
                                                </Field>
                                                {data.use_recovery_code && (
                                                    <Field
                                                        id="recovery_code"
                                                        label="Or, enter a recovery code"
                                                        error={errors.recovery_code}
                                                    >
                                                        <PasswordInput
                                                            id="recovery_code"
                                                            autoComplete="one-time-code"
                                                            invalid={Boolean(errors.recovery_code)}
                                                            value={data.recovery_code}
                                                            onChange={(value) => setData('recovery_code', value)}
                                                        />
                                                    </Field>
                                                )}
                                            </>
                                        ) : (
                                            <>
                                                <Field id="email" label="Email address" required error={errors.email}>
                                                    <InputWrapper
                                                        className="fi-fo-text-input"
                                                        invalid={Boolean(errors.email)}
                                                    >
                                                        <input
                                                            id="email"
                                                            type="email"
                                                            className="fi-input"
                                                            autoComplete="on"
                                                            autoFocus
                                                            required
                                                            value={data.email}
                                                            onChange={(event) => setData('email', event.target.value)}
                                                        />
                                                    </InputWrapper>
                                                </Field>
                                                <Field id="password" label="Password" required error={errors.password}>
                                                    <PasswordInput
                                                        id="password"
                                                        autoComplete="current-password"
                                                        invalid={Boolean(errors.password)}
                                                        required
                                                        value={data.password}
                                                        onChange={(value) => setData('password', value)}
                                                    />
                                                </Field>
                                                <div className="fi-fo-field">
                                                    <label className="fi-fo-field-label">
                                                        <input
                                                            type="checkbox"
                                                            className="fi-checkbox-input fi-valid"
                                                            checked={data.remember}
                                                            onChange={(event) =>
                                                                setData('remember', event.target.checked)
                                                            }
                                                        />
                                                        <span className="fi-fo-field-label-content">Remember me</span>
                                                    </label>
                                                </div>
                                            </>
                                        )}
                                    </div>
                                    <div className="fi-ac fi-width-full">
                                        <Button
                                            type="submit"
                                            color="primary"
                                            label={data.challenge ? 'Confirm sign in' : 'Sign in'}
                                            loading={form.processing}
                                            disabled={form.processing}
                                            className="fi-ac-btn-action"
                                        />
                                    </div>
                                </form>
                                {!data.challenge && look.hooks.formAfter && <Html html={look.hooks.formAfter} />}
                            </div>
                        </div>
                    </main>
                </div>
                {look.hooks.footer && <Html html={look.hooks.footer} />}
            </div>
            <Notifications />
            {look.hooks.bodyEnd && <Html html={look.hooks.bodyEnd} />}
        </>
    );
}
