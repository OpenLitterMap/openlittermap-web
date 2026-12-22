// @vitest-environment jsdom
import {
    toast,
    photo,
    response,
    button,
    list,
    quantity,
    jumpPage,
    edit,
    key,
    queue,
    setPhotosLoad,
} from './reviewFixtures';
import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { nextTick, reactive } from 'vue';
import { calculateTotalXp } from '@/composables/tagging/xpCalculator';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import { useTagsStore } from '@stores/tags/index.js';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useModalStore } from '@/stores/modal';

describe.each([
    ['admin', AdminQueue],
    ['facilitator', FacilitatorQueue],
])('%s queue', (name, component) => {
    function typedPhoto(typeId) {
        const row = photo(1);
        row.new_tags = [
            {
                id: 1,
                quantity: 1,
                object: { id: 1, key: 'cup' },
                category: { id: 2, key: 'food' },
                category_litter_object_id: 5,
                litter_object_type_id: typeId,
            },
        ];
        return row;
    }

    it('blocks approval while the catalogue loads or fails and restores the type on retry', async () => {
        const pending = Promise.withResolvers();
        const catalogue = reactive({ ...useTagsStore(), objects: [], types: [], GET_ALL_TAGS: vi.fn() });
        catalogue.GET_ALL_TAGS.mockReturnValueOnce(pending.promise).mockImplementationOnce(async () => {
            catalogue.objects = [{ id: 1, key: 'cup' }];
            catalogue.types = [{ id: 4, key: 'disposable' }];
        });
        useTagsStore.mockReturnValueOnce(catalogue);
        axios.get.mockResolvedValueOnce(response(1, 42, [typedPhoto(4)]));
        const view = await queue(component);
        expect(button(view, 'Approve photo').element.disabled).toBe(true);
        await key('a');
        pending.resolve(false);
        await flushPromises();
        expect(view.get('[role="alert"]').text()).toContain('Could not load the tag catalogue');
        expect(view.get('.tag-name').element.parentElement.textContent).toContain('Unknown type #4');
        await key('a');
        expect(axios.post).not.toHaveBeenCalled();
        const requests = axios.get.mock.calls.length;
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(catalogue.GET_ALL_TAGS).toHaveBeenCalledTimes(2);
        expect(axios.get).toHaveBeenCalledTimes(requests);
        expect(view.text()).toContain('Disposable');
        expect(view.find('[role="alert"]').exists()).toBe(false);
        expect(button(view, 'Approve photo').element.disabled).toBe(false);
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(1);
    });

    it('shows an unknown saved type and blocks approval until it is corrected', async () => {
        axios.get.mockResolvedValueOnce(response(1, 42, [typedPhoto(999)]));
        const view = await queue(component);
        expect(view.text()).toContain('Unknown type #999');
        expect(button(view, 'Approve photo').element.disabled).toBe(true);
        await key('a');
        await edit(view, 8);
        expect(button(view, 'Save & approve').element.disabled).toBe(true);
        await key('e');
        expect(axios.post).not.toHaveBeenCalled();
        expect(axios.patch).not.toHaveBeenCalled();
        list(view).vm.$emit('set-type', 'existing-1', 4);
        await nextTick();
        expect(button(view, 'Save & approve').element.disabled).toBe(false);
        await key('e');
        const request = name === 'admin' ? axios.post : axios.patch;
        expect(request.mock.calls[0][1].tags[0]).toMatchObject({ quantity: 8, litter_object_type_id: 4 });
    });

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

    it('decreases a historical quantity one at a time without allowing increases above 100', async () => {
        const row = photo(1);
        row.new_tags[0].quantity = row.new_tags[0].extra_tags[0].quantity = 175;
        axios.get.mockResolvedValueOnce(response(1, 42, [row]));
        const view = await queue(component);
        await view.get('[aria-label="Decrease quantity"]').trigger('click');
        expect(quantity(view)).toBe(174);
        expect(view.get('[aria-label="Increase quantity"]').element.disabled).toBe(true);
        await edit(view, 176);
        expect(quantity(view)).toBe(174);
        await edit(view, 173);
        expect(quantity(view)).toBe(173);
        await key('e');
        const request = name === 'admin' ? axios.post : axios.patch;
        expect(request.mock.calls[0][1].tags[0].quantity).toBe(173);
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

    it('keeps the selected draft when a refresh moves the photo to another row', async () => {
        const view = await queue(component);
        await key('k');
        await edit(view, 8);
        const admin = name === 'admin';
        const moved = photo(2, admin ? 'updated' : 'original');
        axios.get.mockResolvedValueOnce(response(1, 42, [moved, photo(3)]));
        if (admin) {
            axios.post.mockRejectedValueOnce({ response: { status: 409 } });
            await key('e');
            expect(view.get('.review-conflict').text()).toContain('Your draft');
        } else {
            await useTeamPhotosStore().refresh(7);
            await flushPromises();
            expect(quantity(view)).toBe(8);
        }
        expect(view.get('footer select').element.value).toBe('2');
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(admin ? 1 : 0);
    });

    it.each(['returned', 'missing'])('keeps the review target through failed refreshes (%s)', async (result) => {
        const view = await queue(component);
        await key('k');
        await edit(view, 8);
        vi.spyOn(console, 'error').mockImplementation(() => {});
        axios.get.mockRejectedValueOnce(new Error('offline')).mockRejectedValueOnce(new Error('still offline'));
        if (name === 'admin') {
            axios.post.mockRejectedValueOnce({ response: { status: 409 } });
            await key('e');
        } else {
            await useTeamPhotosStore().refresh(7);
        }
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(view.text()).toContain('Could not load the review queue');
        const rows = result === 'returned' ? [photo(3), photo(2)] : [photo(3)];
        axios.get.mockResolvedValueOnce(response(1, 42, rows));
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(name === 'admin' ? 1 : 0);
        if (result === 'returned') {
            expect(view.get('footer select').element.value).toBe('2');
            expect(quantity(view)).toBe(8);
        } else {
            expect(button(view, 'Continue review')).toBeTruthy();
            expect(view.find('.photo-viewport').exists()).toBe(false);
        }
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

it.each(['admin', 'facilitator'])('ignores late %s pages', async (name) => {
    const store = name === 'admin' ? useAdminQueueStore() : useTeamPhotosStore();
    const load = (page) => (name === 'admin' ? store.fetchPhotos(page) : store.fetchPhotos(7, page));
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const first = load(1);
    await load(2);
    pending.resolve(response(1));
    expect(await first).toBe(false);
    expect(store.photos.current_page).toBe(2);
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

it.each(['Reset tags', 'Delete photo'])('sends the revision for %s and refreshes a stale photo', async (action) => {
    const view = await queue();
    vi.spyOn(console, 'error').mockImplementation(() => {});
    axios.post.mockRejectedValueOnce({ response: { status: 409, data: { message: 'Changed photo' } } });
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
    await button(view, action).trigger('click');
    await flushPromises();
    expect(axios.post.mock.calls[0][1]).toEqual({ photoId: 1, revision: 'original' });
    expect(toast.error).toHaveBeenCalledWith('Changed photo');
    expect(useAdminQueueStore().photos.data[0].id).toBe(2);
    expect(useAdminQueueStore().submitting).toBe(false);
});

describe('approval needs a visible photo', () => {
    it.each([AdminQueue, FacilitatorQueue])(
        'blocks approval while the photo is loading or unavailable in $name',
        async (component) => {
            setPhotosLoad(false);
            const view = await queue(component);
            expect(button(view, 'Approve photo').element.disabled).toBe(true);
            await key('a');
            await view.get('.photo-viewport img').trigger('error');
            expect(view.text()).toContain('Photo unavailable');
            await key('a');
            await edit(view);
            await key('e');
            expect(axios.post).not.toHaveBeenCalled();
            expect(axios.patch).not.toHaveBeenCalled();
            expect(button(view, 'Delete').element.disabled).toBe(false);
            axios.get.mockResolvedValueOnce(response(1, 42, [photo(2), { ...photo(1), filename: '/fresh.jpg' }]));
            await button(view, 'Retry').trigger('click');
            await flushPromises();
            expect(view.get('.photo-viewport img').attributes('src')).toMatch(/fresh\.jpg$/);
            expect(quantity(view)).toBe(5);
            await key('e');
            expect(axios.post).not.toHaveBeenCalled();
            expect(axios.patch).not.toHaveBeenCalled();
            await view.get('.photo-viewport img').trigger('load');
            await key('e');
            expect(axios.post).toHaveBeenCalledTimes(1);
        }
    );
});

it('requires a new load when the same photo points at a different image', async () => {
    const view = await queue();
    expect(button(view, 'Approve photo').element.disabled).toBe(false);
    setPhotosLoad(false);
    useAdminQueueStore().photos.data[0].filename = '/replacement.jpg';
    await nextTick();
    expect(button(view, 'Approve photo').element.disabled).toBe(true);
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
});
