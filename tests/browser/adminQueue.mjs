// Run against a Vite production build. Serve only synthetic data and local assets.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import { launchChrome } from './chrome.mjs';

const build = process.argv[2] || 'public/build';
const manifest = JSON.parse(readFileSync(join(build, 'manifest.json')));
const entry = manifest['resources/js/app.js'];
const teamsChunk = '/build/' + manifest['resources/js/views/Teams/TeamsHub.vue'].file;
let failTeamsChunk = false;
const assets = new Set(readdirSync(join(build, 'assets')));
const user = { id: 1, name: 'Test Reviewer', roles: [{ name: 'superadmin' }], onboarding_completed_at: '2026-01-01' };
let visitor = user;
let impersonating = true; // Exercise the banner in the layout checks.
const photo = {
    id: 123,
    user_id: 2,
    lat: 0,
    lon: -8.47,
    filename: '/portrait.svg',
    user: { id: 2, name: 'Example Contributor', username: 'test-contributor' },
    user_pending: 612,
    country_relation: { country: 'France' },
    revision: 'original',
};
const tags = Array.from({ length: 25 }, (_, i) => ({
    id: i + 1,
    quantity: 1,
    picked_up: [null, 1, 0][i % 3],
    extra_tags: [
        {
            type: 'brand',
            tag: { id: i + 1, key: ['example', 'brand_two', 'long_brand_name_for_testing_truncation'][i % 3] },
            quantity: 1,
        },
    ],
}));
tags[1].extra_tags.push({ type: 'material', tag: { id: 5, key: 'plastic' } });
tags[3].object = { id: 6, key: 'cigarette' };
tags[3].category_litter_object_id = 11;
tags[3].category = { id: 5, key: 'smoking' };
tags[3].litter_object_type_id = 4;
const requests = [];
const failNext = new Map();
let failTeamPhotos = false;
let holdTeamPhotos;
const photoQueries = [];
const ireland = { id: 1, country: 'Ireland' };
const cork = { id: 7, state: 'Cork' };
const countriesUrl = '/api/admin/get-countries-with-photos';
const statesUrl = '/api/admin/get-states-with-photos';
const approvalUrl = '/api/admin/users/2/photo-approvals';
const member = { ...photo.user, email: 'member@example.test', roles: [], created_at: '2026-01-01' };
const preview = {
    id: 21,
    user_id: 2,
    admin_id: 1,
    photo_id: 123,
    total: 612,
    was_trusted: false,
    approved: 0,
    skipped: 0,
};
const api = {
    '/api/v3/user/photos': {
        photos: [123, 124].map((id) => ({ ...photo, id, new_tags: [], summary: null, status: 'untagged' })),
        pagination: { current_page: 1, last_page: 1, total: 2, per_page: 25 },
        totalUploads: 2,
        leftToTag: 2,
    },
    '/api/admin/users': { success: true, users: { data: [member], current_page: 1, last_page: 1, total: 1 } },
    [approvalUrl + '/preview']: preview,
    [countriesUrl]: { 1: { ...ireland, total: 1 } },
    [statesUrl]: [{ ...cork, total: 1 }],
    get '/check-auth'() {
        return { success: !!visitor };
    },
    get '/api/user/profile/refresh'() {
        return { user: visitor, stats: { xp: 0 } };
    },
    '/api/admin/review-overview': {
        as_of: '2026-12-18T14:32:00+00:00',
        total_pending: 13858,
        total: 13858,
        people: 824,
        oldest: '2020-03-12',
        ages: [
            { label: 'Today', total: 342, date_from: '2026-12-18', date_to: '2026-12-18' },
            { label: '1–6 days', total: 1216, date_from: '2026-12-12', date_to: '2026-12-17' },
            { label: '7–29 days', total: 2300, date_from: '2026-11-19', date_to: '2026-12-11' },
            { label: '30–89 days', total: 3000, date_from: '2026-09-20', date_to: '2026-11-18' },
            { label: '90+ days', total: 7000, date_from: null, date_to: '2026-09-19' },
        ],
        bands: [
            [1, '1', 396, 396],
            [2, '2–10', 299, 1410],
            [11, '11–100', 109, 4002],
            [101, '101+', 20, 8050],
        ].map(([minimum, label, people, total]) => ({ minimum, label, people, total })),
        contributors: [
            'alex',
            'river',
            'blueharbour',
            'seaside',
            'amber',
            'liffey',
            'robin',
            'oak',
            'lane',
            'tide',
        ].map((username, i) => ({
            id: 42 + i,
            username,
            total: 612 - i * 28,
            oldest: 2020 + Math.floor(i / 2) + '-03-12',
            latest: '2026-12-17',
        })),
        locations: [
            'Ireland',
            'United Kingdom',
            'France',
            'Germany',
            'United States',
            'Netherlands',
            'Italy',
            'Canada',
            'Spain',
            'Australia',
        ].map((name, i) => ({
            name,
            id: i + 1,
            total: [4150, 2840, 1960, 1340, 1100, 850, 655, 520, 280, 163][i],
            people: [308, 190, 154, 106, 82, 72, 49, 38, 28, 21][i],
        })),
    },
    '/api/admin/photos': {
        success: true,
        reviewer_id: 1,
        stats: { total_pending: 12450 },
        photos: {
            data: [
                { ...photo, new_tags: tags.slice(0, 4) },
                { ...photo, id: 124, new_tags: tags },
            ],
            current_page: 1,
            last_page: 31,
            total: 612,
            per_page: 20,
            from: 1,
        },
    },
    '/api/teams/joined': [
        { id: 7, name: 'Test school', type_name: 'school', leader: 90, participant_sessions_enabled: true },
    ],
    '/api/teams/7/participants': { participants: [] },
    '/api/teams/types': [],
    '/api/teams/photos/123/tags': { success: true, photo: { ...photo, revision: 'saved' } },
    '/api/teams/photos': {
        success: true,
        can_manage_school: true,
        stats: { total: 1, pending: 1, approved: 0 },
        photos: {
            data: [{ ...photo, new_tags: tags.slice(0, 4), is_public: false }],
            current_page: 1,
            last_page: 1,
            total: 1,
        },
    },
    '/api/tags/all': {
        categories: [tags[3].category],
        objects: [{ ...tags[3].object, categories: [tags[3].category] }],
        brands: [],
        materials: [],
        types: [{ id: 4, key: 'filtered' }],
        category_objects: [{ id: 11, category_id: 5, litter_object_id: 6 }],
        category_object_types: [{ category_litter_object_id: 11, litter_object_type_id: 4 }],
    },
    '/api/points': { type: 'FeatureCollection', features: [], meta: { page: 1, last_page: 2 } },
    '/api/clusters': { type: 'FeatureCollection', features: [] },
    '/api/points/123': { id: 123, lat: 0, lon: -8.47, name: 'Selected test point', verified: 0 },
};

