/** Filament's choice of shades for a color, by the contrast of the panel's own palette. */

import { palettes } from '../generated/palettes';

type Palette = Record<number, string>;

let registered: Record<string, Palette> = { ...palettes };
const cache = new Map<string, string>();

export function setPalettes(next: Record<string, Palette>): void {
    registered = { ...palettes, ...next };
    cache.clear();
}

/** Reads `--primary-500: …` from the panel's CSS. */
export function setPalettesFromCss(css: string): void {
    const found: Record<string, Palette> = {};
    for (const [, name, shade, value] of css.matchAll(/--([a-z][\w-]*?)-(\d{2,3})\s*:\s*([^;}]+)/g)) {
        (found[name] ??= {})[Number(shade)] = value.trim();
    }
    setPalettes(found);
}

function rgb(color: string): [number, number, number] {
    if (color.startsWith('#')) {
        return [1, 3, 5].map((at) => parseInt(color.slice(at, at + 2), 16)) as [number, number, number];
    }
    const numbers = (color.match(/-?[\d.]+/g) ?? []).map(Number);
    if (!color.startsWith('oklch(')) return [numbers[0], numbers[1], numbers[2]];
    const [lightness, chroma, hue = 0] = numbers;
    const a = chroma * Math.cos((hue * Math.PI) / 180);
    const b = chroma * Math.sin((hue * Math.PI) / 180);
    const long = (lightness + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const medium = (lightness - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const short = (lightness - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const srgb = (value: number) =>
        Math.round((value <= 0.0031308 ? 12.92 * value : 1.055 * value ** (1 / 2.4) - 0.055) * 255);

    return [
        srgb(4.0767416621 * long - 3.3077115913 * medium + 0.2309699292 * short),
        srgb(-1.2684380046 * long + 2.6097574011 * medium - 0.3413193965 * short),
        srgb(-0.0041960863 * long - 0.7034186147 * medium + 1.707614701 * short),
    ];
}

function luminance(color: string): number {
    const [r, g, b] = rgb(color).map((channel) => Math.max(channel, 0) / 255);
    return 0.2126 * r ** 2.2 + 0.7152 * g ** 2.2 + 0.0722 * b ** 2.2;
}

function contrast(first: string, second: string): number {
    const [a, b] = [luminance(first), luminance(second)];
    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

const TEXT = 4.5;
const NON_TEXT = 3;
const WHITE = 'oklch(1 0 0)';

interface Find {
    min?: number;
    maxShade?: number;
    minShade?: number;
    darkest?: boolean;
}

function findShade(palette: Palette, surface: string, find: Find): number | null {
    const shades = Object.keys(palette)
        .map(Number)
        .sort((a, b) => (find.darkest ? b - a : a - b));
    return (
        shades.find(
            (shade) =>
                (find.maxShade === undefined || shade <= find.maxShade) &&
                (find.minShade === undefined || shade >= find.minShade) &&
                contrast(surface, palette[shade]) >= (find.min ?? TEXT),
        ) ?? null
    );
}

type Map_ = Record<string, number>;

function buttonMap(palette: Palette): Map_ {
    const shades = Object.keys(palette)
        .map(Number)
        .sort((a, b) => a - b);
    let dark = shades.slice(1);
    const textFor: Map_ = {};
    let fifty = true;
    for (const background of shades) {
        let found = false;
        for (const shade of dark) {
            if (shade >= 800 && contrast(palette[background], palette[shade]) >= TEXT) {
                textFor[background] = shade;
                found = true;
                break;
            }
            dark = dark.filter((other) => other !== shade);
        }
        if (found) continue;
        if (fifty && palette[50]) {
            if (contrast(palette[background], palette[50]) >= TEXT) {
                textFor[background] = 50;
                continue;
            }
            fifty = false;
        }
        textFor[background] = 0;
    }
    const light = (shade: number) => {
        const text = textFor[shade] ?? 0;
        if (text === 0) return true;
        return rgbLightness(palette[text] ?? WHITE);
    };
    const pick = (candidates: [number, number, number?][]): [number, number] => {
        for (const [bg, hover, alternate] of candidates) {
            if (!light(bg)) continue;
            if (light(hover)) return [bg, hover];
            if (alternate !== undefined && light(alternate)) return [bg, alternate];
        }
        const [bg, hover, alternate] = candidates[candidates.length - 1];
        return [bg, light(bg) === light(hover) ? hover : (alternate ?? hover)];
    };
    const [bg, hover] = pick([
        [600, 500],
        [400, 300, 500],
    ]);
    const [darkBg, darkHover] = pick([[600, 500, 700]]);

    return {
        bg,
        'hover:bg': hover,
        'dark:bg': darkBg,
        'dark:hover:bg': darkHover,
        text: textFor[bg] ?? 0,
        'hover:text': textFor[hover] ?? 0,
        'dark:text': textFor[darkBg] ?? 0,
        'dark:hover:text': textFor[darkHover] ?? 0,
    };
}

/** `Color::isLight()`: the OKLCH lightness, or the perceived brightness. */
function rgbLightness(color: string): boolean {
    if (color.startsWith('oklch(')) return Number(/oklch\(\s*([\d.]+)/.exec(color)?.[1] ?? 0) > 0.5;
    const [r, g, b] = rgb(color);
    return Math.sqrt(0.299 * r * r + 0.587 * g * g + 0.114 * b * b) > 127.5;
}

export type ColorComponent =
    | 'button'
    | 'outlinedButton'
    | 'iconButton'
    | 'link'
    | 'badge'
    | 'dropdownItem'
    | 'dropdownHeader'
    | 'toggle'
    | 'text'
    | 'entryText'
    | 'iconColumn'
    | 'statDescription'
    | 'plain';

function colorMap(component: ColorComponent, palette: Palette, gray: Palette): Map_ {
    const slot = (surface: string, fallback: number, find: Find = {}) => findShade(palette, surface, find) ?? fallback;

    switch (component) {
        case 'button':
            return buttonMap(palette);
        case 'outlinedButton':
            return {
                text: slot(gray[50], 900),
                'dark:text': slot(gray[700], 200, { maxShade: 500, darkest: true }),
            };
        case 'iconButton': {
            const light = findShade(palette, gray[50], { min: NON_TEXT });
            const dark = findShade(palette, gray[700], { min: NON_TEXT, maxShade: 500, darkest: true });
            return {
                text: light === null ? 900 : light > 500 ? light : light + 100,
                'hover:text': light === null ? 800 : light > 500 ? light + 100 : light,
                'dark:text': dark ?? 200,
                'dark:hover:text': dark === null ? 100 : dark - 100,
            };
        }
        case 'link':
            return { text: slot(gray[50], 900), 'dark:text': slot(gray[700], 200, { maxShade: 400, darkest: true }) };
        case 'badge':
            return {
                text: slot(palette[50], 900),
                'dark:text': slot(gray[600], 200, { maxShade: 500, darkest: true }),
            };
        case 'dropdownItem':
            return {
                text: slot(WHITE, 950, { minShade: 600 }),
                'hover:text': slot(palette[50], 950, { minShade: 600 }),
                'dark:text': slot(gray[900], 200, { maxShade: 400, darkest: true }),
                'dark:hover:text': slot(palette[950], 100, { maxShade: 400, darkest: true }),
            };
        case 'dropdownHeader':
        case 'statDescription':
            return {
                text: slot(WHITE, 950, { minShade: 600 }),
                'dark:text': slot(gray[900], 200, { maxShade: 400, darkest: true }),
            };
        case 'toggle':
            return {
                bg: slot(gray[50], 900, { min: NON_TEXT }),
                text: slot(WHITE, 900, { min: NON_TEXT }),
                'dark:bg': slot(gray[700], 200, { min: NON_TEXT, darkest: true }),
            };
        case 'text':
            return { text: slot(gray[50], 900), 'dark:text': slot(gray[700], 200, { maxShade: 400, darkest: true }) };
        case 'entryText':
            return { text: slot(WHITE, 900), 'dark:text': slot(gray[800], 200, { maxShade: 600, darkest: true }) };
        case 'iconColumn':
            return {
                text: slot(WHITE, 900, { min: NON_TEXT }),
                'dark:text': slot(gray[800], 200, { min: NON_TEXT, maxShade: 600, darkest: true }),
            };
        case 'plain':
            return {};
    }
}

/** The classes that `FilamentColor::getComponentClasses()` gives. */
export function colorClasses(component: ColorComponent, color: Color): string {
    if (!color) return '';
    // Filament's gray is the components' own look, except for the text of a column or an entry.
    if (color === 'gray' && component !== 'entryText') return '';
    const key = `${component}:${color}`;
    let classes = cache.get(key);
    if (classes === undefined) {
        classes = `fi-color fi-color-${color.replace(/[^\w-]/g, '')}`;
        const palette = registered[color];
        if (palette) {
            for (const [slot, shade] of Object.entries(colorMap(component, palette, registered.gray))) {
                const parts = slot.split(':');
                const kind = parts.pop() as string;
                classes += ` ${[...parts, `fi-${kind}-color-${shade}`].join(':')}`;
            }
        }
        cache.set(key, classes);
    }
    return classes;
}

type Color = string | null | undefined;

/** The server's HTML names a color as `fi-color(button:primary)`, since the palette is here. */
export function withColors(html: string): string {
    return html.replace(/fi-color\((\w+):([\w-]*)\)/g, (_, component: string, color: string) =>
        colorClasses(component as ColorComponent, color),
    );
}
