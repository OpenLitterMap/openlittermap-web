// Rebuilt only when the corresponding catalogue changes.
export const byId = (rows) => new Map(rows.map((row) => [row.id, row]));

export function isUnresolvedTag(tag) {
    return tag.unresolved || (tag.object && !tag.cloId) || (tag.typeId != null && !tag.typeKey);
}

export function indexTypes(links, types) {
    const groups = new Map();
    for (const { category_litter_object_id: cloId, litter_object_type_id: typeId } of links) {
        const type = types.get(typeId);
        if (!type) continue;
        if (!groups.has(cloId)) groups.set(cloId, []);
        groups.get(cloId).push(type);
    }
    return groups;
}
