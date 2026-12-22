// @vitest-environment jsdom
import {
    replaceRoute,
    toast,
    photo,
    response,
    emptyQueue,
    button,
    quantity,
    edit,
    key,
    queue,
    mockDialogs,
} from './reviewFixtures';
import { describe, expect, it, vi } from 'vitest';
import { config, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import { useRoute } from 'vue-router';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useTagsStore } from '@stores/tags/index.js';
import { useUserStore } from '@stores/user/index.js';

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

    it('opens the dashboard without the editor and loads only the selected country and user', async () => {
        useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
        const catalogue = vi.fn();
        useTagsStore.mockReturnValueOnce({ ...useTagsStore(), objects: [], GET_ALL_TAGS: catalogue });
        axios.get.mockResolvedValueOnce({
            data: {
                ...overview,
                locations: [...overview.locations, { id: null, name: null, people: 1, total: 1 }],
            },
        });
        const view = await queue();
        expect(axios.get.mock.calls.map(([url]) => url)).toEqual([endpoint]);
        expect(view.get('main.overview dl').text()).toContain('Countries1');
        expect(view.find('.review-bar').exists()).toBe(false);
        await key('Escape');
        await key('a');
        expect(axios.post).not.toHaveBeenCalled();
        const contributors = Array.from({ length: 10 }, (_, i) => ({ id: i + 1, username: null, total: 2 }));
        contributors.push({ id: 45, username: 'RiverBank', total: 1, latest: '2026-12-01' });
        axios.get.mockResolvedValueOnce({
            data: { ...overview, people: 11, total: 21, contributors, locations: [], total_pending: null },
        });
        await button(view, 'Ireland').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, include_total: 0 });
        expect(useAdminQueueStore().pendingCount).toBe(overview.total_pending);
        const search = view.get('input[type="search"]');
        expect(view.text()).toContain('@RiverBank');
        await search.setValue('unknown');
        expect(view.text()).toContain('No matching contributors');
        await search.setValue('#10');
        expect(view.text()).toContain('#10');
        expect(view.text()).not.toContain('@RiverBank');
        await search.setValue('  rIVER  ');
        expect(view.text()).not.toContain('#10');
        expect(view.get('dl').text()).toContain('Contributors11');
        expect(axios.get.mock.calls.map(([url]) => url)).toEqual([endpoint, endpoint]);
        expect(catalogue).not.toHaveBeenCalled();
        const result = response();
        result.data.stats.total_pending = null;
        result.data.filter_context = { country: { id: 1, country: 'Ireland' } };
        axios.get.mockResolvedValueOnce(result);
        await button(view, '@RiverBank').trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(3);
        expect(axios.get.mock.lastCall).toEqual([
            '/api/admin/photos',
            {
                params: { country_id: 1, user_id: 45, page: 1, per_page: 20, include_total: 0 },
            },
        ]);
        expect(catalogue).toHaveBeenCalledOnce();
        expect(view.find('.contributor-grid').exists()).toBe(true);
        expect(button(view, 'Accept these')).toBeUndefined();
        expect(button(view, 'Trust & approve all')).toBeUndefined();
        expect(replaceRoute).toHaveBeenCalledWith({ query: { country_id: '1', user_id: '45' } });
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(view, 'Back to contributors').trigger('click');
        await flushPromises();
        expect(view.get('dialog input[type="search"]').element.value.trim()).toBe('rIVER');
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1 });
    });

    const tile = (id) => ({ ...photo(id), preview_url: '/thumb-' + id, page_revision: 'page-' + id, user_pending: 38 });
    const gridResponse = (rows, total = 26) => {
        const result = response(1, 42, rows);
        result.data.filter_context = { country: { id: 1, country: 'Ireland' } };
        Object.assign(result.data.photos, { per_page: 20, total, last_page: Math.ceil(total / 20) });
        return result;
    };
    async function grid(rows) {
        useUserStore().hasRole = (role) => role === 'superadmin';
        useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
        axios.get
            .mockResolvedValueOnce({ data: overview })
            .mockResolvedValueOnce({ data: overview })
            .mockResolvedValueOnce(gridResponse(rows));
        const view = await queue();
        await button(view, 'Ireland').trigger('click');
        await flushPromises();
        await button(view, '@testuser').trigger('click');
        await flushPromises();
        return view;
    }

    it('accepts only the displayed IDs once, keeps the country, and shows the remaining six', async () => {
        const rows = Array.from({ length: 20 }, (_, i) => tile(i + 1));
        const view = await grid(rows);
        expect(view.text()).toContain('12 outside this selection');
        expect(view.find('.photo-viewport').exists()).toBe(false);
        expect(view.findAll('article img').map((el) => el.attributes('src'))).toEqual(
            rows.map((row) => location.origin + row.preview_url)
        );
        const accept = button(view, 'Accept these 20');
        expect(accept.element.disabled).toBe(true);
        for (const image of view.findAll('article img')) await image.trigger('load');
        window.confirm.mockReturnValueOnce(false);
        await accept.trigger('click');
        expect(axios.post).not.toHaveBeenCalled();
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        axios.get.mockResolvedValueOnce(
            gridResponse(
                Array.from({ length: 6 }, (_, i) => tile(i + 21)),
                6
            )
        );
        await accept.trigger('click');
        await accept.trigger('click');
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/users/45/photo-approvals/page', {
            country_id: 1,
            user_id: 45,
            photos: rows.map((row) => ({ id: row.id, revision: row.page_revision })),
        });
        pending.resolve({ data: { approved: 20, skipped: 0 } });
        await flushPromises();
        expect(toast.success).toHaveBeenCalledWith('20 accepted, 0 skipped');
        expect(axios.get.mock.lastCall[1].params).toEqual({
            user_id: 45,
            country_id: 1,
            page: 1,
            per_page: 20,
            include_total: 0,
        });
        expect(view.findAll('article')).toHaveLength(6);
        expect(button(view, 'Accept these 6').element.disabled).toBe(true);
    });

    it('browses without writing and returns to the country after the last page is accepted', async () => {
        const view = await grid([tile(1), tile(2)]);
        const second = gridResponse([tile(21)], 21);
        Object.assign(second.data.photos, { current_page: 2, from: 21 });
        axios.get.mockResolvedValueOnce(second);
        await button(view, 'Next').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({
            country_id: 1,
            user_id: 45,
            page: 2,
            per_page: 20,
            include_total: 0,
        });
        expect(axios.post).not.toHaveBeenCalled();
        expect(view.get('article').text()).toContain('#21');
        // A second reviewer has cleared the rest in the meantime.
        axios.get.mockResolvedValueOnce(gridResponse([tile(1)], 1));
        await button(view, 'Previous').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params.page).toBe(1);
        expect(axios.post).not.toHaveBeenCalled();
        const empty = emptyQueue();
        empty.data.filter_context = { country: { id: 1, country: 'Ireland' } };
        axios.get.mockResolvedValueOnce(empty).mockResolvedValueOnce({ data: overview });
        axios.post.mockResolvedValueOnce({ data: { approved: 1, skipped: 0 } });
        await view.get('article img').trigger('load');
        await button(view, 'Accept this photo').trigger('click');
        await flushPromises();
        expect(view.get('dialog').element.open).toBe(true);
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1 });
    });

    it('does not resubmit a page after a lost response or apply a response after access is revoked', async () => {
        const view = await grid([tile(1)]);
        await view.get('article img').trigger('load');
        axios.post.mockRejectedValueOnce(new Error('offline'));
        axios.get.mockResolvedValueOnce(gridResponse([tile(2)]));
        await button(view, 'Accept this photo').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledOnce();
        expect(view.get('article').text()).toContain('#2');
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        await view.get('article img').trigger('load');
        await button(view, 'Accept this photo').trigger('click');
        const calls = axios.get.mock.calls.length;
        useAdminQueueStore().clear('forbidden');
        pending.resolve({ data: { approved: 1, skipped: 0 } });
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(calls);
        expect(view.find('.contributor-grid').exists()).toBe(false);
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('loads originals only on demand and blocks approval for failed images and unresolved tags', async () => {
        const view = await grid([tile(1), { ...tile(2), preview_url: null, new_tags: [] }]);
        expect(view.findAll('article img')).toHaveLength(1);
        await view.get('article img').trigger('error');
        expect(view.findAll('article img')).toHaveLength(0);
        for (const article of view.findAll('article')) {
            await button(article, 'Load original').trigger('click');
            expect(article.get('img').attributes('src')).toContain('/photo.jpg');
            await article.get('img').trigger('load');
        }
        expect(button(view, 'Accept these 2').element.disabled).toBe(true);
        expect(view.text()).toContain('Check tags in editor');
    });

    it('keeps edited drafts and returns to the grid after saving one original', async () => {
        const view = await grid([tile(1), tile(2)]);
        for (const image of view.findAll('article img')) await image.trigger('load');
        await view.findAll('article button')[1].trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(3);
        expect(view.text()).toContain('Photo #2');
        await edit(view);
        await button(view, 'Back to photo grid').trigger('click');
        expect(button(view, 'Accept these 2').element.disabled).toBe(true);
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        await view.findAll('article button')[1].trigger('click');
        await flushPromises();
        expect(quantity(view)).toBe(5);
        axios.get.mockResolvedValueOnce(gridResponse([tile(1)], 1));
        await key('e');
        expect(axios.post.mock.lastCall[1].photoId).toBe(2);
        expect(view.find('.photo-viewport').exists()).toBe(false);
        expect(view.text()).toContain('Accept this photo');
    });

    it('opens the full-size sample before the separate whole-user confirmation', async () => {
        const view = await grid([tile(1)]);
        await button(view, 'Trust & approve all 38').trigger('click');
        await flushPromises();
        expect(view.get('.photo-viewport img').attributes('src')).toContain('/photo.jpg');
        expect(axios.post).not.toHaveBeenCalled();
        axios.post.mockResolvedValueOnce({ data: { id: 1, photo_id: 1, user_id: 45, total: 38, was_trusted: false } });
        await button(view.get('aside'), 'Trust & approve all').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/users/45/photo-approvals/preview', {
            photo_id: 1,
            revision: 'original',
        });
        expect(view.get('dialog').text()).toContain('Trust starts');
    });

    it('resumes only the landing overview after a challenge and ignores stale responses', async () => {
        useRoute.mockReturnValue({ name: 'AdminQueue', query: { no_banner: '' } });
        const pending = Promise.withResolvers();
        axios.get.mockReturnValueOnce(pending.promise);
        const view = await queue();
        const store = useAdminQueueStore();
        store.clear('two_factor_required');
        await nextTick();
        expect(view.find('main.overview').exists()).toBe(false);
        axios.get.mockResolvedValueOnce({ data: overview });
        await store.resumeQueue();
        pending.resolve({ data: { ...overview, total_pending: 999 } });
        await flushPromises();
        expect(store.pendingCount).toBe(18);
        expect(axios.get.mock.calls.map(([url]) => url)).toEqual([endpoint, endpoint]);
    });

    it('returns to contributors after finishing a dashboard user without loading the global queue', async () => {
        useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
        axios.get.mockResolvedValueOnce({ data: overview });
        const view = await queue();
        await view.get('input[type="search"]').setValue('45');
        await button(view, '@testuser').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params.user_id).toBe(45);
        await key('a');
        expect(axios.post).not.toHaveBeenCalled();
        await view.get('article button').trigger('click');
        await flushPromises();
        axios.get.mockResolvedValueOnce(emptyQueue()).mockResolvedValueOnce({ data: overview });
        await key('a');
        expect(view.get('dialog').element.open).toBe(true);
        expect(axios.get.mock.calls.map(([url]) => url)).toEqual([
            endpoint,
            '/api/admin/photos',
            '/api/admin/photos',
            endpoint,
        ]);
    });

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
        expect(axios.get.mock.lastCall[1].params).toEqual({
            country_id: 1,
            state_id: 7,
            page: 1,
            per_page: 20,
            include_total: 0,
        });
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
        expect(useAdminQueueStore().approvalRun.state).toBe('running');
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
            expect(useAdminQueueStore().filters.user_id).toBeNull();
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
        useAdminQueueStore().filterForm.photo_id = '22';
        const dialog = await openOverview(view);
        expect(axios.get.mock.lastCall[1].params).toEqual({});
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(dialog, 'Current queue').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({ date_from: '2026-12-15', user_id: 45 });
        window.confirm.mockReturnValueOnce(false);
        await button(dialog, '1–6 days').trigger('click');
        expect(useAdminQueueStore().filterForm.photo_id).toBe('22');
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
        useAdminQueueStore().clear('forbidden');
        await nextTick();
        pending.resolve({ data: overview });
        await flushPromises();
        expect(useAdminQueueStore().pendingCount).toBe(0);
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
