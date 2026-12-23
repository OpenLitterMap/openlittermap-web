import './bootstrap.js';
import '../css/app.css';

// Main app files
import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import i18n from './i18n';

// Pinia global store
import { createPinia } from 'pinia';
const pinia = createPinia();
import piniaPluginPersistedstate from 'pinia-plugin-persistedstate';
import { useAdminQueueStore } from './stores/adminQueue';
import { catalogueRevisionKey, useTagsStore } from './stores/tags';
import { useUserStore } from './stores/user';
import { useModalStore } from './stores/modal';
pinia.use(piniaPluginPersistedstate);

// Load libraries
import Toast from 'vue-toastification';
import { LoadingPlugin } from 'vue-loading-overlay';
import { RecycleScroller } from 'vue-virtual-scroller';
import FloatingVue from 'floating-vue';
import { install as installRecaptcha } from 'vue3-recaptcha-v2';

// Global global components
import Nav from './components/Nav.vue';
import Modal from './components/Modal/Modal.vue';

// Import CSS
import 'vue-toastification/dist/index.css';
import 'vue-loading-overlay/dist/css/index.css';
import 'vue-virtual-scroller/dist/vue-virtual-scroller.css';
import 'floating-vue/dist/style.css';

// Disable on mobile
FloatingVue.options.themes.tooltip.disabled = window.innerWidth <= 768;

// Register app, components and use plugins
const app = createApp(App, window.initialProps);

app.component('Nav', Nav);
app.component('Modal', Modal);
app.component('RecycleScroller', RecycleScroller);

app.use(i18n);
app.use(router);
app.use(pinia);
app.use(Toast, { position: 'bottom-right' });
app.use(LoadingPlugin);
app.use(FloatingVue);
app.use(installRecaptcha, { sitekey: window.signupCaptcha?.siteKey ?? '' });
app.mount('#app');

window.addEventListener('storage', (event) => {
    if (event.key === catalogueRevisionKey && event.newValue) useTagsStore(pinia).refreshIfLoaded();
});

function clearSession() {
    try {
        // Clear mounted review drafts, then stop watchers before resetting the user.
        useAdminQueueStore().clear('unauthenticated');
        useModalStore().$reset();
        app.unmount();
    } finally {
        useUserStore().$reset();
    }
}
window.addEventListener('olm:session-ended', clearSession, { once: true });
