<template>
    <div class="global-map-container">
        <!-- The map & data -->
        <div id="openlittermap" ref="openlittermap" />

        <!-- Map Drawer - Always render so it can respond to URL parameters -->
        <MapDrawer
            ref="drawer"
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

        <!-- Search Custom Tags -->
        <LiveEvents @fly-to-location="handleFlyToLocation" :mapInstance="mapInstance" />

        <div
            class="map-controls"
            :class="{
                'map-controls--drawer': isDrawerOpen && currentZoom >= CLUSTER_ZOOM_THRESHOLD,
                'map-controls--summary': summaryEnabled,
            }"
            :style="{ '--drawer-height': (drawer?.mobileHeight || 0) + 'px' }"
        >
            <!-- Clusters and data points in view -->
            <div
                v-if="readout.state !== 'loading'"
                class="map-readout"
                :class="{ 'map-readout--dim': isLoadingData }"
                role="status"
                aria-live="polite"
            >
                <MapSummary
                    v-if="summaryEnabled"
                    :query="summaryQuery"
                    :empty="readout.dataPoints === 0"
                    :failed="failed"
                    :label="lines.primary.join(' · ')"
                    @expand="drawer?.collapseForPopup()"
                />
                <span v-else class="map-readout__primary">{{ lines.primary.join(' · ') }}</span>
                <button
                    type="button"
                    class="map-readout__info"
                    :aria-label="t('readout.info')"
                    :aria-expanded="showInfo"
                    @click="showInfo = !showInfo"
                    @keydown.esc="showInfo = false"
                    @blur="showInfo = false"
                >
                    ⓘ
                </button>
                <span v-if="lines.secondary" class="map-readout__secondary">{{ lines.secondary }}</span>
                <span v-if="showInfo" class="map-readout__note">{{ t('readout.info') }}</span>
            </div>

            <!-- Pagination Controls -->
            <PaginationControls
                v-if="showPaginationControls"
                :current-page="currentPage"
                :total-pages="totalPages"
                :is-loading="isLoadingData"
                @previous="changePage(-1)"
                @next="changePage(1)"
            />
        </div>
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
import MapSummary from './components/MapSummary.vue';
import { mapViewParams } from './helpers/pointsHelper.js';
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
const drawer = ref(null);
const isDrawerOpen = ref(false);
const userHasInteractedWithDrawer = ref(false);

// Pagination state
const currentPage = ref(1);
const totalPages = ref(1);
const currentZoom = ref(MIN_ZOOM);
const isLoadingData = ref(true);

// Stats state
const pointsStats = ref(null);

// Filter state
const activeFilter = ref(null);

// Readout state: what the latest applied update showed
const showInfo = ref(false);
const counts = ref(null);
const pagination = ref(null);
const viewFilters = ref(null);
const failed = ref(false);
const lastShownReadout = ref(null);

// Stores
const clustersStore = useClustersStore();
const pointsStore = usePointsStore();

