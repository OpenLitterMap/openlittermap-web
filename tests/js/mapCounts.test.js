// @vitest-environment jsdom
import L from 'leaflet';
import { describe, expect, it, vi } from 'vitest';
import { createI18n } from 'vue-i18n';
import en from '@/langs/en.json';
import { clusterLevelForZoom, countInView, describeView, readoutLines } from '@/views/Maps/helpers/clustersHelper';

vi.mock('@/views/Maps/helpers/glifyHelpers.js', () => ({ removeGlifyPoints: vi.fn() }));

const cluster = (lon, lat, n) => ({
    geometry: { coordinates: [lon, lat] },
    properties: { cluster: true, point_count: n },
});
const none = { year: null, fromDate: null, toDate: null, username: null, tagFilter: null };

it.each([
    [2, 2],
    [3, 4],
    [5, 6],
    [6.4, 6],
    [6.6, 8],
    [15, 16],
    [16, 16],
    [16.4, 16],
])('snaps zoom %s to level %s', (zoom, level) => {
    expect(clusterLevelForZoom(zoom)).toBe(level);
});

it('counts only clusters inside the bounds and sums their photos', () => {
    const features = [cluster(-0.1, 51.5, 137100), cluster(5, 52, 242100), cluster(100, 10, 9)];
    expect(countInView(features, L.latLngBounds([40, -15], [61, 31]))).toEqual({ clusters: 2, dataPoints: 379200 });
});

it('counts each marker once when the view wraps the world', () => {
    const features = [cluster(-170, 0, 1), cluster(170, 0, 2), cluster(120, 0, 4)];
    expect(countInView(features, L.latLngBounds([-60, -250], [60, 110]))).toEqual({ clusters: 1, dataPoints: 1 });
    expect(countInView(features, L.latLngBounds([-85, -400], [85, 400]))).toEqual({ clusters: 3, dataPoints: 7 });
});

it('returns zeros for no features', () => {
    expect(countInView([], L.latLngBounds([0, 0], [1, 1]))).toEqual({ clusters: 0, dataPoints: 0 });
});

describe('describeView', () => {
    it('describes clusters below zoom 17', () => {
        expect(
            describeView({ zoom: 5, counts: { clusters: 4, dataPoints: 382541 }, pagination: null, filters: none })
        ).toMatchObject({
            state: 'ready',
            clusters: 4,
            dataPoints: 382541,
            filterNote: false,
            showing: null,
            cap: null,
        });
    });
    it('notes that date ranges do not apply to clusters', () => {
        expect(
            describeView({
                zoom: 8,
                counts: { clusters: 4, dataPoints: 9 },
                pagination: null,
                filters: { ...none, fromDate: '2024-01-01' },
            }).filterNote
        ).toBe(true);
    });
    it('describes one page of points', () => {
        expect(
            describeView({
                zoom: 17,
                counts: null,
                pagination: { total: 312, total_matching: 312, from: 1, to: 312, last_page: 1 },
                filters: none,
            })
        ).toMatchObject({
            state: 'ready',
            clusters: null,
            dataPoints: 312,
            showing: null,
            cap: null,
            verifiedOnly: false,
        });
    });
    it('describes several pages', () => {
        expect(
            describeView({
                zoom: 17,
                counts: null,
                pagination: { total: 2314, total_matching: 2314, from: 1001, to: 2000, last_page: 3 },
                filters: none,
            })
        ).toMatchObject({ dataPoints: 2314, showing: { from: 1001, to: 2000 }, cap: null });
    });
    it('shows the exact total above the paging cap', () => {
        expect(
            describeView({
                zoom: 19,
                counts: null,
                pagination: { total: 2500, total_matching: 3821, from: 1, to: 250, last_page: 10 },
                filters: none,
            })
        ).toMatchObject({ dataPoints: 3821, showing: { from: 1, to: 250 }, cap: 2500 });
    });
    it('marks tag-filtered points as verified only', () => {
        const filters = { ...none, tagFilter: { type: 'category', id: 'smoking' } };
        const pagination = { total: 48, total_matching: 48, from: 1, to: 48, last_page: 1 };
        expect(describeView({ zoom: 17, counts: null, pagination, filters }).verifiedOnly).toBe(true);
        expect(
            describeView({
                zoom: 17,
                counts: null,
                pagination,
                filters: { ...none, tagFilter: { type: 'date', id: 'x' } },
            }).verifiedOnly
        ).toBe(false);
    });
    it('tells an empty view from an empty filter result', () => {
        const empty = { total: 0, total_matching: 0, from: null, to: null, last_page: 1 };
        expect(describeView({ zoom: 17, counts: null, pagination: empty, filters: none }).state).toBe('empty');
        expect(
            describeView({ zoom: 17, counts: null, pagination: empty, filters: { ...none, username: 'a' } }).state
        ).toBe('empty-filtered');
        expect(
            describeView({
                zoom: 5,
                counts: { clusters: 0, dataPoints: 0 },
                pagination: null,
                filters: { ...none, year: 2024 },
            }).state
        ).toBe('empty');
    });
    it('reports loading and failure', () => {
        expect(
            describeView({
                zoom: 5,
                counts: { clusters: 1, dataPoints: 1 },
                pagination: null,
                filters: none,
                loading: true,
            }).state
        ).toBe('loading');
        expect(describeView({ zoom: 5, counts: null, pagination: null, filters: none, failed: true }).state).toBe(
            'failed'
        );
    });
});

