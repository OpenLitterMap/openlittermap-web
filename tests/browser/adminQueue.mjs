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
    '/check-auth': { success: true },
    '/api/user/profile/refresh': { user, stats: { xp: 0 } },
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
    const path = new URL(req.url, 'http://localhost').pathname;
    requests.push(path);
    if (path === '/admin/queue' || path === '/global') {
        res.setHeader('Content-Type', 'text/html');
        res.setHeader(
            'Content-Security-Policy',
            "connect-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'"
        );
        return res.end(`<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/build/${entry.css[0]}">
            <div id="app"></div><script>window.initialProps=${JSON.stringify({ auth: true, user, impersonating: !req.url.includes('no_banner') })};
            localStorage.setItem('user',JSON.stringify({auth:true,user:window.initialProps.user}))</script>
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
            '<svg xmlns="http://www.w3.org/2000/svg" width="450" height="800"><rect width="450" height="800" fill="#64748b"/><circle cx="225" cy="400" r="90" fill="#cbd5e1"/></svg>'
        );
    }
    res.setHeader('Content-Type', 'application/json');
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
                    toolbarFits: [...document.querySelectorAll('.review-bar button')].every(
                        (button) => button.getBoundingClientRect().right <= innerWidth
                    ),
                    fourFit: list.scrollHeight <= list.clientHeight,
                    viewerHeight: box('main img').height,
                    panesFit: box('aside').bottom <= innerHeight && box('main img').bottom <= innerHeight,
                };
            });
            console.log(width, height, scale, state);
            if (process.env.QUEUE_SCREENSHOT)
                await page.screenshot({ path: `${process.env.QUEUE_SCREENSHOT}-${width}-${scale}.png` });
            assert.ok(state.pageFits && state.toolbarFits && state.panesFit && state.viewerHeight > 250);
            assert.ok(state.fourFit);
        }
    }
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
    assert.ok(
        await page.evaluate(() =>
            [...document.querySelectorAll('.review-bar button')].every(
                (b) => b.getBoundingClientRect().right <= innerWidth
            )
        )
    );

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
    await page.reload();
    await page.waitForFunction(() => document.body.innerText.includes('Email accepted'));
    console.log('Queue layout, map popup, drafts, scrolling, bulk confirmation, progress and reload passed');
} catch (error) {
    console.error(requests.filter((path) => !path.startsWith('/build/')).slice(-22));
    throw error;
} finally {
    server.close();
    await browser.close();
}
