import i18n from '@/i18n.js';
import { useAdminUsersStore } from './adminUsers';
import { useAdminApprovalsStore } from './adminApprovals';
import { emptyFilters } from './adminQueueFilters';
import { defineStore } from 'pinia';
import { useToast } from 'vue-toastification';

const toast = useToast();
const t = i18n.global.t;

// Bumped whenever admin access is lost: a response that started before then must not touch the store.
let generation = 0;

// Only the latest request for each list may touch the store.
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
        await store.refreshAfterWrite();
        return startedIn === generation && data;
    } catch (error) {
        if (startedIn !== generation) return false;
        if (error.response?.status === 409) {
            const leftQueue = error.response.data?.code === 'photo_left_queue';
            if (leftQueue) await store.refreshAfterWrite();
            else await store.fetchPhotos(store.photos.current_page, { preserveSelection: true });
            if (startedIn !== generation) return false;
            if (leftQueue) {
                toast.warning(
                    t('Photo #{id} left the queue. Any unsaved edits were discarded.', { id: payload.photoId })
                );
                // Review is finished locally even if another reviewer completed it.
                return { leftQueue: true };
            }
        }
        if (startedIn === generation) toast.error(error.response?.data?.message || messages.failure);
        return false;
    } finally {
        if (startedIn === generation) store.submitting = false;
    }
}

