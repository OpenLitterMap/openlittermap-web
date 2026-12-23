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