const server = createServer(async (req, res) => {
    const { pathname: path, searchParams } = new URL(req.url, 'http://localhost');
    if (path === teamsChunk && failTeamsChunk) {
        failTeamsChunk = false;
        res.writeHead(404);
        return res.end();
    }
    if (path === '/api/teams/photos' && holdTeamPhotos) await holdTeamPhotos.promise;
    if (path === '/api/teams/photos' && failTeamPhotos) {
        res.writeHead(503, { 'Content-Type': 'application/json' });
        return res.end('{}');
    }
    if (path === '/api/admin/photos') {
        const query = Object.fromEntries(searchParams);
        photoQueries.push(query);
        api[path].filter_context = {
            country: query.country_id === '1' ? ireland : null,
            state: query.state_id === '7' ? cork : null,
            user: query.user_id === '2' ? { id: 2, username: photo.user.username } : null,
        };
    }
    if (path === statesUrl) assert.equal(searchParams.get('country_id'), '1');
    requests.push(path);
    if (failNext.has(path)) {
        const { status, code } = failNext.get(path);
        failNext.delete(path);
        res.writeHead(status, { 'Content-Type': 'application/json' });
        return res.end(JSON.stringify({ code }));
    }
    if (path === '/js/session-sync.js') {
        res.setHeader('Content-Type', 'text/javascript');
        return res.end(readFileSync('public/js/session-sync.js'));
    }
    if (path === '/api/auth/logout') visitor = null;
    if (path === '/api/admin/users/2/impersonate') {
        visitor = member;
        impersonating = true;
    }
    if (path === '/api/impersonate/stop') {
        visitor = user;
        impersonating = false;
    }
    if (
        path === '/upload' ||
        path === '/tag' ||
        path === '/teams' ||
        path === '/admin' ||
        path.startsWith('/admin/') ||
        path === '/global' ||
        path === '/'
    ) {
        res.setHeader('Content-Type', 'text/html');
        res.setHeader(
            'Content-Security-Policy',
            "connect-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'"
        );
        return res.end(`<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/build/${entry.css[0]}">
            <div id="app"></div><script src="/js/session-sync.js"></script>
            <script>window.initialProps=${JSON.stringify({ auth: !!visitor, user: visitor, impersonating: impersonating && !req.url.includes('no_banner') })}</script>
            <script type="module" src="/build/${entry.file}"></script>`);
    }
    const asset = path.split('/').pop();
    if (assets.has(asset)) {
        res.setHeader('Content-Type', asset.endsWith('.css') ? 'text/css' : 'text/javascript');
        return res.end(readFileSync(join(build, 'assets', asset)));
    }
    if (path === '/landscape.svg' || path === '/small.svg') {
        const [width, height] = path === '/small.svg' ? [240, 180] : [4032, 3024];
        res.setHeader('Content-Type', 'image/svg+xml');
        return res.end(
            `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 400 300"><rect width="400" height="300" fill="#64748b"/><rect x="2" y="2" width="396" height="296" fill="none" stroke="#fff" stroke-width="4"/></svg>`
        );
    }
    if (path === '/portrait.svg') {
        res.setHeader('Content-Type', 'image/svg+xml');
        return res.end(
            '<svg xmlns="http://www.w3.org/2000/svg" width="450" height="800"><rect width="450" height="800" fill="#64748b"/><circle cx="225" cy="400" r="90" fill="#cbd5e1"/><circle cx="225" cy="400" r="20" fill="#ef4444"/></svg>'
        );
    }
    res.setHeader('Content-Type', 'application/json');
    res.end(JSON.stringify(api[path] ?? {}));
});

let current = null;
const pageErrors = [];
const stage = (name) => {
    assert.deepEqual(pageErrors, [], 'Unexpected page errors');
    if (current) console.log('passed: ' + current);
    current = name;
};

