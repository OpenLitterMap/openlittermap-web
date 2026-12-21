// Run with node tests/browser/globalMap.mjs [Vite build directory]. No application database is needed.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { createServer } from 'node:http';
import { join } from 'node:path';
import { launchChrome } from './chrome.mjs';

const build = process.argv[2] || 'public/build';
const manifest = JSON.parse(readFileSync(join(build, 'manifest.json')));
const entry = manifest['resources/js/app.js'];
const assets = new Set(readdirSync(join(build, 'assets')));
const feature = (properties) => ({
    type: 'Feature',
    geometry: { type: 'Point', coordinates: [-8.47, 51.9] },
    properties,
});
const pending = feature({ id: 123, verified: 0, datetime: '2026-12-20T14:00:00Z', username: 'Example' });
const clusters = { type: 'FeatureCollection', features: [feature({ cluster: true, point_count: 382541 })] };
let holdPage;
let holdSummary;
let failSummary = false;
let summaryEnabled = true;
let summaryCount;
const summaryRequests = [];
let stale;
let viewportTotal;
let statsCacheControl;
let clusterRequests = 0;
let statsRequests = 0;
const server = createServer(async (req, res) => {
    const { pathname, searchParams } = new URL(req.url, 'http://localhost');
    if (pathname === '/global' || pathname === '/') {
        res.setHeader('Content-Type', 'text/html');
        res.setHeader('Content-Security-Policy', "connect-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'");
        return res.end(`<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/build/${entry.css[0]}">
            <div id="app"></div><script src="/js/session-sync.js"></script>
            <script>window.mapSummaryEnabled=${summaryEnabled};window.initialProps={auth:false,user:null}</script><script type="module" src="/build/${entry.file}"></script>`);
    }
    const asset = pathname.split('/').pop();
    if (assets.has(asset) || pathname === '/js/session-sync.js') {
        res.setHeader('Content-Type', asset.endsWith('.css') ? 'text/css' : 'text/javascript');
        return res.end(readFileSync(assets.has(asset) ? join(build, 'assets', asset) : 'public/js/session-sync.js'));
    }
    res.setHeader('Content-Type', 'application/json');
    if (pathname === '/api/clusters') {
        clusterRequests++;
        return res.end(JSON.stringify(clusters));
    }
    if (pathname === '/api/map/summary') {
        summaryRequests.push(searchParams);
        if (failSummary) {
            res.statusCode = 503;
            return res.end('{}');
        }
        const photos = summaryCount ?? (Number(searchParams.get('zoom')) < 17 ? 382541 : 3821);
        const held = holdSummary;
        if (held) await held.promise;
        return res.end(JSON.stringify({ photos, brands: 359, people: held ? 4 : 1599, teams: 127 }));
    }
    if (pathname === '/api/points/stats') {
        statsRequests++;
        statsCacheControl = req.headers['cache-control'];
        return res.end(JSON.stringify({ data: {
            counts: { photos: 200, users: 1, total_objects: 215, picked_up: 60, not_picked_up: 140 },
            by_category: [{ key: 'smoking', qty: 25 }],
            time_histogram: [],
            meta: { truncated: true, max_results: 1000, total_count: 1550 },
        } }));
    }
    if (pathname === '/api/points/123') {
        return res.end(JSON.stringify({ ...pending.properties, lat: 51.9, lon: -8.47 }));
    }
    if (pathname === '/api/points') {
        const page = Number(searchParams.get('page') || 1);
        if (page === 2 && holdPage) await holdPage.promise;
        const cachedEmpty = stale && req.headers['cache-control'] !== 'no-cache';
        const total = cachedEmpty ? 0 : viewportTotal ?? (Number(searchParams.get('zoom')) === 18 ? 4200 : 3821);
        const capped = Math.min(total, 2500);
        const lastPage = Math.max(1, Math.ceil(capped / 250));
        const empty = !total || page > lastPage;
        const from = empty ? null : (page - 1) * 250 + 1;
        const to = empty ? null : Math.min(page * 250, capped);
        const counts = { page, per_page: 250, last_page: lastPage, total: capped, total_matching: total };
        return res.end(JSON.stringify({
            type: 'FeatureCollection', features: empty ? [] : [pending], ...counts, from, to,
            meta: { ...counts, from_item: from, to_item: to, from: searchParams.has('year') ? '2026-01-01' : null, to: null },
        }));
    }
    res.end('{}');
});

