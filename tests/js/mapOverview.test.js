// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import MapOverview from '@/views/Maps/components/MapOverview.vue';
import en from '@/langs/en.json';

vi.mock('@/views/Maps/helpers/constants.js', async importOriginal => ({
    ...await importOriginal(), MAP_SUMMARY_ENABLED: true,
}));
vi.mock('@/views/Maps/helpers/glifyHelpers.js', () => ({ removeGlifyPoints: vi.fn() }));

afterEach(() => {
    vi.unstubAllGlobals();
    localStorage.clear();
});

it('shares the brand count across the overview and ignores a late result for another year', async () => {
    const response = brands => ({ ok: true, json: async () => ({ brands, photos: 32, people: 3, teams: 1 }) });
    const pending = Promise.withResolvers();
    const request = vi.fn().mockResolvedValueOnce(response(9)).mockReturnValueOnce(pending.promise)
        .mockResolvedValueOnce(response(0));
    vi.stubGlobal('fetch', request);
    const view = mount(MapOverview, {
        props: { query: 'zoom=5', readout: { state: 'ready', dataPoints: 32, clusters: 2 } },
        global: {
            plugins: [createI18n({ legacy: false, locale: 'en', messages: { en } })],
            stubs: { MapYearPicker: true, MapYears: true },
        },
    });
    const toggle = view.get('.overview-counts');
    await flushPromises();
    expect(toggle.text()).toBe('2 clusters · 32 data points · 9 brands');
    await toggle.trigger('click');
    expect(view.get('.summary-panel dd').text()).toBe('9');
    await toggle.trigger('click');
    await view.setProps({ query: '' });
    await view.setProps({ query: 'zoom=5' });
    expect(request).toHaveBeenCalledTimes(1);

    await view.setProps({ query: 'zoom=5&year=2020', year: 2020 });
    expect(toggle.text()).toBe('2 clusters · 32 data points');
    await view.setProps({ query: 'zoom=5&year=2021', year: 2021 });
    expect(request.mock.calls[1][1].signal.aborted).toBe(true);
    pending.resolve(response(4));
    await flushPromises();
    expect(toggle.text()).toBe('2 clusters · 32 data points · 0 brands');
    view.unmount();
});

it('keeps the selected size through points view and only fetches summaries for a visible card', async () => {
    const request = vi.fn().mockResolvedValue({ ok: false });
    vi.stubGlobal('fetch', request);
    localStorage.setItem('global-map:overview', 'minimized');
    const view = mount(MapOverview, {
        props: { query: 'zoom=16', readout: { state: 'ready', dataPoints: 32, clusters: 2 } },
        global: {
            plugins: [createI18n({ legacy: false, locale: 'en', messages: { en } })],
            stubs: { MapYearPicker: true, MapYears: true },
        },
    });
    expect(view.findAll('button')).toHaveLength(1);
    expect(view.find('.map-readout').exists()).toBe(false);
    await view.setProps({ atPoints: true, query: 'zoom=17' });
    expect(view.find('.map-controls').exists()).toBe(false);
    await view.setProps({ atPoints: false, query: 'zoom=16' });
    expect(request).not.toHaveBeenCalled();
    await view.get('.overview-restore').trigger('click');
    expect(request).toHaveBeenCalledTimes(1);
    await view.get('.overview-counts').trigger('click');
    expect(view.find('.overview-details').exists()).toBe(true);
    await view.setProps({ atPoints: true, query: 'zoom=17' });
    expect(view.find('.map-controls').exists()).toBe(false);
    expect(request).toHaveBeenCalledTimes(1);
    await view.setProps({ atPoints: false, query: 'zoom=16' });
    expect(view.find('.overview-details').exists()).toBe(true);
    await view.get('.overview-counts').trigger('keydown.esc');
    expect(view.get('.overview-counts').attributes('aria-expanded')).toBe('false');
    await view.get('.overview-counts').trigger('keydown.esc');
    expect(view.find('.overview-restore').exists()).toBe(true);
    expect(localStorage.getItem('global-map:overview')).toBe('minimized');
    view.unmount();
});
