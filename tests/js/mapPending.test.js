// @vitest-environment jsdom
import L from 'leaflet';
import { afterEach, expect, it, vi } from 'vitest';
import { urlHelper } from '@/views/Maps/helpers/urlHelper';
import { popupHelper } from '@/views/Maps/helpers/popup';
import { pointColor, addGlifyPoints, glifyManager, highlightPointsByCategory, removeGlifyPoints } from '@/views/Maps/helpers/glifyHelpers';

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
    vi.unstubAllGlobals();
    glifyManager.clearAll();
    window.history.replaceState(null, '', '/global');
    document.body.innerHTML = '';
});

it.each([
    [2, true],
    ['2', true],
    [{ value: 2 }, true],
    [5, true],
    [0, false],
    ['0', false],
    ['2abc', false],
    [{ value: 2.5 }, false],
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
    const map = openPopupMap();
    try {
        popupHelper.renderLeafletPopup({ properties: { ...base, verified: 0 } }, [51, -8], t, map);
        expect(spy).not.toHaveBeenCalled();
        popupHelper.renderLeafletPopup({ properties: { ...base, id: 12, verified: 2 } }, [51, -8], t, map);
        expect(spy).toHaveBeenCalledExactlyOnceWith(12, expect.any(HTMLElement));
    } finally {
        map.remove();
    }
});

it('keeps the image for a verified point', () => {
    expect(popupHelper.getContent({ ...base, verified: 2, social: {} }, null, t)).toContain('<img');
});

it('keeps pending images and tags available only in the team review popup', () => {
    const point = {
        ...base,
        verified: 1,
        summary: { tags: [{ object_id: 1, quantity: 2 }], keys: { objects: { 1: 'bottle' } } },
    };
    const review = popupHelper.getContent(point, null, t, { teamReview: true });
    expect(review).toContain('leaflet-litter-img');
    expect(review).toContain('Bottle');
    expect(review).not.toContain('popup.awaiting');
    const publicHtml = popupHelper.getContent(point, null, t);
    expect(publicHtml).not.toContain('Bottle');
    expect(publicHtml).not.toContain('leaflet-litter-img');
});

it('cancels queued redraws when a zoom or year change detaches point layers before the next frame', async () => {
    const redraw = vi.fn();
    const points = { layer: { _frame: L.Util.requestAnimFrame(redraw) }, remove: vi.fn() };
    const highlight = { layer: { _frame: L.Util.requestAnimFrame(redraw) }, remove: vi.fn() };
    glifyManager.currentInstance = highlight;

    removeGlifyPoints(points);
    await new Promise(resolve => L.Util.requestAnimFrame(resolve));

    expect(points.remove).toHaveBeenCalledOnce();
    expect(highlight.remove).toHaveBeenCalledOnce();
    expect(redraw).not.toHaveBeenCalled();
});

it('removes the previous layer and highlight data on an empty page', () => {
    const remove = vi.fn();
    glifyMock.points.mockReturnValueOnce({ remove });
    const features = [{ geometry: { coordinates: [1, 2] }, properties: base }];
    addGlifyPoints({ features }, {}, t);
    expect(addGlifyPoints({ features: [] }, {}, t)).toBeNull();
    expect(remove).toHaveBeenCalledOnce();
    expect(glifyManager.currentInstance).toBeNull();
    expect(highlightPointsByCategory(null, {})).toBeNull();
});

it('renders category labels as text and allows only safe, quoted social links', () => {
    const root = document.createElement('div');
    root.innerHTML = popupHelper.getContent({
        ...base,
        verified: 2,
        summary: {
            keys: { categories: { 1: '<em>other</em>' } },
            tags: [{ category_id: 1, object_id: 1, quantity: 1 }],
        },
        social: {
            twitter: 'https://example.org/a?x=1&y=2" title="another',
            facebook: 'data:text/plain,test',
            personal: '//example.org',
        },
    }, null, t);
    const category = root.querySelector('.popup-tag-category');
    expect(category.children).toHaveLength(0);
    expect(category.textContent.toLowerCase()).toBe('<em>other</em>');
    const links = root.querySelectorAll('.popup-social a');
    expect(links).toHaveLength(1);
    expect(links[0].hasAttribute('title')).toBe(false);
    expect(new URL(links[0].href).searchParams.get('y')).toBe('2" title="another');
});

