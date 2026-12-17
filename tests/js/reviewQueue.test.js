// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';
import { nextTick, reactive } from 'vue';
import AddTags from '@/views/General/Tagging/v2/AddTags.vue';
import { usePhotosStore } from '@stores/photos/index.js';
import { useRoute } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import TwoFactor from '@/components/Modal/Auth/TwoFactor.vue';
import { useTagsStore } from '@stores/tags/index.js';
import { useAdminStore } from '@stores/admin.js';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useModalStore } from '@/stores/modal';
import { useUserStore } from '@stores/user/index.js';
import { buildReviewPayload, hydrateReviewTags } from '@/composables/reviewTags.js';

const toast = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), warning: vi.fn() }));
vi.mock('vue-toastification', () => ({ useToast: () => toast }));
vi.mock('vue-router', () => ({
    useRoute: vi.fn(() => ({ name: 'AdminQueue', query: {} })),
    useRouter: () => ({ replace: vi.fn() }),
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
vi.mock('@/views/General/Tagging/v2/components/PhotoViewer.vue', () => ({ default: { template: '<div />' } }));

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key) => key }) }));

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
        stats: { total_pending: 12450 },
        photos: { data: rows, current_page: page, last_page: 2, per_page: 2, total: 4, from: (page - 1) * 2 + 1 },
    },
});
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

enableAutoUnmount(afterEach);
beforeEach(() => {
    setActivePinia(createPinia());
    useUserStore.mockReturnValue(reactive({ user: { id: 42 } }));
    vi.stubGlobal('axios', {
        get: vi.fn(async (url, config) => (config ? response(config.params.page) : { data: {} })),
        post: vi.fn(async () => ({ data: { success: true, approved: true, approved_count: 1 } })),
        patch: vi.fn(async () => ({ data: { success: true, photo: photo(1, 'saved') } })),
    });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
});
afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

describe.each([
    ['admin', AdminQueue],
    ['facilitator', FacilitatorQueue],
])('%s queue', (name, component) => {
    it('saves the selected category and type when two search results have the same name', async () => {
        const view = await queue(component);
        const search = view.getComponent({ name: 'UnifiedTagSearch' });
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                disconnect() {}
            }
        );
        const input = search.get('input');
        input.element.focus();
        await input.setValue('disposable');
        await vi.waitFor(() => expect(search.findAll('[role=option]')).toHaveLength(3));
        const drinks = search.findAll('[role=option]').find((option) => option.text().includes('Drinks'));
        expect(drinks.text()).toContain('Disposable');
        await drinks.trigger('mousedown', { button: 0 });
        document.activeElement.blur();
        await key('e');
        const request = name === 'admin' ? axios.post : axios.patch;
        expect(request.mock.calls[0][1].tags[1]).toMatchObject({
            category_litter_object_id: 6,
            litter_object_type_id: 4,
        });
    });

    it('preserves a historical quantity on blur and when saving a different edit', async () => {
        const row = photo(1);
        row.new_tags[0].quantity = row.new_tags[0].extra_tags[0].quantity = 175;
        axios.get.mockResolvedValueOnce(response(1, 42, [row]));
        const view = await queue(component);
        const input = view.get('[aria-label="Quantity"]');
        input.element.focus();
        input.element.blur();
        await nextTick();
        expect(quantity(view)).toBe(175);
        expect(button(view, 'Discard draft')).toBeUndefined();
        await view.get('[aria-label="Picked up status"]').trigger('click');
        await key('e');
        const request = name === 'admin' ? axios.post : axios.patch;
        expect(request.mock.calls[0][1].tags[0].quantity).toBe(175);
    });

    it('caps an explicitly edited quantity at 100', async () => {
        const view = await queue(component);
        await edit(view, 101);
        expect(quantity(view)).toBe(100);
        expect(view.get('[aria-label="Increase quantity"]').element.disabled).toBe(true);
    });

    it('uses the same guarded approval for buttons and keys, including explicit discard', async () => {
        const view = await queue(component);
        expect(button(view, 'Approve photo')).toBeTruthy();
        expect(view.text()).toContain('Brand: Example');
        expect(view.text()).toContain('Still there');
        await key('e');
        await edit(view);
        expect(button(view, 'Approve photo')).toBeUndefined();
        await key('A');
        await key('E', { repeat: true });
        await key('e', { ctrlKey: true });
        useModalStore().show = true;
        await key('e');
        useModalStore().show = false;
        expect(axios.post).not.toHaveBeenCalled();
        expect(axios.patch).not.toHaveBeenCalled();
        await button(view, 'Discard draft').trigger('click');
        expect(quantity(view)).toBe(2);
        await button(view, 'Approve photo').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledTimes(1);
        if (component === FacilitatorQueue) document.activeElement.blur();
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(2);
    });

    it('retains per-photo edits across pages and saves a brand-only card with E', async () => {
        const view = await queue(component);
        await edit(view);
        await key('k');
        expect(quantity(view)).toBe(2);
        await edit(view, 8);
        await key('ArrowRight');
        expect(quantity(view)).toBe(2);
        document.activeElement.blur();
        await key('j');
        document.activeElement.blur();
        expect(quantity(view)).toBe(8);
        await key('j');
        expect(quantity(view)).toBe(5);
        await key('e');
        const request = name === 'admin' ? axios.post : axios.patch;
        expect(request.mock.calls[0][1]).toMatchObject({
            revision: 'original',
            tags: [{ quantity: 5, brand_only: true, brand: { id: 44 }, picked_up: false }],
        });
        expect(button(view, 'Approve photo')).toBeTruthy();
        document.activeElement.blur();
        await key('k');
        expect(quantity(view)).toBe(8);
    });

    it('blocks empty replacements and keeps drafts on errors without double submission', async () => {
        const view = await queue(component);
        list(view).vm.$emit('remove-tag', 'existing-1');
        await key('e');
        expect(toast.error).toHaveBeenCalled();
        expect(axios.post).not.toHaveBeenCalled();
        expect(axios.patch).not.toHaveBeenCalled();
        await button(view, 'Discard draft').trigger('click');
        await edit(view);
        const request = name === 'admin' ? axios.post : axios.patch;
        const pending = Promise.withResolvers();
        request.mockReturnValueOnce(pending.promise);
        await button(view, 'Save & approve').trigger('click');
        await key('e');
        await key('k');
        expect(request).toHaveBeenCalledTimes(1);
        vi.spyOn(console, 'error').mockImplementation(() => {});
        pending.reject({ response: { status: 422 } });
        await flushPromises();
        expect(quantity(view)).toBe(5);
        expect(button(view, 'Save & approve')).toBeTruthy();
    });
});

