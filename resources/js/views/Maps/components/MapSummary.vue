<template>
    <div class="summary" @keydown.esc="expanded = false">
        <Transition name="rise">
            <section v-if="expanded && !failed" class="summary-panel" :aria-label="t('map-summary.toggle')">
                <button v-if="error" class="retry" @click="retry++">{{ t('map-summary.retry') }}</button>
                <span v-else-if="!totals">{{ t('map-summary.loading') }}</span>
                <dl v-else>
                    <div v-for="(icon, key) in metrics" :key="key">
                        <dt><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="icon" /></svg>{{ t('map-summary.' + key) }}</dt>
                        <dd>{{ totals[key].toLocaleString(locale) }}</dd>
                    </div>
                </dl>
                <p v-if="outOfSync" class="summary-note">{{ t('map-summary.out-of-sync') }}</p>
            </section>
        </Transition>
        <button
            class="summary-toggle"
            type="button"
            :aria-label="t('map-summary.toggle') + ' · ' + label"
            :aria-expanded="expanded"
            :disabled="failed"
            @click="expanded = !expanded"
        >
            <span class="map-readout__primary">{{ label }}</span>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 15 6-6 6 6" /></svg>
        </button>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { mapRequestHeaders } from '../helpers/pointsHelper.js';

const props = defineProps({ query: String, photoCount: Number, label: String, failed: Boolean });
const emit = defineEmits(['expand']);
const { t, locale } = useI18n();
const metrics = {
    brands: 'M3 3h9l10 10-9 9L3 12Z M8 7a1 1 0 1 0 0 2 1 1 0 1 0 0-2',
    people: 'M8 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2',
    teams: 'M5 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2 M16 4a4 4 0 0 1 0 7 M18 14a5 5 0 0 1 4 5v2',
};
const preference = 'global-map:summary';
const expanded = ref(false);
try {
    expanded.value = localStorage.getItem(preference) === 'open';
} catch { /* Storage is optional. */ }

const totals = ref(null);
const error = ref(false);
const retry = ref(0);
const outOfSync = ref(false);
let loadedQuery = '';
let loadedCount = null;

function reset() {
    totals.value = null;
    loadedQuery = '';
    loadedCount = null;
    error.value = false;
    outOfSync.value = false;
}

watch(expanded, (open) => {
    if (open) emit('expand');
    try {
        localStorage.setItem(preference, open ? 'open' : 'closed');
    } catch { /* Storage is optional. */ }
});

watch([expanded, () => props.query, retry, () => props.failed, () => props.photoCount], async ([open, query, , failed], _, onCleanup) => {
    if (!open || failed) {
        reset();
        return;
    }
    // A move clears the query immediately. Only the settled view can start a request.
    if (!query || (query === loadedQuery && props.photoCount === loadedCount)) return;
    reset();
    if (props.photoCount === 0) {
        totals.value = { brands: 0, people: 0, teams: 0 };
        return;
    }
    const controller = new AbortController();
    onCleanup(() => controller.abort());
    try {
        const response = await fetch('/api/map/summary?' + query, {
            signal: controller.signal,
            headers: mapRequestHeaders(),
        });
        if (!response.ok) throw new Error('Summary unavailable');
        const result = await response.json();
        if (controller.signal.aborted) return;
        if (!['photos', ...Object.keys(metrics)].every(key => Number.isInteger(result[key]) && result[key] >= 0)) {
            throw new Error('Invalid map summary');
        }
        outOfSync.value = result.photos !== props.photoCount;
        loadedQuery = query;
        loadedCount = props.photoCount;
        totals.value = result;
    } catch {
        if (!controller.signal.aborted) error.value = true;
    }
}, { immediate: true });
</script>

<style scoped>
.summary-toggle {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 28px;
    font-weight: 600;
    text-align: left;
}
svg {
    height: 16px;
    width: 16px;
    stroke: #63e993;
    stroke-width: 1.8;
    stroke-linejoin: round;
    stroke-linecap: round;
    fill: none;
    flex-shrink: 0;
}
.summary-toggle svg { transition: transform 160ms ease; }
.summary-toggle[aria-expanded=true] svg { transform: rotate(180deg); }
.summary-panel {
    position: absolute;
    bottom: calc(100% + 6px);
    left: -2px;
    width: min(236px, calc(100vw - 24px));
    padding: 8px 14px;
    border-radius: 10px;
    box-shadow: 0 4px 18px #0003;
    background: #1f2937f7;
    transform-origin: bottom left;
}
dl > div, dt { display: flex; align-items: center; gap: 10px; }
dl > div { justify-content: space-between; padding: 8px 0; }
dl > div + div { border-top: 1px solid #ffffff20; }
dt { color: #e5e7eb; }
dd { font-size: 15px; font-weight: 700; }
.summary-note { margin: 4px 0; color: #fde68a; font-size: 13px; }
.retry { text-decoration: underline; padding: 6px; }
@media (prefers-reduced-motion: no-preference) {
    .rise-enter-active, .rise-leave-active { transition: transform 160ms ease, opacity 160ms ease; }
    .rise-enter-from, .rise-leave-to { transform: translateY(6px) scale(.97); opacity: 0; }
}
</style>
