import { afterAll, afterEach, beforeAll, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { config, mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';
import { reactive } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import { useUserStore } from '@stores/user/index.js';

const replaceRoute = vi.hoisted(() => vi.fn());
const toast = vi.hoisted(() => ({ info: vi.fn(), error: vi.fn(), success: vi.fn(), warning: vi.fn() }));
vi.mock('vue-toastification', () => ({ useToast: () => toast }));
vi.mock('vue-router', () => ({
    onBeforeRouteLeave: vi.fn(),
    onBeforeRouteUpdate: vi.fn(),
    useRoute: vi.fn(() => ({ name: 'AdminQueue', query: {} })),
    useRouter: vi.fn(() => ({ replace: replaceRoute, push: vi.fn() })),
}));
vi.mock('@stores/photos/index.js', () => ({ usePhotosStore: vi.fn() }));
vi.mock('@stores/user/index.js', () => ({ useUserStore: vi.fn() }));
vi.mock('@stores/tags/index.js', () => ({
    useTagsStore: vi.fn(() => ({
        objects: [{ id: 1, key: 'cup' }],
        categories: [
            { id: 2, key: 'food' },
            { id: 3, key: 'drinks' },
        ],
        types: [{ id: 4, key: 'disposable' }],
        categoryObjects: [
            { id: 5, litter_object_id: 1, category_id: 2 },
            { id: 6, litter_object_id: 1, category_id: 3 },
        ],
        categoryObjectTypes: [
            { category_litter_object_id: 5, litter_object_type_id: 4 },
            { category_litter_object_id: 6, litter_object_type_id: 4 },
        ],
        getTypesForClo: () => [{ id: 4, key: 'disposable' }],
        brands: [],
        materials: [],
    })),
}));

vi.mock('vue-i18n', async (importOriginal) => ({
    ...(await importOriginal()),
    useI18n: () => ({ t: (key) => key }),
}));

const photo = (id, revision = 'original') => ({
    id,
    revision,
    filename: '/photo.jpg',
    lat: 0,
    lon: '-8.47',
    user_id: 45,
    user_pending: 612,
    user: { name: 'Contributor', id: 45, username: 'testuser' },
    new_tags: [
        {
            id,
            quantity: 2,
            picked_up: 0,
            extra_tags: [{ type: 'brand', tag: { id: 44, key: 'example' }, quantity: 2 }],
        },
    ],
});
const response = (page = 1, reviewer = 42, rows = [photo(2 * page - 1), photo(2 * page)]) => ({
    data: {
        success: true,
        reviewer_id: reviewer,
        can_manage_school: true,
        stats: { total_pending: 12450 },
        photos: { data: rows, current_page: page, last_page: 2, per_page: 2, total: 4, from: (page - 1) * 2 + 1 },
    },
});
const emptyQueue = () => {
    const page = response(1, 42, []);
    Object.assign(page.data.photos, { total: 0, last_page: 1, from: null });
    return page;
};
const button = (wrapper, label) => wrapper.findAll('button').find((b) => b.text().includes(label));
const list = (wrapper) => wrapper.getComponent({ name: 'ActiveTagsList' });
const quantity = (wrapper) => list(wrapper).props('tags')[0].quantity;
async function jumpPage(view, page) {
    await view.get('[title="Jump to page"]').trigger('click');
    await view.get('#queue-page').setValue(page);
    await view.get('form').trigger('submit');
}
async function edit(wrapper, n = 5) {
    const input = wrapper.get('input[aria-label="Quantity"]');
    await input.setValue(n);
    await input.trigger('blur');
}
async function key(key, options = {}) {
    window.dispatchEvent(new KeyboardEvent('keydown', { key, ...options }));
    await flushPromises();
}
async function queue(component = AdminQueue) {
    const wrapper = mount(component, {
        attachTo: document.body,
        props: component === FacilitatorQueue ? { teamId: 7 } : {},
        global: { mocks: { $t: (s) => s } },
    });
    await flushPromises();
    // The existing facilitator search autofocuses. Move focus out for keyboard review.
    if (component === FacilitatorQueue) document.activeElement.blur();
    return wrapper;
}

config.global.mocks.$t = (key) => key;
enableAutoUnmount(afterEach);
// jsdom never loads images. Report each mounted photo as loaded unless a test opts out.
let photosLoad = true;
let photoObserver;
beforeEach(() => {
    photosLoad = true;
    photoObserver = new MutationObserver(() => {
        if (!photosLoad) return;
        for (const image of document.querySelectorAll('.photo-viewport img:not([data-loaded])')) {
            image.dataset.loaded = '';
            image.dispatchEvent(new Event('load'));
        }
    });
    photoObserver.observe(document.body, { childList: true, subtree: true });
    setActivePinia(createPinia());
    // Editor tests explicitly enter the all-photos queue. Bare /admin/queue opens the dashboard.
    useRoute.mockReturnValue({ name: 'AdminQueue', query: { review: 'all' } });
    useUserStore.mockReturnValue(reactive({ user: { id: 42 } }));
    vi.stubGlobal('axios', {
        get: vi.fn(async (url, config) => {
            if (url === '/api/admin/get-states-with-photos') return { data: [] };
            return config ? response(config.params.page) : { data: {} };
        }),
        post: vi.fn(async () => ({ data: { success: true, approved: true, approved_count: 1 } })),
        delete: vi.fn(),
        patch: vi.fn(async () => ({ data: { success: true, photo: photo(1, 'saved') } })),
    });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
});
afterEach(() => {
    photoObserver.disconnect();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    useRouter.mockReset();
    vi.clearAllMocks();
});

function mockDialogs() {
    beforeAll(() => {
        HTMLDialogElement.prototype.showModal = function () {
            this.open = true;
        };
        HTMLDialogElement.prototype.close = function () {
            this.open = false;
        };
    });
    afterAll(() => {
        delete HTMLDialogElement.prototype.showModal;
        delete HTMLDialogElement.prototype.close;
    });
}

function setPhotosLoad(value) {
    photosLoad = value;
}

export {
    replaceRoute,
    toast,
    photo,
    response,
    emptyQueue,
    button,
    list,
    quantity,
    jumpPage,
    edit,
    key,
    queue,
    mockDialogs,
    setPhotosLoad,
};