it('loads the tag catalogue without waiting for the first page of photos', async () => {
    const loadTags = vi.fn();
    useTagsStore.mockReturnValueOnce({ ...useTagsStore(), objects: [], GET_ALL_TAGS: loadTags });
    const firstPage = Promise.withResolvers();
    axios.get.mockReturnValueOnce(firstPage.promise);
    await queue();
    expect(loadTags).toHaveBeenCalledOnce();
    firstPage.resolve(response());
    await flushPromises();
});

it('keeps form edits separate while paging, then applies and resets on page one', async () => {
    const view = await queue();
    await button(view, 'Filters').trigger('click');
    await view.get('input[placeholder="e.g. 42"]').setValue('9666');
    await key('Escape');
    await jumpPage(view, 2);
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toEqual({ page: 2, per_page: 20 });
    await button(view, 'Filters').trigger('click');
    await button(view, 'Apply').trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ page: 1, user_id: '9666' });
    await jumpPage(view, 2);
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ page: 2, user_id: '9666' });
    await button(view, 'Filters').trigger('click');
    await view
        .findAll('button')
        .find((b) => b.text() === 'Reset')
        .trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toEqual({ page: 1, per_page: 20 });
});

it.each(['admin', 'facilitator'])('ignores late %s pages', async (name) => {
    const store = name === 'admin' ? useAdminStore() : useTeamPhotosStore();
    const load = (page) => (name === 'admin' ? store.fetchPhotos(page) : store.fetchPhotos(7, page));
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const first = load(1);
    await load(2);
    pending.resolve(response(1));
    expect(await first).toBe(false);
    expect(store.photos.current_page).toBe(2);
});

