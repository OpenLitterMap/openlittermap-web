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
let failTimeline = false;
let summaryEnabled = true;
let holdYear;
let failYear = false;
let yearRequests = 0;
let statsYear;
let pointsYear;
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
            <script>window.mapYears=[2017,2026];window.mapSummaryEnabled=${summaryEnabled};window.initialProps={auth:false,user:null}</script><script type="module" src="/build/${entry.file}"></script>`);
    }
    const asset = pathname.split('/').pop();
    if (assets.has(asset) || pathname === '/js/session-sync.js') {
        res.setHeader('Content-Type', asset.endsWith('.css') ? 'text/css' : 'text/javascript');
        return res.end(readFileSync(assets.has(asset) ? join(build, 'assets', asset) : 'public/js/session-sync.js'));
    }
    res.setHeader('Content-Type', 'application/json');
    if (pathname === '/api/clusters/years') {
        yearRequests++;
        if (failTimeline) {
            res.statusCode = 503;
            return res.end('{}');
        }
        return res.end(JSON.stringify(Array.from({ length: 10 }, (_, i) => ({ year: 2017 + i, photos: i * 1200 }))));
    }
    if (pathname === '/api/clusters') {
        clusterRequests++;
        const year = Number(searchParams.get('year'));
        if (year) {
            if (year === 2020 && holdYear) await holdYear.promise;
            if (failYear) {
                res.statusCode = 503;
                return res.end('{}');
            }
            return res.end(JSON.stringify({ type: 'FeatureCollection', features: year === 2017 ? [] :
                [feature({ cluster: true, point_count: year })] }));
        }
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
        return res.end(JSON.stringify({ photos, brands: held ? 2 : 359, people: held ? 4 : 1599, teams: 127 }));
    }
    if (pathname === '/api/points/stats') {
        statsRequests++;
        statsYear = searchParams.get('year');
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
        pointsYear = searchParams.get('year');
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
    page.on('pageerror', error => {
        console.error('Map page error:', error);
        errors.push(error.message);
    });
    page.setDefaultTimeout(6000);
    // Locators wait for a stable, enabled target and retry transient coverage without bypassing hit testing.
    const click = async selector => {
        try {
            await page.locator(selector).click();
        } catch (cause) {
            const blocker = await page.evaluate(selector => {
                const target = document.querySelector(selector);
                if (!target) return 'target missing';
                const { left, top, width, height } = target.getBoundingClientRect();
                const hit = document.elementFromPoint(left + width / 2, top + height / 2);
                return hit?.outerHTML.slice(0, 180) ?? 'outside viewport';
            }, selector);
            throw new Error(`Could not click ${selector} on ${page.url()}. Hit target: ${blocker}`, { cause });
        }
    };
    const ready = async (label) => {
        // The count can render while the loader still intercepts clicks or the drawer moves the controls.
        await page.waitForFunction(text => {
            const readout = document.querySelector('.map-readout:not(.map-readout--dim), .point-controls[aria-busy=false]');
            if (!readout?.innerText.includes(text) || document.querySelector('.leaflet-pan-anim')) return false;
            const controls = document.querySelectorAll('.map-controls, .map-drawer, .drawer-content');
            return [...controls].every(el => el.getAnimations().length === 0);
        }, {}, label);
        await page.waitForSelector('.vl-overlay.vl-full-page', { hidden: true });
    };
    const visit = async (width, query, label) => {
        await page.setViewport({ width, height: 800 });
        await page.goto('http://127.0.0.1:' + server.address().port + '/global?lat=51.9&lon=-8.47&' + query);
        // Linked photos open on the next frame and can trigger a second update via Leaflet auto-pan.
        if (new URLSearchParams(query).has('photo')) {
            await page.waitForSelector('.leaflet-popup-content', { visible: true });
        }
        await ready(label);
        if (Number(new URLSearchParams(query).get('zoom')) >= 17) {
            assert.equal(await page.$('.map-controls'), null);
            assert.ok(await page.$('.drawer-content .point-controls'));
        }
    };
    // Read the populated overview in one browser operation so a refresh cannot swap in the loading state.
    const drawerOverview = () => page.locator(() =>
        document.querySelector('.drawer-content:has(.drawer-body section)')?.innerText
    ).wait();
    const separate = async (a, b) => {
        const overlaps = await page.evaluate((left, right) => {
            const x = document.querySelector(left).getBoundingClientRect();
            const y = document.querySelector(right).getBoundingClientRect();
            return x.left < y.right && x.right > y.left && x.top < y.bottom && x.bottom > y.top;
        }, a, b);
        assert.equal(overlaps, false, a + ' overlaps ' + b);
    };

    const waitForCollapsedDrawer = () => page.waitForFunction(() => {
        const drawer = document.querySelector('.map-drawer.mobile').getBoundingClientRect();
        const popup = document.querySelector('.leaflet-popup-content').getBoundingClientRect();
        return drawer.height === 60 && popup.bottom <= drawer.top;
    });

    await visit(1024, 'zoom=19&open=true&photo=123', 'Showing 1–250');
    await page.waitForFunction(() => document.querySelector('.leaflet-popup-content')?.getBoundingClientRect().left >= 400);
    await separate('.year-controls', '.pagination-controls');
    await separate('.leaflet-popup-content', '.map-drawer.open .drawer-content');

    const overview = await drawerOverview();
    assert.match(overview, /3,821\s+Data points/);
    assert.match(overview, /Based on the first 1,000 photos/);
    assert.match(overview, /Brand mentions \(top 30\)/);
    assert.match(overview, /Contributors to verified photos/);

    await visit(360, 'zoom=19&year=2026&open=true&photo=123', 'Showing 1–250');
    await waitForCollapsedDrawer();
    await separate('.leaflet-popup-content', '.map-drawer.mobile');
    await click('.mobile-drag-handle');
    await page.waitForFunction(() => document.querySelector('.map-drawer.mobile').offsetHeight === 400);
    await separate('.year-controls', '.pagination-controls');
    // Leaflet keeps the previous popup in the DOM during its exit transition.
    const oldPopup = await page.waitForSelector('.leaflet-popup-content');
    await click('.pagination-btn:last-child');
    await ready('Showing 251–500');
    await page.waitForFunction(previous => !previous.isConnected &&
        document.querySelector('.leaflet-popup-content')?.innerText.includes('Awaiting verification'), {}, oldPopup);
    await oldPopup.dispose();

    await visit(1280, 'zoom=19&open=true', '3,821');
    const beforeFilter = statsRequests;
    const category = '.drawer-body section:last-child .cursor-pointer';
    await click(category);
    await ready('3,821 verified data points');
    assert.equal(statsRequests, beforeFilter + 1);
    await click(category);
    await page.waitForFunction(() => !location.search.includes('filter='));
    await ready('3,821 data points');
    assert.equal(statsRequests, beforeFilter + 2);

    await visit(1280, 'zoom=19&open=false', '3,821');
    await click('.drawer-toggle');
    holdPage = Promise.withResolvers();
    await Promise.all([
        page.waitForRequest(req => req.url().includes('/api/points?') && req.url().includes('page=2')),
        click('.pagination-btn:last-child'),
    ]);
    await click('.drawer-toggle');
    await click('.leaflet-control-zoom-out');
    await ready('4,200');
    holdPage.resolve();
    await page.waitForNetworkIdle();
    assert.match(await page.$eval('.point-controls', el => el.innerText), /4,200/);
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
    assert.equal(statsCacheControl, 'no-cache');
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: async link => { window.copiedLink = link; } },
        });
    });
    await click('.popup-copy-btn');
    await page.waitForSelector('.popup-copy-btn--copied');
    assert.equal(new URL(await page.evaluate(() => window.copiedLink)).searchParams.get('photo'), '123');
    stale = false;

    await visit(360, 'zoom=16&username=alex', 'Zoom in to apply point filters');
    await separate('.map-readout', '.leaflet-control-zoom');
    await page.evaluate(() => {
        window.emptyStates = [];
        new MutationObserver(() => {
            const text = document.querySelector('.map-readout, .point-controls')?.innerText;
            if (text?.includes('No matching') || text?.includes('No data')) window.emptyStates.push(text);
        }).observe(document.querySelector('.global-map-container'), { childList: true, subtree: true, characterData: true });
    });
    await click('.leaflet-control-zoom-in');
    await ready('3,821');
    assert.deepEqual(await page.evaluate(() => window.emptyStates), []);
    assert.equal(await page.$('.map-controls'), null);
    await click('.leaflet-control-zoom-out');
    await ready('Zoom in to apply point filters');
    assert.equal(await page.$('.point-controls'), null);

    await visit(1280, 'zoom=5', '382,541');
    await ready('359 brands');
    const before = clusterRequests;
    const beforeRemount = summaryRequests.length;
    summaryCount = 382542;
    await page.evaluate(async () => {
        const router = document.querySelector('#app').__vue_app__.config.globalProperties.$router;
        const original = location.pathname + location.search;
        await router.push('/');
        await router.push(original);
    });
    await ready('1 cluster · 382,541 data points · 359 brands');
    assert.equal(clusterRequests, before + 1);
    assert.equal(summaryRequests.length, beforeRemount + 1);
    const toggle = 'button.overview-counts';
    const panel = '.summary-panel';
    const visible = async () => page.waitForFunction(selector =>
        document.querySelector(selector)?.innerText.includes('1,599'), {}, panel);
    await click(toggle);
    await visible();
    assert.equal(summaryRequests.length, beforeRemount + 1, 'opening reuses the loaded summary');
    assert.equal(await page.$eval(panel, el => el.innerText.trim()), await page.$eval(`${panel} dl`, el => el.innerText.trim()),
        'only the metrics should appear when the summary and map totals differ');
    await ready('382,541');
    summaryCount = 382541;
    assert.deepEqual(await page.$$eval(`${panel} dt`, labels => labels.map(el => el.textContent.trim())),
        ['Brands identified', 'People', 'Teams']);
    assert.equal(summaryRequests.at(-1).get('zoom'), '5');
    await page.waitForFunction(selector => {
        const panel = document.querySelector(selector).getBoundingClientRect();
        const readout = document.querySelector('.map-readout').getBoundingClientRect();
        const header = document.querySelector('.overview-header').getBoundingClientRect();
        return readout.left < 20 && panel.top >= header.bottom && panel.bottom <= readout.bottom &&
            panel.right <= readout.right && readout.bottom > innerHeight - 60;
    }, {}, panel);
    const first = summaryRequests.length;
    // The map can be network-idle during Leaflet's pan and the subsequent debounce.
    await Promise.all([
        page.waitForResponse(res => res.url().includes('/api/map/summary?')),
        pan(),
    ]);
    await page.waitForNetworkIdle();
    assert.equal(summaryRequests.length, first + 1);
    await visible();
    summaryCount = undefined;
    await visit(360, 'zoom=16&year=2026', '2,026 data points');
    await visible();
    assert.equal(summaryRequests.at(-1).get('year'), '2026');
    await separate(panel, '.leaflet-control-zoom');
    const beforePoints = summaryRequests.length;
    await click('.leaflet-control-zoom-in');
    await ready('Showing 1–250');
    assert.equal(await page.$('.map-controls'), null);
    await page.waitForFunction(() => document.querySelector('.map-drawer.mobile').offsetHeight === 400);
    await click('.pagination-btn:last-child');
    await ready('Showing 251–500');
    assert.equal(summaryRequests.length, beforePoints);
    await click('.leaflet-control-zoom-out');
    await ready('2,026 data points');
    await visible();
    await click(toggle);
    await ready('2,026 data points · 359 brands');
    failSummary = true;
    await visit(360, 'zoom=16&year=2026', '2,026 data points');
    await click(toggle);
    await page.waitForSelector(`${panel} .retry`);
    failSummary = false;
    // The source count belongs in JSON and must be a non-negative integer.
    summaryCount = -1;
    await Promise.all([
        page.waitForResponse(res => res.url().includes('/api/map/summary?')),
        click(`${panel} .retry`),
    ]);
    await page.waitForSelector(`${panel} .retry`);
    assert.equal(await page.$(`${panel} dd`), null);
    summaryCount = undefined;
    await click(`${panel} .retry`);
    await visible();
    await click(toggle);
    holdSummary = Promise.withResolvers();
    await Promise.all([
        page.waitForRequest(req => req.url().includes('/api/map/summary?')),
        pan(),
    ]);
    assert.doesNotMatch(await page.$eval(toggle, el => el.innerText), /brands/);
    // Move again before the old response arrives. Its brands and people must be ignored.
    const late = holdSummary;
    holdSummary = null;
    await pan();
    await ready('359 brands');
    late.resolve();
    await page.waitForNetworkIdle();
    await ready('359 brands');
    await click(toggle);
    await visible();
    assert.deepEqual(await page.$$eval(`${panel} dd`, els => els.map(el => el.textContent.trim())), ['359', '1,599', '127']);

    await click(toggle);
    await page.waitForSelector(panel, { hidden: true });
    const beforePicker = yearRequests;

    // The picker and timeline remain available without summary metrics.
    summaryEnabled = false;
    const beforeDisabled = summaryRequests.length;
    await visit(1280, 'zoom=5', '382,541');
    assert.equal(await page.$eval(toggle, el => el.getAttribute('aria-expanded')), 'false');
    assert.doesNotMatch(await page.$eval(toggle, el => el.innerText), /brands/);
    await visit(360, 'zoom=19&open=true', '3,821');
    await page.waitForNetworkIdle();
    assert.equal(await page.$(panel), null);
    assert.equal(summaryRequests.length, beforeDisabled);
    assert.match(await drawerOverview(), /Total Brands/);
    assert.ok(await page.$('.year-controls'));
    const openYearPicker = async () => {
        await click('.year-trigger');
        await page.waitForSelector('.year-options button:focus', { visible: true });
    };
    const selectYear = async year => {
        await openYearPicker();
        await click(`.year-options [value="${year}"]`);
        await page.waitForSelector('.year-options', { hidden: true });
    };
    const query = () => new URL(page.url()).searchParams;
    const allTime = () => page.$eval('.all-years', el => el.getAttribute('aria-pressed'));
    await visit(320, 'zoom=5', '382,541 data points');
    assert.equal(await page.$eval('.all-years', el => el.innerText.trim()), 'All time');
    assert.equal(await allTime(), 'true');
    await separate('.all-years', '.year-picker');
    await openYearPicker();
    assert.equal(await page.$$eval('.year-options button', buttons => buttons.length), 10);
    assert.equal(await page.$eval('.year-options', el => el.scrollWidth <= el.clientWidth), true);
    assert.equal(await page.evaluate(() => document.activeElement.value), '2026');
    await page.keyboard.press('ArrowDown');
    assert.equal(await page.evaluate(() => document.activeElement.value), '2021');
    await page.keyboard.press('Escape');
    assert.equal(await page.$eval('.year-trigger', el => document.activeElement === el), true);
    assert.equal(query().has('year'), false);
    await click('[aria-label="Previous year"]');
    await ready('2,026 data points');
    assert.equal(await allTime(), 'false');
    assert.equal(query().get('year'), '2026');
    await click('.all-years');
    await ready('382,541 data points');
    assert.equal(await allTime(), 'true');
    assert.equal(query().has('year'), false);
    await click('[aria-label="Next year"]');
    await ready('No data points in 2017');
    assert.equal(yearRequests, beforePicker);
    await visit(360, 'zoom=19&fromDate=2020-01-01&toDate=2020-01-31', 'Showing 1–250');
    assert.equal(await allTime(), 'false');
    // Clearing the date range leaves the page label unchanged. Wait for fresh points.
    await Promise.all([
        page.waitForResponse(res => res.url().includes('/api/points?')),
        click('.all-years'),
    ]);
    await ready('Showing 1–250');
    assert.equal(await allTime(), 'true');
    assert.equal(query().has('fromDate'), false);
    assert.equal(query().has('toDate'), false);
    summaryEnabled = true;
    await visit(360, 'zoom=5&year=2027', 'This year is unavailable');
    assert.equal(query().has('year'), false);
    await visit(360, 'zoom=5&year=2021&fromDate=2020-12-01', '2,021 data points');
    assert.equal(query().has('fromDate'), false);
    assert.equal(yearRequests, beforePicker);
    assert.equal(await page.$('.map-readout__secondary'), null);
    await ready('2,021 data points · 359 brands');
    assert.equal(summaryRequests.at(-1).get('year'), '2021');
    const anchor = await page.$eval('.map-readout', el => el.getBoundingClientRect().bottom);
    await click(toggle);
    await visible();
    assert.equal(summaryRequests.at(-1).get('year'), '2021');
    await page.waitForSelector('.year-bars button');
    await separate('.year-chart', panel);
    assert.ok(await page.evaluate(() => {
        const [header, stats, chart, picker] = ['.overview-header', '.summary-panel', '.year-chart', '.year-controls']
            .map(selector => document.querySelector(selector).getBoundingClientRect());
        return picker.bottom <= header.top && header.bottom <= stats.top && stats.bottom <= chart.top;
    }), 'year controls must precede the counts, metrics and worldwide timeline');
    await separate('.map-readout', '.leaflet-control-zoom');
    assert.deepEqual(await page.$$eval('.year-bars .bar-year', labels => labels.map(el => el.textContent.trim())),
        ['17', '18', '19', '20', '21', '22', '23', '24', '25', '26']);
    await click('.year-bars button:nth-child(3)');
    await ready('2,019 data points');
    assert.equal(query().get('year'), '2019');
    assert.match(await page.$eval('.year-bars [aria-pressed=true]', el => el.getAttribute('aria-label')), /^2019/);
    assert.equal(await page.$eval('.year-trigger', el => el.textContent.trim()), '2019');
    assert.equal(await page.$eval('.map-readout', el => el.getBoundingClientRect().bottom), anchor);
    await openYearPicker();
    assert.equal(await page.$eval('.year-options [aria-pressed=true]', el => el.value), '2019');
    await page.keyboard.press('Escape');
    await page.waitForSelector('.year-options', { hidden: true });
    assert.ok(await page.$('.overview-details'));
    assert.equal(yearRequests, beforePicker + 1, 'selecting a bar must keep the timeline open and reuse its data');
    await page.keyboard.press('Escape');
    await page.waitForSelector('.overview-details', { hidden: true });
    assert.equal(await page.$eval(toggle, el => document.activeElement === el), true);
    failTimeline = true;
    await click(toggle);
    await visible();
    await ready('2,019 data points');
    await page.waitForSelector('.retry-years');
    const beforeTimelineRetry = summaryRequests.length;
    failTimeline = false;
    await click('.retry-years');
    await page.waitForSelector('.year-bars button');
    assert.equal(summaryRequests.length, beforeTimelineRetry);
    await click('[aria-label="Next year"]');
    await ready('2,020 data points');
    await page.goBack();
    await ready('2,019 data points');
    await page.goForward();
    await ready('2,020 data points');
    await click('.all-years');
    await ready('382,541 data points');
    assert.equal(query().has('year'), false);
    await selectYear(2017);
    await ready('No data points in 2017');
    assert.equal(await page.$('.leaflet-marker-icon'), null);
    failYear = true;
    await selectYear(2022);
    await ready('Couldn’t load 2022');
    failYear = false;
    await click('.year-retry');
    await ready('2,022 data points');

    holdYear = Promise.withResolvers();
    await Promise.all([
        page.waitForRequest(req => req.url().includes('/api/clusters?') && req.url().includes('year=2020')),
        selectYear(2020),
    ]);
    await selectYear(2021);
    await ready('2,021 data points');
    holdYear.resolve();
    await visible();
    await page.waitForNetworkIdle();
    assert.equal(summaryRequests.at(-1).get('year'), '2021');
    assert.equal(query().get('year'), '2021');
    await ready('2,021 data points');

    // A direct points link should not load a saved open timeline.
    const beforeDirect = yearRequests;
    await visit(360, 'zoom=19&year=2021&open=true', 'Showing 1–250');
    assert.equal(yearRequests, beforeDirect);
    assert.equal(await page.$eval('.point-controls', el => el.scrollWidth <= el.clientWidth), true);

    // Minimize to a single square, then cross the threshold in both directions.
    await visit(1280, 'zoom=16&year=2021&open=false', '2,021 data points');
    await visible();
    await click(toggle);
    await click('.overview-minimize');
    const square = '.overview-restore';
    const squareBounds = await page.$eval(square, el => el.getBoundingClientRect().toJSON());
    assert.equal(squareBounds.width, squareBounds.height);
    assert.equal(squareBounds.width, 44);
    assert.equal(await page.$('.map-readout'), null);
    assert.equal(await page.$eval(square, el => document.activeElement === el), true);
    await click('.leaflet-control-zoom-in');
    await ready('Showing 1–250');
    assert.equal(await page.$('.map-controls'), null);
    assert.equal(pointsYear, '2021');
    assert.equal(statsYear, '2021');
    await click('.drawer-toggle');
    await click('.pagination-btn:last-child');
    await ready('Showing 251–500');
    await selectYear(2022);
    await ready('Showing 1–250');
    assert.equal(query().has('page'), false);
    assert.equal(pointsYear, '2022');
    assert.equal(statsYear, '2022');
    // Scroll over the unobstructed map with the analysis drawer still open.
    await page.mouse.move(660, 440);
    await page.mouse.wheel({ deltaY: 700 });
    await page.waitForSelector(square, { visible: true });
    assert.equal(await page.$('.point-controls'), null);
    assert.equal(await page.$('.map-readout'), null);
    await click(square);
    await ready('2,022 data points');
    assert.equal(await page.$eval(toggle, el => el.getAttribute('aria-expanded')), 'false');
    assert.equal(query().get('year'), '2022');
    summaryEnabled = false;
    await visit(320, 'zoom=19&year=2026&open=true&photo=123', 'Showing 1–250');
    await waitForCollapsedDrawer();
    await page.waitForFunction(() => {
        const popup = document.querySelector('.leaflet-popup-content').getBoundingClientRect();
        return popup.left >= 0 && popup.right <= innerWidth;
    });
    await click('.mobile-drag-handle');
    await Promise.all([
        page.waitForResponse(res => res.url().includes('/api/points?') && res.url().includes('year=2021')),
        selectYear(2021),
    ]);
    await ready('Showing 1–250');
    await page.waitForSelector('.leaflet-popup-content', { hidden: true });
    assert.equal(query().has('photo'), false);
    assert.deepEqual(errors, []);
    console.log('Global map browser checks passed');
} finally {
    holdYear?.resolve();
    holdPage?.resolve();
    holdSummary?.resolve();
    await browser.close();
    server.close();
}
