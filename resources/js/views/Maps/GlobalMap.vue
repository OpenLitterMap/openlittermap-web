<template>
    <div class="global-map-container">
        <!-- The map & data -->
        <div id="openlittermap" ref="openlittermap" />

        <!-- Map Drawer - Always render so it can respond to URL parameters -->
        <MapDrawer
            :stats-data="pointsStats"
            :current-zoom="currentZoom"
            :cluster-zoom-threshold="CLUSTER_ZOOM_THRESHOLD"
            :is-loading="isLoadingData"
            :is-open="isDrawerOpen"
            :active-filter="activeFilter"
            :total-data-points="readout.dataPoints"
            @toggle="handleDrawerToggle"
            @highlight-category="handleCategoryHighlight"
            @highlight-object="handleObjectHighlight"
            @filter-apply="handleFilterApply"
            @filter-clear="handleFilterClear"
        />

        <!-- Clusters and data points in view -->
        <div
            v-if="readout.state !== 'loading'"
            class="map-readout"
            :class="{
                'map-readout--dim': isLoadingData,
                'map-readout--drawer': isDrawerOpen && currentZoom >= CLUSTER_ZOOM_THRESHOLD,
            }"
            role="status"
            aria-live="polite"
        >
            <span class="map-readout__primary">{{ lines.primary.join(' · ') }}</span>
            <button type="button" class="map-readout__info" :title="t('readout.info')" :aria-label="t('readout.info')">
                ⓘ
            </button>
            <span v-if="lines.secondary" class="map-readout__secondary">{{ lines.secondary }}</span>
        </div>

        <!-- Search Custom Tags -->
        <LiveEvents @fly-to-location="handleFlyToLocation" :mapInstance="mapInstance" />

        <!-- Pagination Controls -->
        <PaginationControls
            v-if="showPaginationControls"
            :current-page="currentPage"
            :total-pages="totalPages"
            :is-loading="isLoadingPage"
            @previous="loadPreviousPage"
            @next="loadNextPage"
        />
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useLoading } from 'vue-loading-overlay';
import { useI18n } from 'vue-i18n';
import 'leaflet/dist/leaflet.css';
import { useRoute, useRouter } from 'vue-router';

// Constants
import { CLUSTER_ZOOM_THRESHOLD, MIN_ZOOM } from './helpers/constants.js';

// Helpers
import { urlHelper } from './helpers/urlHelper.js';
import { mapLifecycleHelper } from './helpers/mapLifecycleHelper.js';
import { mapEventHelper } from './helpers/mapEventHelper.js';
import { paginationHelper } from './helpers/paginationHelper.js';
import { countInView, describeView, readoutLines } from './helpers/clustersHelper.js';
import { highlightPointsByCategory, highlightPointsByObject, initializeGlify } from './helpers/glifyHelpers.js';

// Stores
import { useClustersStore } from '../../stores/maps/clusters/index.js';
import { usePointsStore } from '../../stores/maps/points/index.js';

// Components
import LiveEvents from '../../components/Websockets/GlobalMap/LiveEvents.vue';
import MapDrawer from './components/MapDrawer.vue';
import PaginationControls from './components/PaginationControls.vue';

const $loading = useLoading();
const { t, locale } = useI18n();
const router = useRouter();
const route = useRoute();

// Map instance and layers
const mapInstance = ref(null);
const clusters = ref(null);
const points = ref(null);
const prevZoom = ref(MIN_ZOOM);

// Drawer state
const isDrawerOpen = ref(false);
const userHasInteractedWithDrawer = ref(false);

// Pagination state
const currentPage = ref(1);
const totalPages = ref(1);
const isLoadingPage = ref(false);
const currentZoom = ref(MIN_ZOOM);
const isLoadingData = ref(false);

// Stats state
const pointsStats = ref(null);

// Filter state
const activeFilter = ref(null);

// Readout state: what the latest applied update showed
const counts = ref(null);
const pagination = ref(null);
const viewFilters = ref(null);
const failed = ref(false);
const lastShownReadout = ref(null);