it('resumes the challenged photo in place without replaying the interrupted save', async () => {
    const view = await queue();
    const store = useAdminStore();
    await jumpPage(view, 2);
    await flushPromises();
    await key('k');
    await edit(view);
    axios.post.mockImplementationOnce(async () => {
        store.clear('two_factor_required');
        store.clear('two_factor_required');
        throw new Error('2FA');
    });
    await key('e');
    expect(store.photos.data).toEqual([]);
    expect(view.text()).not.toContain('#4');
    expect(view.findComponent({ name: 'ActiveTagsList' }).exists()).toBe(false);
    await button(view, 'Verify your identity').trigger('click');
    const challenge = mount(TwoFactor);
    await challenge.get('input').setValue('123456');
    await challenge.get('form').trigger('submit');
    await flushPromises();
    expect(axios.post).toHaveBeenCalledTimes(2);
    expect(axios.post.mock.lastCall[0]).toBe('/api/admin/two-factor/challenge');
    expect(view.text()).toContain('#4');
    expect(quantity(view)).toBe(5);
    expect(button(view, 'Save & approve')).toBeTruthy();
});

it('requires a decision if the server revision changed during verification', async () => {
    const view = await queue();
    await edit(view);
    const store = useAdminStore();
    store.clear('two_factor_required');
    await nextTick();
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(1, 'changed')]));
    await store.resumeQueue();
    expect(view.get('[role="alert"]').text()).toContain('changed');
    await key('e');
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
    await button(view, 'Discard draft').trigger('click');
    expect(quantity(view)).toBe(2);
});

it.each(['forbidden', 'unauthenticated', 'switch', 'logout'])('purges drafts on %s', async (reason) => {
    const view = await queue();
    await edit(view);
    const store = useAdminStore();
    if (reason === 'logout') useUserStore().user = {};
    else store.clear(reason === 'switch' ? 'two_factor_required' : reason);
    await nextTick();
    expect(store.photos.data).toEqual([]);
    if (reason === 'switch') axios.get.mockResolvedValueOnce(response(1, 77));
    await store.fetchPhotos();
    expect(quantity(view)).toBe(2);
});

it.each(['failed', 'unchanged'])('reports a saved facilitator edit separately from %s approval', async (result) => {
    const view = await queue(FacilitatorQueue);
    await edit(view);
    if (result === 'failed') axios.post.mockRejectedValueOnce(new Error('offline'));
    else axios.post.mockResolvedValueOnce({ data: { success: true, approved_count: 0 } });
    await key('e');
    expect(axios.post.mock.lastCall[1].revision).toBe('saved');
    expect(toast.warning).toHaveBeenCalledWith(expect.stringContaining('Tags saved'));
    expect(toast.success).not.toHaveBeenCalled();
});

it('rejects unresolved objects and missing or unknown extras, preserving independent brand counts', () => {
    for (const row of [
        { object: { id: 5 } },
        { extra_tags: [{ type: 'brand' }] },
        { extra_tags: [{ type: 'unknown' }] },
    ]) {
        const tags = hydrateReviewTags({ new_tags: [{ id: 1, quantity: 1, ...row }] });
        expect(() => buildReviewPayload(tags)).toThrow();
    }
    const input = photo(1);
    input.new_tags[0].extra_tags[0].quantity = 9;
    const tags = hydrateReviewTags(input);
    tags[0].quantity = 4;
    expect(buildReviewPayload(tags)[0]).toMatchObject({ brand: { quantity: 9 }, quantity: 4 });
});

it('resolves a legacy object in its original category, including typed and tri-state pickup values', () => {
    const lookup = vi.fn(() => 11);
    const rows = [true, false, null, 1, 0].map((picked_up, id) => ({
        id,
        quantity: 3,
        picked_up,
        category: { id: 4, key: 'food' },
        object: { id: 5, key: 'cup' },
        litter_object_type_id: 8,
    }));
    const saved = buildReviewPayload(hydrateReviewTags({ new_tags: rows }, lookup));
    expect(lookup).toHaveBeenCalledWith(4, 5);
    expect(saved[0]).toMatchObject({ category_litter_object_id: 11, litter_object_type_id: 8 });
    expect(saved.map((row) => row.picked_up)).toEqual([true, false, null, true, false]);
    rows[0].picked_up = 'invalid';
    expect(() => buildReviewPayload(hydrateReviewTags({ new_tags: rows }, lookup))).toThrow();
});

