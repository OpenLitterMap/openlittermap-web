import { clustersHelper } from './clustersHelper.js';
import { WORLD_LEVEL_MAX_ZOOM } from './constants.js';
import { pointsHelper } from './pointsHelper.js';
import { urlHelper } from './urlHelper.js';

/**
 * Adaptive debounce timings based on action type
 */
const DEBOUNCE_TIMINGS = {
    pan: 500, // Longer for panning to avoid too many requests
    zoom: 200, // Faster for zoom changes (more disruptive to view)
    filter: 100, // Nearly immediate for filter changes
    default: 300, // Fallback
};

/**
 * Request state manager for consistent tracking
 */
class MapRequestState {
    constructor() {
        this.state = {
            updateTimeout: null,
            pointsController: null,
            statsController: null,
            lastRequestHash: null,
            lastBbox: null,
            lastZoom: null,
            lastFilters: null,
        };
    }

    /**
     * Cancel all active operations
     */
    cancelAll() {
        if (this.state.updateTimeout) {
            clearTimeout(this.state.updateTimeout);
            this.state.updateTimeout = null;
        }

        if (this.state.pointsController) {
            this.state.pointsController.abort();
            this.state.pointsController = null;
        }

        if (this.state.statsController) {
            this.state.statsController.abort();
            this.state.statsController = null;
        }
    }

    /**
     * Get appropriate debounce timing based on change type
     */
    getDebounceDelay(prevState, currentState) {
        // Filter change
        if (prevState.lastFilters && JSON.stringify(prevState.lastFilters) !== JSON.stringify(currentState.filters)) {
            return DEBOUNCE_TIMINGS.filter;
        }

        // Zoom change
        if (prevState.lastZoom !== null && Math.abs(prevState.lastZoom - currentState.zoom) >= 1) {
            return DEBOUNCE_TIMINGS.zoom;
        }

        // Pan
        return DEBOUNCE_TIMINGS.pan;
    }

    /**
     * Update tracking state
     */
    updateTrackingState(bbox, zoom, filters) {
        this.state.lastBbox = bbox;
        this.state.lastZoom = zoom;
        this.state.lastFilters = filters;
    }

    /**
     * Generate request hash for deduplication
     */
    generateRequestHash(zoom, bbox, filters) {
        return JSON.stringify({
            z: Math.round(zoom * 10),
            b: [
                Math.round(bbox.left * 1e5),
                Math.round(bbox.bottom * 1e5),
                Math.round(bbox.right * 1e5),
                Math.round(bbox.top * 1e5),
            ],
            f: filters,
        });
    }
}

const requestState = new MapRequestState();

