// Mirror XpScore.php. Upload credit is separate from the tag preview.
const BRAND = 3;
const MATERIAL = 2;
const CUSTOM = 1;
const PICKUP = 5;
const SPECIAL_OBJECT_XP = { dumping_small: 10, dumping_medium: 25, dumping_large: 50, bags_litter: 10 };

function objectXp(tag) {
    const key = tag.object?.key;
    // Both typed dumping observations and legacy keys use the same rates.
    const scoreKey = key === 'dumping' && tag.typeKey ? `dumping_${tag.typeKey}` : key;
    return Object.hasOwn(SPECIAL_OBJECT_XP, scoreKey) ? SPECIAL_OBJECT_XP[scoreKey] : 1;
}

function scoreTag(tag) {
    const qty = tag.quantity ?? 1;
    let quantity = qty;
    let kind = 'object';
    let unit = objectXp(tag);

    if (tag.type === 'brand-only') {
        kind = 'brand';
        quantity = tag.brand?.quantity ?? qty;
        unit = BRAND;
    } else if (tag.type === 'material-only') {
        kind = 'material';
        unit = MATERIAL;
    } else if (tag.custom) {
        kind = 'custom';
        unit = CUSTOM;
    }

    const primary = quantity * unit;
    const brands = (tag.brands ?? []).reduce((sum, brand) => sum + (brand.quantity ?? 1) * BRAND, 0);
    const materials = (tag.materials?.length ?? 0) * qty * MATERIAL;
    const custom = (tag.customTags?.length ?? 0) * qty * CUSTOM;
    const pickup = kind === 'object' && tag.pickedUp ? qty * PICKUP : 0;
    const total = primary + brands + materials + custom + pickup;

    return { kind, quantity, unit, primary, brands, materials, custom, pickup, total };
}

export function calculateTagXp(tag) {
    return scoreTag(tag).total;
}

export function calculateTotalXp(tags) {
    return tags.reduce((sum, tag) => sum + calculateTagXp(tag), 0);
}

export function getTagBreakdownParts(tag) {
    const { kind, quantity, unit, primary, brands, materials, custom, pickup } = scoreTag(tag);
    const parts = [`×${quantity}`];
    if (kind !== 'object') parts.push(`${kind} (+${primary})`);
    else if (unit > 1) parts[0] += ` @ +${unit}`;

    if (brands) parts.push(`${tag.brands.length} brand${tag.brands.length > 1 ? 's' : ''} (+${brands})`);
    if (materials) parts.push(`${tag.materials.length} material${tag.materials.length > 1 ? 's' : ''} (+${materials})`);
    if (custom) parts.push(`${tag.customTags.length} ${tag.custom ? 'more ' : ''}custom (+${custom})`);
    if (pickup) parts.push(`picked up (+${pickup})`);
    return parts;
}

// One line per primary observation, then totals for its details across the photo.
export function getHeaderBreakdown(tags) {
    const lines = [];
    let materials = 0,
        brands = 0,
        custom = 0,
        pickup = 0;
    let materialCount = 0,
        brandCount = 0,
        customCount = 0,
        pickedCount = 0;

    for (const tag of tags) {
        const score = scoreTag(tag);
        const name = tag.custom
            ? `"${tag.key}"`
            : (tag[score.kind]?.key ?? '').replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
        lines.push({ label: `${name} (×${score.quantity})`, xp: score.primary });

        materials += score.materials;
        brands += score.brands;
        custom += score.custom;
        pickup += score.pickup;
        materialCount += tag.materials?.length ?? 0;
        brandCount += tag.brands?.length ?? 0;
        customCount += tag.customTags?.length ?? 0;
        if (score.pickup) pickedCount += score.quantity;
    }

    if (materials) lines.push({ label: `Materials (${materialCount})`, xp: materials });
    if (brands) lines.push({ label: `Brands (${brandCount})`, xp: brands });
    if (custom) lines.push({ label: `Custom tags (${customCount})`, xp: custom });
    if (pickup) lines.push({ label: `Picked up (${pickedCount} object${pickedCount > 1 ? 's' : ''})`, xp: pickup });
    return lines;
}

export function getToastSummary(tags) {
    const parts = [];
    parts.push(`${tags.length} tag${tags.length !== 1 ? 's' : ''}`);

    const pickedUpCount = tags.filter((t) => t.object && t.pickedUp).length;
    if (pickedUpCount > 0) {
        parts.push(`${pickedUpCount} picked up`);
    }

    let totalMaterials = 0;
    let totalBrands = 0;
    tags.forEach((t) => {
        totalMaterials += t.materials?.length || 0;
        if (t.type === 'material-only') totalMaterials++;
        totalBrands += t.brands?.length || 0;
        if (t.type === 'brand-only') totalBrands++;
    });

    if (totalMaterials > 0) parts.push(`${totalMaterials} material${totalMaterials > 1 ? 's' : ''}`);
    if (totalBrands > 0) parts.push(`${totalBrands} brand${totalBrands > 1 ? 's' : ''}`);

    return parts.join(' \u00B7 ');
}
