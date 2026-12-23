import { defineStore } from 'pinia';

const endpoint = '/api/admin/tags';

export const useAdminTagsStore = defineStore('adminTags', {
    state: () => ({
        rows: [],
        catalogue: [],
        completed: [],
        history: [],
        active: null,
        apply_enabled: false,
    }),
    actions: {
        async refresh() {
            const { data } = await axios.get(endpoint);
            this.$patch(data);
        },
        async inspect(sourceId, move) {
            const { data } = await axios.post(endpoint + '/preview', { source_id: sourceId, move });
            return data;
        },
        async samples(sourceId, page, move) {
            const { data } = await axios.get(endpoint + '/samples', { params: { source_id: sourceId, page, move } });
            return data;
        },
        async confirm(preview) {
            const { data } = await axios.post(endpoint + '/migrations', { preview });
            return data;
        },
        async status(id) {
            const { data } = await axios.get(endpoint + '/migrations/' + id);
            return data;
        },
        async recover(id) {
            const { data } = await axios.post(endpoint + '/migrations/' + id + '/recover');
            return data;
        },
    },
});
