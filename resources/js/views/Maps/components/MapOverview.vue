<template>
    <aside class="map-controls" :aria-label="t('map-overview.label')" @keydown.esc="closeDetails">
        <div
            class="map-readout"
            :class="{ 'map-readout--dim': loading }"
        >
            <MapYearPicker
                :year="year"
                :has-date-range="hasDateRange"
                @change="$emit('year', $event)"
                @open="atPoints && $emit('expand')"
            />
            <div class="overview-header">
                <div class="overview-row">
                    <button
                        ref="toggle"
                        class="overview-counts"
                        type="button"
                        :aria-expanded="expanded"
                        :aria-controls="expanded ? 'map-overview-details' : undefined"
                        :aria-label="t(detailsLabel) + ' · ' + label"
                        @click="toggleDetails"
                    >
                        <svg class="chart-icon" viewBox="0 0 20 20" aria-hidden="true">
                            <path d="M3 16v-5m5 5V4m5 12V8m5 8V6" />
                        </svg>
                        <span class="map-readout__primary" role="status" :aria-busy="loading">{{ label }}</span>
                        <svg class="disclosure" viewBox="0 0 20 20" aria-hidden="true">
                            <path d="m5 12 5-5 5 5" />
                        </svg>
                    </button>
                    <button v-if="failed" type="button" class="year-retry" @click="$emit('retry')">
                        {{ t('map-years.retry') }}
                    </button>
                </div>
                <p v-if="invalidYear" class="map-readout__secondary">{{ t('map-years.invalid') }}</p>
                <p v-if="!paged && lines.secondary" class="map-readout__secondary">{{ lines.secondary }}</p>
            </div>

            <div v-if="expanded" class="overview-details" id="map-overview-details">
                <MapSummary
                    v-if="summaryEnabled && !failed"
                    :totals="totals"
                    :error="summaryError"
                    @retry="retrySummary"
                />
                <MapYears :year="year" @change="$emit('year', $event)" />
            </div>

            <PaginationControls
                v-if="paged"
                :current-page="currentPage"
                :total-pages="totalPages"
                :is-loading="loading"
                :range="lines.secondary"
                @previous="$emit('page', -1)"
                @next="$emit('page', 1)"
            />
        </div>
    </aside>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { MAP_SUMMARY_ENABLED as summaryEnabled } from '../helpers/constants.js';
import { useMapSummary } from '../helpers/useMapSummary.js';
import { readoutLines } from '../helpers/clustersHelper.js';
import MapYears from './MapYears.vue';
import MapYearPicker from './MapYearPicker.vue';
import MapSummary from './MapSummary.vue';
import PaginationControls from './PaginationControls.vue';

const props = defineProps({
    readout: { type: Object, required: true },
    year: Number,
    hasDateRange: Boolean,
    invalidYear: Boolean,
    query: String,
    loading: Boolean,
    atPoints: Boolean,
    currentPage: Number,
    totalPages: Number,
});
const emit = defineEmits(['expand', 'year', 'page', 'retry']);
const { t, locale } = useI18n();
const detailsLabel = summaryEnabled ? 'map-overview.details' : 'map-years.timeline';
const failed = computed(() => props.readout.state === 'failed');
const paged = computed(() => !failed.value && props.totalPages > 1);
const expanded = ref(false);
const toggle = ref(null);

const preference = summaryEnabled ? 'global-map:overview' : 'global-map:timeline';
try {
    expanded.value = localStorage.getItem(preference) === 'open';
} catch { /* Storage is optional. */ }

