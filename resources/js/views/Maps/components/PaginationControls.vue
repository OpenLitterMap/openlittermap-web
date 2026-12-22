<template>
    <div class="pagination-controls">
        <button
            class="pagination-btn" type="button" :aria-label="t('map-overview.previous')"
            :disabled="isLoading || currentPage <= 1" @click="$emit('previous')"
        >
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m12 5-5 5 5 5" /></svg>
        </button>
        <div class="pagination-info">
            {{ t('map-overview.page', { page: currentPage, total: totalPages }) }}
            <span v-if="range">{{ range }}</span>
        </div>
        <button
            class="pagination-btn" type="button" :aria-label="t('map-overview.next')"
            :disabled="isLoading || currentPage >= totalPages" @click="$emit('next')"
        >
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m8 5 5 5-5 5" /></svg>
        </button>
    </div>
</template>

<script setup>
import { useI18n } from 'vue-i18n';

defineProps({ currentPage: Number, totalPages: Number, isLoading: Boolean, range: String });
defineEmits(['previous', 'next']);
const { t } = useI18n();
</script>

<style scoped>
.pagination-controls {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 5px;
    border-top: var(--rule);
    padding: 7px 10px;
}
.pagination-btn {
    display: grid;
    place-items: center;
    flex: none;
    width: 36px;
    height: 36px;
    border-radius: 9px;
    background: #ffffff10;
    color: var(--accent);
}
.pagination-btn:disabled { opacity: .35; cursor: default; }
.pagination-btn:hover:enabled { background: #ffffff20; }
.pagination-btn:focus-visible { outline: 2px solid var(--accent); }
svg { width: 18px; height: 18px; stroke: currentColor; stroke-width: 2; stroke-linecap: round; fill: none; }
.pagination-info { text-align: center; font-weight: 600; }
.pagination-info span { display: block; color: var(--muted); font-size: 11px; font-weight: 400; }
</style>
