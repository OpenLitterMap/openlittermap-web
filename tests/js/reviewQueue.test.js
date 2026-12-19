// @vitest-environment jsdom
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';
import { nextTick, reactive, ref } from 'vue';
import {
    calculateTotalXp,
    getHeaderBreakdown,
    getTagBreakdownParts,
} from '@/views/General/Tagging/v2/useXpCalculator.js';
import AddTags from '@/views/General/Tagging/v2/AddTags.vue';
import { usePhotosStore } from '@stores/photos/index.js';
import { useRoute } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import UserRow from '@/views/Admin/components/UserRow.vue';
import TeamPhotoEdit from '@/views/Teams/TeamPhotoEdit.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import TwoFactor from '@/components/Modal/Auth/TwoFactor.vue';
import { useTagsStore } from '@stores/tags/index.js';
import { useAdminStore } from '@stores/admin.js';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useModalStore } from '@/stores/modal';
import { useUserStore } from '@stores/user/index.js';
import { buildReviewPayload, hydrateReviewTags } from '@/composables/reviewTags.js';
import { useTagEdits } from '@/composables/useTagEdits.js';

const replaceRoute = vi.hoisted(() => vi.fn());
const toast = vi.hoisted(() => ({ info: vi.fn(), error: vi.fn(), success: vi.fn(), warning: vi.fn() }));
vi.mock('vue-toastification', () => ({ useToast: () => toast }));
vi.mock('vue-router', () => ({
    useRoute: vi.fn(() => ({ name: 'AdminQueue', query: {} })),
    useRouter: () => ({ replace: replaceRoute, push: vi.fn() }),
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

enableAutoUnmount(afterEach);
beforeEach(() => {
    setActivePinia(createPinia());
    useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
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
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

describe('team photo details', () => {
    mockDialogs();
    const details = (row, props = {}) =>
        mount(TeamPhotoEdit, {
            attachTo: document.body,
            props: { photo: row, teamId: 7, isLeader: true, isSchoolTeam: true, ...props },
        });

    it.each([{ isLeader: false }, { isSchoolTeam: false }])('keeps photos read-only for %o', (props) => {
        const view = details(photo(8), props);
        expect(view.text()).toContain('example');
        expect(button(view, 'Edit tags')).toBeUndefined();
        expect(button(view, 'Delete photo')).toBeUndefined();
    });

    it.each([true, false])('saves the selected photo without publishing it (public=%s)', async (is_public) => {
        const row = { ...photo(8), is_public };
        row.new_tags[0].picked_up = null;
        row.new_tags[0].extra_tags[0].quantity = 9;
        row.new_tags[0].extra_tags.push({ type: 'material', tag: { id: 12, key: 'plastic' } });
        const view = details(row);
        await button(view, 'Edit tags').trigger('click');
        expect(button(view, 'Save changes').element.disabled).toBe(true);
        await edit(view, 5);
        await button(view, 'Save changes').trigger('click');
        await flushPromises();
        expect(axios.patch).toHaveBeenCalledWith('/api/teams/photos/8/tags', {
            revision: 'original',
            tags: [
                expect.objectContaining({
                    quantity: 5,
                    picked_up: null,
                    brand_only: true,
                    brand: { id: 44, key: 'example', quantity: 9 },
                    materials: [12],
                }),
            ],
        });
        expect(axios.post).not.toHaveBeenCalled();
        expect(view.emitted('saved')).toHaveLength(1);
    });

    it('closes stale details and refreshes the list on a delete conflict', async () => {
        const view = details(photo(8));
        axios.delete.mockRejectedValueOnce({ response: { status: 409, data: { message: 'Changed photo' } } });
        await button(view, 'Delete photo').trigger('click');
        await flushPromises();
        expect(axios.delete).toHaveBeenCalledWith('/api/teams/photos/8', {
            params: { team_id: 7, revision: 'original' },
        });
        expect(axios.get).toHaveBeenCalledTimes(1);
        expect(view.emitted('deleted')).toBeUndefined();
        expect(view.emitted('close')).toHaveLength(1);
        expect(toast.error).toHaveBeenCalledWith('Changed photo');
    });

    it('asks before closing a dirty editor and never saves on cancel', async () => {
        const view = details(photo(8));
        await button(view, 'Edit tags').trigger('click');
        await edit(view);
        window.confirm.mockReturnValueOnce(false);
        await view.get('dialog').trigger('cancel');
        expect(view.emitted('close')).toBeUndefined();
        expect(quantity(view)).toBe(5);
        await button(view, 'Cancel').trigger('click');
        expect(view.emitted('close')).toHaveLength(1);
        expect(axios.patch).not.toHaveBeenCalled();
    });

    it('keeps edits on failure and blocks stale resubmission without approving', async () => {
        const view = details(photo(8));
        await button(view, 'Edit tags').trigger('click');
        await edit(view, 5);
        axios.patch.mockRejectedValueOnce({ response: { status: 422, data: { message: 'Invalid tag' } } });
        await button(view, 'Save changes').trigger('click');
        await flushPromises();
        expect(view.get('[role=alert]').text()).toBe('Invalid tag');
        expect(quantity(view)).toBe(5);
        axios.patch.mockRejectedValueOnce({ response: { status: 409 } });
        await button(view, 'Save changes').trigger('click');
        await flushPromises();
        expect(view.get('[role=alert]').text()).toContain('changed');
        expect(button(view, 'Save changes').element.disabled).toBe(true);
        expect(axios.post).not.toHaveBeenCalled();
        expect(view.emitted('saved')).toBeUndefined();
    });
});

it('keeps status filters accessible when a school has no pending photos', async () => {
    axios.get.mockResolvedValueOnce(emptyQueue());
    const view = await queue(FacilitatorQueue);
    expect(view.text()).toContain('No matching photos');
    await button(view, 'Approved').trigger('click');
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ team_id: 7, status: 'approved', page: 1 });
    expect(quantity(view)).toBe(2);
});

describe.each([
    ['admin', AdminQueue],
    ['facilitator', FacilitatorQueue],
])('%s queue', (name, component) => {
    it('scores dumping sizes on load, selection, type changes and removal', async () => {
        const catalogue = useTagsStore();
        catalogue.objects[0].key = 'dumping';
        catalogue.types = ['small', 'medium', 'large'].map((key, i) => ({ id: i + 4, key }));
        catalogue.getTypesForClo = () => catalogue.types;
        catalogue.categoryObjectTypes = catalogue.types.map(({ id }) => ({
            category_litter_object_id: 5,
            litter_object_type_id: id,
        }));
        useTagsStore.mockReturnValueOnce(catalogue);
        const row = photo(1);
        row.new_tags = [
            {
                id: 1,
                quantity: 2,
                object: catalogue.objects[0],
                category_litter_object_id: 5,
                litter_object_type_id: 4,
            },
        ];
        axios.get.mockResolvedValueOnce(response(1, 42, [row]));
        const view = await queue(component);
        const cards = list(view);
        const xp = () => calculateTotalXp(cards.props('tags'));
        expect(xp()).toBe(20);
        const search = view.getComponent({ name: 'UnifiedTagSearch' });
        for (const option of search.props('tags').filter((tag) => tag.typeId > 4)) {
            search.vm.$emit('tag-selected', option);
            cards.vm.$emit('set-picked-up', cards.props('tags').at(-1).id, false);
        }
        expect(xp()).toBe(95);
        cards.vm.$emit('set-type', 'existing-1', 6);
        expect(xp()).toBe(175);
        cards.vm.$emit('set-type', 'existing-1', null);
        expect(xp()).toBe(77);
    });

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
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ page: 1, user_id: 9666 });
    await jumpPage(view, 2);
    await flushPromises();
    expect(axios.get.mock.lastCall[1].params).toMatchObject({ page: 2, user_id: 9666 });
    await button(view, 'Filters').trigger('click');
    await view
        .findAll('button')
        .find((b) => b.text() === 'Clear all filters')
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
    for (const action of ['Save & approve', 'Delete photo', 'Reset tags']) {
        expect(button(view, action).element.disabled).toBe(true);
    }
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
    const saved = buildReviewPayload(hydrateReviewTags({ new_tags: rows }, { getCloId: lookup }));
    expect(lookup).toHaveBeenCalledWith(4, 5);
    expect(saved[0]).toMatchObject({ category_litter_object_id: 11, litter_object_type_id: 8 });
    expect(saved.map((row) => row.picked_up)).toEqual([true, false, null, true, false]);
    rows[0].picked_up = 'invalid';
    expect(() => buildReviewPayload(hydrateReviewTags({ new_tags: rows }, { getCloId: lookup }))).toThrow();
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
    for (const action of ['Save & approve', 'Delete photo', 'Reset tags']) {
        expect(button(view, action).element.disabled).toBe(true);
    }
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
    await key('r');
    expect(axios.post).not.toHaveBeenCalled();
    await view.get('#filter-photo_id').setValue('99');
    axios.get.mockResolvedValueOnce(emptyQueue());
    await button(view, 'Apply').trigger('click');
    await flushPromises();
    expect(view.get('.position').text()).toContain('0 of 0');
    for (const action of ['Approve photo', 'Delete photo', 'Reset tags']) {
        expect(button(view, action).element.disabled).toBe(true);
    }
    await button(view, 'Filters').trigger('click');
    expect(view.get('#filter-photo_id').element.value).toBe('99');
    await key('Escape');
    expect(view.find('form').exists()).toBe(false);
});

it('gives search focus on slash and suppresses review shortcuts while typing', async () => {
    const view = await queue();
    await key('/');
    expect(document.activeElement).toBe(view.get('#queue-search').element);
    await key('a');
    await key('r');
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
    await button(view, 'Filters').trigger('click');
    await key('Escape');
    expect(view.find('#filter-country_id').exists()).toBe(false);
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('150%');
    await key('Escape');
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('Fit');
    expect(view.get('#queue-search').element.value).toBe('cup');
    await key('Escape');
    expect(view.get('#queue-search').element.value).toBe('');
});

it('has one confirmed delete action shared with the keyboard shortcut', async () => {
    const view = await queue();
    const actions = view.get('[aria-label="Photo actions"]').findAll('button');
    expect(actions.map((action) => action.text())).toEqual([
        expect.stringContaining('Approve photo'),
        expect.stringContaining('Delete photo'),
        expect.stringContaining('Reset tags'),
    ]);
    window.confirm.mockReturnValueOnce(false);
    await button(view, 'Delete photo').trigger('click');
    expect(axios.post).not.toHaveBeenCalled();
    await key('d');
    expect(window.confirm).toHaveBeenCalledTimes(2);
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/destroy', { photoId: 1, revision: 'original' });
});

it('confirms Reset tags on R and leaves browser reload shortcuts alone', async () => {
    const view = await queue();
    expect(button(view, 'Reset tags').get('kbd').text()).toBe('R');
    for (const options of [{ ctrlKey: true }, { metaKey: true }, { repeat: true }]) await key('r', options);
    expect(window.confirm).not.toHaveBeenCalled();
    window.confirm.mockReturnValueOnce(false);
    await key('r');
    expect(window.confirm).toHaveBeenCalledWith('Reset all tags and return this photo to the untagged queue?');
    expect(axios.post).not.toHaveBeenCalled();
    await key('R');
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/reset-tags', { photoId: 1, revision: 'original' });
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

describe('verification shortcuts', () => {
    mockDialogs();
    const compass = '[aria-label="Magnifier"]';

    it('shows the complete shortcut guide and keeps photo actions and navigation paused', async () => {
        const view = await queue();
        await edit(view);
        await key('?', { shiftKey: true });
        const dialog = view.get('dialog[open]');
        expect(dialog.text()).toContain('Keyboard shortcuts');
        const keys = dialog.findAll('kbd').map((cap) => cap.text());
        expect(keys).toEqual(
            expect.arrayContaining([
                '?',
                'Esc',
                'A',
                'D',
                'E',
                'R',
                'M',
                'Scroll',
                'Shift + Scroll',
                '/',
                'K',
                'J',
                'S',
                '→',
                '←',
                '↑',
                '↓',
                'Enter',
            ])
        );
        await dialog.trigger('pointerdown');
        for (const action of ['a', 'd', 'e', 'r', 'm', 's', 'k', 'ArrowRight', '/']) await key(action);
        await key('?', { repeat: true });
        expect(view.get('dialog').element.open).toBe(true);
        expect(view.get(compass).attributes('aria-pressed')).toBe('false');
        expect(window.confirm).not.toHaveBeenCalled();
        expect(axios.post).not.toHaveBeenCalled();
        await key('Escape');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.text()).toContain('Photo #1');
        expect(quantity(view)).toBe(5);
        await view.get('[aria-label="Keyboard shortcuts"]').trigger('click');
        await key('?');
        expect(view.find('dialog').exists()).toBe(false);
    });

    it('leaves text entry, popovers and other dialogs alone', async () => {
        const view = await queue();
        await key('/');
        await key('?');
        await key('m');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.get(compass).attributes('aria-pressed')).toBe('false');
        await key('Escape');
        await button(view, 'Filters').trigger('click');
        await key('?');
        expect(view.find('dialog').exists()).toBe(false);
        await key('Escape');
        useModalStore().show = true;
        await key('?');
        await key('m');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.get(compass).attributes('aria-pressed')).toBe('false');
    });

    it('routes wheel input to the active lens and leaves browser zoom and the underlying photo alone', async () => {
        const view = await queue();
        await view.get('main img').trigger('load');
        const viewport = view.get('.photo-viewport');
        const scroll = async (deltaY, options = {}) => {
            const event = new WheelEvent('wheel', { deltaY, cancelable: true, ...options });
            viewport.element.dispatchEvent(event);
            await nextTick();
            return event.defaultPrevented;
        };
        const fit = view.get('[aria-label="Fit photo"]');
        await scroll(-100);
        expect(fit.text()).toBe('120%');
        await key('m');
        const size = view.get('[aria-label="lens size"]');
        const zoom = view.get('[aria-label="lens zoom"]');
        expect(await scroll(-100)).toBe(true);
        expect(zoom.text()).toContain('2.5×');
        expect(size.text()).toContain('180px');
        expect(await scroll(0, { shiftKey: true, deltaX: -100 })).toBe(true);
        expect(size.text()).toContain('200px');
        expect(zoom.text()).toContain('2.5×');
        expect(await scroll(100, { ctrlKey: true })).toBe(false);
        expect(await scroll(100, { metaKey: true })).toBe(false);
        expect(await scroll(0, { deltaX: 100 })).toBe(false);
        expect(zoom.text()).toContain('2.5×');
        for (const delta of [100, -100]) {
            for (let i = 0; i < 15; i++) {
                await scroll(delta);
                await scroll(delta, { shiftKey: true });
            }
            expect(size.text()).toContain(delta > 0 ? '100px' : '320px');
            expect(zoom.text()).toContain(delta > 0 ? '1.5×' : '6×');
            expect(fit.text()).toBe('120%');
        }
        await key('m');
        await scroll(100);
        expect(fit.text()).toBe('Fit');
    });

    it('shares the compass toggle with M and keeps independent lens settings across photos', async () => {
        const view = await queue();
        await key('m', { metaKey: true });
        expect(view.get(compass).attributes('aria-pressed')).toBe('false');
        await key('m');
        expect(view.get(compass).attributes('aria-pressed')).toBe('true');
        await view.get('[aria-label="Increase lens size"]').trigger('click');
        await view.get('[aria-label="Increase lens zoom"]').trigger('click');
        await key('k');
        expect(view.text()).toContain('Photo #2');
        expect(view.get('[aria-label="lens size"]').text()).toContain('200px');
        expect(view.get('[aria-label="lens zoom"]').text()).toContain('2.5×');
        expect(view.get('[aria-label="Fit photo"]').text()).toBe('Fit');
        await view.get(compass).trigger('click');
        expect(view.find('[aria-label="lens size"]').exists()).toBe(false);
        await key('M');
        for (let i = 0; i < 10; i++) {
            await view.get('[aria-label="Decrease lens size"]').trigger('click');
            await view.get('[aria-label="Decrease lens zoom"]').trigger('click');
        }
        expect(view.get('[aria-label="lens size"]').text()).toContain('100px');
        expect(view.get('[aria-label="lens zoom"]').text()).toContain('1.5×');
        expect(axios.post).not.toHaveBeenCalled();
    });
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
        useRoute.mockReturnValue({ name: 'AdminQueue', query: { user_id: '45' } });
    });
    mockDialogs();
    afterEach(() => {
        vi.useRealTimers();
    });

    async function open(view, record = preview) {
        axios.post.mockResolvedValueOnce({ data: record });
        await view.get('.contributor').trigger('click');
        expect(view.text()).toContain('one summary email');
        await button(view, record.was_trusted ? 'Approve all' : 'Trust & approve all').trigger('click');
        await flushPromises();
    }

    it.each(['ordinary', 'unfiltered', 'mismatch'])('hides the action for %s review', async (mode) => {
        if (mode === 'ordinary') useUserStore().hasRole = () => false;
        else useRoute.mockReturnValue({ query: mode === 'mismatch' ? { user_id: '77' } : {} });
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
        expect(useAdminStore().filterForm.user_id).toBe('99');
        await button(view, 'Filters').trigger('click');
        await view.get('#filter-user_id').setValue('45');
        await key('Escape');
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

    it('explains the Users panel limit and keeps approval separate from trust and email', async () => {
        const confirm = vi.fn().mockResolvedValue(false);
        const user = { id: 45, username: 'testuser', roles: [], pending_photos: 12, created_at: '2026-01-03' };
        const row = mount(UserRow, { props: { user }, global: { provide: { confirm } } });
        await button(row, 'Approve photos only').trigger('click');
        expect(confirm.mock.calls[0][0].message).toContain('Trust stays unchanged and no email is sent.');
        expect(axios.post).not.toHaveBeenCalled();

        await row.setProps({ user: { ...user, pending_photos: 612 } });
        confirm.mockResolvedValueOnce(true);
        await button(row, 'Approve up to 500').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/users/45/approve-all');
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

    it('advances after bulk approval, retaining the completed run and email status', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        useRoute.mockReturnValue({ query: { user_id: '45', country_id: '1', state_id: '7' } });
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
        expect(view.get('[aria-label="Remove user filter"]').element.disabled).toBe(true);
        expect(button(view, 'Clear all filters').element.disabled).toBe(true);
        axios.get.mockClear();
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(2);
        axios.get.mockResolvedValueOnce({ data: complete }).mockResolvedValueOnce({
            data: { ...emptyQueue().data, approval_run: complete },
        });
        await vi.advanceTimersByTimeAsync(4999);
        expect(axios.get).not.toHaveBeenCalledWith(url + '/8');
        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(axios.get).toHaveBeenCalledWith(url + '/8');
        expect(axios.get).toHaveBeenCalledWith('/api/admin/get-countries-with-photos');
        expect(axios.get).toHaveBeenCalledWith('/api/admin/get-states-with-photos', { params: { country_id: 1 } });
        expect(view.text()).toContain('607 approved');
        expect(view.text()).toContain('5 skipped');
        expect(view.text()).toContain('Email accepted');
        expect(view.text()).toContain('Photo #1');
        expect(useAdminStore().filters.user_id).toBeNull();
        expect(replaceRoute).toHaveBeenLastCalledWith({ query: { country_id: '1', state_id: '7' } });
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, state_id: 7, page: 1, per_page: 20 });
        await button(view, 'Dismiss').trigger('click');
        expect(view.text()).not.toContain('607 approved');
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
                ...emptyQueue().data,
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
                    ...emptyQueue().data,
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

it('requires tags before approval and allows a facilitator to add them', async () => {
    axios.get.mockResolvedValueOnce(response(1, 42, [{ ...photo(1), new_tags: [] }]));
    const view = await queue(FacilitatorQueue);
    expect(button(view, 'Approve photo').element.disabled).toBe(true);
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();

    const search = view.getComponent({ name: 'UnifiedTagSearch' });
    search.vm.$emit('tag-selected', { type: 'object', cloId: 5, raw: { id: 1, key: 'cup' } });
    await nextTick();
    await button(view, 'Save & approve').trigger('click');
    await flushPromises();
    expect(axios.patch.mock.calls[0][1].tags[0].category_litter_object_id).toBe(5);
    expect(axios.post).toHaveBeenCalledWith('/api/teams/photos/approve', {
        team_id: 7, photo_ids: [1], revision: 'saved',
    });
});

it.each(['r', 'd'])('refreshes a stale facilitator photo after pressing %s', async (shortcut) => {
    await queue(FacilitatorQueue);
    const request = shortcut === 'r' ? axios.post : axios.delete;
    request.mockRejectedValueOnce({ response: { status: 409, data: { message: 'Changed photo' } } });
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(1, 'updated')]));
    await key(shortcut);
    const params = { team_id: 7, revision: 'original' };
    if (shortcut === 'r') {
        expect(axios.post).toHaveBeenCalledWith('/api/teams/photos/revoke', { ...params, photo_ids: [1] });
    } else {
        expect(axios.delete).toHaveBeenCalledWith('/api/teams/photos/1', { params });
    }
    expect(toast.error).toHaveBeenCalledWith('Changed photo');
    expect(useTeamPhotosStore().photos.data[0].revision).toBe('updated');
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

describe('shared tag edits', () => {
    it('sets and clears the saved type and XP key together', () => {
        const tags = ref([{ id: 1 }]);
        const { setTagType } = useTagEdits(tags, { types: [{ id: 4, key: 'large' }] });
        setTagType(1, 4);
        expect(tags.value[0]).toMatchObject({ typeId: 4, typeKey: 'large' });
        setTagType(1, null);
        expect(tags.value[0]).toMatchObject({ typeId: null, typeKey: null });
    });

    it.each([
        ['brand', 'brands', { id: 2, key: 'example', quantity: 3 }],
        ['material', 'materials', { id: 3, key: 'plastic' }],
        ['custom', 'customTags', 'stained'],
    ])('adds a %s detail once and removes it', (type, field, value) => {
        const tags = ref([{ id: 1 }]);
        const { addTagDetail, removeTagDetail } = useTagEdits(tags);
        addTagDetail(1, { type, value });
        addTagDetail(1, { type, value });
        expect(tags.value[0][field]).toEqual([value]);
        removeTagDetail(1, { type, value });
        expect(tags.value[0][field]).toEqual([]);
    });

    it.each(['brand', 'material'])('rejects a detail matching the primary %s ID', (type) => {
        const tags = ref([{ id: 1, [type]: { id: 42, key: 'primary' } }]);
        const { addTagDetail } = useTagEdits(tags);
        addTagDetail(1, { type, value: { id: 42 } });
        expect(tags.value[0][type + 's'] ?? []).toEqual([]);
    });
});

async function uploadEditor(row) {
    useRoute.mockReturnValueOnce({ query: { photo: '1' } });
    useUserStore().REFRESH_USER = vi.fn();
    usePhotosStore.mockReturnValue(
        reactive({
            GET_SINGLE_PHOTO: async () => row,
            REPLACE_TAGS: vi.fn(),
            UPLOAD_TAGS: vi.fn(),
            untaggedStats: {},
        })
    );
    const view = mount(AddTags, {
        attachTo: document.body,
        global: {
            mocks: { $t: (s) => s },
            stubs: { RouterLink: true, OnboardingChips: true, StepIndicator: true },
        },
    });
    await flushPromises();
    return view;
}

it('returns owners to uploads when opening an approved school photo for editing', async () => {
    await uploadEditor({ ...photo(1), team_approved_at: '2026-12-19T12:00:00Z' });
    expect(replaceRoute).toHaveBeenCalledWith('/uploads');
    expect(usePhotosStore().REPLACE_TAGS).not.toHaveBeenCalled();
});

it('adds a second object from the main search as a separate observation', async () => {
    const view = await uploadEditor({ ...photo(1), new_tags: [] });
    const search = view.getComponent({ name: 'UnifiedTagSearch' });
    search.vm.$emit('tag-selected', { type: 'object', cloId: 5, raw: { id: 1, key: 'cup' } });
    await nextTick();
    await button(view, 'Add more tags').trigger('click');
    expect(view.find('[placeholder="Add more objects..."]').exists()).toBe(false);
    expect(view.find('[placeholder="Add brand..."]').exists()).toBe(true);
    search.vm.$emit('tag-selected', { type: 'object', cloId: 8, raw: { id: 2, key: 'lid' } });
    await nextTick();
    await button(view, 'Confirm Tags').trigger('click');
    expect(usePhotosStore().UPLOAD_TAGS).toHaveBeenCalledWith({
        photoId: 1,
        tags: [5, 8].map((id) => expect.objectContaining({ category_litter_object_id: id, quantity: 1 })),
    });
    localStorage.removeItem('recentTags');
});

it.each(['brand', 'material'])('keeps a standalone %s and its details together after editing', async (type) => {
    const row = photo(1);
    row.new_tags[0].picked_up = null;
    row.new_tags[0].extra_tags[0].type = type;
    const view = await uploadEditor(row);
    const cards = list(view);
    const tag = cards.props('tags')[0];
    expect(tag.pickedUp).toBeNull();
    cards.vm.$emit('add-detail', tag.id, { type: 'brand', value: { id: 10, key: 'second', quantity: 7 } });
    cards.vm.$emit('add-detail', tag.id, { type: 'material', value: { id: 12, key: 'glass' } });
    cards.vm.$emit('add-detail', tag.id, { type: 'custom', value: 'stained' });
    await edit(view, 3);
    await button(view, 'Update Tags').trigger('click');
    expect(usePhotosStore().REPLACE_TAGS).toHaveBeenCalledWith({
        photoId: 1,
        tags: [
            {
                [type + '_only']: true,
                [type]: { id: 44, key: 'example' },
                quantity: 3,
                picked_up: null,
                brands: [{ id: 10, quantity: 7 }],
                materials: [12],
                custom_tags: ['stained'],
            },
        ],
    });
});

it('previews the difference from saved XP, including when clearing the last tag', async () => {
    const view = await uploadEditor({ ...photo(1), xp: 6 });
    const header = view.getComponent({ name: 'TaggingHeader' });
    expect(header.text()).toContain('No XP change');
    await edit(view, 5);
    expect(header.text()).toContain('+9 XP');
    await edit(view, 1);
    expect(header.text()).toContain('-3 XP');
    await view.get('[aria-label="Remove tag"]').trigger('click');
    expect(header.text()).toContain('-6 XP');
    await button(view, 'Clear All Tags').trigger('click');
    expect(usePhotosStore().REPLACE_TAGS).toHaveBeenCalledWith({ photoId: 1, tags: [] });
});

it.each([
    [false, false, '+1 XP earned'],
    [true, false, 'XP will be awarded after teacher approval'],
    [false, true, 'No new tags were saved'],
    [true, true, 'No new tags were saved'],
])('reports tag credit for school=%s and duplicate=%s', async (school, duplicate, message) => {
    const view = await uploadEditor({ ...photo(1), new_tags: [], school_team: school });
    usePhotosStore().UPLOAD_TAGS.mockResolvedValue({ success: true, already_tagged: duplicate });
    view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
        type: 'object',
        cloId: 5,
        raw: { id: 1, key: 'cup' },
    });
    await nextTick();
    const header = view.getComponent({ name: 'TaggingHeader' });
    expect(header.text()).toContain(school ? 'XP after teacher approval' : '+1 XP');
    await button(view, 'Confirm Tags').trigger('click');
    await flushPromises();
    const notification = duplicate ? toast.info : toast.success;
    expect(notification.mock.calls[0][0]).toContain(message);
    if (duplicate) expect(toast.success).not.toHaveBeenCalled();
    localStorage.removeItem('recentTags');
});

