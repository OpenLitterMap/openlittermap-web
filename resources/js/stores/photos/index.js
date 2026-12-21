import { defineStore } from 'pinia';
import { readSelection, selectionQuery } from './selection';

export const usePhotosStore = defineStore('photos', {
    state: () => ({
        photos: [],
        pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
        currentFilters: readSelection({}).filters,
        stats: { totalPhotos: 0, totalTags: 0, taggedPercentage: 0 },
        leftToTag: null,
        totalUploads: null,
        loading: false,
        error: false,
        requestId: 0,
        gridReturn: null,
    }),
    getters: {
        currentPage: (state) => state.pagination.current_page,
        lastPage: (state) => state.pagination.last_page,
    },
    actions: {
        async load({ filters, page = 1, anchor = null, grid = false }) {
            const id = ++this.requestId;
            this.loading = true;
            this.error = false;
            const params = { ...selectionQuery(filters), page, per_page: filters.perPage };
            if (anchor) params.anchor = anchor;
            if (grid) params.include_stats = 1;
            try {
                const { data } = await axios.get('/api/v3/user/photos', { params });
                if (id !== this.requestId) return false;
                this.$patch((state) => {
                    state.currentFilters = { ...filters };
                    state.photos = data.photos;
                    state.pagination = data.pagination;
                    state.leftToTag = data.leftToTag;
                    state.totalUploads = data.totalUploads;
                    if (data.stats) state.stats = data.stats;
                });
                return true;
            } catch {
                if (id === this.requestId) this.error = true;
                return false;
            } finally {
                if (id === this.requestId) this.loading = false;
            }
        },
        clearData() {
            const id = this.requestId + 1;
            this.$reset();
            this.requestId = id;
        },
        async saveTags(photo, tags) {
            const method = photo.summary == null && !photo.new_tags?.length ? 'post' : 'put';
            const { data } = await axios[method]('/api/v3/tags', {
                photo_id: photo.id,
                tags,
                revision: photo.revision,
            });
            return data;
        },
        async deletePhoto(photo) {
            await axios.post('/api/profile/photos/delete', { photoid: photo.id, revision: photo.revision });
        },
    },
});
