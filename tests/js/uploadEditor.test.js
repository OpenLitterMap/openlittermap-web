// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { usePhotosStore } from '@/stores/photos';
import { useUserStore } from '@/stores/user';
import { useTagsStore } from '@/stores/tags';
import { readSelection } from '@/stores/photos/selection';
import AddTags from '@/views/General/Tagging/v2/AddTags.vue';
import Uploads from '@/views/User/Uploads/Uploads.vue';

const toast = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn() }));
vi.mock('vue-toastification', () => ({ useToast: () => toast }));
vi.mock('vue-i18n', async (original) => ({ ...(await original()), useI18n: () => ({ t: (s) => s }) }));

const tag = (id) => ({
    id,
    object: { id: 2, key: 'cup' },
    category: { id: 1, key: 'food' },
    category_litter_object_id: 3,
    quantity: 2,
    picked_up: null,
    extra_tags: [{ type: 'material', tag: { id: 8, key: 'paper' }, quantity: 2 }],
});
const photo = (id, tagged = true) => ({
    id,
    filename: '/' + id + '.jpg',
    revision: 'v1',
    summary: tagged ? {} : null,
    total_tags: 0,
    new_tags: tagged ? [tag(id)] : [],
    status: tagged ? 'verified' : 'untagged',
    is_public: true,
});
let rows, router, queries;
function list(url, { params }) {
    queries.push(params);
    const matches = rows.filter((p) => {
        if (params.tag && !p.summary) return false;
        if (params.view === 'untagged') return !p.summary;
        if (params.view === 'verified') return p.status === 'verified' || p.status === 'teacher_approved';
        if (params.view === 'pending') return p.status === 'pending';
        return true;
    });
    const size = params.per_page;
    const i = matches.findIndex((p) => p.id === params.anchor);
    const page = i >= 0 ? Math.floor(i / size) + 1 : params.page;
    return {
        data: {
            photos: structuredClone(matches.slice((page - 1) * size, page * size)),
            pagination: {
                current_page: page,
                per_page: size,
                last_page: Math.max(1, Math.ceil(matches.length / size)),
                total: matches.length,
            },
            stats: params.include_stats
                ? { totalPhotos: matches.length, taggedPercentage: 50, totalTags: 2 }
                : undefined,
            totalUploads: rows.length,
            leftToTag: rows.filter((p) => !p.summary).length,
        },
    };
}
enableAutoUnmount(afterEach);
beforeEach(() => {
    setActivePinia(createPinia());
    const user = useUserStore();
    user.user = { id: 5 };
    user.REFRESH_USER = vi.fn();
    useTagsStore().initAllTags({
        objects: [{ id: 2, key: 'cup', categories: [{ id: 1, key: 'food' }] }],
        categories: [{ id: 1, key: 'food' }],
        types: [{ id: 4, key: 'disposable' }],
        category_objects: [{ id: 3, category_id: 1, litter_object_id: 2 }],
        category_object_types: [{ category_litter_object_id: 3, litter_object_type_id: 4 }],
        materials: [{ id: 8, key: 'paper' }],
        brands: [],
    });
    rows = [photo(7), photo(6, false), photo(5)];
    queries = [];
    vi.stubGlobal('axios', {
        get: vi.fn(list),
        put: vi.fn(async () => ({ data: { success: true } })),
        post: vi.fn(async () => ({ data: { success: true } })),
    });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {});
    Element.prototype.scrollIntoView = vi.fn();
    router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/tag', name: 'AddTags', component: AddTags },
            { path: '/uploads', name: 'Uploads', component: Uploads },
            { path: '/upload', component: { template: '<div />' } },
            { path: '/onboarding/tag', component: AddTags, props: { onboarding: true } },
            { path: '/onboarding/complete', component: { template: '<div />' } },
        ],
    });
});
afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.clearAllMocks();
    localStorage.clear();
});
async function open(path = '/tag?photo=7') {
    await router.push(path);
    const view = mount(RouterView, { attachTo: document.body, global: { plugins: [router], mocks: { $t: (s) => s } } });
    await ready(view);
    return view;
}
async function ready(view) {
    await flushPromises();
    if (view.find('.photo-viewport img').exists()) await view.get('.photo-viewport img').trigger('load');
    await flushPromises();
}
async function key(view, key) {
    document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    await ready(view);
}
const button = (view, label) => view.findAll('button').find((b) => b.text().includes(label));
const query = () => router.currentRoute.value.query;
const plus = '[aria-label="Increase quantity"]';
const quantity = 'input[aria-label="Quantity"]';

