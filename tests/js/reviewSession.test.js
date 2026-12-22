// @vitest-environment jsdom
import {
    replaceRoute,
    toast,
    emptyQueue,
    photo,
    response,
    button,
    quantity,
    jumpPage,
    edit,
    key,
    queue,
} from './reviewFixtures';
import { describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import { useRoute, onBeforeRouteLeave } from 'vue-router';
import AdminQueue from '@/views/Admin/AdminQueue.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import TwoFactor from '@/components/Modal/Auth/TwoFactor.vue';
import i18n from '@/i18n.js';
import { useAdminUsersStore } from '@stores/adminUsers.js';
import { useAdminApprovalsStore } from '@stores/adminApprovals.js';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useUserStore } from '@stores/user/index.js';

it('resumes the challenged photo in place without replaying the interrupted save', async () => {
    const view = await queue();
    const store = useAdminQueueStore();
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

it('pauses review when the selected photo disappears during two-factor verification', async () => {
    const view = await queue();
    const store = useAdminQueueStore();
    await key('k');
    store.clear('two_factor_required');
    await nextTick();
    store.clear('two_factor_required');
    await nextTick();
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(3)]));
    await store.resumeQueue();
    await flushPromises();
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
    expect(view.find('.photo-viewport').exists()).toBe(false);
    await button(view, 'Continue review').trigger('click');
    await flushPromises();
    await key('a');
    expect(axios.post).toHaveBeenCalledWith('/api/admin/verify', { photoId: 3, revision: 'original' });
});

it('restores the challenged draft by ID after a failed resume and a page reorder', async () => {
    const view = await queue();
    const store = useAdminQueueStore();
    await key('k');
    await edit(view, 8);
    store.clear('two_factor_required');
    vi.spyOn(console, 'error').mockImplementation(() => {});
    axios.get.mockRejectedValueOnce(new Error('offline'));
    await store.resumeQueue();
    expect(view.text()).toContain('Could not load the review queue');
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(3), photo(4), photo(2)]));
    await button(view, 'Retry').trigger('click');
    await flushPromises();
    expect(view.get('footer select').element.value).toBe('2');
    expect(quantity(view)).toBe(8);
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
});

it('keeps the filtered queue and draft if verification resumes with no matches', async () => {
    useRoute.mockReturnValue({ name: 'AdminQueue', query: { user_id: '45', country_id: '1' } });
    const view = await queue();
    const store = useAdminQueueStore();
    await edit(view, 8);
    store.clear('two_factor_required');
    await nextTick();
    axios.get.mockResolvedValueOnce(emptyQueue());
    await store.resumeQueue();
    await flushPromises();
    expect(store.activeFilters).toEqual({ user_id: 45, country_id: 1 });
    expect(replaceRoute).not.toHaveBeenCalled();
    expect(view.text()).toContain('No pending photos');
    expect(view.get('footer').text()).toContain('Unsaved drafts (1)');
    await key('a');
    expect(axios.post).not.toHaveBeenCalled();
});

it('requires a decision if the server revision changed during verification', async () => {
    const view = await queue();
    await edit(view);
    const store = useAdminQueueStore();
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
    const store = useAdminQueueStore();
    if (reason === 'logout') useUserStore().user = {};
    else store.clear(reason === 'switch' ? 'two_factor_required' : reason);
    await nextTick();
    expect(store.photos.data).toEqual([]);
    if (reason === 'switch') axios.get.mockResolvedValueOnce(response(1, 77));
    await store.fetchPhotos();
    expect(quantity(view)).toBe(2);
});

