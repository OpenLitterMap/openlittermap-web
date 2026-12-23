// @vitest-environment jsdom
import {
    replaceRoute,
    toast,
    photo,
    response,
    emptyQueue,
    button,
    quantity,
    jumpPage,
    edit,
    key,
    queue,
    mockDialogs,
    setPhotosLoad,
} from './reviewFixtures';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import { useRoute } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import UserRow from '@/views/Admin/components/UserRow.vue';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useUserStore } from '@stores/user/index.js';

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
        else useRoute.mockReturnValue({ query: mode === 'mismatch' ? { user_id: '77' } : { review: 'all' } });
        const view = await queue();
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Review this user')).toBeTruthy();
        expect(button(view, 'approve all')).toBeUndefined();
    });

    it('requires a loaded photo for both the bulk preview and confirmation', async () => {
        setPhotosLoad(false);
        const view = await queue();
        const image = view.get('.photo-viewport img');
        await view.get('.contributor').trigger('click');
        const start = button(view, 'Trust & approve all');
        expect(start.element.disabled).toBe(true);
        await image.trigger('error');
        expect(start.element.disabled).toBe(true);
        await start.trigger('click');
        // Also check the exposed preview action independently of the menu button.
        await view.getComponent({ name: 'ContributorApproval' }).vm.open();
        expect(axios.post).not.toHaveBeenCalled();

        await image.trigger('load');
        expect(start.element.disabled).toBe(false);
        axios.post.mockResolvedValueOnce({ data: preview });
        await start.trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith(url + '/preview', { photo_id: 1, revision: 'original' });
        const confirm = button(view, 'Trust & approve up to');
        expect(confirm.element.disabled).toBe(false);
        await image.trigger('error');
        expect(confirm.element.disabled).toBe(true);
        await confirm.trigger('click');
        expect(axios.post).toHaveBeenCalledTimes(1);
    });

    it('keeps the contributor filter when retrying the last image finds an empty queue', async () => {
        setPhotosLoad(false);
        const view = await queue();
        await view.get('.photo-viewport img').trigger('error');
        axios.get.mockResolvedValueOnce(emptyQueue());
        await button(view, 'Retry').trigger('click');
        await flushPromises();
        expect(useAdminQueueStore().filters.user_id).toBe(45);
        expect(view.text()).toContain('No pending photos');
        expect(replaceRoute).not.toHaveBeenCalled();
    });

    it('blocks contributor approval when an observation cannot be fully inspected', async () => {
        const row = photo(1);
        row.new_tags[0].extra_tags[0].tag = null;
        axios.get.mockResolvedValueOnce(response(1, 42, [row]));
        const view = await queue();
        await view.get('.contributor').trigger('click');
        expect(button(view, 'Trust & approve all').element.disabled).toBe(true);
        await view.getComponent({ name: 'ContributorApproval' }).vm.open();
        expect(axios.post).not.toHaveBeenCalled();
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
        expect(useAdminQueueStore().filterForm.user_id).toBe('99');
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
        await key('a');
        expect(axios.post).toHaveBeenCalledTimes(1);
        await button(view, 'Continue review').trigger('click');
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
        expect(view.get('#approval-title').text()).toContain('approve up to 612 photos');
        expect(view.get('dialog').text()).not.toContain('Your filters match');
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
        expect(useAdminQueueStore().filters.user_id).toBeNull();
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
        expect(view.get('dialog').text()).not.toContain('Future eligible tags');
        expect(button(view, 'Approve up to 612')).toBeTruthy();
    });

    it('locks individual writes and starts polling when a draft lookup discovers a running review', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const view = await queue();
        await edit(view, 8);
        await jumpPage(view, 2);
        await flushPromises();

        const draft = response(1, 42, [photo(1)]);
        draft.data.approval_run = running;
        axios.get.mockResolvedValueOnce(draft);
        await view.get('footer select').setValue('1');
        await flushPromises();
        expect(useAdminQueueStore().approvalRun).toEqual(running);
        expect(view.text()).toContain('100 of 612 checked');
        expect(quantity(view)).toBe(8);
        expect(button(view, 'Save & approve').element.disabled).toBe(true);
        await key('e');
        expect(axios.post).not.toHaveBeenCalled();

        axios.get.mockResolvedValueOnce({ data: { ...running, approved: 198 } });
        await vi.advanceTimersByTimeAsync(5000);
        expect(axios.get).toHaveBeenLastCalledWith(url + '/8');
        expect(view.text()).toContain('200 of 612 checked');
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
        useAdminQueueStore().clear('two_factor_required');
        await nextTick();
        expect(view.find('dialog').exists()).toBe(false);
        pending.reject({ response: { status: 403 } });
        await useAdminQueueStore().resumeQueue();
        await flushPromises();
        expect(axios.post).toHaveBeenCalledTimes(2);
        expect(useAdminQueueStore().approvalRun).toBeNull();
    });
});
