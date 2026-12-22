<template>
    <section class="summary-panel" :aria-label="t('map-summary.toggle')">
        <button v-if="error" type="button" class="retry" @click="retry++">{{ t('map-summary.retry') }}</button>
        <span v-else-if="!totals" role="status">{{ t('map-summary.loading') }}</span>
        <dl v-else>
            <div v-for="(icon, key) in metrics" :key="key">
                <dt>{{ t('map-summary.' + key) }}</dt>
                <dd>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="icon" /></svg>
                    {{ totals[key].toLocaleString(locale) }}
                </dd>
            </div>
        </dl>
    </section>
</template>

<script setup>
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { mapRequestHeaders } from '../helpers/pointsHelper.js';

const props = defineProps({ query: String, photoCount: Number });
const { t, locale } = useI18n();
const metrics = {
    brands: 'M3 3h9l10 10-9 9L3 12Z M8 7a1 1 0 1 0 0 2 1 1 0 1 0 0-2',
    people: 'M8 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2',
    teams: 'M5 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2 M16 4a4 4 0 0 1 0 7 M18 14a5 5 0 0 1 4 5v2',
};

const totals = ref(null);
const error = ref(false);
const retry = ref(0);
let loadedQuery = '';
let loadedCount = null;

function reset() {
    totals.value = null;
    loadedQuery = '';
    loadedCount = null;
    error.value = false;
}

watch([() => props.query, retry, () => props.photoCount], async ([query], _, onCleanup) => {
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
        loadedQuery = query;
        loadedCount = props.photoCount;
        totals.value = result;
    } catch {
        if (!controller.signal.aborted) error.value = true;
    }
}, { immediate: true });
</script>

<style scoped>
.summary-panel {
    border-top: var(--rule);
    padding: 12px 14px 14px;
    min-height: 68px;
    font-size: 12px;
    color: var(--muted);
}
dl { display: grid; grid-template-columns: 1.2fr 1.1fr .9fr; }
dl > div { display: flex; flex-direction: column-reverse; gap: 2px; justify-content: flex-end; }
dl > div + div { border-left: var(--rule); padding-left: 12px; }
dd { display: flex; align-items: center; gap: 6px; color: white; font-size: 17px; font-weight: 650; }
svg { flex: none; width: 16px; height: 16px; stroke: var(--accent); stroke-width: 1.8; stroke-linejoin: round; fill: none; }
.retry { color: var(--accent); text-decoration: underline; min-height: 34px; }
@media (max-width: 350px) {
    dl > div + div { padding-left: 8px; }
    dd { font-size: 16px; }
}
</style>
