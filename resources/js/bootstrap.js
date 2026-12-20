import _ from 'lodash';
import axios from 'axios';
import { useToast } from 'vue-toastification';
import { useAdminQueueStore } from '@/stores/adminQueue';
import { useModalStore } from '@/stores/modal';

window._ = _;
window.axios = axios;
axios.defaults.withCredentials = true;
window.axios.defaults.headers.common['Accept'] = 'application/json';
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

const twoFactorModes = {
    two_factor_required: 'required',
    two_factor_setup_required: 'setup',
};

axios.interceptors.response.use(
    (response) => response,
    (error) => {
        const code = error.response?.data?.code;
        const mode = twoFactorModes[code];

        // Access to admin data is gone, so drop what an earlier visit loaded.
        if (
            error.response?.status === 401 ||
            ['unauthenticated', 'forbidden', 'two_factor_required', 'two_factor_setup_required'].includes(code)
        ) {
            useAdminQueueStore().clear(code);
        }

        if (code === 'impersonating') {
            useToast().warning(error.response.data.message);
        }

        if (mode) {
            const modalStore = useModalStore();

            // Several requests can be refused at once. The first prompt stands until it is answered or closed.
            if (!(modalStore.show && modalStore.type === 'TwoFactor')) {
                modalStore.showModal({ type: 'TwoFactor', title: 'Two-factor verification', action: mode });
            }
        }

        return Promise.reject(error);
    }
);

axios.get('/sanctum/csrf-cookie').catch((err) => {
    console.error('Failed to get Sanctum CSRF cookie:', err);
});

// Websockets
import './echo.js';

// Leaflet
import './views/Maps/helpers/SmoothWheelZoom.js';
import '@css/leaflet/MarkerCluster.css';
import '@css/leaflet/MarkerCluster.Default.css';
import 'leaflet/dist/leaflet.css';
import '@css/leaflet/popup.css';
