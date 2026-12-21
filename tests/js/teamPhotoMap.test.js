// @vitest-environment jsdom
import { mount, flushPromises } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { expect, it, vi } from 'vitest';
import TeamPhotoMap from '@/views/Teams/TeamPhotoMap.vue';

const store = vi.hoisted(() => ({
    fetchMapPoints: vi.fn(),
    mapPoints: [{
        id: 33, lat: 51.9, lng: -8.47, is_public: false, verified: 1, filename: '/pending.jpg',
        summary: { tags: [{ object_id: 1, quantity: 2 }], keys: { objects: { 1: 'bottle' } } },
    }],
}));
vi.mock('@/stores/teamPhotos', () => ({ useTeamPhotosStore: () => store }));

it('opens an authorised pending marker with the review image and tags', async () => {
    const marker = { on: vi.fn() };
    const element = document.createElement('div');
    const popup = {
        setLatLng: vi.fn().mockReturnThis(),
        setContent(html) {
            element.innerHTML = html;
            return this;
        },
        openOn: vi.fn().mockReturnThis(),
        getElement: () => element,
    };
    vi.stubGlobal('L', {
        map: () => ({ setView: vi.fn().mockReturnThis(), fitBounds: vi.fn(), remove: vi.fn() }),
        tileLayer: () => ({ addTo: vi.fn() }),
        layerGroup: () => ({ addTo: vi.fn().mockReturnThis(), clearLayers: vi.fn(), addLayer: vi.fn() }),
        circleMarker: () => marker,
        popup: () => popup,
    });

    const wrapper = mount(TeamPhotoMap, {
        props: { teamId: 7 },
        global: { plugins: [createI18n({ legacy: false, locale: 'en', missingWarn: false })] },
    });
    try {
        await flushPromises();
        expect(store.fetchMapPoints).toHaveBeenCalledWith(7);
        const click = marker.on.mock.calls.find(([event]) => event === 'click')[1];
        click();
        expect(element.querySelector('.leaflet-litter-img').src).toBe(window.location.origin + '/pending.jpg');
        expect(element.textContent).toContain('Bottle');
        expect(element.textContent).not.toContain('popup.awaiting');
    } finally {
        wrapper.unmount();
        vi.unstubAllGlobals();
    }
});
