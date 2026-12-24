/** Filament's simple page with the tenant panel's sign-in form: `App\Filament\Pages\Auth\Login`. */
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useMemo, type FormEvent, type ReactNode } from 'react';
import { PanelStyles } from '../../admin/styles';
import { Button } from '../../admin/ui/Button';
import { setPalettesFromCss } from '../../admin/ui/colors';

interface Props {
    action: string;
    look: {
        brand: { name: string; logo: string | null };
        heading: string | null;
        subheading: string | null;
        css: string;
        head: string;
    };
}

/** The `<style>` of the app's own login view, and the space between the fields. */
const LOGIN_STYLE = `
.fi-simple-page .fi-simple-header { display: flex; flex-direction: column; align-items: center; text-align: center; }
.fi-simple-page .fi-simple-header .fi-logo { height: 4.5rem; width: auto; margin-bottom: 0.75rem; }
.fi-simple-page .fi-simple-header-heading { font-size: 1.25rem; }
.fi-simple-page form { display: grid; gap: 1.5rem; }
`;

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <div className="fi-fo-field">
            <div className="fi-fo-field-label-col">
                <div className="fi-fo-field-label-ctn">
                    <label className="fi-fo-field-label">
                        <span className="fi-fo-field-label-content">
                            {label}
                            <sup className="fi-fo-field-label-required-mark">*</sup>
                        </span>
                    </label>
                </div>
            </div>
            <div className="fi-fo-field-content-col">
                <div className="fi-input-wrp">
                    <div className="fi-input-wrp-content-ctn">{children}</div>
                </div>
                {error && (
                    <p data-validation-error="" className="fi-fo-field-wrp-error-message">
                        {error}
                    </p>
                )}
            </div>
        </div>
    );
}

export default function Login({ action, look }: Props) {
    const form = useForm({ email: '', password: '', remember: false });
    useMemo(() => setPalettesFromCss(look.css), [look.css]);
    useEffect(() => {
        const classes = ['fi-body', 'fi-panel-app'];
        document.documentElement.classList.add('fi');
        document.body.classList.add(...classes);
        return () => document.body.classList.remove(...classes);
    }, []);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(action, { onFinish: () => form.reset('password') });
    };
    const heading = look.heading ?? 'Sign in';

    return (
        <>
            <Head title={`${heading} - ${look.brand.name}`} />
            <PanelStyles css={look.css + LOGIN_STYLE} head={look.head} />
            <div className="fi-simple-layout">
                <div className="fi-simple-main-ctn">
                    <main className="fi-simple-main fi-width-lg">
                        <div className="fi-simple-page">
                            <div className="fi-simple-page-content">
                                <header className="fi-simple-header">
                                    {look.brand.logo && (
                                        <img
                                            src={look.brand.logo}
                                            alt={`${look.brand.name} logo`}
                                            className="fi-logo"
                                        />
                                    )}
                                    <h1 className="fi-simple-header-heading">{heading}</h1>
                                    <p className="fi-simple-header-subheading">
                                        {look.subheading ?? look.brand.name}
                                    </p>
                                </header>
                                <form onSubmit={submit}>
                                    <Field label="Email address" error={form.errors.email}>
                                        <input
                                            type="email"
                                            className="fi-input"
                                            aria-label="Email address"
                                            autoComplete="username"
                                            autoFocus
                                            required
                                            value={form.data.email}
                                            onChange={(event) => form.setData('email', event.target.value)}
                                        />
                                    </Field>
                                    <Field label="Password" error={form.errors.password}>
                                        <input
                                            type="password"
                                            className="fi-input"
                                            aria-label="Password"
                                            autoComplete="new-password"
                                            required
                                            value={form.data.password}
                                            onChange={(event) => form.setData('password', event.target.value)}
                                        />
                                    </Field>
                                    <label className="fi-fo-field-label">
                                        <input
                                            type="checkbox"
                                            className="fi-checkbox-input fi-valid"
                                            checked={form.data.remember}
                                            onChange={(event) => form.setData('remember', event.target.checked)}
                                        />
                                        <span className="fi-fo-field-label-content">Remember me</span>
                                    </label>
                                    <Button
                                        type="submit"
                                        color="primary"
                                        label="Sign in"
                                        disabled={form.processing}
                                        className="fi-width-full"
                                    />
                                </form>
                            </div>
                        </div>
                    </main>
                </div>
            </div>
        </>
    );
}
