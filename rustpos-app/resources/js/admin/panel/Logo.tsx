/** The PHP app's `logo.blade.php`: the image with the name beside it. */
import type { Shell } from '../types';
import { followLink } from '../ui/link';

/** The `<style>` of the app's own logo view. */
export const LOGO_STYLE = `
.fi-logo-with-name { display: inline-flex; align-items: center; gap: 0.625rem; min-width: 0; }
.fi-logo-with-name-text { font-size: 0.9375rem; font-weight: 600; line-height: 1.25; color: var(--sidebar-foreground, inherit); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 14rem; }
.fi-simple-header .fi-logo-with-name { flex-direction: column; gap: 0.5rem; }
.fi-simple-header .fi-logo-with-name-text { font-size: 1.125rem; font-weight: 700; max-width: 100%; }
.fi-topbar .fi-logo-with-name-text { font-size: 1.25rem; font-weight: 700; }
@media (max-width: 30rem) { .fi-topbar .fi-logo-with-name-text { display: none; } }
`;

export function Logo({ brand, url }: { brand: Shell['brand']; url: string }) {
    return (
        <a href={url} onClick={(event) => followLink(event, url)}>
            {brand.logo ? (
                <div className="fi-logo-with-name">
                    <img
                        alt={`${brand.name} logo`}
                        src={brand.logo}
                        className="fi-logo"
                        style={{ height: brand.logoHeight ?? '1.5rem' }}
                    />
                    <span className="fi-logo-with-name-text">{brand.name}</span>
                </div>
            ) : (
                <div className="fi-logo">{brand.name}</div>
            )}
        </a>
    );
}
