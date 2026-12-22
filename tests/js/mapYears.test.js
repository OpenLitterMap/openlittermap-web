// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest';
import { urlHelper } from '@/views/Maps/helpers/urlHelper';
import { describeView } from '@/views/Maps/helpers/clustersHelper';

vi.mock('@/views/Maps/helpers/glifyHelpers.js', () => ({ removeGlifyPoints: vi.fn() }));
vi.mock('@/views/Maps/helpers/constants.js', async importOriginal => ({
    ...await importOriginal(), MAP_YEARS: [2017, 2026],
}));

const state = urlHelper.stateManager;
const url = () => new URLSearchParams(location.search);
afterEach(() => window.history.replaceState(null, '', '/global'));

it('preserves location, unrelated filters and drawer state while changing years', () => {
    window.history.replaceState(null, '', '/global?lat=51&lon=-9&zoom=17&open=true&page=3&photo=5&filter=brand:cola&username=a');
    state.setYear(2019);
    expect(Object.fromEntries(url())).toEqual({
        lat: '51', lon: '-9', zoom: '17', open: 'true', filter: 'brand:cola', username: 'a', year: '2019',
    });
    state.setYear(null);
    expect(url().has('year')).toBe(false);
});

it('resolves dates in both directions and keeps an annual deep link on the requested page', () => {
    window.history.replaceState(null, '', '/global?year=2021&filter=date:2019&fromDate=2019-01-01&toDate=2019-01-31&page=2');
    state.normalizeYear();
    expect(Object.fromEntries(url())).toEqual({ year: '2021', page: '2' });
    state.setTagFilter('date', '2020', { from: '2020-01-01', to: '2020-01-31' });
    expect(state.getFiltersFromURL()).toMatchObject({ year: null, fromDate: '2020-01-01' });
    state.setYear(2022);
    expect(Object.fromEntries(url())).toEqual({ year: '2022' });
});

it.each(['year=2021', 'filter=date:2019&fromDate=2019-01-01&toDate=2019-01-31'])(
    'drops the time filter %s when flying to a live event', filter => {
        window.history.replaceState(null, '', '/global?username=a&page=2&' + filter);
        const mapInstance = {
            getZoom: () => 5, getCenter: () => [0, 0], distance: () => 9e6, getSize: () => ({ x: 800, y: 600 }),
            project: () => ({ subtract: () => ({}) }), unproject: () => [55.99, -4.69], flyTo: vi.fn(),
        };
        urlHelper.updateUrlPhotoIdAndFlyToLocation({ latitude: 55.994272, longitude: -4.699716, photoId: 565457, mapInstance });
        expect(Object.fromEntries(url())).toEqual({
            username: 'a', page: '2', photo: '565457', lat: '55.994272', lon: '-4.699716', zoom: '17.00', load: 'true', open: 'true',
        });
        expect(mapInstance.flyTo).toHaveBeenCalled();
    }
);

it('keeps the address bare at the default world view and writes any other view', () => {
    state.updateMapLocation(-0, 0, 2);
    expect(location.pathname + location.search).toBe('/global');
    state.updateMapLocation(51.5, -9, 6);
    expect(Object.fromEntries(url())).toEqual({ lat: '51.500000', lon: '-9.000000', zoom: '6.00' });
    window.history.replaceState(null, '', location.pathname + location.search + '&year=2021');
    state.updateMapLocation(0, 0, 2);
    expect(Object.fromEntries(url())).toEqual({ year: '2021' });
});

it.each(['2016', '2027', '2018x', '0'])('rejects unsupported year %s without dropping other filters', year => {
    window.history.replaceState(null, '', '/global?username=a&year=' + year);
    expect(state.normalizeYear()).toBe(false);
    expect(Object.fromEntries(url())).toEqual({ username: 'a' });
});

it('only marks point-only filters as inactive on the cluster layer', () => {
    const view = filters => describeView({ zoom: 6, counts: { dataPoints: 5, clusters: 1 }, filters });
    expect(view({ year: 2021 }).filterNote).toBe(false);
    expect(view({ year: 2021, username: 'a' }).filterNote).toBe(true);
    expect(view({ year: 2021, tagFilter: { type: 'brand', id: 'a' } }).filterNote).toBe(true);
});
