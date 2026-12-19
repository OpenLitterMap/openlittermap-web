// Run against a Vite production build. Serve only synthetic data and local assets.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import puppeteer from 'puppeteer';

const build = process.argv[2] || 'public/build';
const entry = JSON.parse(readFileSync(join(build, 'manifest.json')))['resources/js/app.js'];
const assets = new Set(readdirSync(join(build, 'assets')));
const user = { id: 1, name: 'Test Reviewer', roles: [{ name: 'superadmin' }], onboarding_completed_at: '2026-01-01' };
let visitor = user;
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
const requests = [];
const photoQueries = [];
let nextContributor = null;
const ireland = { id: 1, country: 'Ireland' };
const cork = { id: 7, state: 'Cork' };
const countriesUrl = '/api/admin/get-countries-with-photos';
const statesUrl = '/api/admin/get-states-with-photos';
const approvalUrl = '/api/admin/users/2/photo-approvals';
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
const complete = { ...preview, state: 'completed', approved: 607, skipped: 5, mail_status: 'accepted' };
const api = {
    [approvalUrl + '/preview']: preview,
    [approvalUrl + '/21/confirm']: { ...preview, state: 'running', approved: 98, skipped: 2, mail_status: 'pending' },
    [approvalUrl + '/21']: complete,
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
    '/api/tags/all': { categories: [], objects: [], brands: [], materials: [] },
    '/api/points': { type: 'FeatureCollection', features: [], meta: { page: 1, last_page: 2 } },
    '/api/clusters': { type: 'FeatureCollection', features: [] },
    '/api/points/123': { id: 123, lat: 0, lon: -8.47, name: 'Selected test point', verified: 0 },
};

