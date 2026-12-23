import L from 'leaflet';
import { removeGlifyPoints } from './glifyHelpers.js';
import { CLUSTER_ZOOM_THRESHOLD, LARGE_CLUSTER_SIZE, MEDIUM_CLUSTER_SIZE, POINTS_PAGE_CAP } from './constants.js';
import { urlHelper } from './urlHelper.js';

// Cache for marker icons to avoid recreation
const markerIconCache = {
    verified: null,
    unverified: null,
    getVerifiedIcon() {
        if (!this.verified) {
            this.verified = L.divIcon({
                className: 'verified-marker',
                html: '<div class="verified-dot"></div>',
                iconSize: [8, 8],
                iconAnchor: [4, 4],
            });
        }
        return this.verified;
    },
    getUnverifiedIcon() {
        if (!this.unverified) {
            this.unverified = L.divIcon({
                className: 'unverified-marker',
                html: '<div class="unverified-dot"></div>',
                iconSize: [8, 8],
                iconAnchor: [4, 4],
            });
        }
        return this.unverified;
    },
};

const CLUSTER_LEVELS = [0, 2, 4, 6, 8, 10, 12, 14, 16];
const TAG_FILTER_TYPES = ['category', 'object', 'brand', 'material'];

/**
 * Smallest cluster level that is at or above the rounded zoom, or 16.
 */
export function clusterLevelForZoom(zoom) {
    const rounded = Math.round(zoom);
    return CLUSTER_LEVELS.find((level) => level >= rounded) ?? 16;
}

/**
 * Count the clusters whose position is inside the bounds, and the photos they hold.
 */
export function countInView(features, bounds) {
    let clusters = 0;
    let dataPoints = 0;

    for (const feature of features) {
        const [lon, lat] = feature.geometry.coordinates;
        if (bounds.contains([lat, lon])) {
            clusters++;
            dataPoints += feature.properties?.point_count || 0;
        }
    }

    return { clusters, dataPoints };
}

/**
 * Describe what the map is showing, for the readout above it.
 */
export function describeView({ zoom, counts, pagination, filters, loading = false, failed = false }) {
    const atPoints = zoom >= CLUSTER_ZOOM_THRESHOLD;
    const pointFilter = Boolean(filters?.fromDate || filters?.toDate || filters?.username || filters?.tagFilter);
    const anyFilter = pointFilter || Boolean(filters?.year);
    const readout = {
        state: 'ready',
        clusters: null,
        dataPoints: 0,
        verifiedOnly: false,
        showing: null,
        cap: null,
        filterNote: false,
    };

    if (atPoints) {
        readout.dataPoints = pagination ? (pagination.total_matching ?? pagination.total ?? 0) : 0;
        readout.verifiedOnly = TAG_FILTER_TYPES.includes(filters?.tagFilter?.type);
        if (pagination?.last_page > 1) {
            readout.showing = { from: pagination.from, to: pagination.to };
        }
        if (pagination && pagination.total_matching > pagination.total) {
            readout.cap = POINTS_PAGE_CAP;
        }
    } else {
        readout.clusters = counts ? counts.clusters : 0;
        readout.dataPoints = counts ? counts.dataPoints : 0;
        readout.filterNote = pointFilter;
    }

    if (failed) {
        readout.state = 'failed';
    } else if (loading) {
        readout.state = 'loading';
    } else if (readout.dataPoints === 0) {
        readout.state = atPoints && anyFilter ? 'empty-filtered' : 'empty';
    }

    return readout;
}

/**
 * Turn a readout into the translated lines shown on the map.
 * Counts go to t() formatted as named params, with the raw count as the plural choice.
 */
export function readoutLines(readout, t, fmt, brands, year) {
    if (readout.state === 'loading') return { primary: [t('map-years.loading')] };
    if (year && ['empty', 'empty-filtered', 'failed'].includes(readout.state)) {
        const key = readout.state === 'failed' ? 'failed' : 'empty';
        return { primary: [t('map-years.' + key, { year })] };
    }
    if (['empty', 'empty-filtered', 'failed'].includes(readout.state)) {
        return { primary: [t(`readout.${readout.state}`)], secondary: null };
    }

    const counted = (key, count) => t(`readout.${key}`, { n: fmt(count) }, count);
    const primary = [];

    if (readout.clusters !== null && readout.clusters !== undefined) {
        primary.push(counted('clusters', readout.clusters));
    }
    primary.push(counted(readout.verifiedOnly ? 'verified-data-points' : 'data-points', readout.dataPoints));

    if (brands !== undefined) primary.push(counted('brands', brands));

    let secondary = null;
    if (readout.showing) {
        const range = { from: fmt(readout.showing.from), to: fmt(readout.showing.to) };
        secondary = readout.cap
            ? t('readout.showing-capped', { ...range, cap: fmt(readout.cap) })
            : t('readout.showing', range);
    } else if (readout.filterNote) {
        secondary = t('map-years.other-filters');
    }

    return { primary, secondary };
}

