import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { byId } from './catalogue';

export const formatKey = (key) => (key ?? '').replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

export function typeLabel(tag, t) {
    if (tag.typeId == null) return '';
    return tag.typeKey ? formatKey(tag.typeKey) : t('Unknown type') + ' #' + tag.typeId;
}

const brand = (item) => item && formatKey(item.key) + (item.quantity ? ' ×' + item.quantity : '');
export function describeTag(tag, t) {
    return [
        formatKey(tag.categoryKey),
        formatKey(tag.object?.key),
        typeLabel(tag, t),
        tag.key,
        brand(tag.brand),
        formatKey(tag.material?.key),
        ...tag.brands.map(brand),
        ...tag.materials.map((item) => formatKey(item.key)),
        ...tag.customTags,
    ]
        .filter(Boolean)
        .join(' · ');
}

export function useTagSearch(store, { upload = false } = {}) {
    const { t } = useI18n();
    const label = (key, prefix) => {
        if (!prefix) return formatKey(key);
        const path = 'litter.' + prefix + '.' + key;
        const translated = t(path);
        return translated === path ? formatKey(key) : translated;
    };
    return computed(() => {
        const options = [];
        function add(id, type, raw, prefix, fields = {}) {
            const key = type === 'type' ? raw.type.key : raw.key;
            const name = label(key, prefix);
            const categoryLabel = fields.categoryKey ? label(fields.categoryKey, 'categories') : '';
            const objectLabel = fields.objectKey ? label(fields.objectKey, fields.categoryKey) : '';
            const lowerKey = [
                key,
                name,
                !upload && fields.categoryKey,
                !upload && categoryLabel,
                objectLabel,
                fields.objectKey,
                objectLabel && key + '_' + fields.objectKey,
                objectLabel && name + ' ' + objectLabel,
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();
            options.push({ id, type, key, label: name, objectLabel, categoryLabel, lowerKey, raw, ...fields });
        }
        for (const object of store.objects) {
            if (!object.categories?.length) add('obj-' + object.id, 'object', object);
            for (const category of object.categories ?? []) {
                add(`obj-${object.id}-cat-${category.id}`, 'object', object, category.key, {
                    categoryId: category.id,
                    categoryKey: category.key,
                    cloId: store.getCloId(category.id, object.id),
                });
            }
        }
        const types = store.typesById ?? byId(store.types);
        const objects = store.objectsById ?? byId(store.objects);
        const categories = byId(store.categories);
        const links = byId(store.categoryObjects);
        // Upload suggestions represent a single shortcut. Review must expose each distinct category.
        const seen = new Set(upload ? store.objects.map((object) => object.key) : []);
        for (const row of store.categoryObjectTypes) {
            const type = types.get(row.litter_object_type_id);
            const clo = links.get(row.category_litter_object_id);
            if (!type || !clo) continue;
            const object = objects.get(clo.litter_object_id);
            const category = categories.get(clo.category_id);
            if (!object || !category) continue;
            if (upload) {
                const compound = type.key + '_' + object.key;
                if (type.key === 'unknown' || object.key.includes(type.key) || seen.has(compound)) continue;
                seen.add(compound);
            }
            add(`type-${clo.id}-${type.id}`, 'type', { type, object, category, clo }, null, {
                cloId: clo.id,
                typeId: type.id,
                categoryId: category.id,
                objectKey: object.key,
                categoryKey: category.key,
            });
        }
        for (const brand of store.brands) add('brand-' + brand.id, 'brand', brand, 'brands');
        for (const material of store.materials) add('mat-' + material.id, 'material', material, 'material');
        return options;
    });
}

/**
 * Score a match: lower = better.
 *  0 — key starts with query (e.g. "bot" → "bottle")
 *  1 — a word boundary starts with query (e.g. "bot" → "wine_bottle")
 *  2 — substring match anywhere
 */
const scoreMatch = (lowerKey, term, normalizedTerm) => {
    if (lowerKey.startsWith(term) || lowerKey.startsWith(normalizedTerm)) return 0;
    // Check word boundaries (after _ or space)
    const words = lowerKey.split(/[_ ]/);
    if (words.some((w) => w.startsWith(term) || w.startsWith(normalizedTerm))) return 1;
    return 2;
};

// Keep catalogue order within each score, and only retain enough results for each menu.
export function groupMatches(options, query, limit = 15) {
    const term = query.trim().toLowerCase();
    if (!term) return [];
    const normalized = term.replace(/\s+/g, '_');
    const groups = new Map();
    for (const tag of options) {
        const key = tag.lowerKey || tag.key.toLowerCase();
        if (!key.includes(term) && !key.includes(normalized)) continue;
        if (!groups.has(tag.type)) groups.set(tag.type, [[], [], []]);
        const bucket = groups.get(tag.type)[scoreMatch(key, term, normalized)];
        if (bucket.length < limit) bucket.push(tag);
    }
    return ['object', 'type', 'category', 'material', 'brand', 'customTag']
        .filter((type) => groups.has(type))
        .map((type) => ({ type, tags: groups.get(type).flat().slice(0, limit) }));
}