it('ignores a page response arriving after access was lost', async () => {
    const view = await queue();
    const store = useAdminStore();
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const loading = store.fetchPhotos(2);
    await key('a');
    store.clear('forbidden');
    pending.resolve(response(2));
    await loading;
    expect(axios.post).not.toHaveBeenCalled();
    expect(store.photos.data).toEqual([]);
    expect(view.text()).toContain('Admin access required');
});

it('keeps the admin write blocked after a server conflict and shows the latest tags on discard', async () => {
    const view = await queue();
    vi.spyOn(console, 'error').mockImplementation(() => {});
    await edit(view);
    axios.post.mockRejectedValueOnce({ response: { status: 409 } });
    const updated = photo(1, 'updated');
    updated.new_tags[0].quantity = 9;
    axios.get.mockResolvedValueOnce(response(1, 42, [updated]));
    await key('e');
    expect(view.get('[role="alert"]').text()).toContain('changed');
    await key('e');
    expect(axios.post).toHaveBeenCalledTimes(1);
    await button(view, 'Discard draft').trigger('click');
    expect(quantity(view)).toBe(9);
});

it('reports when admin edits are saved without another approval', async () => {
    const view = await queue();
    await edit(view);
    axios.post.mockResolvedValueOnce({ data: { success: true, approved: false } });
    await key('e');
    expect(toast.warning).toHaveBeenCalledWith(expect.stringContaining('Tags saved'));
    expect(toast.success).not.toHaveBeenCalled();
    expect(button(view, 'Approve photo')).toBeTruthy();
});

it('keeps facilitator date filters while paging and after submitting', async () => {
    const view = await queue(FacilitatorQueue);
    await view.findAll('input[type=date]')[1].setValue('2026-03-31');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ date_to: '2026-03-31', page: 1 });
    await button(view, 'Next Page').trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ date_to: '2026-03-31', page: 2 });
    await key('a');
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ date_to: '2026-03-31', page: 2 });
});

it('retries the failed page with the applied filters, even with unapplied form edits', async () => {
    const view = await queue();
    await button(view, 'Filters').trigger('click');
    await view.get('input[placeholder="e.g. 42"]').setValue('9666');
    await key('Escape');
    vi.spyOn(console, 'error').mockImplementation(() => {});
    axios.get.mockRejectedValueOnce(new Error('offline'));
    await jumpPage(view, 2);
    await flushPromises();
    expect(view.text()).toContain('Could not load');
    expect(view.text()).not.toContain('Queue is clear');
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
    await button(view, 'Retry').trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toEqual({ page: 2, per_page: 20 });
    await button(view, 'Filters').trigger('click');
    expect(view.get('input[placeholder="e.g. 42"]').element.value).toBe('9666');
});

it.each(['admin', 'facilitator'])('steps back when approval removes the last %s page', async (name) => {
    const view = await queue(name === 'admin' ? AdminQueue : FacilitatorQueue);
    if (name === 'admin') await jumpPage(view, 2);
    else await button(view, 'Next Page').trigger('click');
    await flushPromises();
    document.activeElement.blur();
    const empty = response(2, 42, []);
    empty.data.photos.last_page = 1;
    axios.get.mockResolvedValueOnce(empty);
    await key('a');
    expect(axios.get.mock.lastCall[1].params.page).toBe(1);
    expect(view.text()).toContain(name === 'admin' ? 'Photo #2' : '#1');
});

it('links the ID to the selected map point without changing the current draft', async () => {
    const view = await queue();
    await edit(view);
    const link = view.get('a[target="_blank"]');
    expect(link.attributes('href')).toBe('/global?lat=0&lon=-8.47&zoom=17&photo=1&load=true');
    expect(link.attributes('rel')).toBe('noopener noreferrer');
    expect(link.attributes('aria-label')).toContain('new tab');
    await key('k');
    expect(view.get('a').attributes('href')).toContain('photo=2&');
    await key('j');
    expect(quantity(view)).toBe(5);
    expect(axios.post).not.toHaveBeenCalled();
});

it('shows a plain ID and location unavailable for an unusable coordinate', async () => {
    axios.get.mockResolvedValueOnce(response(1, 42, [{ ...photo(1), lon: ' ' }]));
    const view = await queue();
    expect(view.find('a[target="_blank"]').exists()).toBe(false);
    expect(view.text()).toContain('Photo #1');
    expect(view.text()).toContain('Location unavailable');
});

