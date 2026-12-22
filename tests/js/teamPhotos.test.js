// @vitest-environment jsdom
import {
    toast,
    photo,
    response,
    emptyQueue,
    button,
    list,
    quantity,
    edit,
    key,
    queue,
    mockDialogs,
} from './reviewFixtures';
import { describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import TeamPhotoEdit from '@/views/Teams/TeamPhotoEdit.vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';

describe('team photo details', () => {
    mockDialogs();
    const details = (row, props = {}) =>
        mount(TeamPhotoEdit, {
            attachTo: document.body,
            props: { photo: row, teamId: 7, canManageSchool: true, ...props },
        });

    it('keeps photos read-only without the school review capability', () => {
        const view = details(photo(8), { canManageSchool: false });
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
        useTeamPhotosStore().teamId = 7;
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
        team_id: 7,
        photo_ids: [1],
        revision: 'saved',
    });
});

it.each(['r', 'd'])('refreshes a stale facilitator photo after pressing %s', async (shortcut) => {
    if (shortcut === 'r')
        axios.get.mockResolvedValueOnce(
            response(1, 42, [{ ...photo(1), is_public: true, team_approved_at: '2026-01-01' }])
        );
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
    axios.get.mockResolvedValueOnce(
        response(1, 42, [{ ...photo(1), is_public: true, team_approved_at: '2026-01-01' }])
    );
    await button(view, 'All').trigger('click');
    await flushPromises();
    axios.post.mockResolvedValueOnce({ data: { success: true, revoked_count: 1 } });
    axios.get.mockResolvedValueOnce(response(1, 42, [photo(1, 'revoked')]));
    await button(view, 'Revoke').trigger('click');
    await flushPromises();
    expect(view.get('footer').text()).toContain('Revoked 1');
    expect(view.get('footer').text()).not.toContain('Reset');
    expect(list(view).props('tags')).toHaveLength(1);
    await edit(view, 8);
    await button(view, 'Save & approve').trigger('click');
    await flushPromises();
    expect(axios.patch.mock.calls[0][1]).toMatchObject({ revision: 'revoked', tags: [{ quantity: 8 }] });
});

describe('team photo refreshes', () => {
    it('ignores a finished approval after the reviewer switches team', async () => {
        const store = useTeamPhotosStore();
        await store.fetchPhotos(7);
        let finish;
        axios.post.mockReturnValueOnce(new Promise((resolve) => (finish = resolve)));
        const approval = store.approvePhotos(7, [1], 'original');
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(99)]));
        await store.fetchPhotos(8);
        finish({ data: { success: true, approved_count: 1 } });
        await approval;
        expect(store.photos.data.map(({ id }) => id)).toEqual([99]);
        expect(axios.get).toHaveBeenCalledTimes(2);
    });

    it('keeps the active editor while a refresh is pending, but locks review actions', async () => {
        const view = await queue(FacilitatorQueue);
        const input = view.get('#queue-search');
        input.element.focus();
        const pending = Promise.withResolvers();
        axios.get.mockReturnValueOnce(pending.promise);
        const refresh = useTeamPhotosStore().refresh(7);
        await nextTick();
        expect(view.get('#queue-search').element).toBe(input.element);
        expect(document.activeElement).toBe(input.element);
        expect(view.get('.team-bar button.bg-green-600').element.disabled).toBe(true);
        await input.setValue('pl');
        pending.resolve(response(1, 42, [photo(3), photo(1)]));
        await refresh;
        await flushPromises();
        expect(document.activeElement).toBe(input.element);
        expect(input.element.value).toBe('pl');
        expect(view.get('.team-bar button.bg-green-600').element.disabled).toBe(false);
    });

    it('suppresses shortcuts after a failed live refresh interrupts typing until the reviewer resumes', async () => {
        const view = await queue(FacilitatorQueue);
        const store = useTeamPhotosStore();
        view.get('#queue-search').element.focus();
        vi.spyOn(console, 'error').mockImplementation(() => {});
        axios.get.mockRejectedValueOnce(new Error('offline'));
        await store.refresh(7);
        await flushPromises();
        expect(view.find('#queue-search').exists()).toBe(false);
        await store.refresh(7);
        await flushPromises();
        expect(view.get('.team-bar button.bg-green-600').element.disabled).toBe(false);
        await key('a');
        await key('s');
        expect(axios.post).not.toHaveBeenCalled();
        await key('Escape');
        await key('a');
        expect(axios.post.mock.calls[0][1].photo_ids).toEqual([1]);
    });

    it('requires a choice before reviewing a replacement when the selected photo disappears', async () => {
        const view = await queue(FacilitatorQueue);
        const store = useTeamPhotosStore();
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(2)]));
        await store.refresh(7);
        await key('a');
        expect(axios.post).not.toHaveBeenCalled();
        await button(view, 'Continue review').trigger('click');
        await flushPromises();
        await key('a');
        expect(axios.post.mock.calls[0][1].photo_ids).toEqual([2]);
    });

    it('keeps the applied filters and page when refreshing', async () => {
        const store = useTeamPhotosStore();
        await store.fetchPhotos(7, 2, { date_from: '2026-01-01', member_id: 3 });
        await store.refresh(7);
        expect(axios.get.mock.lastCall[1].params).toMatchObject({
            team_id: 7,
            page: 2,
            date_from: '2026-01-01',
            member_id: 3,
        });
    });
});

