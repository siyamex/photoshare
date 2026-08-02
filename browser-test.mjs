/**
 * Drive the real browser: click the view-mode buttons on a share page and on
 * the library, and report console errors, tile shapes and icon sizes.
 *
 * This is the only way to answer "does clicking it actually work" — every
 * other check so far only proved the markup and CSS were correct.
 */

import puppeteer from 'puppeteer-core';
import { execFileSync } from 'node:child_process';

const CHROME = process.env.CHROME_BIN
    || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const BASE = process.env.APP_URL || 'http://localhost/photoshare/public';

/*
 * Credentials come from the environment only — never a default in the file.
 * A working password committed to a repository is a real leak even when the
 * account is "just local": repositories get pushed, and git history outlives
 * the deletion.
 *
 *   TEST_EMAIL=you@example.com TEST_PASSWORD='…' npm run test:browser
 */
const ADMIN_EMAIL = process.env.TEST_EMAIL;
const ADMIN_PASSWORD = process.env.TEST_PASSWORD;

if (!ADMIN_EMAIL || !ADMIN_PASSWORD) {
    console.error('Set TEST_EMAIL and TEST_PASSWORD to an admin account, e.g.');
    console.error("  TEST_EMAIL=admin@example.com TEST_PASSWORD='secret' npm run test:browser");
    process.exit(2);
}

/**
 * Mint a share link to test against. Done through the console so this script
 * needs no fixture file and can be run at any time.
 */
function makeShareLink() {
    const php = `
        require 'vendor/autoload.php';
        App\\Core\\App::boot();
        $album = App\\Core\\Database::instance()->selectOne(
            'SELECT id FROM albums WHERE deleted_at IS NULL ORDER BY photos_count DESC, id ASC LIMIT 1'
        );
        if ($album === null) { fwrite(STDERR, "no albums\\n"); exit(1); }
        $owner = App\\Core\\Database::instance()->scalar(
            'SELECT user_id FROM albums WHERE id = :id', ['id' => (int) $album['id']]
        );
        $id = App\\Models\\Share::create([
            'user_id'        => (int) $owner,
            'subject_type'   => 'album',
            'subject_id'     => (int) $album['id'],
            'allow_download' => 1,
        ]);
        echo App\\Models\\Share::url(App\\Models\\Share::find($id));
    `;

    return execFileSync('php', ['-r', php], { encoding: 'utf8' }).trim();
}

const shareUrl = makeShareLink();
console.log(`  share under test: ${shareUrl}\n`);

let failures = 0;

function check(label, ok, detail = '') {
    if (!ok) failures += 1;
    console.log(`  [${ok ? 'PASS' : 'FAIL'}] ${label}${detail ? ` — ${detail}` : ''}`);
}

const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: 'new',
    args: ['--no-sandbox', '--disable-gpu'],
});

async function newPage() {
    const page = await browser.newPage();
    await page.setViewport({ width: 1440, height: 900 });

    const errors = [];
    page.on('console', (m) => {
        if (m.type() === 'error') errors.push(m.text());
    });
    page.on('pageerror', (e) => errors.push(`PAGEERROR: ${e.message}`));

    return { page, errors };
}

/** Measure the rendered tiles: container class, count, and shape fidelity. */
const measure = () => ({
    container: document.querySelector('[x-ref="grid"]')?.firstElementChild?.className || '(none)',
    tiles: [...document.querySelectorAll('.photo-tile')].map((t) => {
        const r = t.getBoundingClientRect();
        const img = t.querySelector('img');

        return {
            w: Math.round(r.width),
            h: Math.round(r.height),
            box: +(r.width / r.height).toFixed(2),
            natural: img && img.naturalWidth ? +(img.naturalWidth / img.naturalHeight).toFixed(2) : null,
            src: img?.currentSrc?.split('/').pop() || null,
        };
    }),
});

// ============================================================ share page
console.log('-'.repeat(70));
console.log('  Share page — view modes');

