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
