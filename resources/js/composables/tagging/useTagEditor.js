import { tagType, useTagEdits } from './useTagEdits';
import { useTagSearch } from './useTagSearch';

export function useTagEditor(
    activeTags,
    store,
    { canEdit, incrementDuplicates = false, pickedUp = (kind) => (kind === 'object' ? true : null), onSelected }
) {
    let nextId = 0;
    function append(kind, fields, matches) {
        if (!canEdit()) return;
        const tags = activeTags.value;
        const existing = incrementDuplicates && tags.find(matches);
        if (existing) {
            if (existing.quantity < 100) existing.quantity++;
            return;
        }
        tags.push({
            id: 'new-' + ++nextId,
            quantity: 1,
            pickedUp: pickedUp(kind),
            brands: [],
            materials: [],
            customTags: [],
            ...fields,
        });
    }

    function handleTagSelection(selected) {
        if (!selected?.raw || !canEdit()) return;
        const { type, raw, cloId } = selected;
        if (type === 'object' || type === 'type') {
            // Older recent tags stored a type key instead of its ID.
            const typeId =
                selected.typeId ??
                (selected.preselectedType
                    ? store.getTypesForClo(cloId).find((t) => t.key === selected.preselectedType)?.id
                    : null);
            append(
                'object',
                {
                    object: type === 'type' ? raw.object : raw,
                    cloId: cloId ?? null,
                    categoryId: selected.categoryId ?? raw.category?.id ?? null,
                    categoryKey: selected.categoryKey ?? raw.category?.key ?? null,
                    ...tagType(store.types, typeId),
                },
                (tag) => cloId && tag.cloId === cloId && (tag.typeId ?? null) === (typeId ?? null)
            );
        } else if (type === 'brand' || type === 'material') {
            append(type, { [type]: raw, type: type + '-only' }, (tag) => tag[type]?.id === raw.id);
        } else return;
        onSelected?.(selected);
    }

    function handleCustomTag({ key }) {
        append('custom', { custom: true, key }, (tag) => tag.custom && tag.key === key);
    }

    function removeTag(id) {
        const index = activeTags.value.findIndex((tag) => tag.id === id);
        if (index >= 0) activeTags.value.splice(index, 1);
    }
    return {
        activeTags,
        searchableTags: useTagSearch(store),
        handleTagSelection,
        handleCustomTag,
        removeTag,
        ...useTagEdits(activeTags, store),
    };
}