export const clustersHelper = {
    clusterLevelForZoom,
    countInView,
    describeView,

    /**
     * Create cluster icon for map markers with caching
     */
    createClusterIcon: (feature, latLng) => {
        // Check if this is an individual point (not a cluster)
        if (!feature.properties.cluster) {
            return feature.properties.verified === 2
                ? L.marker(latLng, { icon: markerIconCache.getVerifiedIcon() })
                : L.marker(latLng, { icon: markerIconCache.getUnverifiedIcon() });
        }

        // This is a cluster - use optimized cluster logic
        const count = feature.properties.point_count;
        const size = count < MEDIUM_CLUSTER_SIZE ? 'small' : count < LARGE_CLUSTER_SIZE ? 'medium' : 'large';

        const colors = {
            small: 'rgba(110,204,57,0.7)',
            medium: 'rgba(240,194,12,0.7)',
            large: 'rgba(241,128,23,0.7)',
        };
        const bg = colors[size];

        const icon = L.divIcon({
            html: `<div style="width:36px;height:36px;border-radius:50%;background:${bg};box-shadow:0 0 6px ${bg};display:flex;align-items:center;justify-content:center;"><span style="color:#4a4a4a;font-weight:600;font-size:11px;line-height:1;">${
                feature.properties.point_count_abbreviated
            }</span></div>`,
            className: 'marker-cluster',
            iconSize: L.point(36, 36),
            iconAnchor: L.point(18, 18),
        });

        return L.marker(latLng, { icon });
    },

    /**
     * Handle each feature when adding to cluster layer
     */
    onEachFeature: (feature, layer, mapInstance) => {
        // Only add click handler for clusters (not individual points)
        if (feature.properties && (feature.properties.cluster || feature.properties.point_count)) {
            layer.on('click', () => {
                const currentZoom = mapInstance.getZoom();
                // More reasonable zoom step for better UX
                const targetZoom = Math.min(currentZoom + 1, CLUSTER_ZOOM_THRESHOLD);

                mapInstance.setView([feature.geometry.coordinates[1], feature.geometry.coordinates[0]], targetZoom, {
                    animate: true,
                    duration: 0.5,
                });
            });
        }
    },

    /**
     * Handle cluster view with abort support. A failed request rejects so the caller can retry the view.
     */
    async handleClusterView({
        clustersStore,
        clusters,
        zoom,
        bbox,
        year,
        points,
        mapInstance,
        abortSignal = null,
    }) {
        // Remove any remaining glify points
        if (points) {
            removeGlifyPoints(points, mapInstance);
        }

        // Clean up URL when zooming out
        this.cleanupClustersURL();

        await clustersStore.GET_CLUSTERS({
            zoom,
            bbox,
            year,
            signal: abortSignal,
        });

        // Check if request was aborted
        if (abortSignal?.aborted) {
            return null;
        }

        clusters.clearLayers();
        const data = clustersStore.clustersGeojson;
        if (data) {
            clusters.addData(data);
        }

        return null; // No points in cluster view
    },

    /**
     * Clear clusters from map
     */
    clearClusters(clusters) {
        if (clusters) {
            clusters.clearLayers();
        }
    },

    /**
     * Remove cluster-related URL parameters using centralized helper
     */
    cleanupClustersURL() {
        const url = new URL(window.location.href);

        // Remove the open photo and page; filters stay for the cluster view
        ['photo', 'photoId', 'page'].forEach((param) => {
            url.searchParams.delete(param);
        });

        urlHelper.stateManager.commitURL(url, true); // Replace state
    },

    /**
     * Check if we should show clusters (below cluster zoom threshold)
     */
    shouldShowClusters(zoom) {
        return zoom < CLUSTER_ZOOM_THRESHOLD;
    },

    /**
     * Handle transition from points to clusters view
     */
    handlePointsToClusterTransition(clusters, points, mapInstance) {
        // Remove any glify points with proper cleanup
        if (points) {
            removeGlifyPoints(points, mapInstance);
        }

        // Clear and prepare clusters layer
        clusters.clearLayers();

        // Clean up URL
        this.cleanupClustersURL();

        return null; // Return null points
    },

    /**
     * Handle transition from clusters to points view
     */
    handleClusterToPointsTransition(clusters) {
        // Clear clusters when switching to points view
        if (clusters) {
            clusters.clearLayers();
        }
    },
};

export default clustersHelper;
