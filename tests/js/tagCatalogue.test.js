import { it, expect, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useTagsStore } from '@stores/tags/index.js';
import { groupMatches, useTagSearch } from '@/composables/tagging/useTagSearch';

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key) => key }) }));

it('indexes a typed object separately per category and invalidates search on catalogue refresh', () => {
    setActivePinia(createPinia());
    const store = useTagsStore();
    const options = useTagSearch(store);
    const categories = [
        { id: 1, key: 'food' },
        { id: 2, key: 'drinks' },
    ];
    const catalogue = {
        categories,
        objects: [{ id: 3, key: 'cup', categories }],
        brands: [],
        materials: [],
        types: [{ id: 4, key: 'paper' }],
        category_objects: categories.map(({ id }) => ({ id: id + 5, category_id: id, litter_object_id: 3 })),
        category_object_types: [6, 7].map((id) => ({ category_litter_object_id: id, litter_object_type_id: 4 })),
    };
    store.initAllTags(catalogue);
    const types = () => options.value.filter((o) => o.type === 'type');
    expect(types().map((o) => [o.cloId, o.categoryKey, o.label])).toEqual([
        [6, 'food', 'Paper'],
        [7, 'drinks', 'Paper'],
    ]);
    expect(store.getCloId(2, 3)).toBe(7);
    expect(store.getTypesForClo(7)).toEqual(catalogue.types);
    store.initAllTags({
        ...catalogue,
        types: [{ id: 4, key: 'plastic' }],
        category_object_types: catalogue.category_object_types.slice(0, 1),
    });
    expect(store.getTypesForClo(7)).toEqual([]);
    expect(types()).toHaveLength(1);
    expect(types()[0].label).toBe('Plastic');
});

it('rejects incomplete responses without caching a partial catalogue', async () => {
    setActivePinia(createPinia());
    const store = useTagsStore();
    const get = vi.fn().mockResolvedValueOnce({ data: { objects: [{ id: 1, key: 'cup' }] } });
    vi.stubGlobal('axios', { get });
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    try {
        expect(await store.GET_ALL_TAGS()).toBe(false);
        expect(store.objects).toEqual([]);
        expect(store.categories).toEqual([]);
    } finally {
        error.mockRestore();
        vi.unstubAllGlobals();
    }
});

it('ranks prefix and word matches before substrings and limits each group independently', () => {
    const options = ['saucepancake', 'green_pan', 'pan', 'pancake'].map((key) => ({ key, type: 'object' }));
    options.push({ key: 'pan', type: 'brand' });
    expect(groupMatches(options, 'PAN', 3).map((group) => group.tags.map((tag) => tag.key))).toEqual([
        ['pan', 'pancake', 'green_pan'],
        ['pan'],
    ]);
    expect(groupMatches(options, 'green pan')[0].tags[0].key).toBe('green_pan');
    expect(groupMatches(options, '  ')).toEqual([]);
});

it('filters unknown, redundant and duplicate type shortcuts and excludes category-only matches for uploads', () => {
    setActivePinia(createPinia());
    const store = useTagsStore();
    const categories = [
        { id: 1, key: 'alcohol' },
        { id: 2, key: 'drinks' },
    ];
    const types = ['unknown', 'glass', 'green', 'paper'].map((key, id) => ({ key, id: id + 1 }));
    store.initAllTags({
        categories,
        types,
        brands: [],
        materials: [],
        objects: [
            { id: 1, key: 'glass_bottle', categories },
            { id: 2, key: 'green_glass_bottle' },
        ],
        category_objects: categories.map(({ id }) => ({ id, category_id: id, litter_object_id: 1 })),
        category_object_types: categories.flatMap((category) =>
            types.map((type) => ({
                category_litter_object_id: category.id,
                litter_object_type_id: type.id,
            }))
        ),
    });
    const suggestions = useTagSearch(store, { upload: true }).value;
    expect(suggestions.filter((o) => o.type === 'type').map((o) => o.key)).toEqual(['paper']);
    expect(groupMatches(suggestions, 'alcohol')).toEqual([]);
    expect(groupMatches(suggestions, 'unknown')).toEqual([]);
    expect(groupMatches(suggestions, 'paper glass bottle')[0].tags[0]).toMatchObject({ cloId: 1, typeId: 4 });
    expect(groupMatches(useTagSearch(store).value, 'alcohol')).not.toEqual([]);
});