const browser = await launchChrome({ headless: true, args: ['--enable-unsafe-swiftshader'] });
try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.setDefaultTimeout(6000);
    const ready = async (label) => {
        await page.waitForFunction(text =>
            document.querySelector('.map-readout:not(.map-readout--dim)')?.innerText.includes(text), {}, label);
    };
    const visit = async (width, query, label) => {
        await page.setViewport({ width, height: 800 });
        await page.goto('http://127.0.0.1:' + server.address().port + '/global?lat=51.9&lon=-8.47&' + query);
        await ready(label);
    };
    const separate = async (a, b) => {
        const overlaps = await page.evaluate((left, right) => {
            const x = document.querySelector(left).getBoundingClientRect();
            const y = document.querySelector(right).getBoundingClientRect();
            return x.left < y.right && x.right > y.left && x.top < y.bottom && x.bottom > y.top;
        }, a, b);
        assert.equal(overlaps, false, a + ' overlaps ' + b);
    };

    await visit(1024, 'zoom=19&open=true&photo=123', 'Showing 1–250');
    await page.waitForSelector('.leaflet-popup-content');
    await page.waitForFunction(() => document.querySelector('.leaflet-popup-content').getBoundingClientRect().left >= 400);
    await separate('.map-readout', '.pagination-controls');
    await separate('.leaflet-popup-content', '.map-drawer.open .drawer-content');
    assert.match(await page.$eval('.drawer-content', el => el.innerText), /3,821\s+Data points/);

    const overview = await page.$eval('.drawer-content', el => el.innerText);
    assert.match(overview, /Based on the first 1,000 photos/);
    assert.match(overview, /Brand mentions \(top 30\)/);
    assert.match(overview, /Contributors to verified photos/);

    await visit(360, 'zoom=19&year=2026&open=true&photo=123', 'Showing 1–250');
    await separate('.map-readout', '.pagination-controls');
    await separate('.map-readout', '.leaflet-control-zoom');
    await separate('.pagination-controls', '.drawer-content');
    await page.waitForSelector('.leaflet-popup-content');
    // Both controls move as the bottom sheet collapses. Wait until their final positions before clicking.
    await page.waitForFunction(() => {
        const drawer = document.querySelector('.map-drawer.mobile').getBoundingClientRect();
        const readout = document.querySelector('.map-readout').getBoundingClientRect();
        const popup = document.querySelector('.leaflet-popup-content').getBoundingClientRect();
        return drawer.height === 60 && Math.abs(drawer.top - readout.bottom - 22) < 0.1 && popup.bottom <= readout.top;
    });
    await separate('.leaflet-popup-content', '.pagination-controls');
    await separate('.leaflet-popup-content', '.map-readout');
    await page.click('.map-readout__info');
    await page.waitForSelector('.map-readout__note');
    await page.click('.map-readout__info');
    await page.waitForSelector('.pagination-btn:last-child:enabled');
    await page.click('.pagination-btn:last-child');
    await ready('Showing 251–500');
    await page.waitForFunction(() => document.querySelector('.leaflet-popup-content')?.innerText.includes('Awaiting verification'));

    await visit(1280, 'zoom=19&open=true', '3,821');
    const beforeFilter = statsRequests;
    const category = '.drawer-body section:last-child .cursor-pointer';
    await page.click(category);
    await ready('3,821 verified data points');
    assert.equal(statsRequests, beforeFilter + 1);
    await page.click(category);
    await page.waitForFunction(() => !location.search.includes('filter='));
    await ready('3,821 data points');
    assert.equal(statsRequests, beforeFilter + 2);

    await visit(1280, 'zoom=19&open=false', '3,821');
    holdPage = Promise.withResolvers();
    const delayed = page.waitForRequest(req => req.url().includes('/api/points?') && req.url().includes('page=2'));
    await page.click('.pagination-btn:last-child');
    await delayed;
    await page.click('.leaflet-control-zoom-out');
    await ready('4,200');
    holdPage.resolve();
    await page.waitForNetworkIdle();
    assert.match(await page.$eval('.map-readout', el => el.innerText), /4,200/);
    assert.match(await page.$eval('.pagination-info', el => el.innerText), /Page 1/);

    // Keep a valid page on short pans, then recover when the viewport loses page two.
    viewportTotal = 300;
    await visit(1280, 'zoom=19&open=false&page=2', 'Showing 251–300');
    const canvas = '.leaflet-overlay-pane canvas';
    await page.waitForSelector(canvas);
    const pan = async () => {
        await page.focus('#openlittermap');
        await page.keyboard.press('ArrowRight');
    };
    viewportTotal = 240;
    await pan();
    await ready('240 data points');
    assert.equal(new URL(page.url()).searchParams.has('page'), false);
    assert.equal(await page.$('.pagination-controls'), null);
    await page.waitForSelector(canvas);
    viewportTotal = 0;
    await pan();
    await ready('No data points here yet');
    assert.equal(await page.$(canvas), null);
    viewportTotal = undefined;

    stale = true;
    await visit(1280, 'zoom=17&open=false&photo=123', '3,821');
    await page.waitForSelector('.leaflet-popup-content');
    assert.equal(statsCacheControl, 'no-cache');
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: async link => { window.copiedLink = link; } },
        });
    });
    await page.click('.popup-copy-btn');
    await page.waitForSelector('.popup-copy-btn--copied');
    assert.equal(new URL(await page.evaluate(() => window.copiedLink)).searchParams.get('photo'), '123');
    stale = false;

    await visit(360, 'zoom=16&year=2026', 'zoom in to apply filters');
    await separate('.map-readout', '.leaflet-control-zoom');
    await page.evaluate(() => {
        window.emptyStates = [];
        new MutationObserver(() => {
            const text = document.querySelector('.map-readout')?.innerText;
            if (text?.includes('No matching') || text?.includes('No data')) window.emptyStates.push(text);
        }).observe(document.querySelector('.global-map-container'), { childList: true, subtree: true, characterData: true });
    });
    await page.click('.leaflet-control-zoom-in');
    await ready('3,821');
    assert.deepEqual(await page.evaluate(() => window.emptyStates), []);

    await visit(1280, 'zoom=5', '382,541');
    const before = clusterRequests;
    await page.evaluate(async () => {
        const router = document.querySelector('#app').__vue_app__.config.globalProperties.$router;
        const original = location.pathname + location.search;
        await router.push('/');
        await router.push(original);
    });
    await ready('382,541');
    assert.equal(clusterRequests, before + 1);
    assert.equal(summaryRequests.length, 0, 'collapsed summaries should not issue a request');
    const toggle = '.summary-toggle';
    const panel = '.summary-panel';
    const visible = async () => page.waitForFunction(selector =>
        document.querySelector(selector)?.innerText.includes('1,599'), {}, panel);
    summaryCount = 382542;
    await page.click(toggle);
    await visible();
    assert.equal(await page.$eval(panel, el => el.innerText.trim()), await page.$eval(`${panel} dl`, el => el.innerText.trim()),
        'only the metrics should appear when the summary and map totals differ');
    await ready('382,541');
    summaryCount = 382541;
    assert.deepEqual(await page.$$eval(`${panel} dt`, labels => labels.map(el => el.textContent.trim())),
        ['Brands identified', 'People', 'Teams']);
    assert.equal(summaryRequests[0].get('zoom'), '5');
    await page.waitForFunction(selector => {
        const panel = document.querySelector(selector).getBoundingClientRect();
        const readout = document.querySelector('.map-readout').getBoundingClientRect();
        return panel.left < 20 && panel.bottom <= readout.top && readout.bottom > innerHeight - 60;
    }, {}, panel);
    const first = summaryRequests.length;
    await pan();
    await page.waitForNetworkIdle();
    assert.equal(summaryRequests.length, first + 1);
    await visible();
    summaryCount = undefined;
    await visit(360, 'zoom=16&year=2026', 'zoom in to apply filters');
    await visible();
    assert.equal(summaryRequests.at(-1).has('year'), false);
    await separate(panel, '.leaflet-control-zoom');
    await visit(360, 'zoom=19&year=2026', '3,821');
    await visible();
    assert.equal(summaryRequests.at(-1).get('year'), '2026');
    await separate(panel, '.pagination-controls');
    await separate('.map-readout', '.map-drawer.mobile');
    const beforePage = summaryRequests.length;
    await page.click('.pagination-btn:last-child');
    await ready('Showing 251–500');
    await visible();
    assert.equal(summaryRequests.length, beforePage);
    await page.click(toggle);
    failSummary = true;
    await page.click(toggle);
    await page.waitForSelector(`${panel} .retry`);
    failSummary = false;
    // The source count belongs in JSON and must be a non-negative integer.
    summaryCount = -1;
    const invalid = page.waitForResponse(res => res.url().includes('/api/map/summary'));
    await page.click(`${panel} .retry`);
    await invalid;
    await page.waitForSelector(`${panel} .retry`);
    assert.equal(await page.$(`${panel} dd`), null);
    summaryCount = undefined;
    await page.click(`${panel} .retry`);
    await visible();
    await page.click(toggle);
    holdSummary = Promise.withResolvers();
    const waiting = page.waitForRequest(req => req.url().includes('/api/map/summary'));
    await page.click(toggle);
    await waiting;
    await page.click(toggle);
    await page.waitForSelector(panel, { hidden: true });
    // Reopen before the old response arrives. Its four people must never replace 1,599.
    const late = holdSummary;
    holdSummary = null;
    await page.click(toggle);
    await visible();
    late.resolve();
    await page.waitForNetworkIdle();
    assert.deepEqual(await page.$$eval(`${panel} dd`, els => els.map(el => el.textContent)), ['359', '1,599', '127']);

    // The disabled build must ignore even a previously saved open preference.
    summaryEnabled = false;
    const beforeDisabled = summaryRequests.length;
    await visit(1280, 'zoom=5', '382,541');
    assert.equal(await page.$(toggle), null);
    await visit(360, 'zoom=19&open=true', '3,821');
    await page.waitForNetworkIdle();
    assert.equal(await page.$(panel), null);
    assert.equal(await page.$(toggle), null);
    assert.equal(summaryRequests.length, beforeDisabled);
    assert.match(await page.$eval('.drawer-content', el => el.innerText), /Total Brands/);
    assert.deepEqual(errors, []);
    console.log('Global map browser checks passed');
} finally {
    holdPage?.resolve();
    holdSummary?.resolve();
    await browser.close();
    server.close();
}
