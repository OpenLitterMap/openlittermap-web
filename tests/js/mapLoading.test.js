// @vitest-environment jsdom
import L from 'leaflet';
import axios from 'axios';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { clusterLevelForZoom, clustersHelper } from '@/views/Maps/helpers/clustersHelper';
import { mapEventHelper } from '@/views/Maps/helpers/mapEventHelper';
import { mapLifecycleHelper } from '@/views/Maps/helpers/mapLifecycleHelper';
import { pointsHelper } from '@/views/Maps/helpers/pointsHelper';
import { useClustersStore } from '@/stores/maps/clusters/index.js';

vi.mock('@/views/Maps/helpers/glifyHelpers.js', () => ({
    addGlifyPoints: vi.fn(),
    removeGlifyPoints: vi.fn(),
    clearGlifyReferences: vi.fn(),
}));
vi.mock('@/views/Maps/helpers/popup.js', () => ({ popupHelper: { renderLeafletPopup: vi.fn() } }));

import { usePointsStore } from '@/stores/maps/points/index.js';
import { addGlifyPoints } from '@/views/Maps/helpers/glifyHelpers.js';

let store;
let pointsStore;
let layer;
let prevZoom;

const update = async ({ zoom, box, page = 1, preservePage = false }) => {
    const [south, west, north, east] = box;
    const bounds = L.latLngBounds([south, west], [north, east]);
    const mapInstance = {
        getBounds: () => bounds,
        getZoom: () => zoom,
        getCenter: () => bounds.getCenter(),
    };
    const result = await mapEventHelper.performUpdate({
        mapInstance,
        clustersStore: store,
        pointsStore,
        clusters: layer,
        points: null,
        prevZoom,
        currentPage: page,
        preservePage,
        t: vi.fn(),
    });
    prevZoom = result.prevZoom;
    return result;
};

beforeEach(() => {
    mapEventHelper.resetRequestState();
    window.history.replaceState(null, '', '/global');
    prevZoom = 2;
    layer = {
        drawn: [],
        clearLayers: vi.fn(() => {
            layer.drawn = [];
        }),
        addData: vi.fn((data) => {
            layer.drawn = [...data.features];
        }),
        getLayers: () => layer.drawn,
    };
    store = {
        worldLevel: null,
        worldYear: null,
        clustersGeojson: { type: 'FeatureCollection', features: [] },
        GET_CLUSTERS: vi.fn(async ({ zoom, bbox }) => {
            store.worldLevel = bbox ? null : clusterLevelForZoom(zoom);
        }),
    };
    pointsStore = {
        pointsGeojson: { type: 'FeatureCollection', features: [], page: 1, last_page: 1 },
        GET_POINTS: vi.fn(async () => {}),
    };
});

afterEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

