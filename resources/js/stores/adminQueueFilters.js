export const emptyFilters = () => ({
    country_id: null,
    state_id: null,
    missing_location: null,
    user_id: null,
    photo_id: null,
    date_from: null,
    date_to: null,
});

export function filterQuery(filters) {
    return Object.fromEntries(
        Object.keys(emptyFilters())
            .filter((key) => filters[key] != null && filters[key] !== '')
            .map((key) => [key, String(filters[key])])
    );
}

// A repeated or invalid parameter must not turn a narrow link into a wider queue.
export function parseFilterQuery(query) {
    const filters = emptyFilters();
    for (const key of Object.keys(filters)) {
        if (!Object.hasOwn(query, key)) continue;
        const value = query[key];
        if (value == null || value === '') continue;
        if (typeof value !== 'string') return null;
        if (key.endsWith('_id')) {
            if (!/^[1-9]\d*$/.test(value) || !Number.isSafeInteger(Number(value))) return null;
            filters[key] = Number(value);
        } else if (key === 'missing_location') {
            if (!['country', 'state'].includes(value)) return null;
            filters[key] = value;
        } else {
            if (
                !/^\d{4}-\d{2}-\d{2}$/.test(value) ||
                !Number.isFinite(Date.parse(value)) ||
                new Date(value).toISOString().slice(0, 10) !== value
            )
                return null;
            filters[key] = value;
        }
    }
    if (filters.state_id && (!filters.country_id || filters.missing_location)) return null;
    if (filters.missing_location === 'country' && filters.country_id) return null;
    if (filters.missing_location === 'state' && !filters.country_id) return null;
    if (filters.date_from && filters.date_to && filters.date_from > filters.date_to) return null;
    return filters;
}