const { totals, summaryError, retrySummary } = useMapSummary(
    () => props.query,
    () => props.readout.dataPoints,
);
const format = computed(() => new Intl.NumberFormat(locale.value));
const lines = computed(() => {
    const { state } = props.readout;
    if (state === 'loading') return { primary: [t('map-years.loading')] };
    if (props.year && (state === 'empty' || state === 'empty-filtered' || failed.value)) {
        const key = failed.value ? 'failed' : 'empty';
        return { primary: [t('map-years.' + key, { year: props.year })] };
    }
    // The expanded panel already shows brands alongside people and teams.
    const brands = expanded.value ? undefined : totals.value?.brands;
    return readoutLines(props.readout, t, n => format.value.format(n), brands);
});
const label = computed(() => lines.value.primary.join(' · '));

// A restored overview needs the same space as one opened manually.
function makeRoom() {
    if (expanded.value && props.atPoints) emit('expand');
}
onMounted(makeRoom);
watch(() => props.atPoints, makeRoom, { flush: 'post' });

function toggleDetails() {
    expanded.value = !expanded.value;
    makeRoom();
    try {
        localStorage.setItem(preference, expanded.value ? 'open' : 'closed');
    } catch { /* Storage is optional. */ }
}

function closeDetails() {
    if (expanded.value) {
        toggleDetails();
        toggle.value?.focus();
    }
}
</script>

<style scoped>
.map-controls {
    --accent: #76efae;
    --muted: #c0cbd8;
    --rule: 1px solid #ffffff20;
    position: absolute;
    z-index: 999;
    left: 14px;
    bottom: 24px;
    max-width: calc(100% - 28px);
    transition: left .25s ease;
}
.map-controls--drawer {
    left: 414px;
    max-width: calc(100% - 428px);
}
.map-readout {
    width: 332px;
    max-width: 100%;
    display: flex;
    flex-direction: column;
    max-height: calc(100dvh - var(--drawer-height) - 114px);
    overflow: auto;
    overscroll-behavior: contain;
    color: #f8fafc;
    background: #172332f7;
    border: 1px solid #ffffff26;
    border-radius: 15px;
    box-shadow: 0 5px 18px #091c3633, 0 1px 3px #091c3629;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
    line-height: 1.35;
}
.overview-details {
    overflow-y: auto;
    flex: 0 1 auto;
    min-height: 0;
    scrollbar-width: thin;
    animation: reveal .18s ease-out;
}
@keyframes reveal {
    from { opacity: 0; }
}
.map-readout > :not(.overview-details) { flex-shrink: 0; }
.overview-header { padding: 6px 8px 6px 14px; }
.overview-row, button {
    display: flex;
    align-items: center;
}
button {
    min-height: 36px;
    border-radius: 8px;
    color: inherit;
    font: inherit;
    cursor: pointer;
}
button:hover { background: #ffffff10; }
button:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
svg { flex: none; width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linejoin: round; stroke-linecap: round; }
.overview-counts {
    flex: 1;
    gap: 9px;
    text-align: left;
    padding: 0 4px;
    margin-left: -4px;
    min-width: 0;
}
.map-readout__primary { text-wrap: balance; font-weight: 600; transition: opacity .16s; }
.map-readout--dim .map-readout__primary { opacity: .65; }
.chart-icon { color: var(--accent); stroke-width: 2.4; }
.disclosure { margin-left: auto; color: var(--accent); transition: transform .18s; }
.overview-counts[aria-expanded=true] .disclosure { transform: rotate(180deg); }
.map-readout__secondary { font-size: 12px; color: var(--muted); padding: 0 6px 6px 0; }
.year-retry { padding: 0 6px; color: var(--accent); }
@media (max-width: 768px) {
    .map-readout { max-height: max(0px, calc(100dvh - var(--drawer-height) - 182px)); }
    .map-controls, .map-controls--drawer {
        position: fixed;
        left: 10px;
        bottom: calc(var(--drawer-height) + 22px);
        max-width: calc(100vw - 20px);
        transition: bottom .3s ease;
    }
}
@media (max-width: 350px) {
    .chart-icon { display: none; }
}
@media (prefers-reduced-motion: reduce) {
    .overview-details, .map-controls, .disclosure { animation: none; transition: none; }
}
</style>