it('toggles the same magnifier with Z, M and click while leaving typing and undo alone', async () => {
    const view = await open();
    const lens = view.get('[aria-label="Magnifier"]');
    expect(lens.attributes('aria-keyshortcuts')).toBe('M Z');
    await key(view, 'z');
    expect(lens.attributes('aria-pressed')).toBe('true');
    await key(view, 'M');
    expect(lens.attributes('aria-pressed')).toBe('false');
    await lens.trigger('click');
    expect(lens.attributes('aria-pressed')).toBe('true');
    await lens.trigger('keydown', { key: 'z', metaKey: true });
    expect(lens.attributes('aria-pressed')).toBe('true');
    await view.get('#unified-tag-search-input').trigger('keydown', { key: 'z' });
    expect(lens.attributes('aria-pressed')).toBe('true');
});

it('does not leak a tag search or page size from uploads into a bare /tag', async () => {
    const view = await open('/uploads?tag=cup&per_page=50');
    expect(view.findAll('[data-upload]')).toHaveLength(2);
    expect(axios.get).toHaveBeenCalledTimes(1);
    expect(usePhotosStore().stats.totalPhotos).toBe(2);
    expect(button(view, 'Not tagged yet').text()).toContain('(1)');
    await router.push('/tag');
    await ready(view);
    expect(queries.at(-1)).toEqual({ view: 'untagged', page: 1, per_page: 25 });
    expect(query().photo).toBe('6');
    expect(view.text()).not.toContain('All photos tagged!');
});

it('carries filters and page size across both boundaries and wraps by keyboard and button', async () => {
    rows = Array.from({ length: 51 }, (_, n) => photo(n + 1));
    const view = await open('/tag?view=verified&tag=cup&picked_up=false&per_page=50&photo=50');
    await key(view, 'ArrowRight');
    expect(query().photo).toBe('51');
    expect(queries.at(-1)).toMatchObject({ page: 2, view: 'verified', tag: 'cup', picked_up: 'false', per_page: 50 });
    await view.get('[aria-label="Next photo"]').trigger('click');
    await ready(view);
    expect(query().photo).toBe('1');
    await key(view, 'ArrowLeft');
    expect(query().photo).toBe('51');
    await key(view, 'j');
    expect(query().photo).toBe('50');
    expect(queries.at(-1)).toMatchObject({ page: 1, tag: 'cup', picked_up: 'false', per_page: 50 });
    expect(readSelection(query(), true).filters).toEqual(usePhotosStore().currentFilters);
});

it('uses the entire backlog and returns to a draft across filters without overwriting it', async () => {
    const view = await open('/tag?photo=7&tag=cup');
    await view.get(plus).trigger('click');
    await button(view, 'Not tagged yet').trigger('click');
    await ready(view);
    expect(query()).toEqual({ view: 'untagged', photo: '6' });
    expect(view.get('[aria-label="Previous photo"]').element.disabled).toBe(true);
    await key(view, 'ArrowLeft');
    expect(query().photo).toBe('6');
    await button(view, '#7').trigger('click');
    await ready(view);
    expect(view.get(quantity).element.value).toBe('3');
    expect(axios.put).not.toHaveBeenCalled();
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(true);
});