it('drops stale team data and ignores a late member list and save on team switch', async () => {
    const store = useTeamPhotosStore();
    await store.fetchPhotos(7);
    expect(store.canManageSchool).toBe(true);
    const members = Promise.withResolvers();
    const save = Promise.withResolvers();
    axios.get.mockReturnValueOnce(members.promise);
    const oldList = store.fetchMemberStats(7);
    axios.patch.mockReturnValueOnce(save.promise);
    const oldSave = store.updateTagsAndApprove(7, 1, [], 'original');
    axios.get.mockResolvedValueOnce({ data: { ...emptyQueue().data, can_manage_school: false } });
    const load = store.fetchPhotos(8);
    expect(store.photos.data).toEqual([]);
    expect(store.canManageSchool).toBe(false);
    await load;
    store.memberStats = [{ id: 8 }];
    members.resolve({ data: { success: true, members: [{ id: 7 }] } });
    save.resolve({ data: { success: true, photo: photo(1) } });
    await Promise.all([oldList, oldSave]);
    expect(store.memberStats).toEqual([{ id: 8 }]);
    expect(axios.post).not.toHaveBeenCalled();
    expect(store.canManageSchool).toBe(false);
});

it('only offers relevant school actions for published photos and edits without reapproval', async () => {
    const published = { ...photo(1), is_public: true, team_approved_at: '2026-01-01' };
    axios.get.mockResolvedValueOnce(response(1, 42, [published]));
    const view = await queue(FacilitatorQueue);
    expect(button(view, 'Approve photo')).toBeUndefined();
    expect(button(view, 'Revoke')).toBeDefined();
    await key('a');
    await edit(view);
    await key('r');
    await button(view, 'Save changes').trigger('click');
    await flushPromises();
    expect(view.get('footer').text()).toContain('Edited 1');
    expect(view.get('footer').text()).toContain('Approved 0');
    expect(axios.patch).toHaveBeenCalledOnce();
    expect(axios.post).not.toHaveBeenCalled();
});

it('prevents review by a school member without the server capability', async () => {
    axios.get.mockResolvedValueOnce({ data: { ...response().data, can_manage_school: false } });
    const view = await queue(FacilitatorQueue);
    expect(view.text()).toContain('School review access required.');
    for (const action of ['a', 'd', 'r', 'e']) await key(action);
    expect(axios.post).not.toHaveBeenCalled();
    expect(axios.delete).not.toHaveBeenCalled();
    expect(axios.patch).not.toHaveBeenCalled();
});

it.each(['status', 'date from', 'date to', 'remove', 'save'])(
    'preserves school filters on draft jump and releases the ID on %s',
    async (action) => {
        const view = await queue(FacilitatorQueue);
        const dates = () => view.findAll('input[type=date]');
        await dates()[1].setValue('2026-03-31');
        await flushPromises();
        await edit(view, 8);
        await button(view, 'Next Page').trigger('click');
        await flushPromises();
        axios.get.mockResolvedValueOnce(response(1, 42, [photo(1)]));
        await view.get('footer select').setValue('1');
        await flushPromises();
        expect(axios.get.mock.lastCall[1].params).toMatchObject({ id: 1, status: 'pending', date_to: '2026-03-31' });
        expect(quantity(view)).toBe(8);
        if (action === 'status') await button(view, 'All').trigger('click');
        if (action === 'date from') await dates()[0].setValue('2026-01-01');
        if (action === 'date to') await dates()[1].setValue('2026-05-01');
        if (action === 'remove') await button(view, 'Clear photo filter').trigger('click');
        if (action === 'save') await key('e');
        await flushPromises();
        const params = axios.get.mock.lastCall[1].params;
        expect(params).not.toHaveProperty('id');
        expect(params.status).toBe(action === 'status' ? 'all' : 'pending');
        expect(params.date_to).toBe(action === 'date to' ? '2026-05-01' : '2026-03-31');
        expect(params.page).toBe(['save', 'remove'].includes(action) ? 2 : 1);
        expect(button(view, 'Clear photo filter')).toBeUndefined();
    }
);
