import { defineStore } from 'pinia';
import { catalogueRevisionKey, useTagsStore } from './tags';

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
            const latest = data.history.find((run) => run.state === 'succeeded');
            if (!data.apply_enabled || !latest) return;
            try {
                if (localStorage.getItem(catalogueRevisionKey) === latest.id) return;
                localStorage.setItem(catalogueRevisionKey, latest.id);
            } catch {
                // The current tab can still refresh when storage is disabled.
            }
            await useTagsStore().refreshIfLoaded();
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
