<template>
    <div class="flex flex-wrap gap-1.5 items-center text-xs">
        <span
            class="px-2 py-1 font-semibold rounded-md"
            :class="
                verified
                    ? 'bg-emerald-100 text-emerald-900'
                    : photo.status === 'untagged'
                      ? 'bg-amber-100 text-amber-950'
                      : 'bg-slate-100 text-slate-800'
            "
        >
            <span v-if="verified" aria-hidden="true">✓ </span>{{ $t(labels[photo.status] || 'Unverified') }}
        </span>
        <time
            v-if="verified && date"
            :datetime="date"
            :title="new Date(date).toLocaleString(undefined, { timeZoneName: 'short' })"
        >
            {{ new Date(date).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) }}
        </time>
        <span v-if="detail">· {{ photo.is_public ? $t('Public') : $t('Private') }}</span>
        <span v-if="detail && photo.status === 'unverified' && !photo.is_public" class="basis-full">
            {{ $t('Private photos stay out of community review.') }}
        </span>
    </div>
</template>
<script setup>
import { computed } from 'vue';
const props = defineProps({ photo: { type: Object, required: true }, detail: Boolean });
const labels = {
    untagged: 'Not tagged yet',
    pending: 'Awaiting review',
    teacher_pending: 'Awaiting teacher review',
    teacher_approved: 'Teacher approved',
    verified: 'Verified',
    unverified: 'Tagged · Unverified',
};
const verified = computed(() => ['teacher_approved', 'verified'].includes(props.photo.status));
const date = computed(() => props.photo.team_approved_at ?? props.photo.approved_at);
</script>
