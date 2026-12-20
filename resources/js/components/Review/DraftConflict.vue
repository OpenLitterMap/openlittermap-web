<template>
    <section class="min-h-0 overflow-auto p-4 text-sm text-slate-100">
        <p role="alert" class="text-amber-300">
            {{ $t('This photo changed while you were editing. Compare your draft with the latest saved tags.') }}
        </p>
        <div v-for="group in groups" :key="group.label" class="mt-4">
            <h3 class="font-semibold">{{ $t(group.label) }}</h3>
            <p v-if="!group.tags.length">{{ $t('No tags') }}</p>
            <ul class="divide-y divide-white/10">
                <li v-for="tag in group.tags" :key="tag.id" class="py-2 break-words">
                    {{ tag.quantity }} × {{ describe(tag) }}
                    <span class="block text-slate-400">{{
                        $t(tag.pickedUp == null ? 'Unknown' : tag.pickedUp ? 'Picked up' : 'Still there')
                    }}</span>
                </li>
            </ul>
        </div>
        <button class="mt-4 rounded-lg bg-sky-700 px-3 py-2 font-semibold hover:bg-sky-600" @click="drafts.keepDraft">
            {{ $t('Keep my draft') }}
        </button>
    </section>
</template>
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatKey, typeLabel } from '@/composables/tagging/useTagSearch';
const { t } = useI18n();
const props = defineProps({ drafts: Object });
const groups = computed(() => [
    { label: 'Your draft', tags: props.drafts.activeTags.value },
    { label: 'Latest saved tags', tags: props.drafts.savedTags.value },
]);
const brand = (item) => item && formatKey(item.key) + (item.quantity ? ' ×' + item.quantity : '');
function describe(tag) {
    return [
        formatKey(tag.categoryKey),
        formatKey(tag.object?.key),
        typeLabel(tag, t),
        tag.key,
        brand(tag.brand),
        formatKey(tag.material?.key),
        ...tag.brands.map(brand),
        ...tag.materials.map((item) => formatKey(item.key)),
        ...tag.customTags,
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>
