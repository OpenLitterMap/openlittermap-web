import axios from 'axios';

// points/requests.js
export const requests = {
    // Get points for a specific bounding box and zoom level
    async GET_POINTS({
        zoom,
        bbox,
        year = null,
        fromDate = null,
        toDate = null,
        username = null,
        tagFilter = null,
        page = 1,
        signal = null,
        revalidate = false,
    }) {
        const requestId = ++this.requestId;
        try {
            this.setLoading(true);
            this.setError(null);

            const params = {
                zoom: Math.round(zoom),
                'bbox[left]': bbox.left,
                'bbox[bottom]': bbox.bottom,
                'bbox[right]': bbox.right,
                'bbox[top]': bbox.top,
            };

            if (page > 1) params.page = page;
            if (year) params.year = year;
            if (fromDate) params.from = fromDate;
            if (toDate) params.to = toDate;
            if (username) params.username = username;

            // Apply tag filter
            if (tagFilter) {
                const filterMap = {
                    category: 'categories[0]',
                    object: 'litter_objects[0]',
                    brand: 'brands[0]',
                    material: 'materials[0]',
                    contributor: 'username',
                };
                const paramKey = filterMap[tagFilter.type];
                if (paramKey) {
                    params[paramKey] = tagFilter.id;
                }
            }

            const config = { params };
            if (signal) config.signal = signal;
            if (revalidate) config.headers = { 'Cache-Control': 'no-cache' };

            const response = await axios.get('/api/points', config);

            if (signal?.aborted) return null;
            if (requestId === this.requestId) this.setPointsGeojson(response.data);
            return response.data;
        } catch (error) {
            if (signal?.aborted || error.name === 'AbortError' || axios.isCancel(error)) return null;

            if (requestId === this.requestId) {
                this.setError(error.response?.data?.message || error.message);
                this.setPointsGeojson(null);
            }
            throw error;
        } finally {
            if (requestId === this.requestId) this.setLoading(false);
        }
    },

    // Set loading state (kept for compatibility but use setLoading instead)
    SET_LOADING(loading) {
        this.setLoading(loading);
    },

    // Clear error state
    CLEAR_ERROR() {
        this.setError(null);
    },

    // Clear all points data
    CLEAR_POINTS() {
        this.requestId++;
        this.setPointsGeojson(null);
        this.categoryData = {};
        this.setError(null);
        this.setLoading(false);
    },
};