function openPopupMap() {
    const container = document.body.appendChild(document.createElement('div'));
    const map = L.map(container, { fadeAnimation: false }).setView([51, -8], 17);
    map.on('popupclose', urlHelper.removePhotoFromURL);
    return map;
}

it('keeps the mobile popup above fixed controls when the header wraps', () => {
    const map = openPopupMap();
    const container = map.getContainer();
    container.insertAdjacentHTML('afterend', '<div class="map-drawer mobile"></div><div class="map-readout"></div>');
    vi.spyOn(map, 'getSize').mockReturnValue(L.point(320, 727));
    vi.spyOn(map, 'panBy').mockReturnValue(map);
    const bounds = vi.spyOn(container, 'getBoundingClientRect');
    const show = overflow => {
        bounds.mockReturnValue({ bottom: window.innerHeight + overflow });
        return popupHelper.renderLeafletPopup({ properties: base }, [51, -8], t, map).options;
    };
    try {
        const normal = show(0);
        const wrapped = show(32);
        expect(wrapped.autoPanPaddingBottomRight[1]).toBe(normal.autoPanPaddingBottomRight[1] + 32);
        expect(wrapped.maxHeight).toBe(normal.maxHeight - 32);
    } finally {
        map.remove();
    }
});

it.each([0, 2])('copies a link as plain text with verification level %i', async (verified) => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    vi.spyOn(popupHelper, 'fetchAndSetSignedUrl').mockResolvedValue();
    window.history.replaceState(null, '', "/global?year=2026#O'Brien-(test)");
    const map = openPopupMap();
    try {
        const popup = popupHelper.renderLeafletPopup({ properties: { ...base, verified } }, [51, -8], t, map);
        const button = popup.getElement().querySelector('.popup-copy-btn');
        expect(button.hasAttribute('onclick')).toBe(false);
        button.click();
        await Promise.resolve();
        expect(button.textContent).toContain('Copied!');
        const link = new URL(writeText.mock.calls[0][0]);
        expect(link.hash).toBe("#O'Brien-(test)");
        expect(link.searchParams.get('photo')).toBe('7');
        expect(link.searchParams.get('year')).toBe('2026');
    } finally {
        map.remove();
    }
});

it.each(['unavailable', 'denied'])('offers a selectable link when clipboard access is %s', async (reason) => {
    const clipboard = reason === 'denied' ? { writeText: vi.fn().mockRejectedValue(new Error('denied')) } : undefined;
    vi.stubGlobal('navigator', { clipboard });
    const map = openPopupMap();
    try {
        const popup = popupHelper.renderLeafletPopup({ properties: base }, [51, -8], t, map);
        const root = popup.getElement();
        root.querySelector('.popup-copy-btn').click();
        await Promise.resolve();
        const field = root.querySelector('input[readonly]');
        expect(new URL(field.value).searchParams.get('photo')).toBe('7');
        expect(field.selectionEnd - field.selectionStart).toBe(field.value.length);
    } finally {
        map.remove();
    }
});

it('keeps the second photo in the URL after Leaflet closes the first popup', () => {
    const map = openPopupMap();
    try {
        for (const id of [7, 8]) {
            const features = [{ geometry: { coordinates: [-8, 51] }, properties: { ...base, id } }];
            addGlifyPoints({ features }, map, t);
            glifyMock.points.mock.lastCall[0].click({ latlng: [51, -8] }, [-8, 51]);
            expect(new URLSearchParams(location.search).get('photo')).toBe(String(id));
        }
        map.closePopup();
        expect(new URLSearchParams(location.search).has('photo')).toBe(false);
    } finally {
        map.remove();
    }
});
