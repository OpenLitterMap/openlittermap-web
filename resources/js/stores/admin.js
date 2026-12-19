import { emptyFilters } from './adminQueueFilters';
import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';

const toast = useToast();

// Bumped whenever admin access is lost: a response that started before then must not touch the store.
let generation = 0;

// Only the latest request for each list may touch the store.
let usersRequest = 0;
let photosRequest = 0;
let countriesRequest = 0;
let statesRequest = 0;

const emptyPage = () => ({ data: [], current_page: 1, last_page: 1, total: 0 });

async function submitPhoto(store, endpoint, payload, messages) {
    if (store.submitting || store.loading || store.queueLock) return false;
    const startedIn = generation;
    store.submitting = true;
    try {
        const { data } = await axios.post(`/api/admin/${endpoint}`, payload);
        if (startedIn !== generation || !data.success) return false;
        if (messages.unchanged && !data.approved) toast.warning(messages.unchanged);
        else toast.success(messages.success);
        await store.fetchPhotos(store.photos.current_page);
        return startedIn === generation;
    } catch (error) {
        if (startedIn !== generation) return false;
        if (error.response?.status === 409) {
            await store.fetchPhotos(store.photos.current_page);
            if (startedIn !== generation) return false;
            if (error.response.data?.code === 'photo_left_queue') {
                toast.warning(`Photo #${payload.photoId} left the queue. Any unsaved edits were discarded.`);
                // Review is finished locally even if another reviewer completed it.
                return true;
            }
        }
        if (startedIn === generation) toast.error(error.response?.data?.message || messages.failure);
        return false;
    } finally {
        if (startedIn === generation) store.submitting = false;
    }
}

export const useAdminStore = defineStore('admin', {
    state: () => ({
        photos: emptyPage(),
        reviewerId: null,
        approvalRun: null,
        queueLock: null,
        photosError: false,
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
        countries: {},
        countriesStatus: 'idle',
        states: [],
        statesStatus: 'idle',
        filterContext: {},
        filterError: '',
        filters: emptyFilters(),
        filterForm: emptyFilters(),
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
        setFilterError(message) {
            photosRequest++;
            this.loading = false;
            this.photos = emptyPage();
            this.approvalRun = null;
            this.filterContext = {};
            this.filterError = message;
        },

        async fetchPhotos(page = 1) {
            const request = ++photosRequest;
            this.photosError = false;
            this.filterError = '';
            this.loading = true;

            try {
                const { data } = await axios.get('/api/admin/photos', {
                    params: {
                        ...this.activeFilters,
                        page,
                        per_page: 20,
                    },
                });

                if (request !== photosRequest) return false;
                if (!data.success || !data.reviewer_id) throw new Error('Invalid review queue response');
                if (page > data.photos.last_page && data.photos.last_page > 0) {
                    return this.fetchPhotos(data.photos.last_page);
                }
                this.filterContext = data.filter_context ?? {};
                this.reviewerId = data.reviewer_id;
                // Keep the completion banner while paging after automatic continuation.
                if (this.filters.user_id || this.approvalRun?.state !== 'completed') {
                    this.approvalRun = data.approval_run ?? null;
                }
                this.photos = data.photos;
                this.queueLock = null;
                Object.assign(this.stats, data.stats);
                return true;
            } catch (e) {
                // Photos from the previous filters must not stay on screen, where they can be acted on.
                if (request === photosRequest) {
                    if (e.response?.status === 422) {
                        this.setFilterError(e.response.data?.message || 'Invalid queue filters.');
                        return false;
                    }
                    console.error('fetchPhotos', e);
                    this.photos = { ...emptyPage(), current_page: page };
                    this.photosError = true;
                    toast.error('Failed to load photos');
                }
            } finally {
                if (request === photosRequest) {
                    this.loading = false;
                }
            }
        },

        refreshLocations(changedCountry = false) {
            return Promise.all([this.fetchCountries(), this.fetchStates(changedCountry)]);
        },

        async fetchCountries() {
            const request = ++countriesRequest;
            this.countriesStatus = 'loading';
            try {
                const { data } = await axios.get('/api/admin/get-countries-with-photos');
                if (request !== countriesRequest) return;
                this.countries = { ...data };
                this.countriesStatus = 'ready';
            } catch {
                if (request === countriesRequest) this.countriesStatus = 'error';
            }
        },

        resetStates() {
            statesRequest++;
            this.states = [];
            this.statesStatus = 'idle';
        },

        async fetchStates(changedCountry = false) {
            const request = ++statesRequest;
            const country = this.filterForm.country_id;
            if (changedCountry || !country) this.states = [];
            this.statesStatus = country ? 'loading' : 'idle';
            if (!country) return;

            try {
                const { data } = await axios.get('/api/admin/get-states-with-photos', {
                    params: { country_id: country },
                });
                if (request !== statesRequest) return;
                this.states = data;
                this.statesStatus = 'ready';
            } catch {
                if (request === statesRequest) this.statesStatus = 'error';
            }
        },

        approvePhoto(photoId, revision) {
            return submitPhoto(
                this,
                'verify',
                { photoId, revision },
                {
                    success: 'Photo approved',
                    failure: 'Failed to approve photo',
                    unchanged: 'Not approved: this photo is no longer in the queue',
                }
            );
        },

        deletePhoto(photoId, revision) {
            return submitPhoto(
                this,
                'destroy',
                { photoId, revision },
                {
                    success: 'Photo deleted',
                    failure: 'Failed to delete photo',
                }
            );
        },

        updateTagsAndApprove(photoId, tags, revision) {
            return submitPhoto(
                this,
                'contentsupdatedelete',
                { photoId, tags, revision },
                {
                    success: 'Tags updated and photo approved',
                    failure: 'Failed to update tags',
                    unchanged: 'Tags saved. No new approval was recorded.',
                }
            );
        },

        resetTags(photoId, revision) {
            return submitPhoto(
                this,
                'reset-tags',
                { photoId, revision },
                {
                    success: 'Tags reset — photo returned to untagged',
                    failure: 'Failed to reset tags',
                }
            );
        },

        // ─── User management ─────────────────────────────

        /**
         * Drop everything loaded and ignore any response still on its way.
         */
        clear(reason) {
            const challenge = reason === 'two_factor_required';
            const { filters, filterForm, photos, filterError } = this;
            generation++;
            usersRequest++;
            photosRequest++;
            countriesRequest++;
            statesRequest++;
            this.$reset();
            this.queueLock = challenge ? 'required' : 'denied';
            if (challenge) {
                this.filters = filters;
                this.filterForm = filterForm;
                this.filterError = filterError;
                this.photos.current_page = photos.current_page;
            }
        },

        async resumeQueue() {
            if (this.queueLock !== 'required') return;
            this.queueLock = null;
            const [loaded] = await Promise.all([
                this.filterError ? undefined : this.fetchPhotos(this.photos.current_page),
                this.refreshLocations(),
            ]);
            return loaded;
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
    },
});
