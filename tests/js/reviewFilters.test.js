// @vitest-environment jsdom
import { replaceRoute, photo, response, emptyQueue, button, jumpPage, edit, key, queue } from './reviewFixtures';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { config, flushPromises } from '@vue/test-utils';
import { reactive } from 'vue';
import { useRoute } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import { useAdminQueueStore } from '@stores/adminQueue.js';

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
            expect(useAdminQueueStore().filterForm).toMatchObject({ user_id: null, date_from: '2025-01-01' });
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
        expect(replaceRoute).toHaveBeenCalledExactlyOnceWith({ query: { review: 'all' } });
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
        expect(replaceRoute).toHaveBeenLastCalledWith({ query: { review: 'all' } });
        expect(useAdminQueueStore().activeFilters).toEqual({});
        expect(useAdminQueueStore().filterForm).toEqual(useAdminQueueStore().filters);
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
        expect(useAdminQueueStore().filterForm).toMatchObject({ date_from: '2025-01-02', user_id: null });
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
        const route = reactive({ name: 'AdminQueue', query: { review: 'all' } });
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
        expect(useAdminQueueStore().states).toEqual([]);
        expect(useAdminQueueStore().statesStatus).toBe('idle');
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
        expect(view.get('#filter-state_id').text()).not.toContain('Cork');
        expect(view.get('footer').text()).toContain('Cork');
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
        const store = useAdminQueueStore();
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

it('removes a country and its dependent state while preserving dates', async () => {
    useRoute.mockReturnValue({ query: { country_id: '1', state_id: '7', date_from: '2026-03-01' } });
    const view = await queue();
    await button(view.get('footer'), 'Country #1').trigger('click');
    await flushPromises();
    expect(useAdminQueueStore().activeFilters).toEqual({ date_from: '2026-03-01' });
    expect(replaceRoute).toHaveBeenCalledWith({ query: { date_from: '2026-03-01' } });
});
