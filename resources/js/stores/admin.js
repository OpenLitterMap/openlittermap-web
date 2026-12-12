import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';

const toast = useToast();

// Bumped whenever admin access is lost: a response that started before then must not touch the store.
let generation = 0;

// Only the latest request for each list may touch the store.
let usersRequest = 0;
let photosRequest = 0;

const emptyPage = () => ({ data: [], current_page: 1, last_page: 1, total: 0 });

export const useAdminStore = defineStore('admin', {
    state: () => ({
        photos: emptyPage(),
        stats: {
            total_pending: 0,
            queue_total: 0,
            queue_today: 0,
            by_verification: {},
            by_country: {},
            total_users: 0,
            users_today: 0,
            flagged_usernames: 0,
            users_last_7_days: 0,
            users_last_30_days: 0,
            unverified_users: 0,
            users_with_pending: 0,
        },
        countries: {},
        filters: {
            country_id: null,
            user_id: null,
            photo_id: null,
            date_from: null,
            date_to: null,
        },
        loading: false,
        submitting: false,

        // User management
        users: emptyPage(),
        usersLoading: false,
        usersError: false,
    }),

    getters: {
        pendingCount: (state) => state.stats.total_pending,
        activeFilters: (state) => {
            return Object.fromEntries(Object.entries(state.filters).filter(([, v]) => v !== null && v !== ''));
        },
    },

    actions: {
        async fetchPhotos(page = 1) {
            const request = ++photosRequest;
            this.loading = true;

            try {
                const { data } = await axios.get('/api/admin/photos', {
                    params: {
                        ...this.activeFilters,
                        page,
                        per_page: 20,
                    },
                });

                if (request === photosRequest && data.success) {
                    this.photos = data.photos;
                    Object.assign(this.stats, data.stats);
                }
            } catch (e) {
                // Photos from the previous filters must not stay on screen, where they can be acted on.
                if (request === photosRequest) {
                    console.error('fetchPhotos', e);
                    this.photos = emptyPage();
                    toast.error('Failed to load photos');
                }
            } finally {
                if (request === photosRequest) {
                    this.loading = false;
                }
            }
        },

        async fetchCountries() {
            try {
                const startedIn = generation;
                const { data } = await axios.get('/api/admin/get-countries-with-photos');

                if (startedIn === generation) {
                    this.countries = data;
                }
            } catch (e) {
                console.error('fetchCountries', e);
            }
        },

        async approvePhoto(photoId) {
            this.submitting = true;

            try {
                const { data } = await axios.post('/api/admin/verify', { photoId });

                if (data.success) {
                    data.approved
                        ? toast.success('Photo approved')
                        : toast.warning('Not approved: this photo is no longer in the queue');
                    await this.fetchPhotos(this.photos.current_page);
                    return true;
                }

                return false;
            } catch (e) {
                console.error('approvePhoto', e);
                toast.error(e.response?.data?.message || 'Failed to approve photo');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        async deletePhoto(photoId) {
            this.submitting = true;

            try {
                const { data } = await axios.post('/api/admin/destroy', { photoId });

                if (data.success) {
                    toast.success('Photo deleted');
                    await this.fetchPhotos(this.photos.current_page);
                    return true;
                }

                return false;
            } catch (e) {
                console.error('deletePhoto', e);
                toast.error('Failed to delete photo');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        async updateTagsAndApprove(photoId, tags) {
            this.submitting = true;

            try {
                const { data } = await axios.post('/api/admin/contentsupdatedelete', {
                    photoId,
                    tags,
                });

                if (data.success) {
                    toast.success(data.approved ? 'Tags updated and photo approved' : 'Tags updated');
                    await this.fetchPhotos(this.photos.current_page);
                    return true;
                }

                return false;
            } catch (e) {
                console.error('updateTagsAndApprove', e);
                toast.error('Failed to update tags');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        async resetTags(photoId) {
            this.submitting = true;

            try {
                const { data } = await axios.post('/api/admin/reset-tags', { photoId });

                if (data.success) {
                    toast.success('Tags reset — photo returned to untagged');
                    await this.fetchPhotos(this.photos.current_page);
                    return true;
                }

                return false;
            } catch (e) {
                console.error('resetTags', e);
                toast.error('Failed to reset tags');
                return false;
            } finally {
                this.submitting = false;
            }
        },

        // ─── User management ─────────────────────────────

        /**
         * Drop everything loaded and ignore any response still on its way.
         */
        clear() {
            generation++;
            usersRequest++;
            photosRequest++;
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

        async markUsernameReviewed(userId, username) {
            try {
                await axios.post(`/api/admin/users/${userId}/username-reviewed`, { username });
                toast.success('Username marked as reviewed');
            } catch (e) {
                toast.error(e.response?.data?.message || 'Failed to mark username as reviewed');
            }
        },

        async toggleTrust(userId, trusted) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/trust`, { trusted });

                if (data.trusted === trusted) {
                    toast.success(trusted ? 'User trusted' : 'User untrusted');
                }
            } catch (e) {
                console.error('toggleTrust', e);
                toast.error(e.response?.data?.message || 'Failed to update trust');
            }
        },

        async approveAllForUser(userId) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/approve-all`);

                toast.success(
                    `${data.approved_count} photos approved` +
                        (data.remaining > 0 ? `, ${data.remaining} still pending` : '')
                );
            } catch (e) {
                console.error('approveAllForUser', e);
                toast.error(e.response?.data?.message || 'Failed to approve photos');
            }
        },

        async toggleSchoolManager(userId, enabled) {
            try {
                const { data } = await axios.post(`/api/admin/users/${userId}/school-manager`, {
                    enabled,
                });

                if (data.school_manager === enabled) {
                    toast.success(enabled ? 'School manager role granted' : 'School manager role removed');
                }
            } catch (e) {
                console.error('toggleSchoolManager', e);
                toast.error(e.response?.data?.message || 'Failed to update school manager role');
            }
        },

        async impersonateUser(userId) {
            try {
                await axios.post(`/api/admin/users/${userId}/impersonate`);
                window.location.href = '/';
            } catch (e) {
                console.error('impersonateUser', e);
                toast.error(e.response?.data?.message || 'Failed to impersonate user');
            }
        },

        async updateUsername(userId, username) {
            try {
                const { data } = await axios.patch(`/api/admin/users/${userId}/username`, {
                    username,
                });

                toast.success(`Username updated to ${data.username}`);
                return true;
            } catch (e) {
                console.error('updateUsername', e);
                const msg =
                    e.response?.data?.errors?.username?.[0] || e.response?.data?.message || 'Failed to update username';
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

        setFilter(key, value) {
            this.filters[key] = value || null;
        },

        /**
         * Point the queue at one user's photos. Photos from an earlier visit are dropped first,
         * so nothing from another user can be acted on while, or if, the new list fails to load.
         */
        showQueueForUser(userId) {
            this.resetFilters();
            this.filters.user_id = userId;
            this.photos = emptyPage();
        },

        resetFilters() {
            this.filters = {
                country_id: null,
                user_id: null,
                photo_id: null,
                date_from: null,
                date_to: null,
            };
        },
    },
});