describe('readoutLines', () => {
    const t = (key, params) => `${key}${params ? ':' + JSON.stringify(params) : ''}`;
    const fmt = (n) => n.toLocaleString('en');

    it('builds the lines the readout shows', () => {
        expect(
            readoutLines(
                {
                    state: 'ready',
                    clusters: 4,
                    dataPoints: 382541,
                    filterNote: true,
                    showing: null,
                    cap: null,
                    verifiedOnly: false,
                },
                t,
                fmt
            )
        ).toEqual({
            primary: ['readout.clusters:{"n":"4"}', 'readout.data-points:{"n":"382,541"}'],
            secondary: 'map-years.other-filters',
        });
        expect(
            readoutLines(
                {
                    state: 'ready',
                    clusters: null,
                    dataPoints: 3821,
                    filterNote: false,
                    showing: { from: 1, to: 250 },
                    cap: 2500,
                    verifiedOnly: false,
                },
                t,
                fmt
            )
        ).toEqual({
            primary: ['readout.data-points:{"n":"3,821"}'],
            secondary: 'readout.showing-capped:{"from":"1","to":"250","cap":"2,500"}',
        });
        expect(
            readoutLines(
                {
                    state: 'ready',
                    clusters: null,
                    dataPoints: 48,
                    verifiedOnly: true,
                    showing: null,
                    cap: null,
                    filterNote: false,
                },
                t,
                fmt
            ).primary
        ).toEqual(['readout.verified-data-points:{"n":"48"}']);
        expect(readoutLines({ state: 'empty' }, t, fmt)).toEqual({ primary: ['readout.empty'], secondary: null });
        expect(readoutLines({ state: 'empty-filtered' }, t, fmt)).toEqual({
            primary: ['readout.empty-filtered'],
            secondary: null,
        });
        expect(readoutLines({ state: 'failed' }, t, fmt)).toEqual({ primary: ['readout.failed'], secondary: null });
    });

    it('renders the English strings through vue-i18n', () => {
        const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });
        const translate = i18n.global.t;
        const ready = { state: 'ready', filterNote: false, showing: null, cap: null, verifiedOnly: false };

        expect(readoutLines({ ...ready, clusters: 1, dataPoints: 1 }, translate, fmt).primary).toEqual([
            '1 cluster',
            '1 data point',
        ]);
        expect(readoutLines({ ...ready, clusters: 4, dataPoints: 382541 }, translate, fmt).primary).toEqual([
            '4 clusters',
            '382,541 data points',
        ]);
        const view = { ...ready, clusters: 4, dataPoints: 382541 };
        expect(readoutLines(view, translate, fmt, 1250).primary).toEqual([
            '4 clusters', '382,541 data points', '1,250 brands',
        ]);
        expect(readoutLines(view, translate, fmt, 1).primary.at(-1)).toBe('1 brand');
        expect(readoutLines(view, translate, fmt, 0).primary.at(-1)).toBe('0 brands');
        expect(
            readoutLines(
                { ...ready, clusters: null, dataPoints: 3821, showing: { from: 1, to: 250 }, cap: 2500 },
                translate,
                fmt
            ).secondary
        ).toBe('Showing 1–250 · first 2,500 available');
    });
});
