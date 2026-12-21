// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest';
import { popupHelper } from '@/views/Maps/helpers/popup';
import { pointColor, addGlifyPoints } from '@/views/Maps/helpers/glifyHelpers';

const glifyMock = vi.hoisted(() => {
    HTMLCanvasElement.prototype.getContext = () => null;

    return { points: vi.fn(() => ({})), longitudeFirst: vi.fn() };
});
vi.mock('leaflet.glify', () => ({ default: glifyMock, glify: glifyMock }));

const t = (key) => key;
const base = {
    id: 7,
    datetime: '2026-12-21 10:00:00',
    username: 'sean',
    name: null,
    team: null,
    summary: null,
    picked_up: null,
};

afterEach(() => {
    vi.restoreAllMocks();
});

it.each([
    [2, true],
    ['2', true],
    [{ value: 2 }, true],
    [5, true],
    [0, false],
    ['0', false],
    [{ value: 1 }, false],
    [null, false],
    [undefined, false],
])('reads verified %j as %s', (verified, expected) => {
    expect(popupHelper.isVerified({ verified })).toBe(expected);
    expect(pointColor({ verified }).g > 0.8).toBe(expected);
});

it('colours pending points amber and verified points green', () => {
    expect(pointColor({ verified: 0 })).toEqual({ r: 0.96, g: 0.62, b: 0.04, a: 1 });
    expect(pointColor({ verified: 2 })).toEqual({ r: 0.054, g: 0.819, b: 0.27, a: 1 });
});

it('colours each glify point from its own feature', () => {
    const features = [
        { geometry: { coordinates: [1, 2] }, properties: { id: 1, verified: 0 } },
        { geometry: { coordinates: [3, 4] }, properties: { id: 2, verified: 2 } },
    ];
    addGlifyPoints({ features }, {}, t);
    const { color } = glifyMock.points.mock.calls.at(-1)[0];
    expect(color(0)).toEqual(pointColor({ verified: 0 }));
    expect(color(1)).toEqual(pointColor({ verified: 2 }));
});

it('shows a pending point without an image, tags or social links', () => {
    const html = popupHelper.getContent({ ...base, verified: 0, social: { twitter: 'https://x.com/a' } }, null, t);
    expect(html).toContain('popup.awaiting');
    expect(html).toContain('popup.pending-note');
    expect(html).toContain('sean');
    expect(html).not.toContain('<img');
    expect(html).not.toContain('x.com');
});

it('does not ask for an image for a pending point', () => {
    const spy = vi.spyOn(popupHelper, 'fetchAndSetSignedUrl').mockResolvedValue();
    const map = document.createElement('div');
    document.body.appendChild(map);
    const mapInstance = {
        _layers: {},
        _popup: null,
        options: {},
        getZoom: () => 10,
        getSize: () => ({ x: 800, y: 600 }),
        latLngToContainerPoint: () => ({ x: 0, y: 0 }),
        hasLayer: () => false,
        addLayer: vi.fn(),
        removeLayer: vi.fn(),
        closePopup: vi.fn(),
        fire: vi.fn(),
        on: vi.fn(),
        off: vi.fn(),
        getContainer: () => map,
    };
    const render = (properties) => {
        try {
            popupHelper.renderLeafletPopup({ properties }, [51, -8], t, mapInstance);
        } catch {
            // the stub map cannot open a real popup; the decision under test is made before that
        }
    };

    render({ ...base, id: 11, verified: 0 });
    expect(spy).not.toHaveBeenCalled();

    render({ ...base, id: 12, verified: 2 });
    expect(spy).toHaveBeenCalledTimes(1);
    expect(spy.mock.calls[0][0]).toBe(12);
});

it('keeps the image for a verified point', () => {
    expect(popupHelper.getContent({ ...base, verified: 2, social: {} }, null, t)).toContain('<img');
});
