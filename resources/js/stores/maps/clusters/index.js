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
        error: null,

        // Cluster level whose complete set is in clustersGeojson, null when it holds one box
        worldLevel: null,
    }),

    actions: {
        /**
         * Get clusters for the global map
         */
        async GET_CLUSTERS({ zoom, year, bbox = null, signal = null }) {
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

                if (signal?.aborted) return null;
                this.clustersGeojson = response.data;

                this.worldLevel = bbox ? null : clusterLevelForZoom(zoom);

                return response.data;
            } catch (error) {
                if (signal?.aborted) return null;
                console.error('GET_CLUSTERS error:', error);
                this.error = error.message;
                throw error;
            } finally {
                this.loading = false;
            }
        },

        /**
         * Clear clusters data
         */
        CLEAR_CLUSTERS() {
            this.clustersGeojson = {
                type: 'FeatureCollection',
                features: [],
            };
            this.worldLevel = null;
            this.error = null;
        },
    },
});
