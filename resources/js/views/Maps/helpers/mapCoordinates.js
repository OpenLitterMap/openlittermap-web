// Match the limits used by the global map when restoring a URL.
function coordinate(value, limit) {
    if (typeof value === 'string' && value.trim() !== '') value = Number(value);
    return Number.isFinite(value) && Math.abs(value) <= limit ? value : null;
}

export function mapCoordinates(photo) {
    const lat = coordinate(photo?.lat, 85);
    const lon = coordinate(photo?.lon, 180);
    return lat === null || lon === null ? null : { lat, lon };
}

export function photoMapUrl(photo) {
    const coords = mapCoordinates(photo);
    if (!coords || !photo.id) return null;
    return '/global?' + new URLSearchParams({ ...coords, zoom: 17, photo: photo.id, load: true });
}

export function mapBounds(bounds) {
    return {
        left: bounds.getWest(),
        bottom: bounds.getSouth(),
        right: bounds.getEast(),
        top: bounds.getNorth(),
    };
}
