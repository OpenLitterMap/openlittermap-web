<template>
    <section class="year-chart" aria-labelledby="map-timeline-title">
        <div class="chart-caption">
            <h3 id="map-timeline-title">{{ t('map-years.world') }}</h3>
            <span v-if="detail">{{ detail.year }} · <strong>{{ detail.photos.toLocaleString(locale) }}</strong></span>
            <span v-else>{{ MAP_YEARS.join('–') }}</span>
        </div>
        <button v-if="error" class="retry-years" type="button" @click="load">{{ t('map-years.retry') }}</button>
        <span v-else-if="!rows" role="status">{{ t('map-years.loading') }}</span>
        <div v-else class="year-bars" @mouseleave="preview = null" @focusout="preview = null">
            <button
                v-for="row in rows"
                :key="row.year"
                type="button"
                :aria-label="row.year + ' · ' + t('readout.data-points', { n: row.photos.toLocaleString(locale) }, row.photos)"
                :aria-pressed="year === row.year"
                @mouseenter="preview = row"
                @focus="preview = row"
                @click="emit('change', row.year)"
            >
                <span class="bar" :style="{ height: (row.photos / peak) * 54 + 'px' }"></span>
                <span class="bar-year">{{ String(row.year).slice(-2) }}</span>
            </button>
        </div>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { MAP_YEARS } from '../helpers/constants.js';

const { t, locale } = useI18n();
const props = defineProps({ year: Number });
const emit = defineEmits(['change']);
const rows = ref(null);
const preview = ref(null);
const error = ref(false);
const peak = computed(() => Math.max(1, ...rows.value.map(row => row.photos)));
const detail = computed(() => preview.value ?? rows.value?.find(row => row.year === props.year));
let request;

async function load() {
    const controller = new AbortController();
    request = controller;
    error.value = false;
    rows.value = null;
    preview.value = null;
    try {
        const response = await fetch('/api/clusters/years', { signal: controller.signal, headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (!Array.isArray(data) || !data.length || !data.every(row =>
            Number.isInteger(row.year) && Number.isInteger(row.photos) && row.photos >= 0
        )) throw new Error('Invalid timeline');
        if (!controller.signal.aborted) rows.value = data;
    } catch {
        if (!controller.signal.aborted) error.value = true;
    }
}

onMounted(load);
onBeforeUnmount(() => request?.abort());
</script>

<style scoped>
.year-chart {
    padding: 13px 14px 10px;
    min-height: 128px;
    border-top: var(--rule);
    color: var(--muted);
    font-size: 12px;
}
.chart-caption { display: flex; align-items: baseline; flex-wrap: wrap; justify-content: space-between; margin-bottom: 7px; }
h3 { color: white; font-size: 13px; font-weight: 600; }
strong, .retry-years { color: var(--accent); }
.retry-years { text-decoration: underline; min-height: 36px; }
.year-bars { display: flex; overflow-x: auto; scrollbar-width: thin; }
.year-bars button {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    min-width: 26px;
    height: 84px;
    gap: 5px;
    border-radius: 6px;
    font-size: 11px;
}
.year-bars button:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
.bar { width: 54%; background: linear-gradient(#a7bdd3, #64809c); border-radius: 4px 4px 1px 1px; }
.bar-year { width: 100%; line-height: 21px; border-radius: 5px; font-size: 11px; font-weight: 550; }
.year-bars button[aria-pressed=true] { background: #76efae12; }
.year-bars button[aria-pressed=true] .bar-year { color: #10291f; background: var(--accent); font-weight: 750; }
.year-bars button:is(:hover, :focus-visible) { background: #ffffff10; }
.year-bars button:is(:hover, :focus-visible, [aria-pressed=true]) { color: var(--accent); font-weight: 700; }
.year-bars button:is(:hover, :focus-visible, [aria-pressed=true]) .bar { background: var(--accent); }
</style>