const server = createServer((req, res) => {
    const { pathname: path, searchParams } = new URL(req.url, 'http://localhost');
    if (path === '/api/admin/photos') {
        const query = Object.fromEntries(searchParams);
        photoQueries.push(query);
        api[path].filter_context = {
            country: query.country_id === '1' ? ireland : null,
            state: query.state_id === '7' ? cork : null,
            user: query.user_id === '2' ? { id: 2, username: photo.user.username } : null,
        };
    }
    if (path === '/api/admin/review-overview' && searchParams.get('country_id') === '1') {
        res.setHeader('Content-Type', 'application/json');
        return res.end(
            JSON.stringify({
                ...api[path],
                locations: [
                    { id: 7, name: 'Cork', total: 1, people: 1 },
                    { id: null, name: null, total: 1, people: 1 },
                ],
            })
        );
    }
    if (path === statesUrl) assert.equal(searchParams.get('country_id'), '1');
    requests.push(path);
    if (path === '/admin' || path.startsWith('/admin/') || path === '/global' || path === '/') {
        res.setHeader('Content-Type', 'text/html');
        res.setHeader(
            'Content-Security-Policy',
            "connect-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'"
        );
        return res.end(`<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/build/${entry.css[0]}">
            <div id="app"></div><script>window.initialProps=${JSON.stringify({ auth: !!visitor, user: visitor, impersonating: visitor === user && !req.url.includes('no_banner') })};
            localStorage.setItem('user',JSON.stringify({auth:window.initialProps.auth,user:window.initialProps.user}))</script>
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
    if (path === '/api/admin/photos' && nextContributor && !searchParams.has('user_id')) {
        return res.end(
            JSON.stringify({
                ...api[path],
                approval_run: null,
                photos: { ...api[path].photos, data: [nextContributor], total: 1, from: 1 },
            })
        );
    }
    res.end(JSON.stringify(api[path] ?? {}));
});

const browser = await puppeteer.launch({ headless: true });
try {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const page = await browser.newPage();
    page.on('pageerror', (e) => console.error(e.message));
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
                    fourFit: list.scrollHeight <= list.clientHeight,
                    viewerHeight: box('main img').height,
                    panesFit: box('aside').bottom <= innerHeight && box('main img').bottom <= innerHeight,
                };
            });
            console.log(width, height, scale, state);
            if (process.env.QUEUE_SCREENSHOT)
                await page.screenshot({ path: `${process.env.QUEUE_SCREENSHOT}-${width}-${scale}.png` });
            await checkToolbar();
            assert.ok(state.pageFits && state.panesFit && state.viewerHeight > 250);
            assert.ok(state.fourFit);
        }
    }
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
    await page.click('.contributor');
    await clickButton('Trust & approve all');
    await page.waitForSelector('dialog[open]');
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Cancel');
    await page.keyboard.press('a');
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog', { hidden: true });
    assert.ok(!requests.includes(approvalUrl + '/21/confirm') && !requests.includes('/api/admin/verify'));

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
    await page.keyboard.press('m');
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
    await page.click('.contributor');
    await page.waitForFunction(() => document.body.innerText.includes('drafts first'));
    await page.reload();
    await page.setViewport({ width: 1024, height: 576, deviceScaleFactor: 1.25 });
    await page.waitForSelector('.contributor');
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
    await clickButton('Trust & approve up to');
    await page.waitForFunction(() => document.body.innerText.includes('100 of 612 checked'));
    api['/api/admin/photos'].approval_run = complete;
    Object.assign(api['/api/admin/photos'].photos, { data: [], total: 0, last_page: 1 });
    await page.waitForFunction(
        () => document.body.innerText.includes('No pending photos') && document.body.innerText.includes('607 approved'),
        { timeout: 10000 }
    );
    assert.equal(requests.filter((path) => path === approvalUrl + '/21/confirm').length, 1);
    await page.waitForFunction(() => !location.search);
    assert.deepEqual(photoQueries.at(-1), { page: '1', per_page: '20' });
    // The original contributor link still opens their completed review.
    await page.goto(originalUrl);
    await page.waitForFunction(() => document.body.innerText.includes('Email accepted'));
    const queue = api['/api/admin/photos'];
    queue.approval_run = null;
    Object.assign(queue.photos, { data: [{ ...openingPhoto, country_relation: ireland, user_pending: 1 }], total: 1 });
    await page.goto(originalUrl.split('?')[0]);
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
    await page.click('[aria-label="Remove user filter"]');
    await page.waitForSelector('.contributor');
    assert.deepEqual(photoQueries.at(-1), locationQuery);
    await selectContributor();

    api['/api/admin/verify'] = { success: true, approved: true };
    api[countriesUrl] = {};
    api[statesUrl] = [];
    Object.assign(queue.photos, { data: [], total: 0 });
    const emptyUserLink = new URL('/admin/queue?user_id=8691', page.url()).href;
    nextContributor = {
        ...openingPhoto,
        id: 725,
        user_id: 3,
        user: { id: 3, name: 'Next Contributor' },
        country_relation: ireland,
    };
    await clickButton('Approve photo');
    await page.waitForFunction(
        () => document.body.innerText.includes('Next Contributor') && !location.search.includes('user_id')
    );
    assert.deepEqual(photoQueries.at(-1), locationQuery);
    assert.equal(await page.$('[aria-label="Remove user filter"]'), null);
    const beforeEmptyLink = photoQueries.length;
    await page.goto(emptyUserLink);
    await page.waitForFunction(() => document.body.innerText.includes('Next Contributor') && !location.search);
    assert.deepEqual(photoQueries.slice(beforeEmptyLink), [
        { user_id: '8691', page: '1', per_page: '20' },
        { page: '1', per_page: '20' },
    ]);
    assert.equal(await page.$('[aria-label="Remove user filter"]'), null);
    nextContributor = null;
    await page.goto(new URL('/admin/queue?country_id=1&state_id=7', page.url()).href);
    await page.waitForFunction(() => document.body.innerText.includes('No pending photos'));
    await clickButton('Filters');
    await page.waitForFunction(() =>
        ['Ireland (0)', 'Cork (0)'].every(
            (name, i) => document.querySelectorAll('form select')[i]?.selectedOptions[0]?.textContent.trim() === name
        )
    );
    // The URL can change before the server sees the new selection.
    const selectFilters = (label) =>
        Promise.all([
            page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/photos'),
            clickButton(label),
        ]);
    await selectFilters('Clear all filters');
    await page.waitForFunction(() => !location.search);
    assert.deepEqual(photoQueries.at(-1), { page: '1', per_page: '20' });
    await page.click(trigger);
    await page.waitForSelector('dialog[open] table');
    await clickButton('Ireland');
    await page.waitForFunction(() => document.querySelector('dialog')?.textContent.includes('Cork'));
    await selectFilters('Cork');
    await page.waitForFunction(() => location.search.includes('state_id=7'));
    assert.deepEqual(photoQueries.at(-1), locationQuery);
    await page.waitForSelector(trigger + ':not(:disabled)');
    await page.click(trigger);
    await page.waitForSelector('dialog[open] table');
    await clickButton('Ireland');
    await page.waitForFunction(() => document.querySelector('dialog')?.textContent.includes('Unknown state'));
    await selectFilters('Unknown state');
    await page.waitForFunction(() => location.search.includes('missing_location=state'));
    assert.deepEqual(photoQueries.at(-1), { country_id: '1', missing_location: 'state', page: '1', per_page: '20' });
    await page.reload();
    await page.waitForSelector(trigger + ':not(:disabled)');
    await clickButton('Filters');
    await page.waitForFunction(() => document.querySelector('#filter-state_id')?.value === 'unknown');
    const origin = new URL(page.url()).origin;
    visitor = { ...user, roles: [{ name: 'admin' }] };
    await page.goto(origin + '/admin');
    await page.waitForSelector(trigger);
    assert.equal(page.url(), origin + '/admin/queue');

    for (const [account, path] of [
        [null, '/admin'],
        [null, '/admin/queue?user_id=42'],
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
    console.log('Admin landing page and guest, member and helper redirects passed');
    console.log('Verification shortcut guide, focus and magnifier alignment passed');
    console.log('Dashboard focus, keyboard isolation, named and unknown state selection passed');
    console.log('State and user filtering, reload, removal and empty locations passed');
    console.log('Queue layout, map popup, drafts, scrolling, bulk confirmation, progress and reload passed');
} catch (error) {
    console.error(requests.filter((path) => !path.startsWith('/build/')).slice(-22));
    throw error;
} finally {
    server.close();
    await browser.close();
}
