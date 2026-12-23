<template>
    <section class="summary-panel" :aria-label="t('map-summary.toggle')">
        <button v-if="error" type="button" class="retry" @click="$emit('retry')">{{ t('map-summary.retry') }}</button>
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
import { useI18n } from 'vue-i18n';

defineProps({ totals: Object, error: Boolean });
defineEmits(['retry']);
const { t, locale } = useI18n();
const metrics = {
    brands: 'M3 3h9l10 10-9 9L3 12Z M8 7a1 1 0 1 0 0 2 1 1 0 1 0 0-2',
    people: 'M8 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2',
    teams: 'M5 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0 M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2 M16 4a4 4 0 0 1 0 7 M18 14a5 5 0 0 1 4 5v2',
};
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
