// @vitest-environment jsdom
import { replaceRoute, toast, photo, button, list, quantity, edit, key } from './reviewFixtures';
import { describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { nextTick, reactive, ref } from 'vue';
import { calculateTotalXp, getHeaderBreakdown, getTagBreakdownParts } from '@/composables/tagging/xpCalculator';
import AddTags from '@/views/General/Tagging/v2/AddTags.vue';
import { usePhotosStore } from '@stores/photos/index.js';
import { useRoute } from 'vue-router';
import { useTagsStore } from '@stores/tags/index.js';
import { useUserStore } from '@stores/user/index.js';
import { buildReviewPayload, hydrateReviewTags } from '@/composables/tagging/tagSerializer';
import { useTagEdits } from '@/composables/tagging/useTagEdits';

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
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {});
    useRoute.mockReturnValueOnce({ query: { photo: '1' } });
    useUserStore().REFRESH_USER = vi.fn();
    usePhotosStore.mockReturnValue(
        reactive({
            load: vi.fn(async () => true),
            photos: [{ ...row, summary: row.new_tags.length ? {} : null }],
            saveTags: vi.fn(async () => ({ success: true })),
            currentFilters: { view: 'all', perPage: 25, pickedUp: 'all' },
            currentPage: 1,
            pagination: { current_page: 1, total: 1, per_page: 25 },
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

it('shows approved school photos read-only in the owner editor', async () => {
    const view = await uploadEditor({ ...photo(1), team_approved_at: '2026-12-19T12:00:00Z' });
    expect(replaceRoute).not.toHaveBeenCalledWith('/uploads');
    expect(view.text()).toContain('Only a school reviewer');
    expect(view.find('.save').exists()).toBe(false);
    expect(usePhotosStore().saveTags).not.toHaveBeenCalled();
});

it('adds a second object from the main search as a separate observation', async () => {
    const view = await uploadEditor({ ...photo(1), new_tags: [] });
    const search = view.getComponent({ name: 'UnifiedTagSearch' });
    search.vm.$emit('tag-selected', { type: 'object', cloId: 5, raw: { id: 1, key: 'cup' } });
    await nextTick();
    await view.get('.disclosure').trigger('click');
    expect(view.find('[placeholder="Add more objects..."]').exists()).toBe(false);
    expect(view.find('[placeholder="Add brand..."]').exists()).toBe(true);
    search.vm.$emit('tag-selected', { type: 'object', cloId: 8, raw: { id: 2, key: 'lid' } });
    await nextTick();
    await button(view, 'Confirm Tags').trigger('click');
    expect(usePhotosStore().saveTags).toHaveBeenCalledWith(
        expect.objectContaining({ id: 1 }),
        [5, 8].map((id) => expect.objectContaining({ category_litter_object_id: id, quantity: 1 }))
    );
    localStorage.removeItem('recentTags:42');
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
    await button(view, 'Save changes').trigger('click');
    expect(usePhotosStore().saveTags).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }), [
        {
            [type + '_only']: true,
            [type]: { id: 44, key: 'example' },
            quantity: 3,
            picked_up: null,
            brands: [{ id: 10, quantity: 7 }],
            materials: [12],
            custom_tags: ['stained'],
        },
    ]);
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
    expect(usePhotosStore().saveTags).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }), []);
});

it.each([
    [false, false, '+1 XP earned'],
    [true, false, 'XP will be awarded after teacher approval'],
    [false, true, 'No new tags were saved'],
    [true, true, 'No new tags were saved'],
])('reports tag credit for school=%s and duplicate=%s', async (school, duplicate, message) => {
    const view = await uploadEditor({ ...photo(1), new_tags: [], school_team: school });
    usePhotosStore().saveTags.mockResolvedValue({ success: true, already_tagged: duplicate });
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
    localStorage.removeItem('recentTags:42');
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
    localStorage.removeItem('recentTags:42');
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

it('offers one typed upload shortcut and only increments the matching category and type', async () => {
    const view = await uploadEditor({ ...photo(1), new_tags: [] });
    const search = view.getComponent({ name: 'UnifiedTagSearch' });
    const choices = search.props('tags').filter((option) => option.typeId === 4);
    expect(choices.map((option) => option.cloId)).toEqual([5]);
    // A previous choice in another category can still be selected from Recent.
    const recent = { ...choices[0], cloId: 6, categoryId: 3, categoryKey: 'drinks' };
    for (const item of [choices[0], recent, recent]) search.vm.$emit('tag-selected', item);
    await nextTick();
    expect(
        list(view)
            .props('tags')
            .map((tag) => [tag.cloId, tag.typeId, tag.quantity])
    ).toEqual([
        [5, 4, 1],
        [6, 4, 2],
    ]);
    localStorage.removeItem('recentTags:42');
});