// Request management
const updateTimeout = ref(null);
const currentPointsRequest = ref(null);
const currentStatsRequest = ref(null);

// Stores
const clustersStore = useClustersStore();
const pointsStore = usePointsStore();

// Computed properties
const showPaginationControls = computed(() =>
    paginationHelper.shouldShowPaginationControls({
        mapInstance: mapInstance.value,
        currentZoom: currentZoom.value,
        totalPages: totalPages.value,
        isLoadingPage: isLoadingPage.value,
    })
);

const liveReadout = computed(() =>
    describeView({
        zoom: currentZoom.value,
        counts: counts.value,
        pagination: pagination.value,
        filters: viewFilters.value,
        loading: isLoadingData.value,
        failed: failed.value,
    })
);

watch(
    liveReadout,
    (current) => {
        if (current.state !== 'loading') {
            lastShownReadout.value = current;
        }
    },
    { immediate: true }
);

// While loading, keep showing the last settled readout
const readout = computed(() =>
    liveReadout.value.state === 'loading' && lastShownReadout.value ? lastShownReadout.value : liveReadout.value
);

const numberFormat = computed(() => new Intl.NumberFormat(locale.value));

const lines = computed(() => readoutLines(readout.value, t, (n) => numberFormat.value.format(n)));

// Recount the loaded clusters inside the current view
const updateCounts = () => {
    if (!mapInstance.value || currentZoom.value >= CLUSTER_ZOOM_THRESHOLD) {
        return;
    }
    counts.value = countInView(clustersStore.clustersGeojson?.features ?? [], mapInstance.value.getBounds());
};

// Helper function to normalize photo parameter in URL
const normalizePhotoParam = () => {
    const url = new URL(window.location.href);
    const photoId = url.searchParams.get('photoId');

    if (photoId) {
        // Convert photoId to photo for consistency
        url.searchParams.delete('photoId');
        url.searchParams.set('photo', photoId);
        window.history.replaceState(null, '', url);
        return parseInt(photoId);
    }

    const photo = url.searchParams.get('photo');
    return photo ? parseInt(photo) : null;
};

// Initialize map on mount
onMounted(async () => {
    const loader = $loading.show({ container: null });

    try {
        // Normalize photo parameter first
        normalizePhotoParam();

        const initialData = await mapLifecycleHelper.initializeMap({
            clustersStore,
            $loading,
            t,
        });

        mapInstance.value = initialData.mapInstance;
        clusters.value = initialData.clusters;
        currentZoom.value = initialData.currentZoom;
        currentPage.value = initialData.currentPage;

        // Initialize glify
        initializeGlify();

        // Check URL for drawer state preference
        const urlParams = new URLSearchParams(window.location.search);
        const openParam = urlParams.get('open');
        const hasLoad = urlParams.get('load') === 'true';

        if (openParam === 'true') {
            isDrawerOpen.value = true;
            userHasInteractedWithDrawer.value = true;
            // Ensure load=true is set if not already
            if (!hasLoad) {
                urlHelper.setLoadInURL();
            }
        } else if (openParam === 'false') {
            isDrawerOpen.value = false;
            userHasInteractedWithDrawer.value = true;
        }

        // Restore active filter from URL
        const urlFilters = urlHelper.stateManager.getFiltersFromURL();
        if (urlFilters.tagFilter) {
            activeFilter.value = urlFilters.tagFilter;
        }

        // Fly to location if specified in URL
        urlHelper.flyToLocationFromURL(mapInstance.value);

        // Set up event handlers
        mapEventHelper.setupMapEvents({
            mapInstance: mapInstance.value,
            onMoveEnd: mapUpdated,
            onPopupClose: handlePopupClose,
            onZoom: handleZoom,
        });

        // Undebounced, so the count follows panning at once
        mapInstance.value.on('moveend', updateCounts);

        // Load the data for the starting view
        await performMapUpdate();
    } finally {
        loader.hide();
    }
});