it('ignores a page response arriving after access was lost', async () => {
    const view = await queue();
    const store = useAdminQueueStore();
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

describe.each([AdminQueue, FacilitatorQueue])('review session in $name', (component) => {
    it('warns on navigation away with off-screen drafts and releases the guard when changes are reverted', async () => {
        const view = await queue(component);
        const guard = onBeforeRouteLeave.mock.lastCall[0];
        expect(guard()).toBe(true);
        await edit(view, 8);
        await key('k');
        expect(view.get('footer').text()).toContain('Unsaved drafts (1)');
        window.confirm.mockReturnValueOnce(false);
        expect(guard()).toBe(false);
        const unload = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(unload);
        expect(unload.defaultPrevented).toBe(true);
        await view.get('footer select').setValue('1');
        expect(quantity(view)).toBe(8);
        await edit(view, 2);
        expect(view.find('footer select').exists()).toBe(false);
        expect(guard()).toBe(true);
        expect(window.confirm).toHaveBeenCalledTimes(1);
        expect(window.dispatchEvent(new Event('beforeunload', { cancelable: true }))).toBe(true);
    });

    it('lets reviewers discard a draft if its photo left the queue on another page', async () => {
        const view = await queue(component);
        await edit(view);
        await key('k');
        await key('k');
        expect(view.text()).toContain('#3');
        axios.get.mockResolvedValueOnce(emptyQueue());
        await view.get('footer select').setValue('1');
        await flushPromises();
        expect(button(view, 'Back to dashboard')).toBeUndefined();
        expect(axios.get.mock.lastCall[1].params).toMatchObject(
            component === AdminQueue ? { photo_id: 1 } : { id: 1, status: 'pending' }
        );
        window.confirm.mockReturnValueOnce(false);
        await button(view, 'Discard unavailable draft').trigger('click');
        expect(view.find('footer select').exists()).toBe(true);
        await button(view, 'Discard unavailable draft').trigger('click');
        expect(view.find('footer select').exists()).toBe(false);
    });

    it('compares a conflicting draft against the latest saved tags', async () => {
        const view = await queue(component);
        await edit(view, 8);
        const updated = photo(1, 'server');
        updated.new_tags[0].quantity = 9;
        axios.get.mockResolvedValueOnce(response(1, 42, [updated]));
        if (component === AdminQueue) await useAdminQueueStore().fetchPhotos();
        else await useTeamPhotosStore().refresh(7);
        expect(view.text()).toMatch(/Your draft.*8 ×.*Latest saved tags.*9 ×/s);
        expect(button(view, 'Save & approve').element.disabled).toBe(true);
        await button(view, 'Discard draft').trigger('click');
        expect(quantity(view)).toBe(9);
    });

    it('can keep a draft, check it again on a newer change and explicitly save against the reviewed revision', async () => {
        const view = await queue(component);
        await edit(view, 8);
        const refresh = async (revision) => {
            const row = photo(1, revision);
            row.new_tags[0].quantity = 9;
            axios.get.mockResolvedValueOnce(response(1, 42, [row]));
            if (component === AdminQueue) await useAdminQueueStore().fetchPhotos();
            else await useTeamPhotosStore().refresh(7);
        };
        await refresh('second');
        window.confirm.mockReturnValueOnce(false);
        await button(view, 'Keep my draft').trigger('click');
        expect(button(view, 'Save & approve').element.disabled).toBe(true);
        await button(view, 'Keep my draft').trigger('click');
        expect(quantity(view)).toBe(8);
        await edit(view, 2);
        expect(button(view, 'Discard draft')).toBeTruthy();
        await refresh('third');
        await key('e');
        expect(axios.post).not.toHaveBeenCalled();
        expect(axios.patch).not.toHaveBeenCalled();
        await button(view, 'Keep my draft').trigger('click');
        const request = component === AdminQueue ? axios.post : axios.patch;
        expect(request).not.toHaveBeenCalled();
        await key('e');
        expect(request.mock.calls[0][1]).toMatchObject({ revision: 'third', tags: [{ quantity: 2 }] });
    });

    it('counts completed individual actions and ignores rejected writes', async () => {
        const view = await queue(component);
        await key('k');
        await key('j');
        await edit(view, 4);
        const request = component === AdminQueue ? axios.post : axios.patch;
        request.mockRejectedValueOnce({ response: { status: 422 } });
        await key('e');
        expect(view.get('footer').text()).toMatch(/Approved 0.*Edited 0.*Skipped 1/s);
        await key('e');
        expect(view.get('footer').text()).toMatch(/Approved 1.*Edited 1.*Skipped 1/s);
    });
});

it('drops user and approval data on losing admin access, including late responses', async () => {
    const users = useAdminUsersStore();
    const approvals = useAdminApprovalsStore();
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const loading = users.fetchUsers();
    approvals.run = { user_id: 2 };
    users.stats.total_users = 123;
    useAdminQueueStore().clear('forbidden');
    pending.resolve({ data: { success: true, users: { data: [{ id: 7 }] } } });
    await loading;
    expect(approvals.run).toBeNull();
    expect(users.stats.total_users).toBe(0);
    expect(users.users.data).toEqual([]);
});

it('localizes admin, user and school toasts with the current locale and preserves server messages', async () => {
    const queueStore = useAdminQueueStore();
    const users = useAdminUsersStore();
    const team = useTeamPhotosStore();
    const { global } = i18n;
    const previous = global.locale.value;
    global.setLocaleMessage('fr', {
        'Photo approved': 'Photo approuvée',
        '{count} photos approved, {remaining} still pending': '{count} photos approuvées, {remaining} en attente',
        'Failed to save edits': 'Échec de la sauvegarde',
    });
    try {
        global.locale.value = 'fr';
        await queueStore.approvePhoto(1, 'original');
        expect(toast.success).toHaveBeenCalledWith('Photo approuvée');
        axios.post.mockResolvedValueOnce({ data: { approved_count: 7, remaining: 2 } });
        await users.approveAllForUser(3);
        expect(toast.success).toHaveBeenCalledWith('7 photos approuvées, 2 en attente');
        await team.fetchPhotos(7);
        axios.patch.mockRejectedValueOnce(new Error());
        await team.updateTagsAndApprove(7, 1, [], 'revision');
        expect(toast.error).toHaveBeenCalledWith('Échec de la sauvegarde');
        axios.patch.mockRejectedValueOnce({ response: { data: { message: 'Server error' } } });
        await team.updateTagsAndApprove(7, 1, [], 'revision');
        expect(toast.error).toHaveBeenLastCalledWith('Server error');
    } finally {
        global.locale.value = previous;
        global.setLocaleMessage('fr', {});
    }
});

it.each(['save', 'remove'])(
    'returns to the filtered admin page after draft %s without losing the run',
    async (action) => {
        useRoute.mockReturnValue({ name: 'AdminQueue', query: { country_id: '1', user_id: '45' } });
        const view = await queue();
        const store = useAdminQueueStore();
        await edit(view, 8);
        await jumpPage(view, 2);
        await flushPromises();
        const run = { user_id: 45, state: 'paused' };
        useAdminApprovalsStore().run = run;
        store.filterForm.date_from = '2025-01-01';
        const target = response(1, 42, [photo(1)]);
        axios.get.mockResolvedValueOnce(target);
        await view.get('footer select').setValue('1');
        await flushPromises();
        expect(store.approvalRun).toEqual(run);
        expect(axios.get.mock.lastCall[1].params).toMatchObject({ photo_id: 1, country_id: 1, user_id: 45, page: 1 });
        expect(quantity(view)).toBe(8);
        if (action === 'save') await key('e');
        else await button(view, 'Clear photo filter').trigger('click');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toEqual({ country_id: 1, user_id: 45, page: 2, per_page: 20 });
        expect(store.filterForm.date_from).toBe('2025-01-01');
        expect(store.photos.current_page).toBe(2);
        expect(replaceRoute).not.toHaveBeenCalled();
        expect(button(view, 'Clear photo filter')).toBeUndefined();
    }
);