export const useAdminQueueStore = defineStore('adminQueue', {
    state: () => ({
        photos: emptyPage(),
        view: 'editor',
        // Direct links and dashboard selections have different empty-result behaviour.
        dashboardSelection: false,
        draftFocus: null,
        reviewerId: null,
        queueLock: null,
        photosError: false,
        stats: {
            total_pending: 0,
            queue_total: 0,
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
    }),

    getters: {
        onDashboard: (state) => state.view === 'dashboard',
        hasGrid: (state) =>
            state.dashboardSelection && !!state.filters.user_id && !state.filters.photo_id && !state.draftFocus,
        approvalRun: () => useAdminApprovalsStore().run,
        pendingCount: (state) => state.stats.total_pending,
        activeFilters: (state) => {
            return Object.fromEntries(Object.entries(state.filters).filter(([, v]) => v !== null && v !== ''));
        },
    },

    actions: {
        dismissRun() {
            useAdminApprovalsStore().run = null;
        },

        showDashboard() {
            photosRequest++;
            this.photos = emptyPage();
            this.loading = false;
            this.filterError = '';
            this.view = 'dashboard';
        },

        setFilterError(message) {
            photosRequest++;
            this.loading = false;
            this.photos = emptyPage();
            this.dismissRun();
            this.filterContext = {};
            this.filterError = message;
        },

        refreshAfterWrite() {
            const page = this.draftFocus?.page ?? this.photos.current_page;
            this.draftFocus = null;
            return this.fetchPhotos(page);
        },

        async fetchPhotos(page = 1, { preserveSelection = false } = {}) {
            const request = ++photosRequest;
            this.photosError = false;
            this.filterError = '';
            this.loading = true;

            try {
                const { data } = await axios.get('/api/admin/photos', {
                    params: {
                        ...this.activeFilters,
                        ...(this.draftFocus ? { photo_id: this.draftFocus.id } : {}),
                        page,
                        per_page: 20,
                        ...(this.dashboardSelection ? { include_total: 0 } : {}),
                    },
                });

                if (request !== photosRequest) return false;
                if (!data.success || !data.reviewer_id) throw new Error('Invalid review queue response');
                if (page > data.photos.last_page && data.photos.last_page > 0) {
                    return this.fetchPhotos(data.photos.last_page, { preserveSelection });
                }
                this.filterContext = data.filter_context ?? {};
                this.reviewerId = data.reviewer_id;
                // A draft lookup may discover a new run. Only keep the previous one if none was returned.
                const keepRun = this.draftFocus || (!this.filters.user_id && this.approvalRun?.state === 'completed');
                if (data.approval_run || !keepRun) {
                    useAdminApprovalsStore().run = data.approval_run ?? null;
                }
                this.photos = { ...data.photos, preserveSelection };
                this.queueLock = null;
                Object.assign(this.stats, data.stats);
                return true;
            } catch (e) {
                // Photos from the previous filters must not stay on screen, where they can be acted on.
                if (request === photosRequest) {
                    if (e.response?.status === 422) {
                        this.setFilterError(e.response.data?.message || t('Invalid queue filters.'));
                        return false;
                    }
                    console.error('fetchPhotos', e);
                    this.photos = { ...emptyPage(), current_page: page, preserveSelection };
                    this.photosError = true;
                    toast.error(t('Failed to load photos'));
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

        async acceptPage(selected) {
            if (this.submitting || this.loading || this.queueLock || this.draftFocus) return;
            const page = this.photos;
            const userId = this.filters.user_id;
            if (
                !userId ||
                !selected?.length ||
                selected.some((photo) => !page.data.includes(photo) || photo.user_id !== userId || !photo.page_revision)
            )
                return;
            const startedIn = generation;
            this.submitting = true;
            try {
                const result = await useAdminApprovalsStore().submit(userId, 'page', {
                    ...this.activeFilters,
                    photos: selected.map(({ id, page_revision }) => ({ id, revision: page_revision })),
                });
                if (startedIn !== generation || page !== this.photos) return;
                toast.success(`${result.approved} accepted, ${result.skipped} skipped`);
                // Refresh the same offset unless these approvals removed the last page.
                const lastPage = Math.max(1, Math.ceil((page.total - result.approved) / page.per_page));
                await this.fetchPhotos(Math.min(page.current_page, lastPage));
                if (startedIn === generation) return result;
            } catch (error) {
                if (startedIn !== generation || page !== this.photos) return;
                toast.error(error.response?.data?.message || t('Could not confirm page approval. Refreshing photos.'));
                // The response may have been lost after a commit. Never repeat the write automatically.
                await this.fetchPhotos(page.current_page);
            } finally {
                if (startedIn === generation) this.submitting = false;
            }
        },

        approvePhoto(photoId, revision) {
            return submitPhoto(
                this,
                'verify',
                { photoId, revision },
                {
                    success: t('Photo approved'),
                    failure: t('Failed to approve photo'),
                    unchanged: t('Not approved: this photo is no longer in the queue'),
                }
            );
        },

        deletePhoto(photoId, revision) {
            return submitPhoto(
                this,
                'destroy',
                { photoId, revision },
                {
                    success: t('Photo deleted'),
                    failure: t('Failed to delete photo'),
                }
            );
        },

        updateTagsAndApprove(photoId, tags, revision) {
            return submitPhoto(
                this,
                'contentsupdatedelete',
                { photoId, tags, revision },
                {
                    success: t('Tags updated and photo approved'),
                    failure: t('Failed to update tags'),
                    unchanged: t('Tags saved. No new approval was recorded.'),
                }
            );
        },

        resetTags(photoId, revision) {
            return submitPhoto(
                this,
                'reset-tags',
                { photoId, revision },
                {
                    success: t('Tags reset — photo returned to untagged'),
                    failure: t('Failed to reset tags'),
                }
            );
        },

        /**
         * Drop everything loaded and ignore any response still on its way.
         */
        clear(reason) {
            const challenge = reason === 'two_factor_required';
            const { filters, filterForm, photos, filterError, draftFocus, view, dashboardSelection } = this;
            generation++;
            useAdminUsersStore().clear();
            useAdminApprovalsStore().$reset();
            photosRequest++;
            countriesRequest++;
            statesRequest++;
            this.$reset();
            this.queueLock = challenge ? 'required' : 'denied';
            if (challenge) {
                this.view = view;
                this.dashboardSelection = dashboardSelection;
                this.draftFocus = draftFocus;
                this.filters = filters;
                this.filterForm = filterForm;
                this.filterError = filterError;
                // Keep the selection in the mounted queue while removing all protected rows.
                this.photos = { ...emptyPage(), current_page: photos.current_page, preserveSelection: true };
            }
        },

        async resumeQueue() {
            if (this.queueLock !== 'required') return;
            this.queueLock = null;
            // The landing overview reloads on mount when the challenge clears.
            if (this.onDashboard) return true;
            const [loaded] = await Promise.all([
                this.filterError ? undefined : this.fetchPhotos(this.photos.current_page, { preserveSelection: true }),
                this.refreshLocations(),
            ]);
            return loaded;
        },
    },
});
