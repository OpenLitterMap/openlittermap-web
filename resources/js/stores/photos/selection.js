export const uploadViews = {
    all: 'All uploads',
    untagged: 'Not tagged yet',
    pending: 'Awaiting review',
    verified: 'Verified',
    tagged: 'Tagged',
};

const positive = (value) => typeof value === 'string' && /^[1-9]\d*$/.test(value) && Number.isSafeInteger(+value);
const text = (value) => (typeof value === 'string' ? value.trim() : '');

// Always derive a complete selection from this URL. A bare /tag starts a fresh backlog.
export function readSelection(query, editor = false) {
    const photo = positive(query.photo) ? +query.photo : null;
    const fallback = editor && !photo ? 'untagged' : 'all';
    return {
        photo,
        page: positive(query.page) ? +query.page : 1,
        filters: {
            view: typeof query.view === 'string' && Object.hasOwn(uploadViews, query.view) ? query.view : fallback,
            perPage: ['25', '50', '100'].includes(query.per_page) ? +query.per_page : 25,
            id: positive(query.id) ? query.id : '',
            idOperator: ['<', '>'].includes(query.id_operator) ? query.id_operator : '=',
            pickedUp: ['true', 'false'].includes(query.picked_up) ? query.picked_up : 'all',
            tag: text(query.tag),
            customTag: text(query.custom_tag),
            dateFrom: text(query.date_from),
            dateTo: text(query.date_to),
        },
    };
}

export function selectionQuery(filters, page = 1, photo = null) {
    const query = { view: filters.view };
    if (page > 1) query.page = String(page);
    if (photo) query.photo = String(photo);
    if (filters.perPage !== 25) query.per_page = String(filters.perPage);
    if (filters.id) {
        query.id = String(filters.id);
        if (filters.idOperator !== '=') query.id_operator = filters.idOperator;
    }
    if (filters.pickedUp !== 'all') query.picked_up = filters.pickedUp;
    if (filters.tag) query.tag = filters.tag;
    if (filters.customTag) query.custom_tag = filters.customTag;
    if (filters.dateFrom) query.date_from = filters.dateFrom;
    if (filters.dateTo) query.date_to = filters.dateTo;
    return query;
}

export function switchView(filters, view) {
    // The counter always opens the entire backlog, even from a tag or pickup search.
    if (view === 'untagged') return { ...readSelection({}).filters, perPage: filters.perPage, view };
    return { ...filters, view };
}

export function destination({ total, per_page }, position) {
    if (!total) return { page: 1, index: 0 };
    const offset = ((position % total) + total) % total;
    return { page: Math.floor(offset / per_page) + 1, index: offset % per_page };
}