// Computed properties
const showPaginationControls = computed(() =>
    paginationHelper.shouldShowPaginationControls({
        mapInstance: mapInstance.value,
        currentZoom: currentZoom.value,
        totalPages: totalPages.value,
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

const summaryEnabled = window.mapSummaryEnabled === true;
const summaryQuery = computed(() => {
    if (!summaryEnabled || isLoadingData.value || failed.value || !mapInstance.value) return '';
    const bounds = mapInstance.value.getBounds();
    const zoom = currentZoom.value;
    const filters = zoom >= CLUSTER_ZOOM_THRESHOLD ? viewFilters.value : undefined;
    return mapViewParams(zoom, {
        left: bounds.getWest(),
        bottom: bounds.getSouth(),
        right: bounds.getEast(),
        top: bounds.getNorth(),
    }, filters).toString();
});

// Recount the loaded clusters inside the current view
const updateCounts = () => {
    if (!mapInstance.value || currentZoom.value >= CLUSTER_ZOOM_THRESHOLD) {
        return;
    }
    counts.value = countInView(clustersStore.clustersGeojson?.features ?? [], mapInstance.value.getBounds());
};

// Initialize map on mount
onMounted(async () => {
    const loader = $loading.show({ container: null });

    try {
        const initialData = await mapLifecycleHelper.initializeMap({ clustersStore });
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

        mapInstance.value.on('popupopen', () => drawer.value?.collapseForPopup());

        // Load the data for the starting view
        await performMapUpdate(initialData.currentPage);
    } finally {
        loader.hide();
    }
});

// Cleanup on unmount
onBeforeUnmount(() => {
    latestUpdate++;
    mapLifecycleHelper.cleanup({
        mapInstance: mapInstance.value,
        clusters: clusters.value,
        points: points.value,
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
        !urlHelper.getPhotoIdFromURL() &&
        !userHasInteractedWithDrawer.value &&
        !isDrawerOpen.value
    ) {
        isDrawerOpen.value = true;
        urlHelper.updateDrawerStateInURL(true);
    }
});

// A move supersedes in-flight work immediately, including during the debounce.
let latestUpdate = 0;
const beginUpdate = () => {
    isLoadingData.value = true;
    return ++latestUpdate;
};

// Handle popup close
const handlePopupClose = () => {
    urlHelper.removePhotoFromURL();
};

// Handle zoom changes
const handleZoom = () => {
    const newZoom = Math.round(mapInstance.value.getZoom());
    if (newZoom === currentZoom.value) return;
    beginUpdate();
    // Returning to the same zoom before the debounce expires still needs new layers.
    mapEventHelper.resetRequestState();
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
const mapUpdated = () => {
    beginUpdate();
    mapEventHelper.debounceMapUpdate({ callback: () => performMapUpdate() });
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

    await performMapUpdate(1);
};

// Handle filter clear
const handleFilterClear = async () => {
    activeFilter.value = null;
    urlHelper.stateManager.clearTagFilter();

    await performMapUpdate(1);
};

const changePage = (delta) => {
    const page = currentPage.value + delta;
    if (isLoadingData.value || page < 1 || page > totalPages.value) return;
    paginationHelper.updatePageInURL(page);
    return performMapUpdate(page);
};

// A page click, filter change and map move share one sequence and abort state.
const performMapUpdate = async (page = null) => {
    const update = beginUpdate();
    currentZoom.value = Math.round(mapInstance.value.getZoom());

    try {
        const result = await mapEventHelper.performUpdate({
            mapInstance: mapInstance.value,
            clustersStore,
            pointsStore,
            clusters: clusters.value,
            points: points.value,
            prevZoom: prevZoom.value,
            currentPage: page ?? currentPage.value,
            preservePage: page !== null,
            t,
        });

        if (update !== latestUpdate) return;
        points.value = result.points;
        prevZoom.value = result.prevZoom;
        failed.value = Boolean(result.error);
        viewFilters.value = urlHelper.stateManager.getFiltersFromURL();
        updateCounts();

        if (result.error) {
            pointsStats.value = null;
            return;
        }

        if (currentZoom.value < CLUSTER_ZOOM_THRESHOLD) {
            pagination.value = null;
            paginationHelper.resetPagination({ currentPage, totalPages, pointsStats });
            return;
        }

        if (result.paginationData) {
            pagination.value = result.paginationData;
            currentPage.value = result.paginationData.current_page;
            totalPages.value = result.paginationData.last_page;
            if (paginationHelper.getPageFromURL() !== currentPage.value) {
                paginationHelper.updatePageInURL(currentPage.value, false);
            }
        }

        if (result.requested || !pointsStats.value) {
            pointsStats.value = null;
            const stats = await paginationHelper.loadPointsStats({
                mapInstance: mapInstance.value,
                currentZoom: currentZoom.value,
                requestState: mapEventHelper.getRequestState(),
            });
            if (update === latestUpdate) pointsStats.value = stats;
        }
    } catch (error) {
        if (update === latestUpdate && error.name !== 'AbortError') {
            failed.value = true;
            console.error('Map update error:', error);
        }
    } finally {
        if (update === latestUpdate) isLoadingData.value = false;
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