it('keeps type pills and independent controls, and never saves on Enter on a disclosure or input', async () => {
    const view = await open();
    expect(view.get('.disclosure').text()).toContain('Paper');
    expect(view.get('.disclosure').find('button').exists()).toBe(false);
    await button(view, 'Disposable').trigger('click');
    expect(view.get('.disclosure').attributes('aria-expanded')).toBe('false');
    await view.get('.upload-card').trigger('click');
    await view.get(plus).trigger('click');
    await view.get('[aria-label="Picked up status"]').trigger('click');
    expect(view.get('.disclosure').attributes('aria-expanded')).toBe('true');
    view.get('.disclosure').element.focus();
    await key(view, 'Enter');
    view.get(quantity).element.focus();
    await key(view, 'ArrowRight');
    await key(view, 'Enter');
    expect(query().photo).toBe('7');
    expect(axios.put).not.toHaveBeenCalled();
    await key(view, 'Escape');
    expect(view.get('.disclosure').attributes('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(view.get('.disclosure').element);
});

it('uses PUT with a revision, stays in place, and reloads the approval state', async () => {
    const view = await open();
    expect(view.get('.save').element.disabled).toBe(true);
    await view.get(plus).trigger('click');
    rows[0].new_tags[0].quantity = 3;
    rows[0].status = 'pending';
    rows[0].revision = 'v2';
    await view.get('.save').trigger('click');
    await ready(view);
    expect(axios.put).toHaveBeenCalledWith('/api/v3/tags', expect.objectContaining({ photo_id: 7, revision: 'v1' }));
    expect(query().photo).toBe('7');
    expect(view.get(quantity).element.value).toBe('3');
    expect(view.get('.save').element.disabled).toBe(true);
    expect(view.text()).not.toContain('Unsaved');
});

it('preserves the draft on conflict and requires an explicit second save', async () => {
    const view = await open();
    await view.get(plus).trigger('click');
    rows[0].new_tags[0].quantity = 9;
    rows[0].revision = 'v2';
    axios.put.mockRejectedValueOnce({ response: { status: 409 } });
    await view.get('.save').trigger('click');
    await ready(view);
    expect(view.text()).toContain('9 × Cup');
    expect(view.text()).toContain('3 × Cup');
    await button(view, 'Keep my draft').trigger('click');
    expect(axios.put).toHaveBeenCalledTimes(1);
    expect(view.get(quantity).element.value).toBe('3');
    await view.get('.save').trigger('click');
    await ready(view);
    expect(axios.put.mock.lastCall[1].revision).toBe('v2');
});

it('confirms empty replacements and deletes, and supports undo', async () => {
    const view = await open();
    await view.get('[aria-label="Remove tag"]').trigger('click');
    await button(view, 'Undo removal').trigger('click');
    expect(view.get(quantity).element.value).toBe('2');
    await button(view, 'Clear').trigger('click');
    window.confirm.mockReturnValue(false);
    await view.get('.save').trigger('click');
    await button(view, 'Delete photo').trigger('click');
    expect(axios.put).not.toHaveBeenCalled();
    expect(axios.post).not.toHaveBeenCalled();
    window.confirm.mockReturnValue(true);
    rows.shift();
    await button(view, 'Delete photo').trigger('click');
    await ready(view);
    expect(query().photo).toBe('6');
    expect(axios.post).toHaveBeenCalledWith('/api/profile/photos/delete', { photoid: 7, revision: 'v1' });
});

it('reports a committed save separately from a failed refresh, retry only reloads', async () => {
    const view = await open();
    await view.get(plus).trigger('click');
    axios.get.mockRejectedValueOnce(new Error('offline'));
    await view.get('.save').trigger('click');
    await flushPromises();
    expect(toast.warning).toHaveBeenCalled();
    await button(view, 'Retry').trigger('click');
    await ready(view);
    expect(axios.put).toHaveBeenCalledTimes(1);
    expect(view.get('.save').element.disabled).toBe(true);
});

it('supports read-only teacher approval and does not invent an approval date', async () => {
    rows[2].status = 'teacher_approved';
    rows[2].team_approved_at = '2026-01-03T00:00:00Z';
    const view = await open();
    expect(view.find('time').exists()).toBe(false);
    await key(view, 'ArrowLeft');
    expect(view.get('time').attributes('datetime')).toBe(rows[2].team_approved_at);
    expect(view.find('.save').exists()).toBe(false);
    await key(view, 'ArrowRight');
    expect(query().photo).toBe('7');
});

it('restores grid page and focus after returning from the editor without invalidating the new grid request', async () => {
    rows = Array.from({ length: 28 }, (_, n) => photo(n + 1));
    const view = await open('/uploads?page=2&view=all');
    await view.get('[data-upload="27"]').trigger('click');
    await ready(view);
    expect(query().photo).toBe('27');
    await key(view, 'ArrowRight');
    expect(query().photo).toBe('28');
    router.back();
    await ready(view);
    expect(view.get('[data-upload="27"]').element).toBe(document.activeElement);
    expect(query().page).toBe('2');
    expect(usePhotosStore().loading).toBe(false);
});

it('uses the anchored response once when the original card moves to another page', async () => {
    rows = Array.from({ length: 28 }, (_, n) => photo(n + 1));
    const view = await open('/uploads?view=verified&page=2');
    await view.get('[data-upload="26"]').trigger('click');
    await ready(view);
    rows.shift();
    queries.length = 0;
    router.back();
    await ready(view);
    expect(queries).toHaveLength(1);
    expect(queries[0]).toMatchObject({ anchor: 26, view: 'verified', page: 2 });
    expect(query()).toEqual({ view: 'verified' });
    expect(document.activeElement).toBe(view.get('[data-upload="26"]').element);
});

it('advances to the former successor after tagging the last item on a page and wraps after the final page disappears', async () => {
    rows = Array.from({ length: 26 }, (_, n) => photo(n + 1, false));
    const view = await open('/tag?view=untagged&photo=25');
    async function addAndSave() {
        view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
            type: 'object',
            cloId: 3,
            raw: { id: 2, key: 'cup' },
        });
        await flushPromises();
        rows.splice(
            rows.findIndex((row) => row.id === +query().photo),
            1
        );
        await view.get('.save').trigger('click');
        await ready(view);
    }
    await addAndSave();
    expect(query().photo).toBe('26');
    expect(usePhotosStore().leftToTag).toBe(25);
    await addAndSave();
    expect(query().photo).toBe('1');
    expect(usePhotosStore().leftToTag).toBe(24);
});

