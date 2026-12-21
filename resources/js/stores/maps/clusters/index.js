import { defineStore } from 'pinia';
import axios from 'axios';
import { clusterLevelForZoom } from '../../../views/Maps/helpers/clustersHelper.js';

export const useClustersStore = defineStore('clusters', {
    state: () => ({
        // Cluster data in GeoJSON format
        clustersGeojson: {
            type: 'FeatureCollection',
            features: [],
        },

        // Loading and error states
        loading: false,
        requestId: 0,
        error: null,

        // Cluster level whose complete set is in clustersGeojson, null when it holds one box
        worldLevel: null,
        worldYear: null,
    }),

    actions: {
        /**
         * Get clusters for the global map
         */
        async GET_CLUSTERS({ zoom, year, bbox = null, signal = null }) {
            const requestId = ++this.requestId;
            this.loading = true;
            this.error = null;

            try {
                const params = { zoom };

                // Add optional parameters
                if (year) params.year = year;
                if (bbox) params.bbox = bbox;

                const config = { params };
                if (signal) config.signal = signal;

                const response = await axios.get('/api/clusters', config);

                if (signal?.aborted || requestId !== this.requestId) return null;
                this.clustersGeojson = response.data;

                this.worldLevel = bbox ? null : clusterLevelForZoom(zoom);
                this.worldYear = bbox ? null : year ?? null;

                return response.data;
            } catch (error) {
                if (signal?.aborted || requestId !== this.requestId) return null;
                console.error('GET_CLUSTERS error:', error);
                this.error = error.message;
                throw error;
            } finally {
                if (requestId === this.requestId) this.loading = false;
            }
        },

        /**
         * Clear clusters data
         */
        CLEAR_CLUSTERS() {
            this.requestId++;
            this.loading = false;
            this.clustersGeojson = {
                type: 'FeatureCollection',
                features: [],
            };
            this.worldLevel = null;
            this.worldYear = null;
            this.error = null;
        },
    },
});
