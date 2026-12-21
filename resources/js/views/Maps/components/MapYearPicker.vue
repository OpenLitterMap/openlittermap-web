<template>
    <div
        ref="picker" class="year-controls" role="group" :aria-label="t('map-years.label')"
        @keydown.esc="escape" @focusout="leave"
    >
        <div class="year-toolbar">
            <button
                type="button" class="all-years" :aria-pressed="!year && !hasDateRange"
                @click="choose(null)"
            >
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <rect x="3" y="5" width="18" height="16" rx="3" />
                    <path d="M7 3v4m10-4v4M3 10h18" />
                </svg>
                {{ t('map-years.all') }}
            </button>
            <div class="year-picker">
                <button
                    type="button" :disabled="year === first" :aria-label="t('map-years.previous')"
                    @click="choose(year ? year - 1 : last)"
                >
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m12 5-5 5 5 5" /></svg>
                </button>
                <button
                    ref="trigger" class="year-trigger" type="button" :class="{ selected: year }"
                    :aria-label="year ? t('map-years.label') + ' ' + year : t('map-years.label')"
                    :aria-expanded="open" aria-controls="map-year-options" @click="toggle"
                    @keydown.down.prevent="show"
                >
                    {{ year || t('map-years.pick') }}
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 8 5 5 5-5" /></svg>
                </button>
                <button
                    type="button" :disabled="year === last" :aria-label="t('map-years.next')"
                    @click="choose(year ? year + 1 : first)"
                >
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m8 5 5 5-5 5" /></svg>
                </button>
            </div>
        </div>
        <div v-show="open" ref="options" id="map-year-options" class="year-options" @keydown="navigate">
            <button
                v-for="value in years" :key="value" type="button" :value="value"
                :aria-pressed="year === value" @click="choose(value, true)"
            >{{ value }}</button>
        </div>
    </div>
</template>

<script setup>
import { nextTick, onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { MAP_YEARS } from '../helpers/constants.js';

const props = defineProps({ year: Number, hasDateRange: Boolean });
const emit = defineEmits(['change', 'open']);
const { t } = useI18n();
const [first, last] = MAP_YEARS;
const years = Array.from({ length: last - first + 1 }, (_, index) => last - index);
const picker = ref(null);
const trigger = ref(null);
const options = ref(null);
const open = ref(false);
const columns = 5;

function leave(event) {
    if (!picker.value.contains(event.relatedTarget ?? event.target)) close();
}

function close() {
    open.value = false;
    document.removeEventListener('pointerdown', leave, true);
}
onBeforeUnmount(close);

function show() {
    open.value = true;
    emit('open');
    document.addEventListener('pointerdown', leave, true);
    nextTick(() => options.value?.children[last - (props.year || last)]?.focus());
}

function toggle() {
    if (open.value) close();
    else show();
}

function choose(value, restoreFocus = false) {
    close();
    if (restoreFocus) trigger.value.focus();
    emit('change', value);
}

function escape(event) {
    if (!open.value) return;
    event.stopPropagation();
    close();
    trigger.value.focus();
}

function navigate(event) {
    const index = years.indexOf(Number(event.target.value));
    const next = {
        ArrowLeft: index - 1, ArrowRight: index + 1,
        ArrowUp: index - columns, ArrowDown: index + columns,
        Home: 0, End: years.length - 1,
    }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    event.currentTarget.children[next]?.focus();
}
</script>

<style scoped>
.year-controls {
    padding: 11px 12px;
    border-bottom: var(--rule);
    background: #ffffff04;
}
.year-toolbar { display: grid; grid-template-columns: 1fr 1.65fr; gap: 10px; }
.year-picker {
    display: grid;
    grid-template-columns: 40px 1fr 40px;
    background: #0b152266;
    box-shadow: inset 0 0 0 1px #ffffff18;
    border-radius: 10px;
}
button {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 40px;
    border-radius: 9px;
    color: #e4edf7;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
}
button:hover:enabled { background: #ffffff14; }
button:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
button:disabled { opacity: .3; cursor: default; }
svg { width: 17px; height: 17px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linejoin: round; stroke-linecap: round; }
.all-years, .year-trigger, .year-options button {
    background: #ffffff0d;
    box-shadow: inset 0 0 0 1px #ffffff12;
}
.year-trigger { font-size: 15px; }
.year-trigger svg { width: 15px; color: var(--accent); }
.year-trigger[aria-expanded=true] svg { transform: rotate(180deg); }
.all-years[aria-pressed=true], .year-trigger.selected {
    background: #76efae20;
    box-shadow: inset 0 0 0 1px #76efae55;
    color: var(--accent);
}
.year-options {
    display: grid;
    grid-template-columns: repeat(v-bind(columns), 1fr);
    gap: 6px;
    margin-top: 10px;
    max-height: 178px;
    overflow-y: auto;
}
.year-options button[aria-pressed=true] {
    color: #10291f;
    background: var(--accent);
    font-weight: 750;
}
.year-options button[aria-pressed=true]:focus-visible { outline-color: #10291f; outline-offset: -4px; }
</style>
