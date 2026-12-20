import { defineStore } from 'pinia';

const endpoint = (userId) => `/api/admin/users/${userId}/photo-approvals`;

export const useAdminApprovalsStore = defineStore('adminApprovals', {
    state: () => ({ run: null }),
    actions: {
        async submit(userId, path, payload) {
            const { data } = await axios.post(`${endpoint(userId)}/${path}`, payload);
            return data;
        },
        async status(userId, runId) {
            const { data } = await axios.get(`${endpoint(userId)}/${runId}`);
            return data;
        },
    },
});