// Cleanup on unmount
onBeforeUnmount(() => {
    mapLifecycleHelper.cleanup({
        mapInstance: mapInstance.value,
        clusters: clusters.value,
        points: points.value,
        updateTimeout: updateTimeout.value,
        currentPointsRequest: currentPointsRequest.value,
        currentStatsRequest: currentStatsRequest.value,
        router,
        route,
    });
});

// Handle drawer toggle - user initiated
const handleDrawerToggle = () => {
    isDrawerOpen.value = !isDrawerOpen.value;
    userHasInteractedWithDrawer.value = true;
    urlHelper.updateDrawerStateInURL(isDrawerOpen.value);
};

// Watch for zoom changes to manage drawer
watch(currentZoom, (newZoom, oldZoom) => {
    // Only auto-manage drawer if user hasn't interacted with it
    if (!userHasInteractedWithDrawer.value) {
        if (newZoom >= CLUSTER_ZOOM_THRESHOLD && oldZoom < CLUSTER_ZOOM_THRESHOLD) {
            // Entering points view - will open drawer after data loads
            urlHelper.setLoadInURL();
        } else if (newZoom < CLUSTER_ZOOM_THRESHOLD && oldZoom >= CLUSTER_ZOOM_THRESHOLD) {
            // Leaving points view - close drawer
            isDrawerOpen.value = false;
        }
    }
});

// Watch for stats data loading to auto-open drawer
watch([pointsStats, isLoadingData, currentZoom], ([stats, loading, zoom]) => {
    // Auto-open drawer when:
    // 1. We're in points view (zoom >= threshold)
    // 2. Stats are loaded
    // 3. Not currently loading
    // 4. User hasn't manually interacted with drawer
    if (
        zoom >= CLUSTER_ZOOM_THRESHOLD &&
        stats &&
        !loading &&
        !userHasInteractedWithDrawer.value &&
        !isDrawerOpen.value
    ) {
        isDrawerOpen.value = true;
        urlHelper.updateDrawerStateInURL(true);
    }
});

const updateState = ref({
    updateTimeout: null,
    currentPointsRequest: null,
    currentStatsRequest: null,
});

// Handle popup close
const handlePopupClose = () => {
    urlHelper.removePhotoFromURL();
};

// Handle zoom changes
const handleZoom = () => {
    const newZoom = Math.round(mapInstance.value.getZoom());
    currentZoom.value = newZoom;

    // Clear points immediately when zooming
    if (points.value) {
        points.value = mapEventHelper.clearPoints(points.value, mapInstance.value);
    }

    // Reset pagination when leaving points view
    if (newZoom < CLUSTER_ZOOM_THRESHOLD) {
        paginationHelper.resetPagination({
            currentPage,
            totalPages,
            pointsStats,
        });
    }
};

// Map update handler (debounced)
const mapUpdated = async () => {
    mapEventHelper.debounceMapUpdate({
        state: updateState.value,
        callback: performMapUpdate,
    });
};

const handleCategoryHighlight = (category) => {
    // Only highlight if we're in points view
    if (currentZoom.value >= CLUSTER_ZOOM_THRESHOLD && mapInstance.value) {
        highlightPointsByCategory(category, mapInstance.value);
    }
};

const handleObjectHighlight = (objectData) => {
    // Only highlight if we're in points view
    if (currentZoom.value >= CLUSTER_ZOOM_THRESHOLD && mapInstance.value) {
        highlightPointsByObject(objectData, mapInstance.value);
    }
};

// Handle filter apply from drawer — toggle behavior
const handleFilterApply = async (filter) => {
    // Toggle off if same filter is already active
    if (
        activeFilter.value &&
        activeFilter.value.type === filter.type &&
        activeFilter.value.id === filter.id
    ) {
        return handleFilterClear();
    }

    activeFilter.value = filter;
    urlHelper.stateManager.setTagFilter(filter.type, filter.id, {
        from: filter.from,
        to: filter.to,
    });

    // Reset pagination and re-fetch
    paginationHelper.resetPagination({ currentPage, totalPages, pointsStats });
    isLoadingData.value = true;

    try {
        await performMapUpdate();
        if (currentZoom.value >= CLUSTER_ZOOM_THRESHOLD) {
            await loadPointsStats();
        }
    } finally {
        isLoadingData.value = false;
    }
};

