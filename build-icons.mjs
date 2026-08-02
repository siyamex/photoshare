/**
 * Extracts the icons this app uses from lucide-static into two committed
 * artifacts:
 *
 *   resources/icons/lucide.php  — name => inner SVG, for server-rendered views
 *   resources/js/icons.js       — the same map, for DOM built in JavaScript
 *
 * Committing the output means node_modules is a BUILD dependency only; the
 * running app never touches it. Re-run with `npm run build:icons` after adding
 * a name to ICONS below.
 */

import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const iconDir = resolve(here, 'node_modules/lucide-static/icons');

/** Every icon the app references, grouped by where it is used. */
const ICONS = [
    // brand / chrome
    'camera', 'sun', 'moon', 'monitor', 'log-out', 'settings', 'shield',
    'search', 'x', 'check', 'chevron-left', 'chevron-right', 'arrow-left',
    'plus', 'minus', 'upload', 'download', 'refresh-cw', 'info',

    // navigation
    'image', 'images', 'folder', 'folder-open', 'heart', 'video', 'link',
    'map-pin', 'trash-2', 'star',

    // actions
    'share-2', 'copy', 'pencil', 'eye', 'eye-off', 'lock', 'unlock',
    'play', 'pause', 'more-horizontal', 'external-link', 'rotate-ccw',

    // layout switcher
    'layout-grid', 'grid-3x3', 'square', 'rows-3', 'list',

    // state / feedback
    'loader-circle', 'circle-alert', 'circle-check', 'triangle-alert',
    'cloud-upload', 'file-image', 'clock',

    // admin
    'users', 'user', 'user-plus', 'user-x', 'hard-drive', 'activity',
    'database', 'mail', 'key', 'server', 'chart-column', 'file-text',
];

const entries = [];

for (const name of ICONS) {
    let raw;

    try {
        raw = readFileSync(resolve(iconDir, `${name}.svg`), 'utf8');
    } catch {
        console.error(`  MISSING icon: ${name}`);
        process.exitCode = 1;
        continue;
    }

    // Keep only the drawing commands; the wrapper <svg> is emitted by the
    // helper so callers control size, colour and accessibility.
    const inner = raw
        .replace(/<svg[^>]*>/, '')
        .replace(/<\/svg>\s*$/, '')
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/\s+/g, ' ')
        .trim();

    if (!inner) {
        console.error(`  EMPTY icon: ${name}`);
        process.exitCode = 1;
        continue;
    }

    entries.push([name, inner]);
}

// ---- PHP map -------------------------------------------------------------
const php = `<?php

declare(strict_types=1);

/**
 * Lucide icon paths (https://lucide.dev — ISC licensed).
 *
 * GENERATED FILE — do not edit by hand.
 * Run \`npm run build:icons\` after changing the ICONS list in build-icons.mjs.
 */

return [
${entries.map(([name, inner]) => `    '${name}' => '${inner.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}',`).join('\n')}
];
`;

mkdirSync(resolve(here, 'resources/icons'), { recursive: true });
writeFileSync(resolve(here, 'resources/icons/lucide.php'), php, 'utf8');

// ---- JS map --------------------------------------------------------------
const js = `/**
 * Lucide icon paths (https://lucide.dev — ISC licensed).
 *
 * GENERATED FILE — do not edit by hand.
 * Run \`npm run build:icons\` after changing the ICONS list in build-icons.mjs.
 */

const PATHS = {
${entries.map(([name, inner]) => `    '${name}': ${JSON.stringify(inner)},`).join('\n')}
};

/**
 * Inline SVG markup for an icon.
 *
 * @param {string} name  a key from PATHS
 * @param {string} className  classes for the <svg> element
 */
export function icon(name, className = 'h-4 w-4') {
    const inner = PATHS[name];

    if (!inner) return '';

    return \`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
        stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
        class="\${className}" aria-hidden="true">\${inner}</svg>\`;
}

export default PATHS;
`;

writeFileSync(resolve(here, 'resources/js/icons.js'), js, 'utf8');

console.log(`  wrote ${entries.length} icons -> resources/icons/lucide.php + resources/js/icons.js`);
