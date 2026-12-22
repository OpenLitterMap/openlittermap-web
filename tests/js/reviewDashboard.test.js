// @vitest-environment jsdom
import {
    replaceRoute,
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