it('distinguishes no matches, a missing deep link and the end of the backlog', async () => {
    const view = await open('/tag?photo=888');
    expect(view.text()).toContain('Photo unavailable');
    await router.push('/tag?view=pending');
    await ready(view);
    expect(view.text()).toContain('No matching uploads');
    rows = [photo(7)];
    await router.push('/tag');
    await ready(view);
    expect(view.text()).toContain('All photos tagged!');
});

it('lets the newest request win if filters change during loading', async () => {
    const initial = Promise.withResolvers();
    axios.get.mockReturnValueOnce(initial.promise);
    const store = usePhotosStore();
    const slow = store.load(readSelection({ tag: 'cup' }));
    await store.load(readSelection({}, true));
    initial.resolve(list('', { params: { view: 'all', page: 1, per_page: 25 } }));
    expect(await slow).toBe(false);
    expect(store.photos.map((p) => p.id)).toEqual([6]);
});

it('opens onboarding with a fresh backlog and completes it after the first successful POST', async () => {
    usePhotosStore().currentFilters.tag = 'cup';
    const view = await open('/onboarding/tag');
    expect(queries.at(-1)).toEqual({ view: 'untagged', page: 1, per_page: 25 });
    view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
        type: 'object',
        cloId: 3,
        raw: { id: 2, key: 'cup' },
    });
    await ready(view);
    await view.get('.save').trigger('click');
    await flushPromises();
    expect(axios.post).toHaveBeenCalledWith('/api/v3/tags', expect.objectContaining({ photo_id: 6, revision: 'v1' }));
    expect(router.currentRoute.value.path).toBe('/onboarding/complete');
    expect(query().photo).toBe('6');
});

