<template>
    <div v-if="status !== 'ready'" class="shrink-0 bg-slate-800 px-3 py-2 text-center text-sm text-amber-200">
        <p v-if="status === 'loading'" role="status">{{ $t('Loading tag catalogue…') }}</p>
        <p v-else-if="status === 'error'" role="alert">
            {{ $t('Could not load the tag catalogue.') }}
            <button class="ml-2 underline" @click="$emit('retry')">{{ $t('Retry') }}</button>
        </p>
        <p v-else role="alert">{{ $t('Correct or remove the unresolved tag before approving this photo.') }}</p>
    </div>
</template>

<script setup>
defineProps({ status: { type: String, required: true } });
defineEmits(['retry']);
</script>
