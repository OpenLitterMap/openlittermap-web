<template>
    <aside v-if="!atPoints" class="map-controls" :aria-label="t('map-overview.label')" @keydown.esc="collapse">
        <button
            v-if="minimized"
            ref="restore"
            type="button"
            class="overview-restore"
            :aria-label="t('map-overview.restore')"
            :title="t('map-overview.restore')"
            @click="setSize('closed')"
        >
            <svg viewBox="0 0 20 20" aria-hidden="true">
                <path d="M3 16v-5m5 5V4m5 12V8m5 8V6" />
            </svg>
        </button>
        <div
            v-else
            class="map-readout"
            :class="{ 'map-readout--dim': loading }"
        >
            <MapYearPicker
                :year="year"
                :has-date-range="hasDateRange"
                @change="$emit('year', $event)"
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
                        @click="setSize(expanded ? 'closed' : 'open')"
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
                    <button
                        v-if="!expanded"
                        type="button"
                        class="overview-minimize"
                        :aria-label="t('map-overview.minimize')"
                        :title="t('map-overview.minimize')"
                        @click="collapse"
                    >
                        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h12" /></svg>
                    </button>
                </div>
                <p v-if="invalidYear" class="map-readout__secondary">{{ t('map-years.invalid') }}</p>
                <p v-if="lines.secondary" class="map-readout__secondary">{{ lines.secondary }}</p>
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
        </div>
    </aside>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { MAP_SUMMARY_ENABLED as summaryEnabled } from '../helpers/constants.js';
import { useMapSummary } from '../helpers/useMapSummary.js';
import { readoutLines } from '../helpers/clustersHelper.js';
import MapYears from './MapYears.vue';
import MapYearPicker from './MapYearPicker.vue';
import MapSummary from './MapSummary.vue';

const props = defineProps({
    readout: { type: Object, required: true },
    year: Number,
    hasDateRange: Boolean,
    invalidYear: Boolean,
    query: String,
    loading: Boolean,
    atPoints: Boolean,
});
defineEmits(['year', 'retry']);
const { t, locale } = useI18n();
const detailsLabel = summaryEnabled ? 'map-overview.details' : 'map-years.timeline';
const failed = computed(() => props.readout.state === 'failed');
const size = ref('closed');
const expanded = computed(() => size.value === 'open');
const minimized = computed(() => size.value === 'minimized');
const toggle = ref(null);
const restore = ref(null);

const preference = summaryEnabled ? 'global-map:overview' : 'global-map:timeline';
try {
    const saved = localStorage.getItem(preference);
    if (saved === 'open' || saved === 'minimized') size.value = saved;
} catch { /* Storage is optional. */ }

const { totals, summaryError, retrySummary } = useMapSummary(
    () => props.atPoints || minimized.value ? '' : props.query,
    () => props.readout.dataPoints,
);
const format = computed(() => new Intl.NumberFormat(locale.value));
const lines = computed(() => {
    // The expanded panel already shows brands alongside people and teams.
    const brands = expanded.value ? undefined : totals.value?.brands;
    return readoutLines(props.readout, t, n => format.value.format(n), brands, props.year);
});
const label = computed(() => lines.value.primary.join(' · '));

async function setSize(value) {
    size.value = value;
    try {
        localStorage.setItem(preference, value);
    } catch { /* Storage is optional. */ }
    await nextTick();
    (minimized.value ? restore : toggle).value?.focus();
}

function collapse() {
    if (!minimized.value) setSize(expanded.value ? 'closed' : 'minimized');
}
</script>

<style scoped>
.map-controls {
    position: absolute;
    z-index: 999;
    left: 14px;
    bottom: 24px;
    max-width: calc(100% - 28px);
}
.map-readout, .overview-restore {
    background: #172332f7;
    border: 1px solid #ffffff26;
    border-radius: 15px;
    box-shadow: 0 5px 18px #091c3633, 0 1px 3px #091c3629;
}
.map-readout {
    width: 332px;
    max-width: 100%;
    display: flex;
    flex-direction: column;
    max-height: calc(100dvh - 114px);
    overflow: auto;
    overscroll-behavior: contain;
    color: #f8fafc;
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
.overview-minimize, .overview-restore { justify-content: center; color: var(--accent); }
.overview-minimize { flex: none; width: 36px; margin-left: 4px; }
.overview-restore { width: 44px; height: 44px; border-radius: 12px; }
.overview-restore svg { width: 22px; height: 22px; stroke-width: 2.4; }
.overview-restore:hover { background: #26394d; }
.disclosure { margin-left: auto; color: var(--accent); transition: transform .18s; }
.overview-counts[aria-expanded=true] .disclosure { transform: rotate(180deg); }
.map-readout__secondary { font-size: 12px; color: var(--muted); padding: 0 6px 6px 0; }
.year-retry { padding: 0 6px; color: var(--accent); }
@media (max-width: 768px) {
    .map-readout { max-height: max(0px, calc(100dvh - 182px)); }
    .map-controls {
        position: fixed;
        left: 10px;
        bottom: 22px;
        max-width: calc(100vw - 20px);
    }
}
@media (max-width: 350px) {
    .chart-icon { display: none; }
}
@media (prefers-reduced-motion: reduce) {
    .overview-details, .disclosure { animation: none; transition: none; }
}
</style>