it('blocks route changes and repeat saves while a write is in flight', async () => {
    const write = Promise.withResolvers();
    axios.put.mockReturnValueOnce(write.promise);
    const view = await open();
    await view.get(plus).trigger('click');
    await view.get('.save').trigger('click');
    await router.push('/tag?photo=5');
    await key(view, 'Enter');
    expect(axios.put).toHaveBeenCalledTimes(1);
    expect(query().photo).toBe('7');
    write.resolve({ data: { success: true } });
    await ready(view);
    expect(query().photo).toBe('7');
});

it('distinguishes a new account from a finished batch and shows the last save immediately', async () => {
    rows = [];
    const view = await open('/tag');
    expect(view.text()).toContain("You haven't uploaded any photos yet.");
    rows = [photo(1, false)];
    await router.push('/tag?view=untagged&photo=1');
    await ready(view);
    view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
        type: 'object',
        cloId: 3,
        raw: { id: 2, key: 'cup' },
    });
    await ready(view);
    rows[0] = photo(1);
    await view.get('.save').trigger('click');
    await ready(view);
    expect(view.text()).toContain('All photos tagged!');
    expect(usePhotosStore().leftToTag).toBe(0);
    expect(query().photo).toBeUndefined();
});

it('clears drafts and ignores a late save when the account changes', async () => {
    const view = await open();
    const write = Promise.withResolvers();
    axios.put.mockReturnValueOnce(write.promise);
    await view.get(plus).trigger('click');
    await view.get('.save').trigger('click');
    useUserStore().$reset();
    await flushPromises();
    write.resolve({ data: { success: true } });
    await flushPromises();
    expect(view.text()).not.toContain('Unsaved');
    expect(usePhotosStore().photos).toHaveLength(0);
    expect(queries).toHaveLength(1);
    expect(toast.success).not.toHaveBeenCalled();
});

it('clears only search criteria and keeps the selected verified photo and page size', async () => {
    const view = await open('/tag?view=verified&per_page=50&date_from=2025-01-01&photo=5');
    await button(view, 'Clear filters').trigger('click');
    await ready(view);
    expect(query()).toEqual({ view: 'verified', per_page: '50', photo: '5' });
});

it('keeps the submitted cards visible while the next revision loads', async () => {
    const view = await open();
    const refresh = Promise.withResolvers();
    axios.get.mockReturnValueOnce(refresh.promise);
    await view.get(plus).trigger('click');
    await view.get('.save').trigger('click');
    await flushPromises();
    expect(view.text()).not.toContain('Loading tags');
    expect(view.get(quantity).element.value).toBe('3');
    expect(view.get('.save').element.disabled).toBe(true);
    rows[0].new_tags[0].quantity = 3;
    rows[0].revision = 'v2';
    refresh.resolve(list('', { params: { view: 'all', page: 1, per_page: 25 } }));
    await ready(view);
    expect(view.text()).not.toContain('This photo changed');
    expect(view.text()).not.toContain('Unsaved');
});

it('repairs observations missing a summary with a confirmed PUT even when the cards are unchanged', async () => {
    rows[0].summary = null;
    const view = await open();
    expect(view.text()).toContain('Repair');
    window.confirm.mockReturnValueOnce(false);
    await view.get('.save').trigger('click');
    expect(axios.put).not.toHaveBeenCalled();
    rows[0].summary = {};
    await view.get('.save').trigger('click');
    await ready(view);
    expect(axios.put).toHaveBeenCalledWith(
        '/api/v3/tags',
        expect.objectContaining({ photo_id: 7, tags: [expect.objectContaining({ quantity: 2 })] })
    );
    expect(axios.post).not.toHaveBeenCalled();
    expect(view.text()).not.toContain('Repair');
});

it('can replace a summary missing observations without silently clearing it', async () => {
    rows[0].new_tags = [];
    const view = await open();
    expect(view.get('.save').element.disabled).toBe(true);
    view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
        type: 'object',
        cloId: 3,
        raw: { id: 2, key: 'cup' },
    });
    await ready(view);
    await view.get('.save').trigger('click');
    expect(window.confirm).toHaveBeenCalled();
    expect(axios.put).toHaveBeenCalledTimes(1);
});

