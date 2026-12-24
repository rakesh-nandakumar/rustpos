// Copies what the admin kit needs from point-filament: `node migration/tools/copy-assets.mjs`.
// Safe to run again. The PHP app is only read.
import { copyFileSync, cpSync, existsSync, mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const app = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const php = join(app, '..', 'point-filament');
const copied = [];
const note = (from, to) => copied.push(`${relative(php, from).replaceAll('\\', '/')} -> ${relative(app, to).replaceAll('\\', '/')}`);

function copy(from, to) {
    if (!existsSync(from)) return;
    mkdirSync(dirname(to), { recursive: true });
    if (statSync(from).isDirectory()) cpSync(from, to, { recursive: true });
    else copyFileSync(from, to);
    note(from, to);
}

function write(to, text, about) {
    mkdirSync(dirname(to), { recursive: true });
    writeFileSync(to, text);
    copied.push(`${about} -> ${relative(app, to).replaceAll('\\', '/')}`);
}

function* files(folder, extension) {
    if (!existsSync(folder)) return;
    for (const entry of readdirSync(folder, { withFileTypes: true })) {
        const path = join(folder, entry.name);
        if (entry.isDirectory()) yield* files(path, extension);
        else if (entry.name.endsWith(extension)) yield path;
    }
}

// The compiled theme, by its name in Vite's manifest.
const manifest = JSON.parse(readFileSync(join(php, 'public/build/manifest.json'), 'utf8'));
copy(join(php, 'public/build', manifest['resources/css/filament/app/theme.css'].file), join(app, 'public/vendor/admin/theme.css'));
copy(join(php, 'public/css/filament'), join(app, 'public/css/filament'));
copy(join(php, 'public/js/filament'), join(app, 'public/js/filament'));
copy(join(php, 'public/fonts/filament'), join(app, 'public/fonts/filament'));
copy(join(php, 'public/images'), join(app, 'public/images'));
// Alpine as the PHP app runs it: the copy inside Livewire, with the same plugins. Livewire is never started.
const livewire = readFileSync(join(php, 'vendor/livewire/livewire/dist/livewire.esm.js'), 'utf8');
// What `Livewire.start()` hands to `Alpine.plugin()`, in its order, without the two that belong to its own
// page changes.
const plugins = [...livewire.matchAll(/^ {2}import_alpinejs\d+\.default\.plugin\(([\w.]+)\);$/gm)]
    .map((match) => match[1])
    .filter((name) => !['history', 'navigate_default'].includes(name));
if (!plugins.includes('import_morph.default')) throw new Error("Livewire's list of Alpine plugins has moved");
write(
    join(app, 'public/vendor/admin/alpine.js'),
    `${livewire}\nexport const plugins = [${plugins.join(', ')}];\n`,
    'vendor/livewire/livewire/dist/livewire.esm.js and the list of its plugins',
);
// The live previews on Master Control's business form.
copy(join(php, 'resources/js/preview-bridge.js'), join(app, 'public/js/app/preview-bridge.js'));
copy(join(php, 'resources/css/filament/central/tenant-preview.css'), join(app, 'public/css/app/tenant-preview.css'));

// The heroicons that the PHP app and Filament name.
const vendor = join(php, 'vendor/filament');
const cases = new Map(
    [...readFileSync(join(vendor, 'support/src/Icons/Heroicon.php'), 'utf8').matchAll(/case (\w+) = '([\w-]+)';/g)].map(
        (match) => [match[1], match[2]],
    ),
);
const names = new Set();
// The menu's icons are bare names, drawn through `Heroicon::tryFrom()` by the permission picker.
const known = new Set(cases.values());
for (const file of files(join(php, 'database/seeders/Menu'), '.php')) {
    for (const match of readFileSync(file, 'utf8').matchAll(/'icon' => '([a-z0-9-]+)'/g)) {
        if (known.has(match[1])) for (const size of ['s', 'm', 'c']) names.add(`${size}-${match[1]}`);
    }
}
const sources = [join(php, 'app'), join(php, 'resources/views'), join(php, 'config')];
for (const folder of readdirSync(vendor)) sources.push(join(vendor, folder, 'src'), join(vendor, folder, 'resources/views'));
for (const source of sources) {
    for (const file of files(source, '.php')) {
        if (file.endsWith('Heroicon.php')) continue;
        const text = readFileSync(file, 'utf8');
        for (const match of text.matchAll(/heroicon-([osmc]-[a-z0-9-]+)/g)) names.add(match[1]);
        for (const match of text.matchAll(/Heroicon::(\w+)/g)) {
            const value = cases.get(match[1]);
            if (value === undefined) continue;
            if (value.startsWith('o-')) names.add(value);
            else for (const size of ['s', 'm', 'c']) names.add(`${size}-${value}`);
        }
    }
}
const svgs = join(php, 'vendor/blade-ui-kit/blade-heroicons/resources/svg');
const icons = {};
for (const name of [...names].sort()) {
    const file = join(svgs, `${name}.svg`);
    if (!existsSync(file)) continue;
    const svg = readFileSync(file, 'utf8');
    const [, attributes, body] = /<svg([^>]*)>([\s\S]*)<\/svg>/.exec(svg);
    icons[name] = [
        Object.fromEntries([...attributes.matchAll(/([\w-]+)="([^"]*)"/g)].map((match) => [match[1], match[2]])),
        body.replace(/\s*\n\s*/g, ''),
    ];
}
write(
    join(app, 'resources/js/admin/generated/icons.ts'),
    `// Written by migration/tools/copy-assets.mjs.\nexport const icons: Record<string, [Record<string, string>, string]> = ${JSON.stringify(icons)};\n`,
    `vendor/blade-ui-kit/blade-heroicons/resources/svg (${Object.keys(icons).length} icons)`,
);
// The views on the server draw the same icons.
write(join(app, 'crates/views/src/icons.json'), `${JSON.stringify(icons)}\n`, 'the same icons');

// Filament's own palettes, used when the panel's CSS doesn't give one.
const color = readFileSync(join(vendor, 'support/src/Colors/Color.php'), 'utf8');
const palette = (name) => {
    const [, body] = new RegExp(`const ${name} = \\[([\\s\\S]*?)\\];`).exec(color);
    return Object.fromEntries([...body.matchAll(/(\d+) => '([^']+)'/g)].map((match) => [match[1], match[2]]));
};
const defaults = { danger: 'Red', gray: 'Zinc', info: 'Blue', primary: 'Amber', success: 'Green', warning: 'Amber' };
write(
    join(app, 'resources/js/admin/generated/palettes.ts'),
    `// Written by migration/tools/copy-assets.mjs.\nexport const palettes: Record<string, Record<number, string>> = ${JSON.stringify(
        Object.fromEntries(Object.entries(defaults).map(([key, name]) => [key, palette(name)])),
    )};\n`,
    'vendor/filament/support/src/Colors/Color.php',
);

console.log(copied.join('\n'));
