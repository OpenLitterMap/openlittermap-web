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
import { useRoute, useRouter } from 'vue-router';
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

    async function dashboardRouter(url = '/admin/queue') {
        const { createMemoryHistory, createRouter } = await vi.importActual('vue-router');
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/admin/queue', name: 'AdminQueue', component: {} }],
        });
        await router.push(url);
        useRouter.mockReturnValue(router);
        useRoute.mockReturnValue({
            get name() {
                return router.currentRoute.value.name;
            },
            get query() {
                return router.currentRoute.value.query;
            },
            get hash() {
                return router.currentRoute.value.hash;
            },
            get fullPath() {
                return router.currentRoute.value.fullPath;
            },
        });
        return router;
    }

    it('returns to the same country, search and sort with Back and reopens the grid with Forward', async () => {
        const router = await dashboardRouter();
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
        await button(view, 'Longest waiting').trigger('click');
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
        expect(button(view, 'Accept selected')).toBeUndefined();
        expect(button(view, 'Trust & approve all')).toBeUndefined();
        expect(router.currentRoute.value.query).toEqual({ country_id: '1', user_id: '45' });
        expect(button(view, 'Back to contributors')).toBeUndefined();
        axios.get.mockResolvedValueOnce({ data: { ...overview, contributors, locations: [], total_pending: null } });
        router.back();
        await flushPromises();
        expect(router.currentRoute.value.fullPath).toBe('/admin/queue');
        expect(view.get('main.overview input[type="search"]').element.value).toBe('  rIVER  ');
        expect(button(view, 'Longest waiting').attributes('aria-pressed')).toBe('true');
        expect(view.text()).toContain('Ireland');
        expect(view.text()).toContain('@RiverBank');
        expect(view.text()).not.toContain('#10');
        expect(axios.get).toHaveBeenCalledTimes(4);
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, include_total: 0 });
        axios.get.mockResolvedValueOnce(result);
        router.forward();
        await flushPromises();
        expect(view.find('.contributor-grid').exists()).toBe(true);
        expect(axios.get).toHaveBeenCalledTimes(5);
        expect(axios.get.mock.lastCall[1].params.user_id).toBe(45);
    });

    const tile = (id) => ({ ...photo(id), preview_url: '/thumb-' + id, page_revision: 'page-' + id, user_pending: 38 });
    const gridResponse = (rows, total = 26) => {
        const result = response(1, 42, rows);
        result.data.filter_context = { country: { id: 1, country: 'Ireland' } };
        Object.assign(result.data.photos, { per_page: 20, total, last_page: Math.ceil(total / 20) });
        return result;
    };
    async function grid(rows, router) {
        useUserStore().hasRole = (role) => role === 'superadmin';
        if (!router) useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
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

    it('ignores a late photo response after Back to the worldwide dashboard', async () => {
        const router = await dashboardRouter();
        axios.get.mockResolvedValueOnce({ data: overview });
        const view = await queue();
        const pending = Promise.withResolvers();
        axios.get.mockReturnValueOnce(pending.promise);
        await button(view, '@testuser').trigger('click');
        await flushPromises();
        axios.get.mockResolvedValueOnce({ data: overview });
        router.back();
        await flushPromises();
        pending.resolve(gridResponse([tile(1)]));
        await flushPromises();
        expect(view.get('main.overview').text()).toContain('Countries');
        expect(axios.get.mock.lastCall[1].params).toEqual({});
        expect(useAdminQueueStore().photos.data).toHaveLength(0);
    });

    it.each(['review=all', 'country_id=1&user_id=45'])(
        'restores the toolbar dashboard from %s with its country, search and sort',
        async (query) => {
            const router = await dashboardRouter('/admin/queue?' + query);
            const view = await queue();
            const dialog = await openOverview(view);
            axios.get.mockImplementation(async (url) =>
                url === endpoint ? { data: overview } : gridResponse([tile(1)])
            );
            await button(dialog, 'Ireland').trigger('click');
            await flushPromises();
            await dialog.get('input[type="search"]').setValue('test');
            await button(dialog, 'Longest waiting').trigger('click');
            await button(dialog, '@testuser').trigger('click');
            await flushPromises();
            expect(view.find('.contributor-grid').exists()).toBe(true);
            router.back();
            await flushPromises();
            const restored = view.get('dialog');
            expect(restored.get('input[type="search"]').element.value).toBe('test');
            expect(button(restored, 'Longest waiting').attributes('aria-pressed')).toBe('true');
            expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1 });
            router.forward();
            await flushPromises();
            expect(view.find('dialog').exists()).toBe(false);
            expect(view.find('.contributor-grid').exists()).toBe(true);
        }
    );

    it('sorts matching contributors locally, puts missing dates last and identifies trusted users', async () => {
        useRoute.mockReturnValue({ name: 'AdminQueue', query: {} });
        const contributors = [
            { id: 2, username: 'second', total: 5, oldest: null },
            { id: 3, username: 'third', total: 3, oldest: '2026-05-01' },
            { id: 1, username: 'first', total: 1, oldest: '2026-01-03', is_trusted: true },
        ];
        axios.get.mockResolvedValueOnce({ data: { ...overview, contributors } });
        const view = await queue();
        const names = () =>
            view
                .findAll('button.row')
                .map((b) => b.text().match(/@\w+/)?.[0])
                .filter(Boolean);
        expect(button(view, '@first').text()).toContain('Trusted');
        expect(names()).toEqual(['@second', '@third', '@first']);
        expect(button(view, 'Most photos').attributes('aria-pressed')).toBe('true');
        await button(view, 'Longest waiting').trigger('click');
        expect(button(view, 'Longest waiting').attributes('aria-pressed')).toBe('true');
        expect(names()).toEqual(['@first', '@third', '@second']);
        const search = view.get('input[type="search"]');
        await search.setValue('third');
        expect(names()).toEqual(['@third']);
        expect(view.get('#contributors-heading').text()).toContain('1 of 3');
        await view.get('button[aria-label="Clear contributor search"]').trigger('click');
        expect(document.activeElement).toBe(search.element);
        expect(names()).toEqual(['@first', '@third', '@second']);
        await button(view, 'Most photos').trigger('click');
        expect(names()).toEqual(['@second', '@third', '@first']);
        expect(axios.get).toHaveBeenCalledOnce();
    });

    it('keeps explicit exclusions by ID when the page refills, including across revision changes', async () => {
        const view = await grid([tile(1), tile(2), tile(3)]);
        const loadImages = async () => {
            for (const img of view.findAll('article img')) await img.trigger('load');
        };
        await loadImages();
        await view.findAll('article input')[1].setValue(false);
        axios.post.mockResolvedValueOnce({ data: { approved: 2, skipped: 0 } });
        axios.get.mockResolvedValueOnce(gridResponse([{ ...tile(2), page_revision: 'updated' }, tile(4)], 2));
        await button(view, 'Accept selected (2/3)').trigger('click');
        expect(window.confirm).not.toHaveBeenCalled();
        await flushPromises();
        expect(axios.post.mock.lastCall[1].photos).toEqual([
            { id: 1, revision: 'page-1' },
            { id: 3, revision: 'page-3' },
        ]);
        await loadImages();
        const [kept, fresh] = view.findAll('article input');
        expect(kept.element.checked).toBe(false);
        expect(fresh.element.checked).toBe(true);
        await fresh.setValue(false);
        expect(button(view, 'Accept selected (0/2)').element.disabled).toBe(true);
        await kept.setValue(true);
        axios.post.mockResolvedValueOnce({ data: { approved: 1, skipped: 0 } });
        axios.get.mockResolvedValueOnce(gridResponse([tile(4)], 1));
        await button(view, 'Accept selected (1/2)').trigger('click');
        await flushPromises();
        expect(axios.post.mock.lastCall[1].photos).toEqual([{ id: 2, revision: 'updated' }]);
    });

    it('enlarges the original without leaving the grid and edits that photo on demand', async () => {
        const view = await grid([tile(1), { ...tile(2), country_relation: { country: 'Ireland' } }]);
        const second = view.findAll('article')[1];
        expect(second.text()).toContain('Ireland');
        await second.get('img').trigger('click');
        await flushPromises();
        const dialog = view.get('dialog');
        expect(dialog.element.open).toBe(true);
        expect(dialog.get('img').attributes('src')).toContain('/photo.jpg');
        expect(view.find('.photo-viewport').exists()).toBe(false);
        await button(dialog, 'Edit').trigger('click');
        await flushPromises();
        expect(view.text()).toContain('Photo #2');
        expect(axios.get).toHaveBeenCalledTimes(3);
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('accepts only the displayed IDs once, keeps the country, and shows the remaining six', async () => {
        const rows = Array.from({ length: 20 }, (_, i) => tile(i + 1));
        const view = await grid(rows);
        expect(view.text()).toContain('12 outside this selection');
        expect(view.find('.photo-viewport').exists()).toBe(false);
        expect(view.findAll('article img').map((el) => el.attributes('src'))).toEqual(
            rows.map((row) => location.origin + row.preview_url)
        );
        const accept = button(view, 'Accept selected (0/20)');
        expect(accept.element.disabled).toBe(true);
        for (const image of view.findAll('article img')) await image.trigger('load');
        expect(accept.text()).toContain('Accept selected (20/20)');
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        axios.get.mockResolvedValueOnce(
            gridResponse(
                Array.from({ length: 6 }, (_, i) => tile(i + 21)),
                6
            )
        );
        await accept.trigger('click');
        expect(window.confirm).not.toHaveBeenCalled();
        expect(axios.post).toHaveBeenCalledOnce();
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
        expect(button(view, 'Accept selected (0/6)').element.disabled).toBe(true);
    });

    it('refreshes the previous page directly after accepting the final photo on page two', async () => {
        const view = await grid([tile(1)]);
        const second = gridResponse([tile(21)], 21);
        Object.assign(second.data.photos, { current_page: 2, from: 21 });
        axios.get.mockResolvedValueOnce(second);
        await button(view, 'Next').trigger('click');
        await flushPromises();
        await view.get('article img').trigger('load');
        axios.get.mockClear().mockResolvedValueOnce(gridResponse([tile(1)], 20));
        axios.post.mockResolvedValueOnce({ data: { approved: 1, skipped: 0 } });
        await button(view, 'Accept selected (1/1)').trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledOnce();
        expect(axios.get.mock.lastCall[1].params.page).toBe(1);
    });

    it('browses without writing and returns to the country after the last page is accepted', async () => {
        const view = await grid([tile(1), tile(2)]);
        await view.findAll('article img')[0].trigger('load');
        await view.findAll('article input')[0].setValue(false);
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
        expect(view.get('article input').element.checked).toBe(false);
        await view.get('article input').setValue(true);
        await button(view, 'Accept selected (1/1)').trigger('click');
        await flushPromises();
        expect(view.get('dialog').element.open).toBe(true);
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1 });
    });

    it('does not resubmit a page after a lost response or apply a response after access is revoked', async () => {
        const view = await grid([tile(1)]);
        await view.get('article img').trigger('load');
        axios.post.mockRejectedValueOnce(new Error('offline'));
        axios.get.mockResolvedValueOnce(gridResponse([tile(2)]));
        await button(view, 'Accept selected (1/1)').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledOnce();
        expect(view.get('article').text()).toContain('#2');
        const pending = Promise.withResolvers();
        axios.post.mockReturnValueOnce(pending.promise);
        await view.get('article img').trigger('load');
        await button(view, 'Accept selected (1/1)').trigger('click');
        const calls = axios.get.mock.calls.length;
        useAdminQueueStore().clear('forbidden');
        pending.resolve({ data: { approved: 1, skipped: 0 } });
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(calls);
        expect(view.find('.contributor-grid').exists()).toBe(false);
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('loads originals only on demand and excludes unresolved tags from approval', async () => {
        const view = await grid([tile(1), { ...tile(2), preview_url: null, new_tags: [] }]);
        expect(view.findAll('article img')).toHaveLength(1);
        await view.get('article img').trigger('error');
        expect(view.findAll('article img')).toHaveLength(0);
        expect(view.text()).toContain('Missing previews (2)');
        await button(view, 'Load missing originals (2)').trigger('click');
        for (const article of view.findAll('article')) {
            expect(article.get('img').attributes('src')).toContain('/photo.jpg');
            await article.get('img').trigger('load');
        }
        expect(button(view, 'Accept selected (1/2)').element.disabled).toBe(false);
        expect(view.findAll('article input')[1].element.disabled).toBe(true);
        expect(view.text()).toContain('Check tags in editor');
    });

    it('preserves the grid and draft on browser Back and consumes the editor entry after saving', async () => {
        const router = await dashboardRouter();
        const view = await grid([tile(1), tile(2)], router);
        for (const image of view.findAll('article img')) await image.trigger('load');
        await view.get('article input').setValue(false);
        await view.findAll('article .edit')[1].trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(3);
        expect(view.text()).toContain('Photo #2');
        await edit(view);
        expect(view.text()).not.toContain('Back to photo grid');
        expect(router.currentRoute.value.hash).toBe('#edit-2');
        router.back();
        await flushPromises();
        expect(view.find('.photo-viewport').exists()).toBe(false);
        expect(axios.get).toHaveBeenCalledTimes(3);
        expect(router.currentRoute.value.query).toEqual({ country_id: '1', user_id: '45' });
        expect(view.get('article input').element.checked).toBe(false);
        await view.get('article input').setValue(true);
        router.forward();
        await flushPromises();
        expect(quantity(view)).toBe(5);
        router.back();
        await flushPromises();
        expect(button(view, 'Accept selected (1/2)').element.disabled).toBe(false);
        expect(view.findAll('article input')[1].element.disabled).toBe(true);
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        axios.post.mockResolvedValueOnce({ data: { approved: 1, skipped: 0 } });
        axios.get.mockResolvedValueOnce(gridResponse([tile(2), tile(3)], 2));
        await button(view, 'Accept selected (1/2)').trigger('click');
        await flushPromises();
        expect(axios.post.mock.lastCall[1].photos).toEqual([{ id: 1, revision: 'page-1' }]);
        expect(view.findAll('article')[0].text()).toContain('Draft');
        await view.get('article .edit').trigger('click');
        await flushPromises();
        expect(quantity(view)).toBe(5);
        axios.get.mockResolvedValueOnce(gridResponse([tile(1)], 1));
        await key('e');
        expect(axios.post.mock.lastCall[1].photoId).toBe(2);
        expect(router.currentRoute.value.hash).toBe('');
        expect(view.find('.photo-viewport').exists()).toBe(false);
        expect(view.text()).toContain('Accept selected');
        axios.get.mockResolvedValueOnce({ data: overview });
        router.back();
        await flushPromises();
        expect(button(view.get('main.overview'), 'Ireland')).toBeDefined();
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, include_total: 0 });
    });

    it('prefers a loaded sample over broken or still-loading previews', async () => {
        const view = await grid([tile(1), tile(2), tile(3)]);
        const images = view.findAll('article img');
        await images[0].trigger('error');
        await images[2].trigger('load');
        axios.post.mockResolvedValueOnce({ data: { id: 1, photo_id: 3, user_id: 45, total: 38, was_trusted: false } });
        await button(view, 'Trust & approve all 38').trigger('click');
        await flushPromises();
        expect(axios.post.mock.lastCall[1].photo_id).toBe(3);
        expect(view.get('dialog').text()).toContain('Review sample #3');
    });

    it('requires the full-size sample inside whole-user confirmation and warns about exclusions', async () => {
        const view = await grid([tile(1)]);
        await view.get('article img').trigger('load');
        await view.get('article input').setValue(false);
        axios.post.mockResolvedValueOnce({ data: { id: 1, photo_id: 1, user_id: 45, total: 38, was_trusted: false } });
        await button(view, 'Trust & approve all 38').trigger('click');
        await flushPromises();
        const dialog = view.get('dialog');
        expect(dialog.text()).toContain('deselected photos');
        expect(dialog.text()).toContain('outside your filters');
        const confirm = button(dialog, 'Trust & approve up to');
        expect(confirm.element.disabled).toBe(true);
        expect(dialog.get('img').attributes('src')).toContain('/photo.jpg');
        await dialog.get('img').trigger('load');
        expect(confirm.element.disabled).toBe(false);
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/users/45/photo-approvals/preview', {
            photo_id: 1,
            revision: 'original',
        });
        expect(dialog.text()).toContain('Future eligible tags will be approved automatically.');
        await button(dialog, 'Cancel').trigger('click');
        expect(view.get('article input').element.checked).toBe(false);
        axios.post.mockResolvedValueOnce({ data: { id: 2, photo_id: 1, user_id: 45, total: 38, was_trusted: false } });
        await button(view, 'Trust & approve all 38').trigger('click');
        await flushPromises();
        expect(button(view.get('dialog'), 'Trust & approve up to').element.disabled).toBe(true);
        await view.get('dialog img').trigger('error');
        expect(button(view.get('dialog'), 'Trust & approve up to').element.disabled).toBe(true);
        expect(axios.post).toHaveBeenCalledTimes(2);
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
        await view.get('article .edit').trigger('click');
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
        const router = await dashboardRouter('/admin/queue?' + new URLSearchParams(query));
        const view = await queue();
        const dialog = await openOverview(view);
        axios.get.mockResolvedValueOnce({ data: overview });
        await button(dialog, 'Current queue').trigger('click');
        await flushPromises();
        axios.get.mockClear().mockResolvedValueOnce(emptyQueue());
        await button(dialog, '@testuser').trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenCalledTimes(1);
        expect(router.currentRoute.value.query).toEqual({ ...query, user_id: '45' });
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
        const router = await dashboardRouter('/admin/queue?date_from=2026-12-15&user_id=45');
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
        expect(router.currentRoute.value.query.date_to).toBeUndefined();
        await button(dialog, '1–6 days').trigger('click');
        await flushPromises();
        expect(router.currentRoute.value.query).toEqual({
            date_from: '2026-12-15',
            date_to: '2026-12-17',
            user_id: '45',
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
