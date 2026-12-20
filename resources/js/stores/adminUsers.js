import i18n from '@/i18n.js';
import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';
import { useUserStore } from './user';

const toast = useToast();
const t = i18n.global.t;

// Bumped whenever admin access is lost: a response that started before then must not touch the store.
let generation = 0;

// Only the latest request for each list may touch the store.
let usersRequest = 0;
const emptyPage = () => ({ data: [], current_page: 1, last_page: 1, total: 0 });

export const useAdminUsersStore = defineStore('adminUsers', {
    state: () => ({
        users: emptyPage(),
        usersLoading: false,
        usersError: false,
        stats: {
            total_pending: 0,
            queue_total: 0,
            total_users: 0,
            users_today: 0,
            flagged_usernames: 0,
            users_last_7_days: 0,
            users_last_30_days: 0,
            unverified_users: 0,
            users_with_pending: 0,
        },
    }),
    actions: {
        clear() {
            usersRequest++;
            generation++;
            this.$reset();
        },

        async fetchUsers(params = {}) {
            const request = ++usersRequest;
            this.usersLoading = true;
            this.usersError = false;

            try {
                const { data } = await axios.get('/api/admin/users', { params });

                if (request === usersRequest && data.success) {
                    this.users = data.users;
                }
            } catch (e) {
                // Rows from the previous filters must not stay on screen as if they matched the new ones.
                if (request === usersRequest) {
                    console.error('fetchUsers', e);
                    this.users = emptyPage();
                    this.usersError = true;
                }
            } finally {
                if (request === usersRequest) {
                    this.usersLoading = false;
                }
            }
        },

        async markUsernameReviewed(userId) {
            try {
                await axios.post(`/api/admin/users/${userId}/username-reviewed`);
                toast.success(t('Username marked as reviewed'));
            } catch (e) {
                toast.error(e.response?.data?.message || t('Failed to mark username as reviewed'));
            }
        },

        async toggleTrust(userId, trusted) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/trust`, { trusted });

                if (data.trusted === trusted) {
                    toast.success(trusted ? t('User trusted') : t('User untrusted'));
                }
            } catch (e) {
                console.error('toggleTrust', e);
                toast.error(e.response?.data?.message || t('Failed to update trust'));
            }
        },

        async approveAllForUser(userId) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/approve-all`);

                const counts = { count: data.approved_count, remaining: data.remaining };
                toast.success(
                    data.remaining > 0
                        ? t('{count} photos approved, {remaining} still pending', counts)
                        : t('{count} photos approved', counts)
                );
            } catch (e) {
                console.error('approveAllForUser', e);
                toast.error(e.response?.data?.message || t('Failed to approve photos'));
            }
        },

        async toggleSchoolManager(userId, enabled) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/school-manager`, {
                    enabled,
                });

                if (data.school_manager === enabled) {
                    toast.success(enabled ? t('School manager role granted') : t('School manager role removed'));
                }
            } catch (e) {
                console.error('toggleSchoolManager', e);
                toast.error(e.response?.data?.message || t('Failed to update school manager role'));
            }
        },

        async impersonateUser(userId) {
            try {
                await axios.post(`/api/admin/users/${userId}/impersonate`);
                useUserStore().changeIdentity('/');
            } catch (e) {
                console.error('impersonateUser', e);
                toast.error(e.response?.data?.message || t('Failed to impersonate user'));
            }
        },

        async updateUsername(userId, username) {
            try {
                const { data } = await axios.patch(`/api/admin/users/${userId}/username`, {
                    username,
                });

                toast.success(t('Username updated to {username}', { username: data.username }));
                return true;
            } catch (e) {
                console.error('updateUsername', e);
                const msg =
                    e.response?.data?.errors?.username?.[0] ||
                    e.response?.data?.message ||
                    t('Failed to update username');
                toast.error(msg);
                return false;
            }
        },

        async fetchStats() {
            try {
                const startedIn = generation;
                const { data } = await axios.get('/api/admin/stats');

                if (data.success && startedIn === generation) {
                    Object.assign(this.stats, data.stats);
                }
            } catch (e) {
                console.error('fetchStats', e);
            }
        },
    },
});