it('matches backend special object scores and uses independent brand quantities', () => {
    const tags = ['dumping_small', 'dumping_medium', 'dumping_large', 'bags_litter'].map((key) => ({
        object: { key },
        quantity: 2,
    }));
    expect(calculateTotalXp(tags)).toBe(190);
    expect(getHeaderBreakdown(tags).map((line) => line.xp)).toEqual([20, 50, 100, 20]);

    const tag = {
        object: { key: 'cup' },
        quantity: 2,
        pickedUp: true,
        brands: [{ quantity: 3 }],
        materials: [{ id: 1 }],
        customTags: ['dirty'],
    };
    expect(getTagBreakdownParts(tag)).toEqual([
        '×2',
        '1 brand (+9)',
        '1 material (+4)',
        '1 custom (+2)',
        'picked up (+10)',
    ]);
    expect(calculateTotalXp([tag])).toBe(27);
});

it('leaves historical upload quantities alone when reselecting a brand or custom tag', async () => {
    const row = photo(1);
    row.new_tags[0].quantity = 175;
    row.new_tags.push({ id: 2, quantity: 150, extra_tags: [{ type: 'custom_tag', tag: { id: 9, key: 'example' } }] });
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

it('keeps upload XP in sync when changing a dumping size and adding or removing details', async () => {
    const catalogue = useTagsStore();
    catalogue.types = [
        { id: 4, key: 'small' },
        { id: 5, key: 'large' },
    ];
    useTagsStore.mockReturnValueOnce(catalogue);
    const row = photo(1);
    row.new_tags = [
        {
            id: 1,
            quantity: 2,
            picked_up: false,
            object: { id: 1, key: 'dumping' },
            category_litter_object_id: 5,
            litter_object_type_id: 4,
        },
    ];
    const view = await uploadEditor(row);
    const cards = list(view);
    const id = cards.props('tags')[0].id;
    const xp = () => view.getComponent({ name: 'TaggingHeader' }).props('xpPreview');
    expect(xp()).toBe(20);
    cards.vm.$emit('set-type', id, 5);
    cards.vm.$emit('set-picked-up', id, true);
    const detail = { type: 'brand', value: { id: 18, key: 'example', quantity: 3 } };
    cards.vm.$emit('add-detail', id, detail);
    cards.vm.$emit('add-detail', id, detail);
    await nextTick();
    expect(xp()).toBe(119);
    cards.vm.$emit('remove-detail', id, detail);
    await nextTick();
    expect(xp()).toBe(110);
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
    await button(view, action).trigger('click');
    await flushPromises();
    expect(axios.post.mock.calls[0][1]).toEqual({ photoId: 1, revision: 'original' });
    expect(toast.error).toHaveBeenCalledWith('Changed photo');
    expect(useAdminStore().photos.data[0].id).toBe(2);
    expect(useAdminStore().submitting).toBe(false);
});

describe('review queue location and user filters', () => {
    const photos = '/api/admin/photos';
    const countries = '/api/admin/get-countries-with-photos';
    const states = '/api/admin/get-states-with-photos';
    const ireland = { id: 1, country: 'Ireland', total: 20 };
    const cork = { id: 7, state: 'Cork', total: 12 };
    const chip = '[aria-label="Remove user filter"]';
    const queries = () => axios.get.mock.calls.filter(([url]) => url === photos).map(([, config]) => config.params);
    let lookup;

    beforeEach(() => {
        lookup = vi.fn(async () => ({ data: [cork] }));
        axios.get.mockImplementation(async (url, config) => {
            if (url === countries) return { data: { 1: ireland, 2: { id: 2, country: 'France', total: 3 } } };
            if (url === states) return lookup(config.params.country_id);
            const result = response(config.params.page);
            result.data.filter_context = { country: ireland, state: cork, user: { id: 45, username: 'testuser' } };
            return result;
        });
    });

    it.each(['Approve photo', 'Save & approve', 'Reset tags', 'Delete photo'])(
        'continues with the next contributor after %s clears the filtered queue',
        async (action) => {
            useRoute.mockReturnValue({
                query: { user_id: '45', country_id: '1', state_id: '7', date_to: '2026-03-01' },
            });
            const view = await queue();
            await button(view, 'Filters').trigger('click');
            await view.get('#filter-date_from').setValue('2025-01-01');
            await key('Escape');
            if (action === 'Save & approve') await edit(view);
            axios.get
                .mockResolvedValueOnce(emptyQueue())
                .mockResolvedValueOnce(response(1, 42, [{ ...photo(91), user_id: 88 }]));
            await button(view, action).trigger('click');
            await flushPromises();
            expect(axios.post).toHaveBeenCalledOnce();
            expect(queries()).toHaveLength(3);
            expect(queries()[1].user_id).toBe(45);
            expect(queries()[2]).toEqual({ country_id: 1, state_id: 7, date_to: '2026-03-01', page: 1, per_page: 20 });
            expect(replaceRoute).toHaveBeenCalledWith({
                query: { country_id: '1', state_id: '7', date_to: '2026-03-01' },
            });
            expect(useAdminStore().filterForm).toMatchObject({ user_id: null, date_from: '2025-01-01' });
            expect(view.find(chip).exists()).toBe(false);
            expect(view.text()).toContain('Photo #91');
        }
    );

    it('stops after one broader fetch when no other photos match', async () => {
        useRoute.mockReturnValue({ query: { user_id: '45', photo_id: '1' } });
        const view = await queue();
        axios.get.mockResolvedValueOnce(emptyQueue()).mockResolvedValueOnce(emptyQueue());
        await key('a');
        expect(queries()).toHaveLength(3);
        expect(queries().at(-1)).toEqual({ photo_id: 1, page: 1, per_page: 20 });
        expect(view.text()).toContain('No pending photos');
    });

    it('clears an empty user link and shows the oldest available photo', async () => {
        useRoute.mockReturnValue({ query: { user_id: '8691' } });
        axios.get.mockResolvedValueOnce(emptyQueue());
        const view = await queue();
        expect(queries()).toEqual([
            { user_id: 8691, page: 1, per_page: 20 },
            { page: 1, per_page: 20 },
        ]);
        expect(replaceRoute).toHaveBeenCalledExactlyOnceWith({ query: {} });
        expect(view.find(chip).exists()).toBe(false);
        expect(view.text()).toContain('Photo #1');
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('clears the whole selection once when an applied user has no matches and the full queue is empty', async () => {
        useRoute.mockReturnValue({ query: { country_id: '1', state_id: '7' } });
        const view = await queue();
        await button(view, 'Filters').trigger('click');
        await flushPromises();
        await view.get('#filter-user_id').setValue('8691');
        axios.get.mockResolvedValueOnce(emptyQueue()).mockResolvedValueOnce(emptyQueue());
        await button(view, 'Apply').trigger('click');
        await flushPromises();
        expect(queries()).toHaveLength(3);
        expect(queries()[1]).toMatchObject({ country_id: 1, state_id: 7, user_id: 8691 });
        expect(queries()[2]).toEqual({ page: 1, per_page: 20 });
        expect(replaceRoute).toHaveBeenLastCalledWith({ query: {} });
        expect(useAdminStore().activeFilters).toEqual({});
        expect(useAdminStore().filterForm).toEqual(useAdminStore().filters);
        expect(view.text()).toContain('No pending photos');
    });

    it('keeps a failed link until a successful retry confirms the user has no matches', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        useRoute.mockReturnValue({ query: { user_id: '8691' } });
        axios.get.mockRejectedValueOnce(new Error('offline'));
        const view = await queue();
        expect(view.get(chip).exists()).toBe(true);
        expect(replaceRoute).not.toHaveBeenCalled();
        axios.get.mockResolvedValueOnce(emptyQueue());
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(queries().map((q) => q.user_id)).toEqual([8691, 8691, undefined]);
        expect(view.text()).toContain('Photo #1');
    });

    it('keeps the user for remaining matches or a failed reload', async () => {
        useRoute.mockReturnValue({ query: { user_id: '45' } });
        const view = await queue();
        expect(view.get(chip).exists()).toBe(true);
        await key('a');
        expect(view.get(chip).exists()).toBe(true);
        vi.spyOn(console, 'error').mockImplementation(() => {});
        axios.get.mockRejectedValueOnce(new Error('offline'));
        await key('a');
        expect(view.text()).toContain('Could not load');
        expect(view.get(chip).exists()).toBe(true);
        expect(replaceRoute).not.toHaveBeenCalled();
    });

    it('applies location and user independently, keeps drafts and ignores a repeated user', async () => {
        const view = await queue();
        await button(view, 'Filters').trigger('click');
        expect(lookup).not.toHaveBeenCalled();
        await view.get('#filter-country_id').setValue('1');
        await flushPromises();
        expect(view.get('#filter-state_id').text()).toContain('All states (20)');
        await view.get('#filter-state_id').setValue('7');
        expect(queries()).toHaveLength(1);
        await button(view, 'Apply').trigger('click');
        await flushPromises();
        await button(view, 'Filters').trigger('click');
        await view.get('#filter-user_id').setValue('99');
        await view.get('#filter-date_from').setValue('2025-01-02');
        await key('Escape');
        await view.get('.contributor').trigger('click');
        await button(view, 'Review this user').trigger('click');
        await flushPromises();
        expect(queries().at(-1)).toEqual({ country_id: 1, state_id: 7, user_id: 45, page: 1, per_page: 20 });
        expect(replaceRoute).toHaveBeenLastCalledWith({ query: { country_id: '1', state_id: '7', user_id: '45' } });
        expect(view.get(chip).text()).toContain('@testuser');
        expect(view.get(chip).text()).toContain('(#45)');
        expect(button(view, 'Filters').text()).toContain('3');
        await key('k');
        await view.get('.contributor').trigger('click');
        await button(view, 'Review this user').trigger('click');
        expect(queries()).toHaveLength(3);
        expect(view.text()).toContain('2 of 4');
        await view.get(chip).trigger('click');
        await flushPromises();
        expect(queries().at(-1)).toEqual({ country_id: 1, state_id: 7, page: 1, per_page: 20 });
        expect(useAdminStore().filterForm).toMatchObject({ date_from: '2025-01-02', user_id: null });
    });

    it('restores six parameters before fetching and handles navigation without a duplicate fetch', async () => {
        const query = {
            country_id: '1',
            state_id: '7',
            user_id: '45',
            photo_id: '1',
            date_from: '2024-02-29',
            date_to: '2026-03-01',
        };
        const route = reactive({ name: 'AdminQueue', query });
        useRoute.mockReturnValue(route);
        const view = await queue();
        expect(queries()).toEqual([
            { ...query, country_id: 1, state_id: 7, user_id: 45, photo_id: 1, page: 1, per_page: 20 },
        ]);
        await button(view, 'Filters').trigger('click');
        await button(view, 'Apply').trigger('click');
        await flushPromises();
        expect(replaceRoute).toHaveBeenLastCalledWith({ query });
        route.query = { ...query };
        await flushPromises();
        expect(queries()).toHaveLength(2);
        route.query = { user_id: '99' };
        await flushPromises();
        expect(queries().at(-1)).toEqual({ user_id: 99, page: 1, per_page: 20 });
    });

    it('restores a missing state with blank optional parameters and clears it on a country change', async () => {
        useRoute.mockReturnValue({ query: { country_id: '1', missing_location: 'state', user_id: '', state_id: '' } });
        const view = await queue();
        expect(queries()).toEqual([{ country_id: 1, missing_location: 'state', page: 1, per_page: 20 }]);
        await button(view, 'Filters').trigger('click');
        await flushPromises();
        expect(view.get('#filter-state_id').element.value).toBe('unknown');
        await view.get('#filter-country_id').setValue('2');
        await flushPromises();
        await button(view, 'Apply').trigger('click');
        expect(queries().at(-1)).toEqual({ country_id: 2, page: 1, per_page: 20 });
    });

    it.each([
        { missing_location: 'state' },
        { missing_location: 'country', country_id: '1' },
        { country_id: '1', state_id: '7', missing_location: 'state' },
        { missing_location: 'city' },
        { state_id: '7' },
        { user_id: ['1', '2'] },
        { date_to: '2025-02-29' },
        { photo_id: '0' },
    ])('blocks malformed route %j until explicitly cleared', async (query) => {
        useRoute.mockReturnValue({ query });
        const view = await queue();
        await key('a');
        expect(view.text()).toContain('Invalid queue link');
        expect(queries()).toHaveLength(0);
        expect(axios.post).not.toHaveBeenCalled();
        await button(view, 'Clear all filters').trigger('click');
        expect(queries()).toEqual([{ page: 1, per_page: 20 }]);
    });

    it('keeps stale photos out of a rejected selection and never retries without the state', async () => {
        const route = reactive({ name: 'AdminQueue', query: {} });
        useRoute.mockReturnValue(route);
        const view = await queue();
        axios.get.mockRejectedValueOnce({ response: { status: 422, data: { message: 'Invalid state' } } });
        route.query = { country_id: '2', state_id: '7' };
        await flushPromises();
        expect(view.text()).toContain('Invalid state');
        expect(view.find('.contributor').exists()).toBe(false);
        await key('a');
        expect(axios.post).not.toHaveBeenCalled();
        expect(queries()).toHaveLength(2);
        expect(queries().at(-1)).toMatchObject({ country_id: 2, state_id: 7 });
    });

    it('ignores late results and errors through A → B → A and reset', async () => {
        const view = await queue();
        await button(view, 'Filters').trigger('click');
        const a = Promise.withResolvers();
        const b = Promise.withResolvers();
        lookup.mockReturnValueOnce(a.promise).mockReturnValueOnce(b.promise);
        const country = view.get('#filter-country_id');
        for (const id of ['1', '2', '1']) await country.setValue(id);
        await flushPromises();
        a.resolve({ data: [] });
        b.reject(new Error('offline'));
        await flushPromises();
        expect(view.get('#filter-state_id').text()).toContain('Cork (12)');
        const pending = Promise.withResolvers();
        lookup.mockReturnValueOnce(pending.promise);
        await country.setValue('2');
        await button(view, 'Clear all filters').trigger('click');
        pending.resolve({ data: [cork] });
        await flushPromises();
        expect(useAdminStore().states).toEqual([]);
        expect(useAdminStore().statesStatus).toBe('idle');
    });

    it('retains a selection on refresh failure, clears on switching and permits retry', async () => {
        useRoute.mockReturnValue({ query: { country_id: '1', state_id: '7' } });
        const view = await queue();
        lookup.mockRejectedValueOnce(new Error('offline'));
        await button(view, 'Filters').trigger('click');
        await flushPromises();
        expect(view.get('#filter-state_id').element.value).toBe('7');
        expect(view.text()).toContain('Counts unavailable');
        lookup.mockRejectedValueOnce(new Error('offline'));
        await view.get('#filter-country_id').setValue('2');
        await flushPromises();
        expect(view.get('#filter-state_id').element.value).toBe('');
        expect(view.text()).not.toContain('Cork');
        lookup.mockResolvedValueOnce({ data: [] });
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(view.text()).toContain('No states available');
        await button(view, 'Apply').trigger('click');
        expect(queries().at(-1)).toEqual({ country_id: 2, page: 1, per_page: 20 });
    });

    it('purges options on challenge, rejects stale results and reloads the draft country', async () => {
        const view = await queue();
        await button(view, 'Filters').trigger('click');
        const pending = Promise.withResolvers();
        lookup.mockReturnValueOnce(pending.promise);
        await view.get('#filter-country_id').setValue('1');
        const store = useAdminStore();
        store.clear('two_factor_required');
        pending.resolve({ data: [cork] });
        await flushPromises();
        expect(store.states).toEqual([]);
        expect(store.filterContext).toEqual({});
        await store.resumeQueue();
        expect(lookup).toHaveBeenCalledTimes(2);
        expect(store.states).toEqual([cork]);
    });
});

describe('pending review dashboard', () => {
    const endpoint = '/api/admin/review-overview';
    const trigger = '.review-bar [aria-haspopup="dialog"]';
    const overview = {
        as_of: '2026-12-18T23:59:59+00:00',
        total_pending: 18,
        total: 18,
        people: 2,
        oldest: '2026-01-03 10:11:12',
        ages: [
            { label: 'Today', total: 0, date_from: '2026-12-18', date_to: '2026-12-18' },
            { label: '1–6 days', total: 3, date_from: '2026-12-12', date_to: '2026-12-17' },
            { label: '7+ days', total: 15, date_from: null, date_to: '2026-12-11' },
        ],
        bands: [
            { minimum: 1, label: '1', people: 0, total: 0 },
            { minimum: 2, label: '2–10', people: 1, total: 3 },
            { minimum: 11, label: '11–100', people: 1, total: 15 },
            { minimum: 101, label: '101+', people: 0, total: 0 },
        ],
        contributors: [{ id: 45, username: 'testuser', total: 15, oldest: '2026-01-03' }],
        locations: [{ id: 1, name: 'Ireland', people: 2, total: 18 }],
    };
    mockDialogs();
    async function openOverview(view) {
        axios.get.mockResolvedValueOnce({ data: overview });
        await view.get(trigger).trigger('click');
        await flushPromises();
        return view.get('dialog');
    }

    it('loads on demand, prevents queue shortcuts and preserves the current draft', async () => {
        const view = await queue();
        await edit(view);
        expect(axios.get.mock.calls.some(([url]) => url === endpoint)).toBe(false);
        const dialog = await openOverview(view);
        expect(dialog.text()).toContain('Pending per contributor');
        expect(dialog.get('dl').text()).toContain('Uploaded 7+ days ago');
        expect(button(dialog, '7+ days').text()).toContain('15');
        expect(view.get(trigger).text()).toContain('18');
        await dialog.trigger('pointerdown');
        for (const action of ['a', 'd', 'r', 'e', '/', 'k', 'ArrowRight', '?', 'm']) await key(action);
        expect(axios.post).not.toHaveBeenCalled();
        expect(view.get('dialog').element.open).toBe(true);
        await key('Escape');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.text()).toContain('Photo #1');
        expect(quantity(view)).toBe(5);
    });

    it('drills into a country and opens a state queue only when chosen', async () => {
        const view = await queue();
        const dialog = await openOverview(view);
        axios.get.mockResolvedValueOnce({
            data: { ...overview, locations: [{ id: 7, name: 'Cork', total: 4, people: 2 }] },
        });
        await button(dialog, 'Ireland').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1 });
        expect(replaceRoute).not.toHaveBeenCalled();
        await button(dialog, 'Cork').trigger('click');
        await flushPromises();
        expect(replaceRoute).toHaveBeenCalledWith({ query: { country_id: '1', state_id: '7' } });
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, state_id: 7, page: 1, per_page: 20 });
    });

    it('opens unknown countries and shows the matching selection in Filters', async () => {
        const view = await queue();
        axios.get.mockResolvedValueOnce({
            data: { ...overview, locations: [{ id: null, name: null, people: 1, total: 1 }] },
        });
        await view.get(trigger).trigger('click');
        await flushPromises();
        await button(view.get('dialog'), 'Unknown country').trigger('click');
        await flushPromises();
        expect(replaceRoute).toHaveBeenCalledWith({ query: { missing_location: 'country' } });
        await button(view, 'Filters').trigger('click');
        await flushPromises();
        expect(view.get('#filter-country_id').element.value).toBe('unknown');
    });

    it('keeps the previous snapshot visible and inactive until the drill-down arrives', async () => {
        const view = await queue();
        const dialog = await openOverview(view);
        const pending = Promise.withResolvers();
        axios.get.mockReturnValueOnce(pending.promise);
        await button(dialog, 'Ireland').trigger('click');
        await nextTick();
        expect(dialog.text()).toContain('Updating overview');
        expect(dialog.text()).toContain('@testuser');
        expect(button(dialog, 'Review 18').element.disabled).toBe(true);
        await button(dialog, '@testuser').trigger('click');
        expect(replaceRoute).not.toHaveBeenCalled();
        pending.resolve({
            data: { ...overview, total: 3, locations: [{ id: null, name: null, people: 1, total: 3 }] },
        });
        await flushPromises();
        await button(dialog, 'Unknown state').trigger('click');
        await flushPromises();
        expect(replaceRoute).toHaveBeenCalledWith({ query: { country_id: '1', missing_location: 'state' } });
    });

    it('keeps country, dates and user when the dashboard selection is already gone', async () => {
        const query = { country_id: '1', date_from: '2026-12-10', date_to: '2026-12-18' };
        useRoute.mockReturnValue({ query });
        const view = await queue();
        const dialog = await openOverview(view);
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(dialog, 'Current queue').trigger('click');
        await flushPromises();
        axios.get.mockClear().mockResolvedValueOnce(emptyQueue());
        await button(dialog, '@testuser').trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(1);
        expect(replaceRoute).toHaveBeenCalledExactlyOnceWith({ query: { ...query, user_id: '45' } });
        expect(view.text()).toContain('No photos match this selection');
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(view, 'Back to dashboard').trigger('click');
        await flushPromises();
        expect(view.get('dialog').element.open).toBe(true);
        await key('Escape');
    });

    it('allows browsing but blocks review actions during bulk approval', async () => {
        useUserStore().hasRole = (role) => role === 'superadmin';
        useRoute.mockReturnValue({ query: { user_id: '45' } });
        const run = { id: 8, admin_id: 42, user_id: 45, state: 'running', total: 10, approved: 2, skipped: 0 };
        axios.get.mockResolvedValueOnce({ data: { ...response().data, approval_run: run } });
        const view = await queue();
        const dialog = await openOverview(view);
        expect(dialog.text()).toContain('You can browse');
        for (const label of ['Review 18', '1–6 days', '@testuser'])
            expect(button(dialog, label).element.disabled).toBe(true);
        expect(button(dialog, 'Ireland').element.disabled).toBe(false);
        await key('Escape');
        expect(replaceRoute).not.toHaveBeenCalled();
        expect(useAdminStore().approvalRun.state).toBe('running');
    });

    it('keeps the dashboard open and updates the snapshot when a bulk run empties the user queue', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        try {
            useUserStore().hasRole = (role) => role === 'superadmin';
            useRoute.mockReturnValue({ query: { user_id: '45' } });
            const run = { id: 8, admin_id: 42, user_id: 45, state: 'running', total: 10, approved: 2, skipped: 0 };
            const complete = { ...run, state: 'completed', approved: 10, mail_status: 'accepted' };
            axios.get.mockResolvedValueOnce({ data: { ...response().data, approval_run: run } });
            const view = await queue();
            const dialog = await openOverview(view);
            axios.get.mockImplementation(async (url, config) => {
                if (url.endsWith('photo-approvals/8')) return { data: complete };
                if (url === endpoint) return { data: { ...overview, total: 8, total_pending: 8 } };
                if (url === '/api/admin/photos')
                    return config.params.user_id
                        ? { data: { ...emptyQueue().data, approval_run: complete } }
                        : response();
                return { data: {} };
            });
            await vi.advanceTimersByTimeAsync(5000);
            await flushPromises();
            expect(useAdminStore().filters.user_id).toBeNull();
            expect(view.get('dialog').element.open).toBe(true);
            expect(button(dialog, 'Review 8').element.disabled).toBe(false);
            expect(view.get(trigger).text()).toContain('8');
            await key('Escape');
            expect(view.text()).toContain('10 approved');
        } finally {
            vi.useRealTimers();
        }
    });

    it('intersects the server age range with current filters and protects unapplied edits', async () => {
        useRoute.mockReturnValue({ query: { date_from: '2026-12-15', user_id: '45' } });
        const view = await queue();
        useAdminStore().filterForm.photo_id = '22';
        const dialog = await openOverview(view);
        expect(axios.get.mock.lastCall[1].params).toEqual({});
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(dialog, 'Current queue').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({ date_from: '2026-12-15', user_id: 45 });
        window.confirm.mockReturnValueOnce(false);
        await button(dialog, '1–6 days').trigger('click');
        expect(useAdminStore().filterForm.photo_id).toBe('22');
        expect(replaceRoute).not.toHaveBeenCalled();
        await button(dialog, '1–6 days').trigger('click');
        expect(replaceRoute).toHaveBeenCalledWith({
            query: { date_from: '2026-12-15', date_to: '2026-12-17', user_id: '45' },
        });
    });

    it('does not let a late response change the queue after access loss', async () => {
        const view = await queue();
        const pending = Promise.withResolvers();
        axios.get.mockReturnValueOnce(pending.promise);
        await view.get(trigger).trigger('click');
        useAdminStore().clear('forbidden');
        await nextTick();
        pending.resolve({ data: overview });
        await flushPromises();
        expect(useAdminStore().pendingCount).toBe(0);
        expect(view.find('dialog').exists()).toBe(false);
    });

    it('distinguishes a failed request from a confirmed empty queue', async () => {
        const view = await queue();
        axios.get.mockRejectedValueOnce(new Error('offline'));
        await view.get(trigger).trigger('click');
        await flushPromises();
        expect(view.get('dialog').text()).toContain('Couldn’t load');
        axios.get.mockResolvedValueOnce({ data: { total_pending: 0, total: 0, as_of: overview.as_of } });
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(view.get('dialog').text()).toContain('No pending photos');
        await button(view, 'Close').trigger('click');
        expect(view.find('dialog').exists()).toBe(false);
    });
});