it('separates filtered position, global count and contributor backlog and jumps between pages', async () => {
    const view = await queue();
    expect(view.get('header').text()).toContain((12450).toLocaleString());
    expect(view.get('.contributor').text()).toContain('612 pending');
    expect(view.get('.position').text()).toContain('1 of 4');
    await jumpPage(view, 2);
    await flushPromises();
    expect(view.get('.position').text()).toContain('3 of 4');
    await button(view, 'Prev').trigger('click');
    await flushPromises();
    expect(view.get('.position').text()).toContain('2 of 4');
    await view.get('.contributor').trigger('click');
    await button(view, 'Review this user').trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toEqual({ user_id: 45, page: 1, per_page: 20 });
    expect(view.get('.position').text()).toContain('1 of 4');
    expect(button(view, 'Filters').text()).toContain('1');
});

it('keeps filters accessible with no matches and prevents actions behind popovers', async () => {
    const view = await queue();
    await button(view, 'Filters').trigger('click');
    await key('a');
    await key('d');
    expect(axios.post).not.toHaveBeenCalled();
    await view.get('#filter-user_id').setValue('99');
    const empty = response(1, 42, []);
    Object.assign(empty.data.photos, { total: 0, last_page: 1, from: null });
    axios.get.mockResolvedValueOnce(empty);
    await button(view, 'Apply').trigger('click');
    await flushPromises();
    expect(view.get('.position').text()).toContain('0 of 0');
    expect(button(view, 'Approve photo').element.disabled).toBe(true);
    await button(view, 'Filters').trigger('click');
    expect(view.get('#filter-user_id').element.value).toBe('99');
    await key('Escape');
    expect(view.find('form').exists()).toBe(false);
});

it('gives search focus on slash and suppresses review shortcuts while typing', async () => {
    const view = await queue();
    await key('/');
    expect(document.activeElement).toBe(view.get('#queue-search').element);
    await key('a');
    await key('j');
    expect(axios.post).not.toHaveBeenCalled();
    await key('Escape');
    expect(view.get('#queue-search').element.value).toBe('');
});

it('shows one compact editor at a time and retains edits when switching rows', async () => {
    const row = photo(1);
    row.new_tags.push(...photo(2).new_tags);
    axios.get.mockResolvedValueOnce(response(1, 42, [row]));
    const view = await queue();
    const rows = view.findAll('.compact-card');
    expect(rows).toHaveLength(2);
    expect(view.text()).not.toContain(' XP');
    await rows[0].get('[aria-label="Edit details"]').trigger('click');
    await rows[0].get('[aria-label="Increase quantity"]').trigger('click');
    expect(rows[0].text()).toContain(' XP');
    await rows[1].get('[aria-label="Edit details"]').trigger('click');
    expect(rows[0].text()).not.toContain(' XP');
    expect(rows[1].text()).toContain(' XP');
    expect(quantity(view)).toBe(3);
    const other = await queue(FacilitatorQueue);
    expect(other.find('.compact-card').exists()).toBe(false);
    expect(other.text()).toContain(' XP');
});

it('prioritizes closing a menu, then fitting the photo, then clearing the search', async () => {
    const view = await queue();
    const image = view.get('main img');
    Object.defineProperties(image.element, { naturalWidth: { value: 300 }, naturalHeight: { value: 400 } });
    await image.trigger('load');
    await view.get('[aria-label="Zoom in"]').trigger('click');
    await view.get('#queue-search').setValue('cup');
    await view.get('[aria-label="More photo actions"]').trigger('click');
    await key('Escape');
    expect(button(view, 'Delete photo')).toBeUndefined();
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('150%');
    await key('Escape');
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('Fit');
    expect(view.get('#queue-search').element.value).toBe('cup');
    await key('Escape');
    expect(view.get('#queue-search').element.value).toBe('');
});

it('has one confirmed delete action shared with the keyboard shortcut', async () => {
    const view = await queue();
    expect(button(view, 'Delete photo')).toBeUndefined();
    await view.get('[aria-label="More photo actions"]').trigger('click');
    window.confirm.mockReturnValueOnce(false);
    await button(view, 'Delete photo').trigger('click');
    expect(axios.post).not.toHaveBeenCalled();
    await key('d');
    expect(window.confirm).toHaveBeenCalledTimes(2);
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/destroy', { photoId: 1, revision: 'original' });
});

