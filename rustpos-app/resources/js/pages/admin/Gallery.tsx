/** Every component of the kit, drawn from the fixtures that the DOM test proves. */
import { Head } from '@inertiajs/react';
import { useEffect } from 'react';
import { Notifications } from '../../admin/Notifications';
import { bootAlpine } from '../../admin/runtime/alpine';
import { notifications } from '../../admin/runtime/notifications';
import { PanelStyles } from '../../admin/styles';
import { CaseView } from '../../admin/tests/CaseView';
import { cases } from '../../admin/tests/cases';
import palette from '../../admin/tests/fixtures/palette.json';
import { Button } from '../../admin/ui/Button';
import { setPalettes } from '../../admin/ui/colors';

setPalettes(palette as unknown as Parameters<typeof setPalettes>[0]);

const css = `:root { ${Object.entries(palette)
    .flatMap(([name, shades]) => Object.entries(shades).map(([shade, value]) => `--${name}-${shade}: ${value};`))
    .join(' ')} }`;

/** A modal covers the page, and the panel's parts are the page's frame: each is shown on request. */
const covering = new Set(['modal-confirm', 'modal-form']);

export default function Gallery() {
    useEffect(() => {
        void bootAlpine();
        document.documentElement.classList.add('fi');
        document.body.classList.add('fi-body');
    }, []);
    const only = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search).get('only');
    const shown = cases.filter((item) => (only ? item.name === only : !covering.has(item.name)));

    return (
        <>
            <Head title="Component gallery" />
            <PanelStyles css={css} />
            <div style={{ maxWidth: '80rem', margin: '0 auto', padding: '2rem', display: 'grid', gap: '2rem' }}>
                <p>
                    <Button
                        label="Send a notification"
                        onClick={() => notifications.send({ title: 'Saved', status: 'success' })}
                    />{' '}
                    {[...covering].map((name) => (
                        <a key={name} href={`?only=${name}`} style={{ marginInlineStart: '1rem' }}>
                            {name}
                        </a>
                    ))}
                </p>
                {shown.map((item) => (
                    <section key={item.name}>
                        <h2 style={{ fontWeight: 600, marginBottom: '0.5rem' }}>
                            <a href={`?only=${item.name}`}>{item.name}</a>
                        </h2>
                        <CaseView item={item} />
                    </section>
                ))}
            </div>
            <Notifications />
        </>
    );
}