// Handle filter clear
const handleFilterClear = async () => {
    activeFilter.value = null;
    urlHelper.stateManager.clearTagFilter();

    // Reset pagination and re-fetch
    paginationHelper.resetPagination({ currentPage, totalPages, pointsStats });
    isLoadingData.value = true;

    try {
        await performMapUpdate();
        if (currentZoom.value >= CLUSTER_ZOOM_THRESHOLD) {
            await loadPointsStats();
        }
    } finally {
        isLoadingData.value = false;
    }
};

// Sequence number of the latest map update; older results are dropped
let latestUpdate = 0;

const performMapUpdate = async () => {
    const update = ++latestUpdate;
    const isLatest = () => update === latestUpdate;

    currentZoom.value = Math.round(mapInstance.value.getZoom());

    // Handle pagination
    const urlPage = paginationHelper.getPageFromURL();
    if (urlPage !== currentPage.value) {
        currentPage.value = urlPage;
    } else {
        currentPage.value = 1;
        paginationHelper.updatePageInURL(1);
    }

    isLoadingData.value = true;

    try {
        const result = await mapEventHelper.performUpdate({
            mapInstance: mapInstance.value,
            clustersStore,
            pointsStore,
            clusters: clusters.value,
            points: points.value,
            prevZoom: prevZoom.value,
            currentPage: currentPage.value,
            t,
        });

        if (!isLatest()) {
            return;
        }

        points.value = result.points;
        prevZoom.value = result.prevZoom;

        failed.value = Boolean(result.error) && result.error.name !== 'AbortError';
        viewFilters.value = urlHelper.stateManager.getFiltersFromURL();
        if (result.paginationData) {
            pagination.value = result.paginationData;
        } else if (currentZoom.value < CLUSTER_ZOOM_THRESHOLD) {
            pagination.value = null;
        }
        updateCounts();

        // Update pagination info
        if (result.paginationData) {
            currentPage.value = result.paginationData.current_page;
            totalPages.value = result.paginationData.last_page;

            // Load stats for points view
            if (currentZoom.value >= CLUSTER_ZOOM_THRESHOLD) {
                await loadPointsStats(isLatest);
            }
        } else {
            paginationHelper.resetPagination({
                currentPage,
                totalPages,
                pointsStats,
            });
        }
    } catch (error) {
        if (error.name !== 'AbortError') {
            console.error('Map update error:', error);
        }
    } finally {
        if (isLatest()) {
            isLoadingData.value = false;
        }
    }
};

// Load previous page
const loadPreviousPage = async () => {
    await paginationHelper.loadPreviousPage({
        currentPage,
        isLoadingPage,
        loadPageData,
        loadPointsStats,
    });
};

// Load next page
const loadNextPage = async () => {
    await paginationHelper.loadNextPage({
        currentPage,
        totalPages,
        isLoadingPage,
        loadPageData,
        loadPointsStats,
    });
};

// Load page data
const loadPageData = async () => {
    const result = await paginationHelper.loadPageData({
        mapInstance: mapInstance.value,
        pointsStore,
        points: points.value,
        currentPage: currentPage.value,
        currentPointsRequest,
    });

    points.value = result.points;
    if (result.paginationData) {
        pagination.value = result.paginationData;
        currentPage.value = result.paginationData.current_page;
        totalPages.value = result.paginationData.last_page;
    }
};

// Load points statistics, keeping them only while isLatest() holds
const loadPointsStats = async (isLatest = () => true) => {
    const stats = await paginationHelper.loadPointsStats({
        mapInstance: mapInstance.value,
        currentZoom: currentZoom.value,
        currentStatsRequest,
    });

    if (isLatest()) {
        pointsStats.value = stats;
    }
};

// Handle fly to location from LiveEvents
const handleFlyToLocation = (location) => {
    urlHelper.updateUrlPhotoIdAndFlyToLocation({
        ...location,
        mapInstance: mapInstance.value,
    });
};
</script>

<style scoped>
@import './styles/GlobalMap.css';
</style>
