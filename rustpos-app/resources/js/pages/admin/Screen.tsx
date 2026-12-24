/** Every admin page: the panel's shell around one screen. */
import { Head, router } from '@inertiajs/react';
import { useEffect, useMemo } from 'react';
import { createHost } from '../../admin/host';
import { Layout } from '../../admin/panel/Layout';
import { LOGO_STYLE } from '../../admin/panel/Logo';
import { runPanelScripts } from '../../admin/runtime/alpine';
import { HostContext } from '../../admin/runtime/host';
import { ScreenView } from '../../admin/Screen';
import { PanelStyles } from '../../admin/styles';
import type { ScreenData, Shell } from '../../admin/types';
import { setPalettesFromCss } from '../../admin/ui/colors';
import { setNavigator } from '../../admin/ui/link';

interface Props {
    panel: Shell;
    screen: ScreenData;
}

export default function AdminScreen({ panel, screen }: Props) {
    const host = useMemo(() => createHost(panel.url), [panel.url]);
    // Before anything is drawn: the colour classes depend on the panel's palettes.
    useMemo(() => panel.css && setPalettesFromCss(panel.css), [panel.css]);
    const view = screen.view;
    const heading = view?.type === 'page' ? view.heading : null;

    useEffect(() => {
        void runPanelScripts(panel.scripts ?? []);
    }, [panel.scripts]);
    useEffect(() => {
        setNavigator(panel.spa ? (url) => router.visit(url) : null, panel.url);
    }, [panel.spa, panel.url]);

    return (
        <HostContext.Provider value={host}>
            <Head title={heading ? `${heading} - ${panel.brand.name}` : panel.brand.name} />
            <PanelStyles
                css={`
                    ${panel.css ?? ''}${LOGO_STYLE}
                `}
                favicon={panel.brand.favicon}
                head={panel.head}
            />
            <Layout shell={panel}>
                {/* Another screen is another state: nothing of the last one stays. */}
                <ScreenView key={screen.checksum} data={screen} unsavedAlerts={panel.unsavedChangesAlerts} />
            </Layout>
        </HostContext.Provider>
    );
}