const browser = await launchChrome({ headless: true });
try {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    stage('Upload fits the viewport and adding the first tag keeps the editor controls in place');
    for (const [width, height] of [
        [1366, 768],
        [390, 844],
    ]) {
        const editor = await browser.newPage();
        editor.on('pageerror', (e) => pageErrors.push(e.message));
        editor.setDefaultTimeout(5000);
        await editor.setViewport({ width, height });
        await editor.goto(`http://127.0.0.1:${server.address().port}/upload?no_banner=1`);
        await editor.waitForSelector('.custom-filepond .filepond--drop-label');
        assert.ok(
            await editor.$eval('.upload-page', (upload) =>
                upload.scrollWidth <= upload.clientWidth && document.documentElement.scrollWidth <= innerWidth
            ),
            `Upload should fit the ${width}px viewport`
        );
        await editor.goto(`http://127.0.0.1:${server.address().port}/tag?photo=123&no_banner=1`);
        const search = '#unified-tag-search-input';
        await editor.waitForSelector(search);
        await editor.focus(search);
        const positions = () =>
            editor.evaluate(() =>
                ['.photo-viewport', '#unified-tag-search-input', '.tag-panel h3', '.save'].map((selector) => {
                    const { x, y } = document.querySelector(selector).getBoundingClientRect();
                    return { selector, x, y };
                })
            );
        const before = await positions();
        await editor.keyboard.type('cigarette');
        await editor.waitForSelector('[role="option"]');
        await editor.keyboard.press('Enter');
        await editor.waitForSelector('.upload-card');
        assert.deepEqual(await positions(), before);
        assert.ok(!(await editor.evaluate(() => document.body.innerText.includes('Unsaved'))));
        await editor.close();
    }

    const page = await browser.newPage();
    page.on('pageerror', (e) => pageErrors.push(e.message));
    page.setDefaultTimeout(5000);
    await page.goto(`http://127.0.0.1:${server.address().port}/admin/queue?user_id=2`);
    await page.waitForSelector('.compact-card');
    const checkToolbar = async () => {
        const fits = await page.evaluate(() => {
            const buttons = [...document.querySelectorAll('.review-bar button')];
            const boxes = buttons.map((button) => button.getBoundingClientRect());
            const actions = boxes.slice(-3);
            return (
                actions.every((box) => box.top === actions[0].top && box.width > 0) &&
                boxes.every(
                    (box, i) =>
                        box.left >= 0 &&
                        box.right <= innerWidth &&
                        boxes.slice(i + 1).every((next) => next.top >= box.bottom || next.left >= box.right)
                )
            );
        });
        assert.ok(fits, 'Photo actions must share one row and toolbar buttons must fit without overlapping');
    };
    stage('Queue layout at common laptop sizes');
    for (const [width, height] of [
        [1280, 720],
        [1366, 768],
        [1440, 900],
    ]) {
        for (const scale of [1, 1.25]) {
            await page.setViewport({
                width: Math.floor(width / scale),
                height: Math.floor(height / scale),
                deviceScaleFactor: scale,
            });
            const state = await page.evaluate(() => {
                const box = (selector) => document.querySelector(selector).getBoundingClientRect();
                const list = document.querySelector('.review-list');
                return {
                    pageFits:
                        document.documentElement.scrollHeight <= innerHeight &&
                        document.documentElement.scrollWidth <= innerWidth,
                    listHeight: list.clientHeight,
                    needed: list.scrollHeight,
                    fourFit: list.scrollHeight <= list.clientHeight,
                    viewerHeight: box('main img').height,
                    panesFit: box('aside').bottom <= innerHeight && box('main img').bottom <= innerHeight,
                };
            });
            if (process.env.QUEUE_SCREENSHOT)
                await page.screenshot({ path: `${process.env.QUEUE_SCREENSHOT}-${width}-${scale}.png` });
            await checkToolbar();
            assert.ok(state.pageFits && state.panesFit && state.viewerHeight > 250);
            assert.ok(state.fourFit, JSON.stringify({ width, height, scale, ...state }));
        }
    }
    stage('Phone photo and editor fit and collapse independently');
    for (const width of [320, 375, 390, 430]) {
        await page.setViewport({ width, height: 844 });
        const measure = () =>
            page.evaluate(() => {
                const box = (selector) => document.querySelector(selector).getBoundingClientRect();
                return {
                    width: box('.photo-viewport').width,
                    height: box('main img').height,
                    editor: box('.review-list').height,
                    overlap: box('main img').bottom > box('aside').top,
                    fits: [...document.querySelectorAll('.review-bar button')].every(
                        (b) => b.getBoundingClientRect().right <= innerWidth
                    ),
                };
            });
        const before = await measure();
        assert.ok(
            before.width >= width - 48 && before.height > 100 && before.editor > 40 && !before.overlap && before.fits,
            JSON.stringify(before)
        );
        await page.click('.editor-toggle');
        assert.ok((await measure()).height > before.height);
        await page.click('.editor-toggle');
    }
    await page.setViewport({ width: 1280, height: 720 });
    stage('Shortcut guide and dashboard hold focus and block review keys');
    const helpButton = '[aria-label="Keyboard shortcuts"]';
    await page.focus(helpButton);
    await page.keyboard.down('Shift');
    await page.keyboard.press('Slash');
    await page.keyboard.up('Shift');
    await page.waitForSelector('dialog[open] #shortcuts-title');
    for (const key of ['a', 'm', 'k', '/']) await page.keyboard.press(key);
    assert.ok(
        await page.$eval(
            'dialog[open]',
            (el) => el.contains(document.activeElement) && el.scrollWidth <= el.clientWidth
        )
    );
    assert.equal(await page.$eval('[aria-label="Magnifier"]', (el) => el.ariaPressed), 'false');
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-shortcuts.png' });
    await page.keyboard.press('Escape');
    await page.waitForFunction(
        (selector) => document.activeElement === document.querySelector(selector),
        {},
        helpButton
    );
    await page.click(helpButton);
    await page.click('dialog[open] button');
    await page.waitForSelector('dialog', { hidden: true });
    const trigger = '.review-bar [aria-haspopup="dialog"]';
    await page.click(trigger);
    await page.waitForSelector('dialog[open] table');
    for (const key of ['a', 'd', 'e', 'ArrowRight']) await page.keyboard.press(key);
    assert.ok(
        await page.$eval(
            'dialog[open]',
            (el) => el.scrollWidth <= el.clientWidth && el.contains(document.activeElement)
        )
    );
    if (process.env.QUEUE_SCREENSHOT) {
        const viewport = page.viewport();
        await page.setViewport({ width: 1240, height: 1100, deviceScaleFactor: 1 });
        await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-dashboard.png' });
        await page.setViewport(viewport);
    }
    await page.keyboard.press('Escape');
    await page.waitForFunction((selector) => document.activeElement === document.querySelector(selector), {}, trigger);
    assert.ok(!requests.includes('/api/admin/verify') && !requests.includes('/api/admin/destroy'));
    assert.equal(photoQueries.length, 1);
    stage('Photo fits its pane at its original aspect ratio');
    const openingPhoto = api['/api/admin/photos'].photos.data[0];
    const originalUrl = page.url();
    const checkFit = async () => {
        await page.waitForFunction(() => document.querySelector('main img')?.naturalWidth > 0);
        const fits = await page.$eval('main img', (img) => {
            const box = img.getBoundingClientRect();
            const pane = img.closest('section').getBoundingClientRect();
            const toolbar = img.closest('section').firstElementChild.getBoundingClientRect();
            return (
                box.left >= pane.left + 10 &&
                box.right <= pane.right - 10 &&
                box.top >= toolbar.bottom + 7 &&
                box.bottom <= innerHeight - 17 &&
                box.width <= img.naturalWidth &&
                box.height <= img.naturalHeight &&
                Math.abs(box.width / box.height - img.naturalWidth / img.naturalHeight) < 0.01
            );
        });
        assert.ok(fits, 'Fit mode must keep all four edges visible at the original aspect ratio');
    };
    await checkFit();
    await page.setViewport({ width: 1511, height: 874, deviceScaleFactor: 2 });
    for (const filename of ['/landscape.svg', '/small.svg']) {
        openingPhoto.filename = filename;
        await page.goto(originalUrl + '&no_banner=1');
        await checkFit();
        if (filename === '/landscape.svg') {
            if (process.env.QUEUE_SCREENSHOT)
                await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-landscape.png' });
            await page.setViewport({ width: 1280, height: 680, deviceScaleFactor: 1 });
            await checkFit();
        }
    }
    openingPhoto.filename = photo.filename;
    await page.goto(originalUrl);
    await page.waitForSelector('.compact-card');
    const clickButton = async (label) => {
        const handle = await page.evaluateHandle(
            (text) => [...document.querySelectorAll('button')].find((button) => button.textContent.includes(text)),
            label
        );
        assert.ok(handle.asElement(), label);
        await handle.asElement().click();
    };
    stage('Bulk approval dialog opens on Cancel and ignores the approve key');
    await page.waitForSelector('button.primary:not(:disabled)');
    await page.click('.contributor');
    await clickButton('Trust & approve all');
    await page.waitForSelector('dialog[open]');
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Cancel');
    await page.keyboard.press('a');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog', { hidden: true });
    assert.ok(!requests.includes(approvalUrl + '/21/confirm') && !requests.includes('/api/admin/verify'));

    stage('Magnifier, zoom and pan stay aligned with the cursor');
    const imageBox = await (await page.$('main img')).boundingBox();
    const cx = imageBox.x + imageBox.width / 2;
    const cy = imageBox.y + imageBox.height / 2;
    // Measure the red target in the magnified image to verify the sampled pixels, scale and cursor alignment.
    const checkLens = async (size, power, offset = 0) => {
        await page.waitForSelector('.photo-viewport canvas', { visible: true });
        const sample = await page.$eval('.photo-viewport canvas', (canvas) => {
            const box = canvas.getBoundingClientRect();
            const ctx = canvas.getContext('2d');
            const line = ctx.getImageData(0, canvas.height / 2, canvas.width, 1).data;
            const red = [];
            for (let x = 0; x < canvas.width; x++) {
                if (line[x * 4] > 220 && line[x * 4 + 1] < 100) red.push(x);
            }
            return {
                width: box.width,
                redWidth: red.length / devicePixelRatio,
                targetX: box.left + (red[0] + red.at(-1)) / (2 * devicePixelRatio),
                cursor: getComputedStyle(canvas.parentElement).cursor,
            };
        });
        assert.equal(sample.cursor, 'none');
        assert.equal(sample.width, size);
        assert.ok(Math.abs(sample.redWidth - (imageBox.width * 40 * power) / 450) < 3, JSON.stringify(sample));
        assert.ok(Math.abs(sample.targetX - (cx - (power - 1) * offset)) < 3, JSON.stringify(sample));
    };
    await page.mouse.move(cx, cy);
    await page.keyboard.press('z');
    assert.equal(await page.$eval('[aria-label="Magnifier"]', (el) => el.ariaPressed), 'true');
    await page.keyboard.press('m');
    assert.equal(await page.$eval('[aria-label="Magnifier"]', (el) => el.ariaPressed), 'false');
    await page.keyboard.press('z');
    await checkLens(180, 2);
    const scrollLens = async (deltaY, size, power) => {
        await page.mouse.wheel({ deltaY });
        await page.waitForFunction(
            (size, power) =>
                document.querySelector('[aria-label="lens size"] output').textContent.includes(size + 'px') &&
                document.querySelector('[aria-label="lens zoom"] output').textContent.includes(power + '×'),
            {},
            size,
            power
        );
        await checkLens(size, power);
    };
    await scrollLens(-100, 180, 2.5);
    await page.keyboard.down('Shift');
    await scrollLens(-100, 200, 2.5);
    await scrollLens(100, 180, 2.5);
    await page.keyboard.up('Shift');
    await scrollLens(100, 180, 2);
    assert.equal(await page.$eval('[aria-label="Fit photo"]', (button) => button.textContent.trim()), 'Fit');
    await page.click('[aria-label="Increase lens size"]');
    await page.click('[aria-label="Increase lens zoom"]');
    await page.mouse.move(cx + 16, cy);
    await checkLens(200, 2.5, 16);
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-lens.png' });
    await page.mouse.move(10, 10);
    await page.waitForSelector('.photo-viewport canvas', { hidden: true });
    await page.click('[aria-label="Magnifier"]');
    await page.waitForSelector('.photo-viewport canvas', { hidden: true });
    await page.mouse.click(cx, cy + 40);
    await page.waitForFunction(() => document.querySelector('[aria-label="Fit photo"]').textContent === '200%');
    const imageShift = () => page.$eval('main img', (image) => new DOMMatrix(getComputedStyle(image).transform).m42);
    assert.ok(Math.abs((await imageShift()) + 40) <= 1, 'Zoom keeps the point under the cursor');
    await page.mouse.move(cx, cy);
    await page.mouse.down();
    await page.mouse.move(cx, cy + 60, { steps: 5 });
    await page.mouse.up();
    assert.ok(Math.abs((await imageShift()) - 20) <= 1, 'Dragging pans the zoomed image');
    await page.keyboard.press('Escape');
    assert.equal(await imageShift(), 0);
    stage('Toolbar while editing, map link in a new tab and tag list scrolling');
    await page.click('[aria-label="Increase quantity"]');
    const editingViewport = page.viewport();
    for (const width of [1280, 1152, 1024, 768]) {
        await page.setViewport({ ...editingViewport, width });
        await checkToolbar();
    }
    await page.setViewport(editingViewport);

    const opened = browser.waitForTarget((target) => target.url().includes('/global?'), { timeout: 5000 });
    await page.click('main a[target="_blank"]');
    const map = await (await opened).page();
    await map.waitForSelector('.leaflet-popup-content', { timeout: 6000 });
    assert.ok(
        (await map.$eval('.leaflet-popup-content', (popup) => popup.textContent)).includes('Selected test point')
    );
    assert.ok(requests.includes('/api/points') && requests.includes('/api/points/123'));
    assert.equal(await map.evaluate(() => window.opener), null);
    await map.close();
    assert.equal(await page.$eval('[aria-label="Quantity"]', (input) => input.value), '2');
    await page.keyboard.press('k');
    await page.waitForFunction(() => document.querySelectorAll('.compact-card').length === 25);
    assert.ok(
        await page.evaluate(() => {
            const list = document.querySelector('.review-list');
            const positions = () =>
                ['main img', '#queue-search', '.review-bar'].map(
                    (s) => document.querySelector(s).getBoundingClientRect().top
                );
            const before = positions();
            list.scrollTop = list.scrollHeight;
            return (
                list.scrollTop > 0 &&
                positions().every((n, i) => n === before[i]) &&
                document.documentElement.scrollHeight <= innerHeight
            );
        })
    );
    stage('Unsaved edits warn before reload');
    const beforeUnload = new Promise((resolve) =>
        page.once('dialog', async (dialog) => {
            await dialog.accept();
            resolve(dialog.type());
        })
    );
    await page.reload();
    assert.equal(await Promise.race([beforeUnload, Promise.resolve(null)]), 'beforeunload');
    stage('Bulk approval dialog fits a small screen');
    await page.setViewport({ width: 1024, height: 576, deviceScaleFactor: 1.25 });
    await page.waitForSelector('button.primary:not(:disabled)');
    await page.click('.contributor');
    await clickButton('Trust & approve all');
    await page.waitForSelector('dialog[open]');
    assert.ok(
        await page.$eval(
            'dialog',
            (el) => el.scrollHeight <= el.clientHeight && el.getBoundingClientRect().bottom <= innerHeight
        )
    );
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-approval.png' });
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog', { hidden: true });
    stage('Catalogue failure blocks review until retry restores the saved type');
    failNext.set('/api/tags/all', { status: 503 });
    await page.reload();
    await page.waitForFunction(() => document.body.innerText.includes('Could not load the tag catalogue'));
    assert.ok(await page.evaluate(() => document.body.innerText.includes('Unknown type #4')));
    assert.equal(await page.$eval('button.primary', (button) => button.disabled), true);
    await page.keyboard.press('a');
    await clickButton('Retry');
    await page.waitForSelector('button.primary:not(:disabled)');
    assert.ok(await page.evaluate(() => document.body.innerText.includes('Filtered')));
    assert.ok(!requests.includes('/api/admin/verify'));

    stage('Retry after a failed conflict refresh keeps the edited photo');
    await page.keyboard.press('k');
    await page.waitForSelector('.photo-viewport img[alt="Photo #124"]');
    await page.click('[aria-label="Increase quantity"]');
    await page.waitForSelector('button.primary.edited:not(:disabled)');
    failNext.set('/api/admin/contentsupdatedelete', { status: 409 });
    failNext.set('/api/admin/photos', { status: 503 });
    await page.keyboard.press('e');
    await page.waitForFunction(() => document.body.innerText.includes('Could not load the review queue'));
    await clickButton('Retry');
    await page.waitForSelector('button.primary.edited:not(:disabled)');
    assert.equal(await page.$eval('.photo-viewport img', (img) => img.alt), 'Photo #124');
    assert.equal(await page.$eval('[aria-label="Quantity"]', (input) => input.value), '2');
    page.once('dialog', (dialog) => dialog.accept());
    await clickButton('Discard draft');
    await page.waitForSelector('footer select', { hidden: true });

    stage('Two-factor recovery pauses when the selected photo is gone');
    const queue = api['/api/admin/photos'];
    failNext.set('/api/admin/verify', { status: 403, code: 'two_factor_required' });
    await page.keyboard.press('a');
    const code = 'input[autocomplete=one-time-code]';
    await page.waitForSelector(code);
    queue.photos.data.pop();
    await page.type(code, '123456');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.body.innerText.includes('Photo #124 is no longer on this page.'));
    await page.keyboard.press('a');
    assert.equal(await page.$('.photo-viewport'), null);
    await clickButton('Continue review');
    await page.waitForSelector('button.primary:not(:disabled)');
    assert.equal(await page.$eval('.photo-viewport img', (img) => img.alt), 'Photo #123');
    assert.equal(requests.filter((path) => path === '/api/admin/verify').length, 1);
    stage('Location and user filters survive a reload');
    Object.assign(queue.photos, { data: [{ ...openingPhoto, country_relation: ireland, user_pending: 1 }], total: 1 });
    await page.goto(originalUrl.split('?')[0] + '?review=all');
    await page.waitForSelector('.contributor');
    await clickButton('Filters');
    await page.waitForSelector('#filter-country_id option[value="1"]');
    await page.select('#filter-country_id', '1');
    await page.waitForSelector('#filter-state_id option[value="7"]');
    await page.select('#filter-state_id', '7');
    await clickButton('Apply');
    const selectContributor = async () => {
        await page.waitForSelector('.contributor');
        await page.click('.contributor');
        await clickButton('Review this user');
        await page.waitForSelector('[aria-label="Remove user filter"]:not(:disabled)');
        await page.waitForFunction(() => location.search.includes('user_id=2'));
    };
    await selectContributor();
    const beforeReload = photoQueries.length;
    await page.reload();
    await page.waitForSelector('.contributor');
    const locationQuery = { country_id: '1', state_id: '7', page: '1', per_page: '20' };
    assert.deepEqual(photoQueries.slice(beforeReload), [{ ...locationQuery, user_id: '2' }]);
    stage('Missing photo blocks contributor approval');
    queue.photos.data[0].filename = '/missing.jpg';
    await page.reload();
    await page.waitForFunction(() => document.body.innerText.includes('Photo unavailable'));
    await page.click('.contributor');
    const previews = () => requests.filter((url) => url === approvalUrl + '/preview').length;
    const beforePreview = previews();
    await clickButton('Trust & approve all');
    assert.ok(
        await page.evaluate(() =>
            [...document.querySelectorAll('button')].some(
                (button) => button.textContent.includes('Trust & approve all') && button.disabled
            )
        )
    );
    assert.equal(previews(), beforePreview);
    await page.keyboard.press('Escape');
    await page.click('[aria-label="Remove user filter"]');
    await page.waitForSelector('.contributor');
    assert.deepEqual(photoQueries.at(-1), locationQuery);
    stage('Unloaded photo cannot be approved by button or shortcut');
    await page.waitForFunction(() => document.body.innerText.includes('Photo unavailable'));
    assert.equal(await page.$eval('button.primary', (b) => b.disabled), true);
    const writes = requests.filter((url) => url === '/api/admin/verify').length;
    await page.keyboard.press('a');
    await page.click('button.primary');
    assert.equal(requests.filter((url) => url === '/api/admin/verify').length, writes);
    stage('Retry refreshes the photo URL with the current filters');
    queue.photos.data[0].filename = photo.filename;
    const beforeRetry = photoQueries.length;
    await clickButton('Retry');
    await page.waitForSelector('button.primary:not(:disabled)');
    assert.deepEqual(photoQueries.slice(beforeRetry), [locationQuery]);
    assert.ok((await page.$eval('.photo-viewport img', (image) => image.src)).endsWith(photo.filename));
    stage('Superadmin tag catalogue, review, confirmation and history');
    impersonating = false;
    const origin = new URL(page.url()).origin;
    const tag = {
        id: 9, old: 'water_bottle', new: 'bottle', type: 'water', status: 'ready',
        categories: [{ category: 'softdrinks', missing: true, records: 17189, items: 21889 }],
        broken: 17189, records: 17189, items: 21889, quick_tags: 0, xp_delta: 0,
    };
    const tagUrl = '/api/admin/tags';
    const bags = {
        ...tag, id: 15, old: 'bagsLitter', new: 'bags_litter', type: null, status: 'ready',
        source_category: 'other', destination_category: 'civic', move_locked: true,
        categories: [{ category: 'other', missing: true, records: 1041, items: 2239 }],
        broken: 1041, records: 1041, items: 2239, xp_delta: 9,
    };
    const crisp = {
        ...tag, id: 14, old: 'crisp_small', new: 'crisp_packet', type: 'small', prepare_type: true,
        categories: [{ category: 'food', missing: true, records: 4654, items: 5037 }],
        broken: 4654, records: 4654, items: 5037,
    };
    const straws = {
        ...tag, id: 13, old: 'straws', new: 'straw', type: null, prepare_links: ['marine', 'alcohol'],
        categories: [
            { category: 'softdrinks', missing: true, records: 7368, items: 8438 },
            { category: 'marine', missing: true, records: 175, items: 226 },
        ],
        broken: 7543, records: 7543, items: 8664,
    };
    const randomLitter = {
        ...tag, id: 12, old: 'randomLitter', new: 'random_litter', type: null,
        categories: [{ category: 'other', missing: true, records: 12821, items: 33801 }],
        broken: 12821, records: 12821, items: 33801,
    };
    const mask = {
        ...tag, id: 11, old: 'facemask', new: 'face_mask', type: null, status: 'needs_category_move',
        source_category: 'sanitary', destination_category: 'medical', excluded_records: 0,
        categories: [{ category: 'sanitary', missing: true, records: 7742, items: 7910 }],
        broken: 7742, records: 7742, items: 7910,
    };
    api[tagUrl] = {
        apply_enabled: true,
        rows: [tag, mask, randomLitter, straws, crisp, bags, { ...tag, id: 10, old: 'iceTea_bottle', type: 'iced_tea', prepare_type: true, broken: 829 }],
        catalogue: [
            { id: 1, category: 'softdrinks', object: 'bottle', types: ['water', 'juice'], records: 695, items: 722 },
            { id: 2, category: 'medical', object: 'face_mask', types: [], records: 13, items: 17 },
            { id: 3, category: 'softdrinks', object: 'straw', types: [], records: 11, items: 12 },
        ],
        history: [{ id: 'previous', old_key: 'wine_bottle', new_key: 'bottle', type_key: 'wine', state: 'succeeded', created_at: '2026-12-23' }],
        completed: [{old: 'beer_can', new: 'can', type: 'beer', retired_at: '2026-10-11'}], active: null,
    };
    const mediumPlastic = {
        ...tag, id: 16, old: 'mediumplastics', new: 'medium_plastic', type: null,
        prepare_object: true, prepare_links: ['marine'],
        categories: [{ category: 'marine', missing: true, records: 1564, items: 4004 }],
        broken: 1564, records: 1564, items: 4004,
    };
    api[tagUrl].rows.push(mediumPlastic);
    api[tagUrl + '/migrations/previous'] = {
        ...api[tagUrl].history[0], output: 'Migration complete.',
        result: { records: 638, photos: 620, items: 700, remaining: 0, quick_tags: 0 },
    };
    api[tagUrl + '/preview'] = { row: tag, samples: [], photos: 17189, passed: true, preview: 'approved', output: 'DRY RUN' };
    api[tagUrl + '/migrations'] = {
        id: 'run', old_key: tag.old, new_key: tag.new, state: 'queued', active: true, total_rows: 17189, remaining: 17189,
    };
    await page.goto(origin + '/admin/tags');
    await page.waitForSelector('.tags-page tbody tr');
    stage('Tag tables sort by visible columns, keep filters and remember each tab’s order');
    const tagColumn = (index = 0) => page.$$eval('.tags-page tbody tr', (rows, i) =>
        rows.map((row) => row.cells[i].innerText.trim()), index);
    const tagDirection = () => page.$eval('.tags-page th[aria-sort]', (header) => header.getAttribute('aria-sort'));
    assert.equal(await tagDirection(), 'descending');
    assert.equal((await tagColumn())[0], 'water_bottle');
    const categoryFilter = '[aria-label="Filter by category"]';
    await page.select(categoryFilter, 'alcohol');
    assert.deepEqual(await tagColumn(), ['straws']);
    assert.equal(await page.$eval('.tags-page span[role=status]', (el) => el.innerText.trim()), '1 result');
    assert.deepEqual(await tagColumn(1), ['softdrinks, marine, alcohol (new)']);
    assert.deepEqual(await tagColumn(2), ['7,543']);
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-categories.png'});
    await page.select(categoryFilter, 'medical');
    assert.deepEqual(await tagColumn(), ['facemask']);
    assert.deepEqual(await tagColumn(1), ['sanitary → medical']);
    await page.select(categoryFilter, '');
    await page.type('[aria-label="Search tags"]', 'alcohol');
    assert.deepEqual(await tagColumn(), ['straws']);
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('[aria-label="Search tags"]').value);
    await clickButton('Broken records');
    assert.equal(await tagDirection(), 'ascending');
    assert.deepEqual(await tagColumn(), ['iceTea_bottle', 'bagsLitter', 'mediumplastics', 'crisp_small', 'straws', 'facemask', 'randomLitter', 'water_bottle']);
    await clickButton('Object');
    assert.equal((await tagColumn())[0], 'bagsLitter');
    await clickButton('Object');
    assert.equal((await tagColumn())[0], 'water_bottle');
    await page.select('[aria-label="Filter by status"]', 'ready');
    assert.deepEqual(await tagColumn(), ['water_bottle', 'straws', 'randomLitter', 'mediumplastics', 'iceTea_bottle', 'crisp_small', 'bagsLitter']);
    await clickButton('Category');
    assert.equal((await tagColumn())[0], 'crisp_small');
    await page.select('[aria-label="Filter by status"]', '');
    await clickButton('Catalogue');
    assert.equal(await tagDirection(), 'descending');
    await clickButton('Items');
    await clickButton('Items');
    assert.deepEqual(await tagColumn(4), ['12', '17', '722']);
    await clickButton('Migration history');
    assert.equal((await tagColumn())[0], 'wine_bottle');
    await clickButton('Date');
    assert.equal((await tagColumn())[0], 'beer_can');
    await clickButton('Catalogue');
    assert.deepEqual(await tagColumn(4), ['12', '17', '722']);
    await clickButton('Needs attention');
    assert.equal(await tagDirection(), 'ascending');
    const sortDesktop = page.viewport();
    await page.setViewport({ width: 375, height: 667 });
    await page.select('.tags-page label select', 'broken');
    assert.equal((await tagColumn())[0], 'water_bottle');
    await page.click('[aria-label="Sort ascending"]');
    assert.equal((await tagColumn())[0], 'iceTea_bottle');
    await page.click('[aria-label="Sort descending"]');
    await page.setViewport(sortDesktop);
    const readyPreview = api[tagUrl + '/preview'];
    stage('Civic bags show the approved XP change with a fixed destination');
    await page.select(categoryFilter, 'civic');
    assert.deepEqual(await tagColumn(1), ['other → civic']);
    assert.deepEqual(await tagColumn(3), ['civic/bags_litter']);
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: bags, photos: 1041, impact: { xp_changed: 1041, xp_delta: 20151, with_other_tags: 551 },
    };
    await clickButton('Preview move');
    await page.waitForSelector('dialog[open] [aria-label="Tag change"]');
    assert.match(await page.$eval('dialog', (el) => el.innerText), /\+20,151 XP overall/);
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Update Tags');
    assert.equal(await page.$('dialog fieldset'), null);
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('Crisp preview shows the packet size before Apply');
    await page.select(categoryFilter, 'food');
    assert.deepEqual(await tagColumn(3), ['crisp_packet + small']);
    api[tagUrl + '/preview'] = { ...readyPreview, row: crisp, photos: 4654 };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.match(await page.$eval('dialog', (el) => el.innerText), /Apply adds the small type to food\/crisp_packet/);
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Apply');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    await page.select(categoryFilter, '');
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: mask, photos: 7742, impact: { with_other_tags: 794, xp_changed: 0, xp_delta: 0 },
        samples: [{ id: 7270, filename: photo.filename, xp_before: 1, xp_after: 1, other_records: 0,
            changes: [{ category: 'sanitary', quantity: 1, picked_up: false }] }],
    };
    await clickButton('Preview move');
    const tagChange = 'dialog[open] [aria-label="Tag change"]';
    await page.waitForSelector(tagChange);
    const tagChangeText = () => page.$eval(tagChange, (group) => group.textContent.replace(/\s+/g, ''));
    assert.equal(await tagChangeText(), 'Oldtagsanitary/facemask→Newtagmedical/face_mask');
    assert.ok(await page.$eval('dialog fieldset', (fieldset) => fieldset.offsetHeight === 0));
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-move.png'});
    const moveDesktop = page.viewport();
    await page.setViewport({ width: 375, height: 667 });
    assert.ok(await page.$eval(tagChange, (group) => {
        const [oldTag, arrow, newTag] = [...group.children].map((el) => el.getBoundingClientRect());
        return oldTag.right <= arrow.left && arrow.right <= newTag.left && newTag.right <= innerWidth;
    }));
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-move-mobile.png'});
    await page.setViewport(moveDesktop);
    await clickButton('Change destination');
    await page.waitForSelector('dialog[open] fieldset select', { visible: true });
    const selectors = await page.$$('dialog fieldset select');
    assert.equal(await selectors[0].evaluate((select) => select.value), 'medical');
    assert.equal(await selectors[1].evaluate((select) => select.value), 'face_mask');
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Update Tags');
    await selectors[0].select('softdrinks');
    assert.equal(await page.$('dialog [aria-label="Photo preview"]'), null);
    assert.equal(await page.$('dialog footer .primary'), null);
    await selectors[1].select('bottle');
    await selectors[2].select('juice');
    assert.equal(await tagChangeText(), 'Oldtagsanitary/facemask→Newtagsoftdrinks/bottleType·juice');
    api[tagUrl + '/preview'].row = { ...mask, new: 'bottle', destination_category: 'softdrinks', type: 'juice' };
    const selected = page.waitForRequest((req) => req.url().endsWith(tagUrl + '/preview'));
    await clickButton('Preview selection');
    assert.deepEqual(JSON.parse((await selected).postData()).move, {category:'softdrinks', object:'bottle', type:'juice'});
    await page.waitForSelector('dialog input[autocomplete=off]');
    assert.equal(await tagChangeText(), 'Oldtagsanitary/facemask→Newtagsoftdrinks/bottleType·juice');
    assert.ok(await page.$eval('dialog .primary', (button) => button.disabled));
    await page.type('dialog input[autocomplete=off]', 'softdrinks/bottle + juice');
    await page.waitForSelector('dialog .primary:not(:disabled)');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('Local MySQL update is visible after preview without a maintenance prompt');
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: randomLitter, photos: 12821,
        impact: { with_other_tags: 235, xp_changed: 1, xp_delta: 2 },
        sample_pagination: { page: 1, last_page: 2, from: 1, to: 5, total: 8 },
        samples: [3944, 3968, 4500, 9353, 9591].map((id, i) => ({
            id, filename: photo.filename, xp_before: i + 1, xp_after: i + 1, other_records: 0,
            changes: [{ category: 'other', quantity: i + 1, picked_up: null }],
        })),
    };
    const tagSearch = '.tags-page input[type=search]';
    await page.type(tagSearch, 'randomLitter');
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.equal(await page.$('dialog input[type=checkbox]'), null);
    assert.doesNotMatch(await page.$eval('dialog', (modal) => modal.innerText), /Redis|Recheck|backup/i);
    const previewText = () => page.$eval('dialog', (modal) => modal.innerText);
    assert.equal(await tagChangeText(), 'Oldtagother/randomLitter→Newtagother/random_litter');
    assert.match(await previewText(), /other\/randomLitter × 1/);
    assert.match(await previewText(), /other\/random_litter × 1/);
    assert.match(await previewText(), /\+2 XP overall/);
    assert.doesNotMatch(await previewText(), /DRY RUN/);
    assert.equal(await page.$('dialog details[open]'), null);
    const tagDesktop = page.viewport();
    for (const viewport of [tagDesktop, { width: 375, height: 667 }]) {
        await page.setViewport(viewport);
        if (process.env.QUEUE_SCREENSHOT) {
            await page.screenshot({ path: process.env.QUEUE_SCREENSHOT + '-random-' + viewport.width + '.png' });
        }
        assert.ok(await page.$eval('dialog[open]', (modal) => {
            const button = modal.querySelector('button.primary').getBoundingClientRect();
            return modal.scrollWidth <= modal.clientWidth && button.bottom <= innerHeight &&
                modal.querySelector('dl').getBoundingClientRect().bottom < button.top;
        }));
    }
    assert.equal((await page.$$('dialog [aria-label^="Select photo"]')).length, 5);
    assert.ok(await page.$eval('dialog [aria-label="Previous photos"]', (button) => button.disabled));
    await page.click('dialog [aria-label="Select photo 3968"]');
    assert.match(await previewText(), /Photo #3968/);
    assert.match(await previewText(), /other\/random_litter × 2/);
    const tagPreviewCount = requests.filter((path) => path === tagUrl + '/preview').length;
    api[tagUrl + '/samples'] = {
        sample_pagination: { page: 2, last_page: 2, from: 6, to: 8, total: 8 },
        samples: api[tagUrl + '/preview'].samples.slice(0, 3).map((sample, i) => ({ ...sample, id: 10000 + i })),
    };
    const nextPage = page.waitForRequest((req) => new URL(req.url()).pathname === tagUrl + '/samples');
    await page.click('dialog [aria-label="Next photos"]');
    const sampleParams = new URL((await nextPage).url()).searchParams;
    assert.equal(sampleParams.get('source_id'), String(randomLitter.id));
    assert.equal(sampleParams.get('page'), '2');
    await page.waitForSelector('dialog [aria-label="Select photo 10000"]');
    assert.equal((await page.$$('dialog [aria-label^="Select photo"]')).length, 3);
    assert.match(await previewText(), /6–8 of 8/);
    assert.match(await previewText(), /Photo #10000/);
    assert.ok(await page.$eval('dialog [aria-label="Next photos"]', (button) => button.disabled));
    api[tagUrl + '/samples'] = api[tagUrl + '/preview'];
    await page.click('dialog [aria-label="Previous photos"]');
    await page.waitForSelector('dialog [aria-label="Select photo 3944"]');
    assert.match(await previewText(), /Photo #3944/);
    assert.equal(requests.filter((path) => path === tagUrl + '/preview').length, tagPreviewCount);
    assert.equal(requests.filter((path) => path === tagUrl + '/migrations').length, 0);
    await page.click('dialog [aria-label=Close]');
    await page.waitForSelector('dialog[open]', { hidden: true });
    await page.setViewport(tagDesktop);
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.waitForFunction((selector) => !document.querySelector(selector).value, {}, tagSearch);
    api[tagUrl + '/preview'] = readyPreview;
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-tags.png'});
    await page.type('.tags-page input[type=search]', 'water');
    assert.equal((await page.$$('.tags-page tbody tr')).length, 1);
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] .primary');
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-tag-preview.png'});
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Update Tags');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('Medium plastic preview explains creation of the Marine object and link');
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.type(tagSearch, 'medium_plastic');
    assert.deepEqual(await tagColumn(), ['mediumplastics']);
    api[tagUrl + '/preview'] = { ...readyPreview, row: mediumPlastic, photos: 1564 };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.match(await previewText(), /marine\/medium_plastic\s+Create object and link on Apply/);
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Apply');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('Marine bag repair keeps the key and adds Other for new tags');
    const bagRepair = {
        ...tag, id: 17, old: 'bag', new: 'bag', type: null, repair_link: true, source_category: 'marine',
        move_locked: true, prepare_links: ['marine', 'other'], excluded_records: 55,
        categories: [{ category: 'marine', missing: true, records: 1161, items: 1662 }],
        broken: 1161, records: 1161, items: 1662,
    };
    const glassJar = {
        ...tag, id: 18, old: 'glass_jar', new: 'jar', type: null, material: 'glass',
        categories: [{ category: 'food', missing: true, records: 131, items: 188 }],
        broken: 131, records: 131, items: 188,
    };
    const oilRepair = {
        ...bagRepair, id: 19, old: 'oil', new: 'oil_container', prepare_links: ['industrial'],
        source_category: 'industrial', excluded_records: 0, broken: 57, records: 57, items: 69,
        categories: [{ category: 'industrial', missing: true, records: 57, items: 69 }],
    };
    api[tagUrl].rows.push(bagRepair, glassJar, oilRepair);
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.select(categoryFilter, 'marine');
    await page.type(tagSearch, 'bag');
    await clickButton('Refresh');
    await page.waitForSelector('.tags-page tbody tr button:not(:disabled)');
    assert.deepEqual(await tagColumn(), ['bag']);
    assert.deepEqual(await tagColumn(1), ['marine, other (new)']);
    assert.deepEqual(await tagColumn(3), ['Repair link']);
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: bagRepair, photos: 1161, impact: { with_other_tags: 413, xp_changed: 0, xp_delta: 0 },
    };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.match(await previewText(), /marine\/bag/);
    assert.match(await previewText(), /other\/bag available for future tagging/);
    assert.doesNotMatch(await previewText(), /retired|Move tag|Replace tag/);
    assert.equal(await page.$('dialog fieldset'), null);
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Apply');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    await page.select(categoryFilter, '');
    stage('Only unlinked oil changes to oil containers');
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.type(tagSearch, 'oil');
    assert.deepEqual(await tagColumn(3), ['oil_container']);
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: oilRepair, photos: 57, impact: { with_other_tags: 0, xp_changed: 0, xp_delta: 0 },
    };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.match(await previewText(), /industrial\/oil\s*→\s*New tag\s*industrial\/oil_container/);
    assert.match(await previewText(), /industrial\/oil stays available for\s+future tagging/);
    assert.doesNotMatch(await previewText(), /retired|Keep the same object/);
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('Jar preview distinguishes glass material from a product type');
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.type(tagSearch, 'glass_jar');
    assert.deepEqual(await tagColumn(3), ['jar + glass (material)']);
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: glassJar, photos: 131,
        impact: { material_additions: 125, with_other_tags: 72, xp_changed: 125, xp_delta: 364 },
    };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.match(await previewText(), /Material · glass/);
    assert.match(await previewText(), /Add glass to 125 records/);
    assert.match(await previewText(), /\+364 XP overall/);
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    stage('One Apply prepares the straw links and updates both categories');
    await page.focus(tagSearch);
    await page.keyboard.press('Escape');
    await page.type(tagSearch, 'straws');
    api[tagUrl + '/preview'] = {
        ...readyPreview, row: straws, preview: 'approved-straws', photos: 7541,
        impact: { with_other_tags: 4442, xp_changed: 0, xp_delta: 0 },
        samples: [{ id: 421, filename: photo.filename, xp_before: 1, xp_after: 1, other_records: 0,
            changes: [{ category: 'marine', quantity: 1, picked_up: null }] }],
    };
    api[tagUrl + '/migrations'] = {
        id: 'run', old_key: 'straws', new_key: 'straw', state: 'queued', active: true, total_rows: 7543, remaining: 7543,
    };
    await clickButton('Preview');
    await page.waitForSelector('dialog[open] footer .primary:not(:disabled)');
    assert.equal(await tagChangeText(), 'Oldtagstraws→Newtagstraw');
    assert.match(await previewText(), /softdrinks, marine, alcohol \(new\)/);
    assert.match(await previewText(), /softdrinks\/straw\s+Use existing link/);
    assert.match(await previewText(), /marine\/straw\s+Create link on Apply/);
    assert.match(await previewText(), /alcohol\/straw for future tagging/);
    if (process.env.QUEUE_SCREENSHOT) await page.screenshot({path: process.env.QUEUE_SCREENSHOT + '-straws.png'});
    assert.equal(await page.$eval('dialog footer .primary', (button) => button.textContent.trim()), 'Apply');
    const migration = page.waitForRequest((req) => req.url().endsWith(tagUrl + '/migrations'));
    await page.click('dialog footer .primary');
    assert.deepEqual(JSON.parse((await migration).postData()), { preview: 'approved-straws' });
    await page.waitForSelector('.tags-page progress');
    assert.equal(requests.filter((path) => path === tagUrl + '/migrations').length, 1);
    await clickButton('Catalogue');
    assert.ok(await page.$eval('.tags-page table', (table) => table.innerText.includes('juice')));
    await clickButton('Migration history');
    assert.ok(await page.$eval('.tags-page table', (table) => table.innerText.includes('beer_can')));
    await clickButton('View report');
    await page.waitForSelector('dialog[open] details');
    assert.match(await previewText(), /Rebuilt 620 photo summaries/);
    assert.equal(await page.$('dialog details[open]'), null);
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog[open]', { hidden: true });
    await clickButton('Needs attention');
    stage('A completed migration refreshes straw search in an open tagging tab without losing edits');
    const catalogue = api['/api/tags/all'];
    const drinks = { id: 16, key: 'softdrinks' };
    const alcohol = { id: 2, key: 'alcohol' };
    const straw = { id: 25, key: 'straw', categories: [drinks] };
    api['/api/tags/all'] = {
        ...catalogue,
        categories: [...catalogue.categories, drinks, alcohol],
        objects: [...catalogue.objects, straw],
        category_objects: [...catalogue.category_objects, { id: 161, category_id: drinks.id, litter_object_id: straw.id }],
    };
    const tagging = await browser.newPage();
    tagging.setDefaultTimeout(6000);
    tagging.on('pageerror', (e) => pageErrors.push(e.message));
    await tagging.goto(origin + '/tag?photo=123&no_banner=1');
    const tagInput = '#unified-tag-search-input';
    await tagging.waitForSelector(tagInput);
    await tagging.type(tagInput, 'cigarette');
    await tagging.waitForSelector('[role="option"]');
    await tagging.keyboard.press('Enter');
    await tagging.waitForSelector('.upload-card');
    await tagging.type(tagInput, 'straw');
    const hasCategory = (category) => [...document.querySelectorAll('[role="option"]')]
        .some((option) => option.innerText.toLowerCase().replace(/\s/g, '').includes(category));
    await tagging.waitForFunction(hasCategory, {}, 'softdrinks');
    assert.equal(await tagging.evaluate(hasCategory, 'alcohol'), false);
    await tagging.keyboard.press('Escape');
    straw.categories.push(alcohol);
    api['/api/tags/all'].category_objects.push({ id: 200, category_id: alcohol.id, litter_object_id: straw.id });
    const finished = { ...api[tagUrl + '/migrations'], active: null, state: 'succeeded', created_at: '2026-12-24' };
    api[tagUrl + '/migrations/run'] = finished;
    api[tagUrl].history.unshift(finished);
    await page.bringToFront();
    await clickButton('Refresh');
    await tagging.bringToFront();
    await tagging.type(tagInput, 'straw');
    await tagging.waitForFunction(hasCategory, {}, 'alcohol');
    assert.ok(await tagging.evaluate(hasCategory, 'softdrinks'));
    assert.equal((await tagging.$$('.upload-card')).length, 1);
    await tagging.close();
    api['/api/tags/all'] = catalogue;
    await page.bringToFront();
    const desktop = page.viewport();
    await page.setViewport({ width: 390, height: 844 });
    await page.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth);
    await page.setViewport(desktop);
    stage('Admin landing page and guest, member and helper redirects');
    visitor = { ...user, roles: [{ name: 'admin' }] };
    const beforeDashboard = requests.length;
    await page.goto(origin + '/admin');
    await page.waitForSelector('main.overview table');
    assert.deepEqual(
        requests.slice(beforeDashboard).filter((url) => url.startsWith('/api/admin/')),
        ['/api/admin/review-overview']
    );
    assert.equal(page.url(), origin + '/admin/queue');
    await clickButton('Ireland');
    await page.waitForFunction(() => document.querySelector('main.overview').innerText.includes('States and regions'));
    await page.type('main.overview input[type="search"]', 'alex');
    await clickButton('Longest waiting');
    await page.click('main.overview section:nth-of-type(2) button.row');
    await page.waitForSelector('.contributor-grid article');
    assert.equal(await page.$('.photo-viewport'), null);
    await page.click('.contributor-grid article button.edit');
    await page.waitForSelector('.contributor');
    await page.waitForFunction(() => location.hash.startsWith('#edit-'));
    const requestsBeforeBack = photoQueries.length;
    await page.goBack();
    await page.waitForSelector('.contributor-grid', { visible: true });
    assert.equal(photoQueries.length, requestsBeforeBack);
    assert.deepEqual(photoQueries.at(-1), { country_id: '1', user_id: '42', page: '1', per_page: '20', include_total: '0' });
    await page.goBack();
    await page.waitForSelector('main.overview table');
    assert.equal(page.url(), origin + '/admin/queue');
    assert.equal(photoQueries.length, requestsBeforeBack);
    assert.equal(await page.$eval('main.overview input[type="search"]', input => input.value), 'alex');
    assert.equal(await page.$eval('main.overview .sort[aria-pressed="true"]', button => button.textContent.trim()), 'Longest waiting');
    assert.ok(await page.$eval('main.overview', main => main.innerText.includes('States and regions')));

    for (const [account, path] of [
        [null, '/admin'],
        [null, '/admin/queue?user_id=42'],
        [{ ...user, roles: [{ name: 'admin' }] }, '/admin/tags'],
        [{ ...user, roles: [] }, '/admin/users'],
        [{ ...user, roles: [{ name: 'helper' }] }, '/admin/redis/42'],
    ]) {
        visitor = account;
        const before = requests.length;
        await page.goto(origin + path);
        await page.waitForSelector('h1.main-title');
        assert.equal(page.url(), origin + '/');
        assert.equal(await page.$('input[type="password"]'), null);
        assert.equal(await page.evaluate(() => sessionStorage.getItem('intended_route')), null);
        assert.ok(!requests.slice(before).some((url) => url.startsWith('/api/admin/')));
    }
    stage('A missing lazy route chunk triggers one full navigation to the intended URL');
    visitor = { ...user, roles: [{ name: 'school_manager' }] };
    const teamsBefore = requests.filter((url) => url === '/teams').length;
    failTeamsChunk = true;
    await page.goto(origin + '/teams?tab=approval#review');
    await page.waitForSelector('.team-bar');
    assert.equal(page.url(), origin + '/teams?tab=approval#review');
    assert.equal(requests.filter((url) => url === '/teams').length, teamsBefore + 2);
    assert.equal(await page.evaluate(() => sessionStorage.getItem('olm:chunk-retry')), null);
    stage('School review links recover on mobile after an initial photo request fails');
    await page.setViewport({ width: 390, height: 844 });
    failTeamPhotos = true;
    await page.goto(origin + '/teams?tab=approval');
    await page.waitForFunction(() => document.body.innerText.includes('Could not check access to school review'));
    assert.equal(await page.$('.team-bar'), null);
    failTeamPhotos = false;
    await clickButton('Retry');
    await page.waitForSelector('.team-bar button.bg-green-600:not(:disabled)');
    const teamSize = await page.$eval('.photo-viewport', (node) => [node.clientWidth, node.clientHeight]);
    assert.ok(teamSize[0] >= 300 && teamSize[1] >= 140, JSON.stringify(teamSize));
    const typeAcrossLiveUpdate = async (prefix, suffix) => {
        const input = await page.waitForSelector('#queue-search');
        await input.focus();
        await input.evaluate((field) => field.select());
        await page.keyboard.type(prefix);
        const before = requests.length;
        // Keep the response pending long enough to check focus and the approval lock independently.
        const action = '.team-bar button[title*="approve" i]';
        holdTeamPhotos = Promise.withResolvers();
        try {
            await page.evaluate(() =>
                window.Echo.private('team.7').subscription.emit('school.data.approved', { photo_count: 1 })
            );
            await page.waitForSelector(action + ':disabled');
            assert.ok(await input.evaluate((field) => field === document.activeElement && !field.closest('[inert]')));
        } finally {
            holdTeamPhotos.resolve();
            holdTeamPhotos = undefined;
        }
        await page.waitForSelector(action + ':not(:disabled)');
        await page.keyboard.type(suffix, { delay: 35 });
        assert.deepEqual(
            requests.slice(before).filter((path) => path.startsWith('/api/teams/photos/')),
            []
        );
        assert.equal(await input.evaluate((field) => field === document.activeElement), true);
        assert.equal(await input.evaluate((field) => field.value), prefix + suffix);
        await page.keyboard.press('Escape');
    };

    stage('Typing plastic through a live update keeps focus and never approves');
    await typeAcrossLiveUpdate('pl', 'astic');

    stage('Typing beer through a live update keeps the draft and never saves or approves');
    await page.click('[aria-label="Increase quantity"]');
    await page.waitForSelector('footer select');
    await typeAcrossLiveUpdate('b', 'eer');
    assert.equal(await page.$eval('[aria-label="Quantity"]', (input) => input.value), '2');
    assert.equal(await page.$eval('footer select', (select) => select.value), '123');

    stage('Cancelling a team tab change preserves the draft and leaving resets the Photos filter');
    const openPhotos = () =>
        page.evaluate(() =>
            [...document.querySelectorAll('button')]
                .find((b) => b.offsetWidth && b.innerText.trim() === 'Photos')
                .click()
        );
    page.once('dialog', (dialog) => dialog.dismiss());
    await openPhotos();
    assert.ok(await page.$('footer select'));
    const photoList = page.waitForResponse((response) => {
        const url = new URL(response.url());
        return url.pathname === '/api/teams/photos' && url.searchParams.get('status') === 'all';
    });
    page.once('dialog', (dialog) => dialog.accept());
    await openPhotos();
    await photoList;
    await page.waitForSelector('.team-bar', { hidden: true });
    stage('Participant links retry the permission check before loading the class');
    failTeamPhotos = true;
    const beforeParticipants = requests.length;
    await page.goto(origin + '/teams?tab=participants');
    await page.waitForFunction(() => document.body.innerText.includes('Could not check access to school review'));
    assert.ok(!requests.slice(beforeParticipants).includes('/api/teams/7/participants'));
    failTeamPhotos = false;
    await clickButton('Retry');
    await page.waitForFunction(() => document.body.innerText.includes('Create Slots'));
    assert.ok(requests.slice(beforeParticipants).includes('/api/teams/7/participants'));
    stage('Ordinary members cannot open school review or participants directly');
    visitor = { ...user, roles: [] };
    api['/api/teams/photos'].can_manage_school = false;
    await page.goto(origin + '/teams?tab=approval');
    await page.waitForFunction(() => document.body.innerText.includes('Test school'));
    assert.equal(await page.$('.team-bar'), null);
    const beforeDenied = requests.length;
    await page.goto(origin + '/teams?tab=participants');
    await page.waitForFunction(() => document.body.innerText.includes('Test school'));
    assert.ok(!requests.slice(beforeDenied).includes('/api/teams/7/participants'));

    stage('Logout clears another admin tab with an unsaved draft and sends only one logout request');
    visitor = user;
    await page.setViewport({ width: 1280, height: 720 });
    await page.goto(origin + '/admin/queue?review=all&no_banner');
    await page.waitForSelector('.compact-card');
    await page.click('[aria-label="Increase quantity"]');
    await page.waitForSelector('footer select');
    const other = await browser.newPage();
    other.setDefaultTimeout(5000);
    other.on('pageerror', (e) => pageErrors.push(e.message));
    await other.goto(origin + '/admin/queue?review=all&no_banner');
    await other.waitForSelector('.compact-card');
    const clickLogout = async () => {
        await other.mouse.move(0, 0);
        await other.hover('.nav-item.relative');
        await other.waitForSelector('.nav-item.relative button', { visible: true });
        await other.click('.nav-item.relative button');
    };
    failNext.set('/api/auth/logout', { status: 503, code: 'unavailable' });
    await clickLogout();
    await other.waitForFunction(() => document.body.innerText.includes('Could not confirm logout'));
    assert.ok(await page.$('.compact-card'));
    assert.equal(await page.evaluate(() => localStorage.getItem('olm:logout')), null);
    const beforeLogout = requests.length;
    // Read storage before any landing-page code can repair a missed reset.
    for (const tab of [page, other]) {
        assert.equal(await tab.evaluate(() => JSON.parse(localStorage.getItem('user')).user.id), user.id);
        await tab.evaluateOnNewDocument(() => {
            window.userBeforeBoot = JSON.parse(localStorage.getItem('user'));
        });
    }
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 5000 }),
        other.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 5000 }),
        clickLogout(),
    ]);
    for (const tab of [page, other]) {
        assert.equal(tab.url(), origin + '/');
        assert.equal(await tab.$('.compact-card'), null);
        const beforeBoot = await tab.evaluate(() => window.userBeforeBoot);
        assert.equal(beforeBoot.auth, false);
        assert.deepEqual(beforeBoot.user, {});
        assert.deepEqual(await tab.evaluate(() => JSON.parse(localStorage.getItem('user')).user), {});
    }
    assert.equal(requests.slice(beforeLogout).filter((path) => path === '/api/auth/logout').length, 1);

    stage('Starting and stopping impersonation clears other tabs and loads the correct identity');
    visitor = user;
    await page.goto(origin + '/admin/queue?review=all');
    await page.waitForSelector('.compact-card');
    await other.goto(origin + '/admin/users');
    const loginAs = '[title="Login as this user"]';
    await other.waitForSelector(loginAs);
    const changeSession = async (click) => {
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 5000 }),
            other.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 5000 }),
            click(),
        ]);
    };
    const beforeSwitch = requests.length;
    await other.click(loginAs);
    await other.waitForSelector('dialog[open]');
    await changeSession(() => other.click('dialog button[value="confirm"]'));
    for (const tab of [page, other]) {
        await tab.waitForFunction(() => document.body.innerText.includes('Viewing as test-contributor'));
        assert.equal(tab.url(), origin + '/');
        assert.equal(await tab.$('.compact-card'), null);
        assert.equal(await tab.evaluate(() => window.initialProps.user.id), member.id);
        assert.deepEqual(await tab.evaluate(() => JSON.parse(localStorage.getItem('user')).user.roles), []);
    }
    const returnToAdmin = () =>
        other.evaluate(() =>
            [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Return to Admin').click()
        );
    await changeSession(returnToAdmin);
    await other.waitForSelector(loginAs);
    assert.equal(new URL(other.url()).pathname, '/admin/users');
    assert.equal(page.url(), origin + '/');
    for (const tab of [page, other]) {
        assert.equal(await tab.evaluate(() => window.initialProps.user.id), user.id);
        assert.equal(await tab.evaluate(() => document.body.innerText.includes('Viewing as')), false);
    }
    assert.deepEqual(
        requests.slice(beforeSwitch).filter((path) => path.includes('impersonate') || path === '/api/auth/logout'),
        ['/api/admin/users/2/impersonate', '/api/impersonate/stop']
    );
    await other.close();
    stage(null);
} catch (error) {
    console.error('failed: ' + current, pageErrors);
    console.error(requests.filter((path) => !path.startsWith('/build/') || path === teamsChunk).slice(-12));
    throw error;
} finally {
    server.close();
    await browser.close();
}
