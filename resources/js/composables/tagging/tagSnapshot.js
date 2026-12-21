// Compare only persisted fields. A translated label or catalogue refresh is not an edit.
export function snapshot(tags) {
    return JSON.stringify(
        tags.map((tag) => [
            tag.cloId,
            tag.typeId,
            tag.quantity,
            tag.pickedUp,
            tag.custom && tag.key,
            tag.brand?.id,
            tag.brand?.quantity,
            tag.material?.id,
            tag.brands.map((item) => [item.id, item.quantity ?? 1]),
            tag.materials.map((item) => item.id),
            tag.customTags,
        ])
    );
}