it('keeps the current view for a genuine conflict if the photo still matches', async () => {
    const view = await open('/tag?view=verified&photo=7&tag=cup');
    await view.get(plus).trigger('click');
    rows[0].new_tags[0].quantity = 9;
    rows[0].revision = 'v2';
    axios.put.mockRejectedValueOnce({ response: { status: 409 } });
    await view.get('.save').trigger('click');
    await ready(view);
    expect(query()).toEqual({ view: 'verified', photo: '7', tag: 'cup' });
    expect(view.text()).toContain('This photo changed');
});

it('recognizes the committed draft after a lost first-save response without showing a conflict', async () => {
    const view = await open('/tag');
    view.getComponent({ name: 'UnifiedTagSearch' }).vm.$emit('tag-selected', {
        type: 'object',
        cloId: 3,
        raw: { id: 2, key: 'cup' },
    });
    await ready(view);
    rows[1] = { ...photo(6), revision: 'v2', new_tags: [{ ...tag(6), quantity: 1, extra_tags: [] }] };
    axios.post.mockResolvedValueOnce({ data: { success: true, already_tagged: true } });
    await view.get('.save').trigger('click');
    await ready(view);
    expect(toast.info).toHaveBeenCalled();
    expect(view.text()).not.toContain('This photo changed');
    expect(view.text()).not.toContain('Unsaved');
    expect(query().photo).toBe('6');
    expect(axios.put).not.toHaveBeenCalled();
});

it('steps through grid views with Back and Forward, including the mobile selector and an empty view', async () => {
    const view = await open('/uploads?view=all&tag=cup&per_page=50');
    await button(view, 'Not tagged yet').trigger('click');
    await ready(view);
    await view.get('select[aria-label="View uploads"]').setValue('pending');
    await ready(view);
    expect(view.text()).toContain('No matching uploads');
    router.back();
    await ready(view);
    expect(query()).toEqual({ view: 'untagged', per_page: '50' });
    expect(view.find('[data-upload="6"]').exists()).toBe(true);
    router.back();
    await ready(view);
    expect(query()).toEqual({ view: 'all', tag: 'cup', per_page: '50' });
    expect(view.findAll('[data-upload]')).toHaveLength(2);
    router.forward();
    await ready(view);
    expect(query().view).toBe('untagged');
});

it('navigates editor views with Back and Forward without stepping through arrows or losing drafts', async () => {
    const view = await open('/tag?view=all&photo=7&tag=cup');
    await view.get(plus).trigger('click');
    await button(view, 'Verified').trigger('click');
    await ready(view);
    await key(view, 'ArrowRight');
    expect(query().photo).toBe('5');
    await button(view, 'Not tagged yet').trigger('click');
    await ready(view);
    await button(view, 'Awaiting review').trigger('click');
    await ready(view);
    expect(query().view).toBe('pending');
    router.back();
    await ready(view);
    expect(query()).toEqual({ view: 'untagged', photo: '6' });
    router.back();
    await ready(view);
    expect(query()).toEqual({ view: 'verified', photo: '5', tag: 'cup' });
    router.back();
    await ready(view);
    expect(query()).toEqual({ view: 'all', photo: '7', tag: 'cup' });
    expect(view.get(quantity).element.value).toBe('3');
    router.forward();
    await ready(view);
    expect(query()).toEqual({ view: 'verified', photo: '5', tag: 'cup' });
    expect(window.confirm).not.toHaveBeenCalled();
});

it('returns directly to the original grid with My uploads after switching editor views', async () => {
    const view = await open('/uploads?view=all&tag=cup');
    await view.get('[data-upload="7"]').trigger('click');
    await ready(view);
    await button(view, 'Verified').trigger('click');
    await ready(view);
    await button(view, 'Not tagged yet').trigger('click');
    await ready(view);
    await button(view, 'My uploads').trigger('click');
    await ready(view);
    expect(router.currentRoute.value.fullPath).toBe('/uploads?view=all&tag=cup');
    expect(document.activeElement).toBe(view.get('[data-upload="7"]').element);
});
