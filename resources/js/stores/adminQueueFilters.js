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

export function describeFilters(f, { country, state }, t) {
    const chips = [];
    if (f.country_id) chips.push({ key: 'country_id', label: country?.country || t('Country') + ' #' + f.country_id });
    if (f.state_id) chips.push({ key: 'state_id', label: state?.state || t('State') + ' #' + f.state_id });
    if (f.missing_location)
        chips.push({
            key: 'missing_location',
            label: f.missing_location === 'country' ? t('Unknown country') : t('Unknown state'),
        });
    if (f.user_id) chips.push({ key: 'user_id', label: t('User') + ' #' + f.user_id });
    if (f.photo_id) chips.push({ key: 'photo_id', label: t('Photo') + ' #' + f.photo_id });
    if (f.date_from) chips.push({ key: 'date_from', label: t('From') + ' ' + f.date_from });
    if (f.date_to) chips.push({ key: 'date_to', label: t('To') + ' ' + f.date_to });
    return chips;
}