describe('contributor approvals', () => {
    const url = '/api/admin/users/45/photo-approvals';
    const preview = {
        id: 8,
        admin_id: 42,
        user_id: 45,
        photo_id: 1,
        total: 612,
        was_trusted: false,
        approved: 0,
        skipped: 0,
    };
    const running = { ...preview, state: 'running', approved: 98, skipped: 2, mail_status: 'pending' };
    const complete = { ...running, state: 'completed', approved: 607, skipped: 5, mail_status: 'accepted' };
    beforeEach(() => {
        useUserStore().hasRole = (name) => name === 'superadmin';
        useAdminStore().filters.user_id = 45;
        HTMLDialogElement.prototype.showModal = function () {
            this.open = true;
        };
        HTMLDialogElement.prototype.close = function () {
            this.open = false;
        };
    });
    afterEach(() => {
        delete HTMLDialogElement.prototype.showModal;
        delete HTMLDialogElement.prototype.close;
        vi.useRealTimers();
    });

    async function open(view, record = preview) {
        axios.post.mockResolvedValueOnce({ data: record });
        await view.get('.contributor').trigger('click');
        await button(view, record.was_trusted ? 'Approve all' : 'Trust & approve all').trigger('click');
        await flushPromises();
    }

    it.each(['ordinary', 'unfiltered', 'mismatch'])('hides the action for %s review', async (mode) => {
        if (mode === 'ordinary') useUserStore().hasRole = () => false;
        else useAdminStore().filters.user_id = mode === 'mismatch' ? 77 : null;
        const view = await queue();
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Review this user')).toBeTruthy();
        expect(button(view, 'approve all')).toBeUndefined();
    });

    it('blocks unapplied filters and drafts on a different photo by the contributor', async () => {
        const view = await queue();
        await button(view, 'Filters').trigger('click');
        await view.get('#filter-user_id').setValue('99');
        await key('Escape');
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        await button(view, 'Review this user').trigger('click');
        await flushPromises();
        await edit(view);
        await key('k');
        await view.get('.contributor').trigger('click');
        expect(view.text()).toContain('drafts first');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('releases a draft only when the server confirms the photo left the queue', async () => {
        const view = await queue();
        await edit(view);
        axios.post.mockRejectedValueOnce({ response: { status: 409, data: { code: 'photo_left_queue' } } });
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
        await key('e');
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(false);
        expect(toast.warning).toHaveBeenCalledWith(expect.stringContaining('#1'));
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('keeps edits on the next photo when another reviewer removes the current one', async () => {
        const view = await queue();
        await key('k');
        await edit(view, 8);
        await key('j');
        await edit(view);
        axios.post.mockRejectedValueOnce({ response: { status: 409, data: { code: 'photo_left_queue' } } });
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
        await key('e');
        expect(quantity(view)).toBe(8);
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
    });

    it('retains a draft that merely moved off the current page on conflict', async () => {
        const view = await queue();
        await edit(view);
        axios.post.mockRejectedValueOnce({ response: { status: 409 } });
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
        await key('e');
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        axios.get.mockResolvedValueOnce(response(2, 42, [photo(1)]));
        await jumpPage(view, 2);
        await flushPromises();
        expect(quantity(view)).toBe(5);
    });

    it('previews the complete backlog, focuses Cancel, and ignores approval shortcuts', async () => {
        const view = await queue();
        await open(view);
        expect(axios.post).toHaveBeenCalledWith(url + '/preview', { photo_id: 1, revision: 'original' });
        expect(view.get('dialog').text()).toContain('Your filters match 4');
        expect(view.get('dialog').text()).toContain('612 pending public photos');
        expect(document.activeElement.textContent.trim()).toBe('Cancel');
        await key('a');
        await key('e');
        await key('k');
        await button(view, 'Cancel').trigger('click');
        expect(view.find('dialog').exists()).toBe(false);
        expect(axios.post).toHaveBeenCalledTimes(1);
    });

    it('submits once and keeps status visible after polling refreshes an empty queue', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const view = await queue();
        await open(view);
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        const confirm = button(view, 'Trust & approve up to');
        await confirm.trigger('click');
        await confirm.trigger('click');
        expect(axios.post).toHaveBeenCalledTimes(2);
        expect(axios.post).toHaveBeenLastCalledWith(url + '/8/confirm', { photo_id: 1 });
        pending.resolve({ data: running });
        await flushPromises();
        expect(view.text()).toContain('100 of 612 checked');
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(2);
        axios.get.mockResolvedValueOnce({ data: complete }).mockResolvedValueOnce({
            data: { ...response(1, 42, []).data, approval_run: complete },
        });
        await vi.advanceTimersByTimeAsync(4999);
        expect(axios.get).not.toHaveBeenCalledWith(url + '/8');
        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(axios.get).toHaveBeenCalledWith(url + '/8');
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/get-countries-with-photos');
        expect(view.text()).toContain('607 approved');
        expect(view.text()).toContain('5 skipped');
        expect(view.text()).toContain('Email accepted');
        expect(view.text()).toContain('No pending photos');
        expect(useAdminStore().filters.user_id).toBe(45);
        expect(button(view, 'Clear filters')).toBeTruthy();
    });

    it.each(['running', 'queued', 'sending'])('suspends %s polling while the tab is hidden', async (state) => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        const record = state === 'running' ? running : { ...complete, mail_status: state };
        axios.get.mockResolvedValueOnce({ data: { ...response().data, approval_run: record } });
        const view = await queue();
        axios.get.mockClear().mockResolvedValue({ data: { ...record } });
        await vi.advanceTimersByTimeAsync(3000);
        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(20000);
        expect(axios.get).not.toHaveBeenCalled();
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(5000);
        expect(axios.get).toHaveBeenCalledExactlyOnceWith(url + '/8');
        view.unmount();
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(10000);
        expect(axios.get).toHaveBeenCalledTimes(1);
    });

    it('defers a completion refresh if the tab becomes hidden during a status request', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        axios.get.mockResolvedValueOnce({ data: { ...response().data, approval_run: running } });
        await queue();
        const pending = Promise.withResolvers();
        axios.get.mockClear().mockReturnValueOnce(pending.promise);
        await vi.advanceTimersByTimeAsync(5000);
        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        pending.resolve({ data: complete });
        await vi.advanceTimersByTimeAsync(15000);
        expect(axios.get).toHaveBeenCalledExactlyOnceWith(url + '/8');
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        axios.get.mockResolvedValueOnce({ data: complete });
        await vi.advanceTimersByTimeAsync(5000);
        expect(axios.get).toHaveBeenCalledWith('/api/admin/photos', expect.anything());
    });

    it('does not propose a new trust change for an already trusted contributor', async () => {
        const page = response();
        page.data.photos.data[0].user.is_trusted = true;
        axios.get.mockResolvedValueOnce(page);
        const view = await queue();
        await open(view, { ...preview, was_trusted: true });
        expect(view.get('dialog').text()).not.toContain('Trust');
        expect(button(view, 'Approve up to 612')).toBeTruthy();
    });

    it('recovers a paused run on reload, and resumes only when explicitly requested', async () => {
        axios.get.mockResolvedValueOnce({
            data: {
                ...response(1, 42, []).data,
                approval_run: { ...running, state: 'paused', pause_reason: 'worker_failed', granted_trust: true },
            },
        });
        const view = await queue();
        expect(view.text()).toContain('Earlier approvals still apply');
        expect(axios.post).not.toHaveBeenCalled();
        axios.post.mockResolvedValueOnce({ data: running });
        await button(view, 'Resume review').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith(url + '/8/resume', {});
        expect(view.text()).toContain('Reviewing');
    });

    it('requires explicit confirmation to finish a paused review without resuming it', async () => {
        axios.get.mockResolvedValueOnce({
            data: {
                ...response().data,
                approval_run: { ...running, admin_id: 43, state: 'paused', pause_reason: 'authority_revoked' },
            },
        });
        const view = await queue();
        expect(button(view, 'Resume review')).toBeUndefined();
        window.confirm.mockReturnValueOnce(false);
        await button(view, 'End review').trigger('click');
        expect(axios.post).not.toHaveBeenCalled();
        axios.post.mockResolvedValueOnce({ data: complete });
        await button(view, 'End review').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith(url + '/8/finish', {});
    });

    it.each(['failed', 'unknown', 'accepted', 'skipped'])(
        'offers mail retry only for confirmed failures (%s)',
        async (mail_status) => {
            axios.get.mockResolvedValueOnce({
                data: {
                    ...response(1, 42, []).data,
                    approval_run: { ...complete, mail_status },
                },
            });
            const view = await queue();
            const retry = button(view, 'Retry email');
            if (mail_status === 'failed') {
                axios.post.mockResolvedValueOnce({ data: { ...complete, mail_status: 'queued' } });
                await retry.trigger('click');
                await flushPromises();
                expect(axios.post).toHaveBeenCalledWith(url + '/8/retry-mail', {});
                expect(view.text()).toContain('Email queued');
            } else {
                expect(retry).toBeUndefined();
            }
        }
    );

    it('drops the preview on second-factor lock and never replays the write', async () => {
        const view = await queue();
        await open(view);
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        await button(view, 'Trust & approve up to').trigger('click');
        useAdminStore().clear('two_factor_required');
        await nextTick();
        expect(view.find('dialog').exists()).toBe(false);
        pending.reject({ response: { status: 403 } });
        await useAdminStore().resumeQueue();
        await flushPromises();
        expect(axios.post).toHaveBeenCalledTimes(2);
        expect(useAdminStore().approvalRun).toBeNull();
    });
});

it('keeps reloaded tags editable after revoking the selected photo in All', async () => {
    const view = await queue(FacilitatorQueue);
    await button(view, 'All').trigger('click');
    await flushPromises();
    axios.post.mockResolvedValueOnce({ data: { success: true, revoked_count: 1 } });
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(1, 'revoked')]));
    await button(view, 'Revoke').trigger('click');
    await flushPromises();
    expect(list(view).props('tags')).toHaveLength(1);
    await edit(view, 8);
    await button(view, 'Save & approve').trigger('click');
    await flushPromises();
    expect(axios.patch.mock.calls[0][1]).toMatchObject({ revision: 'revoked', tags: [{ quantity: 8 }] });
});

