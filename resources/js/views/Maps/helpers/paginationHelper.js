import { CLUSTER_ZOOM_THRESHOLD } from './constants.js';
import { pointsHelper } from './pointsHelper.js';
import { urlHelper } from './urlHelper.js';

export const paginationHelper = {
    /**
     * Check if pagination controls should be shown
     */
    shouldShowPaginationControls({ mapInstance, currentZoom, totalPages }) {
        return mapInstance && currentZoom >= CLUSTER_ZOOM_THRESHOLD && totalPages > 1;
    },

    /**
     * Get page number from URL
     */
    getPageFromURL() {
        return parseInt(urlHelper.stateManager.getFiltersFromURL().page) || 1;
    },

    /**
     * Update page number in URL
     */
    updatePageInURL(page, isUserAction = true) {
        urlHelper.stateManager.updatePage(page, isUserAction);
    },

    /**
     * Remove page parameter from URL
     */
    removePageFromURL() {
        urlHelper.stateManager.updatePage(1, false);
    },

    /**
     * Reset pagination state explicitly
     */
    resetPagination({ currentPage, totalPages, pointsStats }) {
        if (currentPage?.value !== undefined) {
            currentPage.value = 1;
        }
        if (totalPages?.value !== undefined) {
            totalPages.value = 1;
        }
        if (pointsStats?.value !== undefined) {
            pointsStats.value = null;
        }
        this.removePageFromURL();
    },

    /**
     * Load points statistics with unified request management
     */
    async loadPointsStats({ mapInstance, currentZoom, requestState }) {
        if (currentZoom < CLUSTER_ZOOM_THRESHOLD) {
            return null;
        }

        // Cancel any ongoing stats request through unified state
        if (requestState?.statsController) {
            requestState.statsController.abort();
            requestState.statsController = null;
        }

        const statsController = new AbortController();

        if (requestState) {
            requestState.statsController = statsController;
        }

        try {
            const zoom = Math.round(mapInstance.getZoom());
            const filters = urlHelper.stateManager.getFiltersFromURL();

            const stats = await pointsHelper.loadPointsStats({
                mapInstance,
                zoom,
                year: filters.year,
                fromDate: filters.fromDate,
                toDate: filters.toDate,
                username: filters.username,
                tagFilter: filters.tagFilter,
                abortSignal: statsController.signal,
            });

            // Only return if request wasn't aborted
            if (!statsController.signal.aborted) {
                if (requestState?.statsController === statsController) {
                    requestState.statsController = null;
                }
                return stats;
            }

            return null;
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.error('Error loading points stats:', error);
            }

            if (requestState?.statsController === statsController) {
                requestState.statsController = null;
            }

            return null;
        }
    },
};

export default paginationHelper;
