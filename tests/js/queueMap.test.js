// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest';
import { photoMapUrl } from '@/views/Maps/helpers/mapCoordinates';
import { pointsHelper } from '@/views/Maps/helpers/pointsHelper';
import { popupHelper } from '@/views/Maps/helpers/popup';

vi.mock('@/views/Maps/helpers/glifyHelpers.js', () => ({ addGlifyPoints: vi.fn() }));
vi.mock('@/views/Maps/helpers/popup.js', () => ({ popupHelper: { renderLeafletPopup: vi.fn() } }));

afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    window.history.replaceState(null, '', '/');
});

it.each([
    [0, -8.5],
    [53, 0],
    [0, 0],
    ['0', '0'],
    ['-85', '180'],
])('links a point at %s, %s and fetches it when missing from the first page', async (lat, lon) => {
    const point = { id: 100, lat, lon };
    const target = photoMapUrl(point);
    expect(target).toBe(`/global?lat=${Number(lat)}&lon=${Number(lon)}&zoom=17&photo=100&load=true`);
    window.history.replaceState(null, '', target);
    vi.stubGlobal('requestAnimationFrame', (fn) => fn());
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({ ok: true, json: async () => point }))
    );
    const mapInstance = {};
    const t = vi.fn();
    const pointsStore = { GET_POINTS: vi.fn(), pointsGeojson: { features: [{ properties: { id: 5 } }] } };
    await pointsHelper.handlePointsView({
        mapInstance,
        pointsStore,
        zoom: 17,
        prevZoom: 17,
        t,
        bbox: { left: -1, right: 1, top: 1, bottom: -1 },
    });
    await Promise.resolve();
    expect(fetch).toHaveBeenCalledWith('/api/points/100', expect.objectContaining({ signal: expect.any(AbortSignal) }));
    expect(popupHelper.renderLeafletPopup).toHaveBeenCalledExactlyOnceWith(
        { type: 'Feature', geometry: { type: 'Point', coordinates: [Number(lon), Number(lat)] }, properties: point },
        [Number(lat), Number(lon)],
        t,
        mapInstance
    );
});

it.each([null, undefined, '', '  ', 'bad', NaN, Infinity, false, [], {}])(
    'rejects invalid coordinates (%j) in both the queue and fallback',
    async (invalid) => {
        for (const [lat, lon] of [
            [invalid, 3],
            [2, invalid],
            [85.1, 3],
            [2, -180.1],
        ]) {
            const point = { id: 100, lat, lon };
            expect(photoMapUrl(point)).toBeNull();
            vi.stubGlobal('requestAnimationFrame', (fn) => fn());
            vi.stubGlobal('fetch', async () => ({ ok: true, json: async () => point }));
            await pointsHelper.fetchAndShowPhoto(100, null, {});
            expect(popupHelper.renderLeafletPopup).not.toHaveBeenCalled();
        }
    }
);

it('never opens the wrong point or a refused or cancelled request', async () => {
    vi.stubGlobal('requestAnimationFrame', (fn) => fn());
    vi.stubGlobal('fetch', async () => ({ ok: true, json: async () => ({ id: 42, lat: 0, lon: 12 }) }));
    await pointsHelper.fetchAndShowPhoto(43, null, {});
    await pointsHelper.fetchAndShowPhoto(42, null, {}, AbortSignal.abort());
    vi.stubGlobal('fetch', async () => ({ ok: false }));
    await pointsHelper.fetchAndShowPhoto(42, null, {});
    expect(popupHelper.renderLeafletPopup).not.toHaveBeenCalled();
});

it.each(['/global', '/global?photo=43'])('ignores a delayed linked photo after navigation to %s', async (next) => {
    window.history.replaceState(null, '', '/global?photo=42');
    const frame = vi.fn();
    vi.stubGlobal('requestAnimationFrame', frame);
    vi.stubGlobal('fetch', async () => ({ ok: true, json: async () => ({ id: 42, lat: 0, lon: 12 }) }));
    await pointsHelper.fetchAndShowPhoto(42, null, {});
    window.history.replaceState(null, '', next);
    frame.mock.lastCall[0]();
    expect(popupHelper.renderLeafletPopup).not.toHaveBeenCalled();
});
