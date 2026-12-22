<template>
    <footer
        class="flex shrink-0 items-center gap-3 overflow-x-auto bg-slate-800 px-3 py-1 text-xs text-slate-300 whitespace-nowrap"
    >
        <label v-if="ids.length" class="flex items-center gap-2 text-amber-200">
            {{ $t('Unsaved drafts') }} ({{ ids.length }})
            <select
                class="rounded border-0 bg-slate-700 pl-2 pr-7 py-1 text-xs"
                :disabled="busy"
                :value="ids.includes(currentId) ? currentId : ''"
                @change="$emit('jump', Number($event.target.value))"
            >
                <option disabled value="">{{ $t('Go to photo') }}</option>
                <option v-for="id in ids" :key="id" :value="id">#{{ id }}</option>
            </select>
        </label>
        <button
            v-if="draftPhotoId"
            :disabled="busy"
            class="text-sky-300 underline"
            @click="$emit('clear-draft-filter')"
        >
            {{ $t('Clear photo filter') }} #{{ draftPhotoId }}
        </button>
        <slot />
        <span class="ml-auto font-medium">{{ $t('This session') }}</span>
        <span v-for="(count, label) in counts" :key="label" class="tabular-nums">{{ $t(label) }} {{ count }}</span>
    </footer>
</template>

<script setup>
defineProps({ ids: Array, draftPhotoId: Number, currentId: Number, busy: Boolean, counts: Object });
defineEmits(['jump', 'clear-draft-filter']);
</script>
