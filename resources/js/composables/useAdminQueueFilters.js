import { ref, computed, watch, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import { storeToRefs } from 'pinia';
import { useI18n } from 'vue-i18n';
import { describeFilters, emptyFilters, filterQuery, parseFilterQuery } from '@stores/adminQueueFilters';
import { useAdminQueueStore } from '@stores/adminQueue.js';

export function useAdminQueueFilters({ currentIndex, panel, dialogOpen, busy, activeRun }) {
    const { t } = useI18n();
    const adminStore = useAdminQueueStore();
    const route = useRoute();
    const router = useRouter();
    const toast = useToast();
    let disposed = false;
    onUnmounted(() => {
        disposed = true;
    });
    const { filterForm, dashboardSelection } = storeToRefs(adminStore);
    const appliedUsername = computed(() => {
        const user = adminStore.filterContext.user;
        return user?.id === Number(adminStore.filters.user_id) ? user.username : null;
    });
    const hasOtherFilters = computed(() => Object.keys(adminStore.activeFilters).some((key) => key !== 'user_id'));
    const draftLabels = ref({});
    const filterLabels = computed(() => ({ ...adminStore.filterContext, ...draftLabels.value }));
    const hasFilterEdits = computed(() =>
        Object.keys(adminStore.filters).some(
            (key) => String(filterForm.value[key] ?? '') !== String(adminStore.filters[key] ?? '')
        )
    );
    function isDashboard(query, selection) {
        return query.review !== 'all' && selection && !Object.keys(filterQuery(selection)).length;
    }

    function loadRoute(query, grid = false) {
        adminStore.draftFocus = null;
        dashboardSelection.value = grid;
        const selection = parseFilterQuery(query);
        draftLabels.value = {};
        currentIndex.value = 0;
        adminStore.filters = selection ?? emptyFilters();
        filterForm.value = { ...adminStore.filters };
        adminStore.dismissRun();
        adminStore.filterContext = {};
        if (isDashboard(query, selection)) {
            panel.value = '';
            adminStore.showDashboard();
            return;
        }
        adminStore.view = adminStore.hasGrid ? 'grid' : 'editor';
        if (!selection) {
            adminStore.fetchStates(true);
            adminStore.setFilterError(t('Invalid queue link. Correct the filters or clear them to continue.'));
            return;
        }
        adminStore.resetStates();
        return fetchSelection();
    }

    // A contributor opened from the toolbar dashboard should return to that dialog.
    let dialogOrigin;
    // Resolve the initial screen before the editor or overview can mount with stale store data.
    loadRoute(route.query);
    watch(
        () => route.query,
        (query) => {
            if (route.name !== 'AdminQueue' || adminStore.queueLock) return;
            const selection = parseFilterQuery(query);
            const grid = !!router.options?.history.state.reviewGrid;
            if (dialogOrigin && route.fullPath === dialogOrigin && adminStore.hasGrid && !grid) {
                panel.value = 'dashboard';
                return loadRoute(query);
            }
            if (grid && !dashboardSelection.value) {
                panel.value = '';
                return loadRoute(query, true);
            }
            // Our own navigation already started the fetch. Keep any unrelated form edits.
            if (
                selection &&
                !adminStore.filterError &&
                adminStore.onDashboard === isDashboard(query, selection) &&
                Object.keys(selection).every((key) => String(selection[key]) === String(adminStore.filters[key]))
            )
                return;
            loadRoute(query, grid);
        }
    );

    watch(panel, (open) => {
        if (open === 'filters') adminStore.refreshLocations();
    });

    const handleFilterUpdate = (key, value) => {
        if (busy.value) return;
        if (key === 'country_id' || key === 'state_id') {
            filterForm.value.missing_location = value === 'unknown' ? key.replace('_id', '') : null;
            if (value === 'unknown') value = null;
        }
        filterForm.value[key] = value || null;
        if (key === 'country_id') {
            filterForm.value.state_id = null;
            draftLabels.value = { country: adminStore.countries[value] };
            adminStore.fetchStates(true);
        } else if (key === 'state_id') {
            draftLabels.value.state = adminStore.states.find((state) => state.id === Number(value));
        }
    };

    function emptyUserSelection() {
        const { filters, photos, photosError, filterError, queueLock, loading } = adminStore;
        if (
            disposed ||
            adminStore.draftFocus ||
            !filters.user_id ||
            photos.total !== 0 ||
            photosError ||
            filterError ||
            queueLock ||
            loading
        )
            return false;
        // Keep an active run accessible for progress and recovery, even with no photos.
        return !activeRun.value || activeRun.value.state === 'completed';
    }

    // A new lookup with no matches should take the reviewer back to the full queue.
    function recoverEmptyLookup() {
        if (dashboardSelection.value || !emptyUserSelection()) return;
        toast.info(`No matching photos for user #${adminStore.filters.user_id}. Filters cleared.`);
        return changeFilters(emptyFilters(), { keepRun: true });
    }

    async function fetchSelection(page = 1, options) {
        if (!(await adminStore.fetchPhotos(page, options))) return false;
        // Recovering a selection must never switch to a different contributor.
        if (options?.preserveSelection) return true;
        const fallback = recoverEmptyLookup();
        if (!fallback) return true;
        await fallback;
        return false; // The requested page was replaced by page one of the full queue.
    }

    // Finishing an existing review keeps the other filters in place.
    function continueReview() {
        if (!emptyUserSelection()) return;
        if (dashboardSelection.value) {
            panel.value = 'dashboard';
            return;
        }
        const { filters } = adminStore;
        if (Number(filterForm.value.user_id) === Number(filters.user_id)) filterForm.value.user_id = null;
        return changeFilters({ ...filters, user_id: null }, { userOnly: true, keepRun: true });
    }

    function changeFilters(filters, { userOnly = false, keepRun = false, fromDashboard = false } = {}) {
        const replacingGrid = adminStore.hasGrid && adminStore.view === 'grid';
        const landing = adminStore.onDashboard;
        // A background approval can advance the queue while the reviewer browses.
        if (!keepRun || !dialogOpen.value) panel.value = '';
        currentIndex.value = 0;
        adminStore.draftFocus = null;
        dashboardSelection.value = fromDashboard;
        if (!keepRun) adminStore.dismissRun();
        if (!userOnly) {
            filterForm.value = { ...filters };
            draftLabels.value = {};
            if (fromDashboard || !filters.country_id) adminStore.resetStates();
        }
        adminStore.filters = filters;
        adminStore.view = adminStore.hasGrid ? 'grid' : 'editor';
        const query = filterQuery(filters);
        if (adminStore.hasGrid) {
            // Moving straight to the next contributor keeps one Back step to the overview.
            const target = { query, state: { reviewGrid: true } };
            if (replacingGrid) router.replace(target);
            else {
                dialogOrigin = landing ? null : route.fullPath;
                // The toolbar can select the same user as the current editor URL.
                router.push({ ...target, force: true });
            }
        } else {
            const target = { query: Object.keys(query).length ? query : { review: 'all' } };
            if (router.options?.history.state.reviewGrid) target.state = { reviewGrid: false };
            router.replace(target);
        }
        return filters.user_id ? fetchSelection() : adminStore.fetchPhotos(1);
    }

    function setUser(id) {
        if (busy.value || Number(adminStore.filters.user_id) === Number(id)) return;
        filterForm.value.user_id = id;
        return changeFilters({ ...adminStore.filters, user_id: id }, { userOnly: true });
    }

    function reviewSelection(selection, fromDashboard = true) {
        if (busy.value) return;
        if (hasFilterEdits.value && !window.confirm(t('Replace your unapplied filter edits with this selection?')))
            return;
        return changeFilters({ ...emptyFilters(), ...selection }, { fromDashboard });
    }

    function applyFilters() {
        if (busy.value) return;
        const filters = parseFilterQuery(filterQuery(filterForm.value));
        if (!filters) {
            toast.error(t('Check the filter IDs and date range.'));
            return;
        }
        return changeFilters(filters);
    }

    function resetFilters() {
        if (busy.value) return;
        return changeFilters(emptyFilters());
    }

    const filterChips = computed(() =>
        describeFilters(adminStore.activeFilters, adminStore.filterContext, t).filter((chip) => chip.key !== 'user_id')
    );
    function removeFilter(key) {
        const next = { ...adminStore.filters, [key]: null };
        if (key === 'country_id') {
            next.state_id = null;
            next.missing_location = null;
        }
        reviewSelection(next, false);
    }

    return {
        filterChips,
        removeFilter,
        dashboardSelection,
        filterForm,
        appliedUsername,
        hasOtherFilters,
        draftLabels,
        filterLabels,
        hasFilterEdits,
        fetchSelection,
        continueReview,
        setUser,
        reviewSelection,
        applyFilters,
        resetFilters,
        handleFilterUpdate,
    };
}