async function uploadEditor(row) {
    useRoute.mockReturnValueOnce({ query: { photo: '1' } });
    usePhotosStore.mockReturnValue(reactive({ GET_SINGLE_PHOTO: async () => row, untaggedStats: {} }));
    const view = mount(AddTags, {
        attachTo: document.body,
        global: {
            mocks: { $t: (s) => s },
            stubs: { RouterLink: true, TaggingHeader: true, OnboardingChips: true, StepIndicator: true },
        },
    });
    await flushPromises();
    return view;
}

it('leaves historical upload quantities alone when reselecting a brand or custom tag', async () => {
    const row = photo(1);
    row.new_tags[0].quantity = 175;
    row.new_tags.push({ id: 2, quantity: 150, extra_tags: [{ type: 'custom_tag', tag: { key: 'example' } }] });
    const view = await uploadEditor(row);
    const search = view.getComponent({ name: 'UnifiedTagSearch' });
    search.vm.$emit('tag-selected', { id: 'brand-44', type: 'brand', raw: { id: 44, key: 'example' } });
    search.vm.$emit('custom-tag', { key: 'example' });
    await nextTick();
    expect(
        list(view)
            .props('tags')
            .map((tag) => tag.quantity)
    ).toEqual([175, 150]);
    localStorage.removeItem('recentTags');
});

it('calculates XP from the edited card quantity for a saved brand-only upload', async () => {
    const view = await uploadEditor(photo(1));
    const header = view.getComponent({ name: 'TaggingHeader' });
    expect(header.props('xpPreview')).toBe(6);
    await edit(view, 5);
    expect(header.props('xpPreview')).toBe(15);
    expect(list(view).text()).toContain('+15 XP');
});

it.each(['Reset tags', 'Delete photo'])('sends the revision for %s and refreshes a stale photo', async (action) => {
    const view = await queue();
    vi.spyOn(console, 'error').mockImplementation(() => {});
    axios.post.mockRejectedValueOnce({ response: { status: 409, data: { message: 'Changed photo' } } });
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
    await view.get('[aria-label="More photo actions"]').trigger('click');
    await button(view, action).trigger('click');
    await flushPromises();
    expect(axios.post.mock.calls[0][1]).toEqual({ photoId: 1, revision: 'original' });
    expect(toast.error).toHaveBeenCalledWith('Changed photo');
    expect(useAdminStore().photos.data[0].id).toBe(2);
    expect(useAdminStore().submitting).toBe(false);
});
