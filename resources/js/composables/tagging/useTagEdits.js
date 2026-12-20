// Keep the saved type ID and the key used for XP in sync.
export function tagType(types, typeId = null) {
    return { typeId, typeKey: typeId ? (types.find((type) => type.id === typeId)?.key ?? null) : null };
}

// Older observations can exceed 100. Let the reviewer lower those counts without losing the excess in one step.
export const quantityLimit = (current = 1) => Math.max(100, current);

export function useTagEdits(activeTags, tagsStore) {
    const find = (id) => activeTags.value.find((tag) => tag.id === id);

    function updateTagQuantity(id, quantity) {
        const tag = find(id);
        if (tag) tag.quantity = Math.max(1, Math.min(quantityLimit(tag.quantity), quantity));
    }

    function setPickedUp(id, value) {
        const tag = find(id);
        if (tag) tag.pickedUp = value;
    }

    function setTagType(id, typeId) {
        const tag = find(id);
        if (tag) Object.assign(tag, tagType(tagsStore.types, typeId));
    }

    function addTagDetail(id, { type, value }) {
        const tag = find(id);
        if (!tag) return;
        if (type === 'custom') {
            tag.customTags ??= [];
            if (tag.key !== value && !tag.customTags.includes(value)) tag.customTags.push(value);
        } else if (type === 'brand' || type === 'material') {
            const extras = (tag[type + 's'] ??= []);
            if (tag[type]?.id !== value.id && !extras.some((item) => item.id === value.id)) extras.push(value);
        }
    }

    function removeTagDetail(id, { type, value }) {
        const tag = find(id);
        if (!tag) return;
        if (type === 'custom') {
            tag.customTags = tag.customTags?.filter((key) => key !== value) ?? [];
        } else if (type === 'brand' || type === 'material') {
            const key = type + 's';
            tag[key] = tag[key]?.filter((item) => item.id !== value.id) ?? [];
        }
    }

    return { updateTagQuantity, setPickedUp, setTagType, addTagDetail, removeTagDetail };
}
