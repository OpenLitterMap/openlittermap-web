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

let store;
let pointsStore;
let layer;
let prevZoom;

const update = async ({ zoom, box }) => {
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
        currentPage: 1,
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
    const { mapInstance, clusters } = await mapLifecycleHelper.initializeMap({ clustersStore: store, t: vi.fn() });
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
    vi.spyOn(console, 'log').mockImplementation(() => {});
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
