<template>
    <div class="flex flex-wrap items-center gap-1.5 text-sm" role="group" :aria-label="$t('Filter uploads')">
        <select
            class="md:hidden min-w-0 flex-1 bg-slate-800 rounded-lg p-2 text-white"
            :disabled="disabled"
            :value="view"
            :aria-label="$t('View uploads')"
            @change="$emit('change', $event.target.value)"
        >
            <option v-for="(label, name) in uploadViews" :key="name" :value="name">{{ $t(label) }}</option>
        </select>
        <button
            v-for="(label, name) in uploadViews"
            :key="name"
            :class="[
                name !== 'untagged' && 'hidden md:inline-flex',
                view === name
                    ? 'bg-emerald-700 border-emerald-600 text-white font-semibold'
                    : 'border-slate-400/40 hover:underline',
            ]"
            class="rounded-lg border px-3 py-2 items-center disabled:opacity-60"
            :aria-pressed="view === name"
            :disabled="disabled"
            @click="$emit('change', name)"
        >
            {{ $t(label) }}
            <span v-if="name === 'untagged'" class="tabular-nums ml-1" aria-live="polite"
                >({{ count?.toLocaleString() ?? '…' }})</span
            >
        </button>
    </div>
</template>

<script setup>
import { uploadViews } from '@/stores/photos/selection';
defineProps({ view: String, count: Number, disabled: Boolean });
defineEmits(['change']);
</script>