it('fetches the whole level once at zoom 5 and reuses it while panning', async () => {
    await update({ zoom: 5, box: [42, -14, 60, 30] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(1);
    expect(store.GET_CLUSTERS.mock.lastCall[0]).toMatchObject({ zoom: 5, bbox: null });
    const result = await update({ zoom: 5, box: [42, 0, 60, 44] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(1);
    expect(result.requested).toBe(false);
});

it('fetches again when the level changes', async () => {
    await update({ zoom: 5, box: [42, -14, 60, 30] });
    await update({ zoom: 4, box: [30, -40, 70, 60] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(2);
    expect(store.GET_CLUSTERS.mock.lastCall[0]).toMatchObject({ zoom: 4, bbox: null });
});

it('redraws the loaded level when returning from the points view', async () => {
    store.clustersGeojson = { type: 'FeatureCollection', features: [{ id: 1 }] };
    await update({ zoom: 5, box: [42, -14, 60, 30] });
    await update({ zoom: 17, box: [53.34, -6.27, 53.35, -6.25] });
    layer.addData.mockClear();
    const result = await update({ zoom: 5, box: [42, -14, 60, 30] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(1);
    expect(result.requested).toBe(false);
    expect(layer.addData).toHaveBeenCalledExactlyOnceWith(store.clustersGeojson);
});

it.each([
    [6.4, null],
    [6.6, 'box'],
])('at zoom %s requests %s', async (zoom, kind) => {
    await update({ zoom, box: [50, 0, 52, 3] });
    const { bbox } = store.GET_CLUSTERS.mock.lastCall[0];
    if (kind === null) {
        expect(bbox).toBeNull();
    } else {
        expect(bbox).toMatchObject({ left: 0, right: 3 });
    }
});

it('deduplicates identical stats requests while keeping distinct sub-metre edges', async () => {
    const fetchStats = vi.spyOn(globalThis, 'fetch').mockResolvedValue({ ok: true, json: async () => ({ data: {} }) });
    const load = (east) =>
        pointsHelper.loadPointsStats({
            zoom: 17,
            mapInstance: { getBounds: () => L.latLngBounds([52.14, 4.41], [52.15, east]) },
        });

    await Promise.all([load(4.430002), load(4.430002), load(4.430003)]);

    expect(fetchStats).toHaveBeenCalledTimes(2);
    expect(fetchStats.mock.calls[0][0]).toContain('4.430002');
    expect(fetchStats.mock.calls[1][0]).toContain('4.430003');
});

it('treats a 40 px pan at zoom 19 as a new view', async () => {
    await update({ zoom: 19, box: [53.3498, -6.2603, 53.3502, -6.2597] });
    await update({ zoom: 19, box: [53.3498, -6.26025, 53.3502, -6.25965] });
    expect(pointsStore.GET_POINTS).toHaveBeenCalledTimes(2);
});

it('retries the same view after a failed request', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    store.GET_CLUSTERS.mockRejectedValueOnce(new Error('offline'));
    const failed = await update({ zoom: 9, box: [50, 0, 52, 3] });
    expect(failed.error).toBeInstanceOf(Error);
    await update({ zoom: 9, box: [50, 0, 52, 3] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(2);
});

it('reloads the clusters after a failed points request on the same box', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    pointsStore.GET_POINTS.mockRejectedValueOnce(new Error('offline'));
    await update({ zoom: 9, box: [50, 0, 52, 3] });
    const failed = await update({ zoom: 17, box: [50, 0, 52, 3] });
    expect(failed.error).toBeInstanceOf(Error);
    await update({ zoom: 9, box: [50, 0, 52, 3] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(2);
});

it('redraws the loaded level after a failed points request', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    store.clustersGeojson = { type: 'FeatureCollection', features: [{ id: 1 }] };
    pointsStore.GET_POINTS.mockRejectedValueOnce(new Error('offline'));
    await update({ zoom: 5, box: [42, -14, 60, 30] });
    await update({ zoom: 17, box: [53.34, -6.27, 53.35, -6.25] });
    expect(layer.getLayers()).toHaveLength(0);
    const result = await update({ zoom: 5, box: [42, -14, 60, 30] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(1);
    expect(result.requested).toBe(false);
    expect(layer.getLayers()).toEqual([{ id: 1 }]);
});

it('does not repeat an identical successful request', async () => {
    const first = await update({ zoom: 9, box: [50, 0, 52, 3] });
    expect(first.requested).toBe(true);
    const second = await update({ zoom: 9, box: [50, 0, 52, 3] });
    expect(store.GET_CLUSTERS).toHaveBeenCalledTimes(1);
    expect(second.requested).toBe(false);
});

it('keeps date and contributor filters when returning to clusters', () => {
    window.history.replaceState(
        null,
        '',
        '/global?filter=date:2025-03&fromDate=2025-03-01&toDate=2025-03-31&username=sean&photo=7&page=2'
    );
    clustersHelper.cleanupClustersURL();
    const q = new URLSearchParams(window.location.search);
    expect([q.get('filter'), q.get('fromDate'), q.get('toDate'), q.get('username')]).toEqual([
        'date:2025-03',
        '2025-03-01',
        '2025-03-31',
        'sean',
    ]);
    expect([q.get('photo'), q.get('page')]).toEqual([null, null]);
});

it('makes no request while the map is being created', async () => {
    window.history.replaceState(null, '', '/global?lat=52&lon=8&zoom=5');
    document.body.innerHTML = '<div id="openlittermap" style="width: 800px; height: 600px"></div>';
    store.CLEAR_CLUSTERS = vi.fn();
    const { mapInstance, clusters } = await mapLifecycleHelper.initializeMap({ clustersStore: store });
    expect(store.GET_CLUSTERS).not.toHaveBeenCalled();
    expect(mapInstance.hasLayer(clusters)).toBe(true);
    expect(clusters.getLayers()).toHaveLength(0);
    expect(mapInstance.getZoom()).toBe(5);
    mapInstance.remove();
});

it('returns the uncapped total and the page range from the points store', () => {
    const store = {
        pointsGeojson: { page: 1, last_page: 10, per_page: 250, total: 2500, total_matching: 3821, from: 1, to: 250 },
    };
    expect(pointsHelper.getPaginationData(store)).toMatchObject({
        current_page: 1,
        last_page: 10,
        total: 2500,
        total_matching: 3821,
        from: 1,
        to: 250,
    });
});

it('records the complete level only for a request without a box', async () => {
    setActivePinia(createPinia());
    const clustersStore = useClustersStore();
    vi.spyOn(axios, 'get').mockResolvedValue({ status: 200, data: { type: 'FeatureCollection', features: [] } });

    expect(clustersStore.worldLevel).toBeNull();
    await clustersStore.GET_CLUSTERS({ zoom: 5 });
    expect(clustersStore.worldLevel).toBe(6);
    await clustersStore.GET_CLUSTERS({ zoom: 9, bbox: { left: 0, bottom: 50, right: 3, top: 52 } });
    expect(clustersStore.worldLevel).toBeNull();
    await clustersStore.GET_CLUSTERS({ zoom: 3 });
    expect(clustersStore.worldLevel).toBe(4);
    clustersStore.CLEAR_CLUSTERS();
    expect(clustersStore.worldLevel).toBeNull();
});

it.each([null, '2026-01-01'])('reads item positions with a date filter of %s', (from) => {
    const meta = {
        page: 2, last_page: 10, total: 2500, total_matching: 3821, from, to: null, from_item: 251, to_item: 500,
    };
    expect(pointsHelper.getPaginationData({ pointsGeojson: { meta } })).toMatchObject({
        current_page: 2, from: 251, to: 500, total_matching: 3821,
    });
});

it('cancels a slow page before it can replace the newer points or markers', async () => {
    setActivePinia(createPinia());
    pointsStore = usePointsStore();
    const old = Promise.withResolvers();
    const geojson = { features: [], meta: { page: 1, last_page: 2, total_matching: 4200 } };
    vi.spyOn(axios, 'get').mockReturnValueOnce(old.promise).mockResolvedValueOnce({ data: geojson });
    const box = [51, -9, 52, -8];
    const pending = update({ zoom: 19, box });
    const current = await update({ zoom: 18, box });
    old.resolve({ data: { features: [], meta: { page: 2, total_matching: 3821 } } });
    await pending;
    expect(pointsStore.pointsGeojson).toEqual(geojson);
    expect(addGlifyPoints.mock.lastCall[0]).toEqual(geojson);
    expect(current.paginationData.total_matching).toBe(4200);
    const duplicate = await update({ zoom: 18, box });
    expect(duplicate.requested).toBe(false);
    expect(duplicate.paginationData.last_page).toBe(2);
});

it('revalidates cached points on a direct photo link', async () => {
    setActivePinia(createPinia());
    pointsStore = usePointsStore();
    window.history.replaceState(null, '', '/global?photo=123');
    const feature = { properties: { id: 123 }, geometry: { coordinates: [-8.47, 51.9] } };
    const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { features: [feature], page: 1, total: 1 } });
    await update({ zoom: 17, box: [51, -9, 52, -8] });
    expect(get.mock.lastCall[1].headers).toEqual({ 'Cache-Control': 'no-cache' });
    mapEventHelper.resetRequestState();
});

it('keeps a valid page on small pans and retries page one only when that page disappears', async () => {
    setActivePinia(createPinia());
    pointsStore = usePointsStore();
    window.history.replaceState(null, '', '/global?page=2&year=2026');
    const pageTwo = { features: [{ id: 2 }], meta: { page: 2, last_page: 2, total: 300 } };
    const missing = { features: [], meta: { page: 2, last_page: 1, total: 240 } };
    const first = { features: [{ id: 1 }], meta: { page: 1, last_page: 1, total: 240 } };
    const get = vi.spyOn(axios, 'get')
        .mockResolvedValueOnce({ data: pageTwo })
        .mockResolvedValueOnce({ data: pageTwo })
        .mockResolvedValueOnce({ data: missing })
        .mockResolvedValueOnce({ data: first });
    await update({ zoom: 19, box: [51, -9, 52, -8], page: 2, preservePage: true });
    const kept = await update({ zoom: 19, box: [51, -8.9, 52, -7.9], page: 2 });
    expect(kept.paginationData.current_page).toBe(2);

    addGlifyPoints.mockClear();
    const box = [51, -8.8, 52, -7.8];
    const result = await update({ zoom: 19, box, page: 2 });
    expect(get.mock.calls.map(([, config]) => config.params.page ?? 1)).toEqual([2, 2, 2, 1]);
    expect(get.mock.lastCall[1].params.year).toBe(2026);
    expect(result.paginationData).toMatchObject({ current_page: 1, last_page: 1, total: 240 });
    expect(addGlifyPoints).toHaveBeenCalledExactlyOnceWith(first, expect.anything(), expect.anything());
    window.history.replaceState(null, '', '/global?year=2026');
    expect((await update({ zoom: 19, box })).requested).toBe(false);
});

it.each(['resolve', 'reject'])('releases loading on abort when the old request ends with %s', async (outcome) => {
    setActivePinia(createPinia());
    pointsStore = usePointsStore();
    const pending = Promise.withResolvers();
    vi.spyOn(axios, 'get').mockReturnValueOnce(pending.promise);
    const request = update({ zoom: 17, box: [51, -9, 52, -8] });
    expect(pointsStore.loading).toBe(true);
    mapEventHelper.resetRequestState();
    pending[outcome](outcome === 'reject' ? new Error('cancelled') : { data: { features: [] } });
    await request;
    expect(pointsStore.loading).toBe(false);
    expect(pointsStore.error).toBeNull();
    expect(pointsStore.pointsGeojson).toBeNull();
});

it('does not clear loading for the next view when a cancelled request settles', async () => {
    setActivePinia(createPinia());
    pointsStore = usePointsStore();
    const first = Promise.withResolvers();
    const second = Promise.withResolvers();
    vi.spyOn(axios, 'get').mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const box = [51, -9, 52, -8];
    const previous = update({ zoom: 17, box });
    const current = update({ zoom: 18, box });
    first.reject(new Error('cancelled'));
    await previous;
    expect(pointsStore.loading).toBe(true);
    second.resolve({ data: { features: [] } });
    await current;
    expect(pointsStore.loading).toBe(false);
});

it('revalidates stats on photo links and retains the breakdown sample metadata', async () => {
    window.history.replaceState(null, '', '/global?photo=123');
    const data = { meta: { truncated: true, total_count: 1400, max_results: 1000 } };
    const fetchStats = vi.spyOn(window, 'fetch').mockResolvedValue({ ok: true, json: async () => ({ data }) });
    const mapInstance = { getBounds: () => L.latLngBounds([51, -9], [52, -8]) };
    expect(await pointsHelper.loadPointsStats({ mapInstance, zoom: 19 })).toEqual(data);
    expect(fetchStats.mock.lastCall[1].headers['Cache-Control']).toBe('no-cache');
    window.history.replaceState(null, '', '/global');
    await pointsHelper.loadPointsStats({ mapInstance, zoom: 19 });
    expect(fetchStats.mock.lastCall[1].headers['Cache-Control']).toBeUndefined();
});

it('reuses a complete level only for the same year, including after a late response', async () => {
    setActivePinia(createPinia());
    store = useClustersStore();
    const box = [42, -14, 60, 30];
    const pan = [42, 0, 60, 44];
    const held = Promise.withResolvers();
    const result = year => ({ data: { features: [{ year }] } });
    const get = vi.spyOn(axios, 'get')
        .mockResolvedValueOnce(result(2019))
        .mockReturnValueOnce(held.promise)
        .mockResolvedValueOnce(result(2021))
        .mockResolvedValueOnce(result(null));
    window.history.replaceState(null, '', '/global?year=2019');
    await update({ zoom: 5, box });
    await update({ zoom: 5, box: pan });
    expect(get).toHaveBeenCalledTimes(1);
    window.history.replaceState(null, '', '/global?year=2020');
    const old = update({ zoom: 5, box });
    window.history.replaceState(null, '', '/global?year=2021');
    await update({ zoom: 5, box });
    held.resolve(result(2020));
    await old;
    expect(store.worldYear).toBe(2021);
    expect(layer.drawn).toEqual([{ year: 2021 }]);
    window.history.replaceState(null, '', '/global');
    await update({ zoom: 5, box });
    expect(layer.drawn).toEqual([{ year: null }]);
    expect(get.mock.calls.map(([, config]) => config.params.year)).toEqual([2019, 2020, 2021, undefined]);
});
