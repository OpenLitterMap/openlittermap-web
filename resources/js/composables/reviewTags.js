import { tagType } from './useTagEdits.js';

const positive = (value) => Number.isSafeInteger(value) && value > 0;
const validKey = (key) => typeof key === 'string' && key.trim() && key.length <= 255;

export function hydrateReviewTags(photo, { getCloId, types = [] } = {}) {
    return (photo.new_tags ?? []).map((row) => {
        const tag = {
            id: `existing-${row.id}`,
            quantity: row.quantity,
            pickedUp: row.picked_up == null ? null : [true, 1, '1'].includes(row.picked_up),
            cloId: row.category_litter_object_id ?? null,
            categoryId: row.category?.id ?? null,
            categoryKey: row.category?.key ?? null,
            ...tagType(types, row.litter_object_type_id),
            brands: [],
            materials: [],
            customTags: [],
        };
        if (row.picked_up != null && ![true, false, 1, 0, '1', '0'].includes(row.picked_up)) tag.unresolved = true;
        for (const extra of row.extra_tags ?? []) {
            if (!extra.tag?.key || !extra.tag.id) {
                tag.unresolved = true;
            } else if (extra.type === 'brand') {
                tag.brands.push({ ...extra.tag, quantity: extra.quantity ?? 1 });
            } else if (extra.type === 'material') {
                tag.materials.push(extra.tag);
            } else if (extra.type === 'custom_tag') {
                tag.customTags.push(extra.tag.key);
            } else {
                tag.unresolved = true;
            }
        }

        // On objectless rows the writer inserts the primary detail first.
        // Both photo endpoints return extras in insertion order.
        const primary = row.extra_tags?.[0]?.type;
        if (row.object) {
            tag.object = row.object;
            if (!tag.cloId && tag.categoryId) tag.cloId = getCloId?.(tag.categoryId, row.object.id);
        } else if (tag.cloId || tag.typeId || tag.categoryId) {
            tag.unresolved = true;
        } else if (primary === 'custom_tag' && tag.customTags.length) {
            tag.custom = true;
            tag.key = tag.customTags.shift();
            tag.customTags = tag.customTags.filter((key) => key !== tag.key);
        } else if (primary === 'material' && tag.materials.length) {
            tag.type = 'material-only';
            tag.material = tag.materials.shift();
        } else if (primary === 'brand' && tag.brands.length) {
            tag.type = 'brand-only';
            tag.brand = tag.brands.shift();
            // The primary brand normally follows the card quantity.
            if (tag.brand.quantity === tag.quantity) delete tag.brand.quantity;
        } else {
            tag.unresolved = true;
        }
        return tag;
    });
}

export function buildReviewPayload(tags) {
    if (!tags.length) throw new Error('Add a tag or discard your edits.');
    return tags.map((tag) => {
        const row = {
            quantity: tag.quantity,
            picked_up: tag.pickedUp,
            materials: (tag.materials ?? []).map((m) => m.id),
            brands: (tag.brands ?? []).map((b) => ({ id: b.id, quantity: b.quantity ?? 1 })),
            custom_tags: tag.customTags ?? [],
        };
        if (
            tag.unresolved ||
            !positive(row.quantity) ||
            ![true, false, null].includes(row.picked_up) ||
            !row.materials.every(positive) ||
            !row.custom_tags.every(validKey) ||
            !row.brands.every((b) => positive(b.id) && positive(b.quantity))
        ) {
            throw new Error('Correct or remove the invalid tag before saving.');
        }
        if (tag.object && positive(tag.cloId) && (tag.typeId == null || positive(tag.typeId))) {
            return { ...row, category_litter_object_id: tag.cloId, litter_object_type_id: tag.typeId ?? null };
        }
        if (tag.custom && validKey(tag.key)) return { ...row, custom: true, key: tag.key };
        if (tag.type === 'material-only' && positive(tag.material?.id)) {
            return { ...row, material_only: true, material: { id: tag.material.id, key: tag.material.key } };
        }
        if (tag.type === 'brand-only' && positive(tag.brand?.id) && positive(tag.brand.quantity ?? tag.quantity)) {
            const { id, key, quantity } = tag.brand;
            return { ...row, brand_only: true, brand: { id, key, quantity } };
        }
        throw new Error('Choose a valid observation before saving.');
    });
}

// Queue search results retain category and type identity even for identical display names.
export function reviewSearchOptions(store) {
    const options = [];
    function add(id, type, raw, extra = {}) {
        const key = type === 'type' ? raw.type.key : raw.key;
        options.push({ id, type, key, lowerKey: key.toLowerCase(), text: key, raw, ...extra });
    }

    for (const object of store.objects) {
        if (!object.categories?.length) {
            add(`obj-${object.id}`, 'object', object, { categoryId: null, categoryKey: null, cloId: null });
        }
        for (const category of object.categories ?? []) {
            add(`obj-${object.id}-cat-${category.id}`, 'object', object, {
                categoryId: category.id,
                categoryKey: category.key,
                cloId: store.getCloId(category.id, object.id),
            });
        }
    }

    const byId = (rows = []) => new Map(rows.map((row) => [row.id, row]));
    const types = byId(store.types);
    const categoryObjects = byId(store.categoryObjects);
    const objects = byId(store.objects);
    const categories = byId(store.categories);
    for (const row of store.categoryObjectTypes) {
        const type = types.get(row.litter_object_type_id);
        const clo = categoryObjects.get(row.category_litter_object_id);
        if (!type || !clo) continue;
        const object = objects.get(clo.litter_object_id);
        const category = categories.get(clo.category_id);
        if (!object || !category) continue;
        add(
            `type-${clo.id}-${type.id}`,
            'type',
            { type, object, category, clo },
            {
                cloId: clo.id,
                typeId: type.id,
                objectKey: object.key,
                categoryKey: category.key,
            }
        );
    }
    for (const brand of store.brands) add(`brand-${brand.id}`, 'brand', brand);
    for (const material of store.materials) add(`mat-${material.id}`, 'material', material);
    return options;
}