export const mapEventHelper = {
    /**
     * Setup all map event handlers
     */
    setupMapEvents({ mapInstance, onMoveEnd, onPopupClose, onZoom }) {
        if (!mapInstance) return;

        mapInstance.on('moveend', onMoveEnd);
        mapInstance.on('popupclose', onPopupClose);
        mapInstance.on('zoom', onZoom);

        // Add error handling for context loss
        mapInstance.on('error', (e) => {
            console.error('Map error:', e);
            if (e.error?.message?.includes('WebGL')) {
                // Handle WebGL context loss
                requestState.cancelAll();
            }
        });
    },

    /**
     * Clear points from map
     */
    clearPoints(points, mapInstance) {
        return pointsHelper.clearPoints(points, mapInstance);
    },

    /**
     * Debounce map updates with adaptive timing
     */
    debounceMapUpdate({ callback, forceDelay = null }) {
        // Cancel any pending updates
        requestState.cancelAll();

        // Determine appropriate delay
        const currentFilters = urlHelper.stateManager.getFiltersFromURL();
        const currentState = {
            zoom: null, // Will be set in callback
            filters: currentFilters,
        };

        const delay = forceDelay ?? requestState.getDebounceDelay(requestState.state, currentState);

        // Set new timeout
        requestState.state.updateTimeout = setTimeout(async () => {
            requestState.state.updateTimeout = null;
            await callback();
        }, delay);
    },

    /**
     * Perform the actual map update with proper abort handling
     */
    async performUpdate({
        mapInstance,
        clustersStore,
        pointsStore,
        clusters,
        points,
        prevZoom,
        currentPage,
        t,
        preservePage = false,
    }) {
        if (!mapInstance) return { points, prevZoom, requested: false };

        requestState.cancelAll();

        // Update URL with current location
        urlHelper.updateLocationInURL(mapInstance);

        const bounds = mapInstance.getBounds();
        const bbox = {
            left: bounds.getWest(),
            bottom: bounds.getSouth(),
            right: bounds.getEast(),
            top: bounds.getNorth(),
        };
        const zoom = Math.round(mapInstance.getZoom());

        // Get current filters
        const filters = urlHelper.stateManager.getFiltersFromURL();

        const atWorldLevel = zoom <= WORLD_LEVEL_MAX_ZOOM;
        const previous = requestState.state;
        const shouldResetPage = !preservePage && (
            zoom !== previous.lastZoom ||
            pointsHelper.shouldResetPagination(
                { bbox: previous.lastBbox, zoom: previous.lastZoom, filters: previous.lastFilters },
                { bbox, zoom, filters }
            )
        );
        const pageToLoad = shouldResetPage ? 1 : currentPage || 1;
        filters.page = pageToLoad;
        const requestHash = requestState.generateRequestHash(zoom, bbox, filters);
        if (requestHash === previous.lastRequestHash) {
            return {
                points, prevZoom, requested: false,
                paginationData: pointsHelper.shouldShowPoints(zoom) ? pointsHelper.getPaginationData(pointsStore) : null,
            };
        }

        // Clear existing points when changing view significantly
        if (points && (shouldResetPage || preservePage)) {
            points = pointsHelper.clearPoints(points, mapInstance);
        }

        // Handle transitions between cluster and points views
        if (clustersHelper.shouldShowClusters(zoom) && pointsHelper.shouldShowPoints(prevZoom)) {
            // Transitioning from points to clusters
            points = clustersHelper.handlePointsToClusterTransition(clusters, points, mapInstance);
        } else if (pointsHelper.shouldShowPoints(zoom) && clustersHelper.shouldShowClusters(prevZoom)) {
            // Transitioning from clusters to points
            clustersHelper.handleClusterToPointsTransition(clusters);
        }

        // Update tracking state
        requestState.updateTrackingState(bbox, zoom, filters);

        // The whole level is already loaded: redraw it if the layer was cleared, without a request
        if (atWorldLevel && clustersStore.worldLevel === clustersHelper.clusterLevelForZoom(zoom)) {
            if (clusters.getLayers().length === 0) {
                clusters.addData(clustersStore.clustersGeojson);
            }
            requestState.state.lastRequestHash = requestHash;

            return {
                points,
                prevZoom: zoom,
                paginationData: null,
                shouldResetPagination: false,
                requested: false,
            };
        }

        // The transition may have cleared the map: forget the last view until this request is applied
        requestState.state.lastRequestHash = null;

        // Keep the signal until the next view to cancel deferred popup work as well.
        const controller = new AbortController();
        requestState.state.pointsController = controller;

        try {
            // Load appropriate data based on zoom level
            if (clustersHelper.shouldShowClusters(zoom)) {
                points = await clustersHelper.handleClusterView({
                    clustersStore,
                    clusters,
                    zoom,
                    bbox: atWorldLevel ? null : bbox,
                    year: filters.year,
                    points,
                    mapInstance,
                    abortSignal: controller.signal,
                });

                if (!controller.signal.aborted) {
                    requestState.state.lastRequestHash = requestHash;
                }

                return {
                    points,
                    prevZoom: zoom,
                    paginationData: null,
                    shouldResetPagination: false,
                    requested: true,
                };
            } else {
                points = await pointsHelper.handlePointsView({
                    mapInstance,
                    pointsStore,
                    clusters,
                    prevZoom,
                    zoom,
                    bbox,
                    year: filters.year,
                    fromDate: filters.fromDate,
                    toDate: filters.toDate,
                    username: filters.username,
                    tagFilter: filters.tagFilter,
                    t,
                    page: pageToLoad,
                    abortSignal: controller.signal,
                });

                const paginationData = pointsHelper.getPaginationData(pointsStore);
                if (!controller.signal.aborted) {
                    // Record the page actually drawn, including recovery from an out-of-range page.
                    const applied = { ...filters, page: paginationData?.current_page ?? pageToLoad };
                    requestState.updateTrackingState(bbox, zoom, applied);
                    requestState.state.lastRequestHash = requestState.generateRequestHash(zoom, bbox, applied);
                }

                return {
                    points,
                    prevZoom: zoom,
                    paginationData,
                    requested: true,
                };
            }
        } catch (error) {
            if (!controller.signal.aborted && error.name !== 'AbortError') {
                console.error('Map update error:', error);
            }
            return { points, prevZoom, error, requested: true };
        }
    },

    /**
     * Export request state for external use
     */
    getRequestState() {
        return requestState.state;
    },

    /**
     * Forget the previous view when its layers are destroyed
     */
    resetRequestState() {
        requestState.cancelAll();
        Object.assign(requestState.state, {
            lastRequestHash: null,
            lastBbox: null,
            lastZoom: null,
            lastFilters: null,
        });
    },
};

export default mapEventHelper;