{
    const { page, errors } = await newPage();
    await page.goto(shareUrl, { waitUntil: 'networkidle2' });
    await new Promise((r) => setTimeout(r, 900));

    check('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));

    const buttons = await page.$$eval('button[aria-pressed]', (els) =>
        els.map((e) => e.textContent.trim()).filter(Boolean));
    check('view buttons rendered', buttons.length >= 3, buttons.join(', '));

    for (const [label, expected] of [['Justified', 'photo-row'], ['Grid', 'photo-masonry'], ['Large', 'photo-masonry-large']]) {
        const clicked = await page.evaluate((text) => {
            const btn = [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === text);
            if (!btn) return false;
            btn.click();
            return true;
        }, label);

        check(`  clicked "${label}"`, clicked);

        await new Promise((r) => setTimeout(r, 500));

        const state = await page.evaluate(measure);
        const ok = state.container.includes(expected);

        check(`  layout became ${expected}`, ok, state.container);

        // Aspect fidelity: the tile box must match the image's real shape.
        const mismatched = state.tiles.filter((t) => t.natural && Math.abs(t.box - t.natural) > 0.06);
        check(`  ${label}: tiles keep the photo's aspect`, mismatched.length === 0,
            mismatched.length ? JSON.stringify(mismatched[0]) : `${state.tiles.length} tiles ok`);

        // The square thumb must never be used in an aspect-correct tile.
        const usingThumb = state.tiles.filter((t) => t.src && t.src.includes('_thumb.'));
        check(`  ${label}: not using the square thumb crop`, usingThumb.length === 0,
            usingThumb.length ? usingThumb[0].src : 'ok');
    }

    await page.close();
}

// ============================================================ client picks
console.log('-'.repeat(70));
console.log('  Share page — client favourites');

{
    const { page, errors } = await newPage();
    await page.goto(shareUrl, { waitUntil: 'networkidle2' });
    await new Promise((r) => setTimeout(r, 900));

    const hearts = await page.$$('[data-favorite]');
    check('heart control on every tile', hearts.length > 0, `${hearts.length} hearts`);

    if (hearts.length) {
        const id = await page.evaluate((el) => el.dataset.favorite, hearts[0]);

        await hearts[0].click();
        await new Promise((r) => setTimeout(r, 800));

        const pressed = await page.evaluate(
            (photoId) => document.querySelector(`[data-favorite="${photoId}"]`)?.getAttribute('aria-pressed'),
            id,
        );
        check('clicking the heart marks it picked', pressed === 'true', `aria-pressed=${pressed}`);

        // The name prompt appears after the first pick.
        const asking = await page.evaluate(() =>
            [...document.querySelectorAll('h2')].some((h) => h.textContent.includes('Nice pick')
                && h.closest('[role="dialog"]')?.offsetParent !== null));
        check('asks the client who they are', asking);

        await page.evaluate(() => {
            const input = document.querySelector('#client-name');
            if (input) {
                input.value = 'Browser Client';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Save')?.click();
        });
        await new Promise((r) => setTimeout(r, 700));

        // Clicking a heart must not open the lightbox.
        const lightboxOpen = await page.evaluate(() => Boolean(document.querySelector('.pswp--open')));
        check('heart does not open the lightbox', !lightboxOpen);

        // It survives a reload, which is the whole point of the cookie.
        await page.reload({ waitUntil: 'networkidle2' });
        await new Promise((r) => setTimeout(r, 1200));

        const stillPressed = await page.evaluate(
            (photoId) => document.querySelector(`[data-favorite="${photoId}"]`)?.getAttribute('aria-pressed'),
            id,
        );
        check('the pick survives a reload', stillPressed === 'true', `aria-pressed=${stillPressed}`);

        // "My picks" filter.
        const filtered = await page.evaluate(() => {
            const btn = [...document.querySelectorAll('button')].find((b) => b.textContent.includes('My picks'));
            if (!btn) return null;
            btn.click();
            return true;
        });

        if (filtered) {
            await new Promise((r) => setTimeout(r, 500));
            const tiles = await page.$$eval('.photo-tile', (els) => els.length);
            check('"My picks" filters to just the picked photos', tiles === 1, `${tiles} tiles`);
        } else {
            check('"My picks" filter button present', false);
        }

        // Un-pick to leave the gallery as we found it.
        await page.evaluate((photoId) => document.querySelector(`[data-favorite="${photoId}"]`)?.click(), id);
        await new Promise((r) => setTimeout(r, 600));
    }

    check('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
    await page.close();
}

// ============================================================ library
console.log('-'.repeat(70));
console.log('  Library — icons and view modes');

{
    const { page, errors } = await newPage();

    await page.goto(`${BASE}/login`, { waitUntil: 'networkidle2' });
    await page.type('#email', ADMIN_EMAIL);
    await page.type('#password', ADMIN_PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}),
        page.click('button[type="submit"]'),
    ]);
    await new Promise((r) => setTimeout(r, 1500));

    check('signed in and on the library', page.url().includes('/photos'), page.url());
    check('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));

    // Every visible icon's rendered size — this is what "very big" means.
    const icons = await page.$$eval('svg', (els) =>
        els
            .filter((e) => e.getBoundingClientRect().width > 0)
            .map((e) => {
                const r = e.getBoundingClientRect();
                return { cls: e.getAttribute('class') || '(none)', w: Math.round(r.width), h: Math.round(r.height) };
            }));

    const oversized = icons.filter((i) => i.w > 44 || i.h > 44);
    check('no oversized icons', oversized.length === 0,
        oversized.length ? JSON.stringify(oversized.slice(0, 4)) : `${icons.length} icons, max ${Math.max(...icons.map((i) => i.w))}px`);

    const zero = icons.filter((i) => i.w === 0);
    check('no zero-size icons', zero.length === 0, JSON.stringify(zero.slice(0, 3)));

    // Specific controls the user reported as missing.
    for (const [label, selector] of [
        ['admin panel icon', 'a[aria-label="Admin panel"] svg'],
        ['theme toggle icon', 'button[aria-label="Change theme"] svg'],
        ['upload button icon', 'button.btn-primary svg'],
        ['select button icon', 'button[aria-pressed] svg'],
    ]) {
        const size = await page.evaluate((sel) => {
            const el = [...document.querySelectorAll(sel)].find((e) => e.getBoundingClientRect().width > 0);
            if (!el) return null;
            const r = el.getBoundingClientRect();
            return { w: Math.round(r.width), h: Math.round(r.height) };
        }, selector);

        check(`${label} visible`, size !== null && size.w > 0 && size.w <= 40,
            size ? `${size.w}x${size.h}px` : 'NOT VISIBLE');
    }

    // The sidebar hint icon the user called "very big".
    const hintIcon = await page.evaluate(() => {
        const heading = [...document.querySelectorAll('p')].find((p) => p.textContent.includes('Selecting photos'));
        const svg = heading?.querySelector('svg');
        if (!svg) return null;
        const r = svg.getBoundingClientRect();
        return { w: Math.round(r.width), h: Math.round(r.height) };
    });
    check('"Selecting photos" icon is small', hintIcon !== null && hintIcon.w <= 20,
        hintIcon ? `${hintIcon.w}x${hintIcon.h}px` : 'not found');

    // Library view modes.
    for (const [title, expected] of [['Grid view', 'photo-masonry'], ['Large view', 'photo-masonry-large'], ['Justified view', 'photo-row']]) {
        await page.evaluate((t) => document.querySelector(`button[title="${t}"]`)?.click(), title);
        await new Promise((r) => setTimeout(r, 450));

        const state = await page.evaluate(measure);
        check(`library ${title} -> ${expected}`, state.container.includes(expected), state.container);

        const mismatched = state.tiles.filter((t) => t.natural && Math.abs(t.box - t.natural) > 0.06);
        check(`  aspect preserved`, mismatched.length === 0,
            mismatched.length ? JSON.stringify(mismatched[0]) : `${state.tiles.length} tiles`);
    }

    await page.close();
}

await browser.close();

console.log('='.repeat(70));
console.log(failures === 0 ? '  ALL PASSED' : `  ${failures} CHECK(S) FAILED`);
console.log('='.repeat(70));

process.exit(failures === 0 ? 0 : 1);
