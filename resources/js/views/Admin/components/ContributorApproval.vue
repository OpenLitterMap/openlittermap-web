<template>
    <div v-if="run" class="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 bg-slate-800 px-3 py-2 text-sm">
        <span role="status" class="tabular-nums">
            <strong
                >#{{ userId }} ·
                {{
                    run.state === 'paused' ? $t('Paused') : run.state === 'completed' ? $t('Complete') : $t('Reviewing')
                }}</strong
            >
            · {{ (run.approved + run.skipped).toLocaleString() }} of {{ run.total.toLocaleString() }} checked ·
            {{ run.approved.toLocaleString() }} approved · {{ run.skipped.toLocaleString() }} skipped
            <template v-if="run.state === 'completed'"> · Email {{ run.mail_status }}</template>
        </span>
        <span v-if="run.state === 'paused'" class="text-amber-200">
            {{ pauseReasons[run.pause_reason] && $t(pauseReasons[run.pause_reason]) }}
            {{ run.granted_trust ? $t('Trust was granted.') : '' }}
            {{ run.approved ? $t('Earlier approvals still apply.') : '' }}
        </span>
        <span v-if="run.mail_status === 'unknown'" class="text-amber-200">{{
            $t('Check provider records before resending.')
        }}</span>
        <span v-if="pollError" class="text-amber-200">{{ $t('Reconnecting…') }}</span>
        <button
            v-if="run.state === 'paused' && run.admin_id === store.reviewerId"
            class="text-sky-300 underline disabled:opacity-50"
            :disabled="disabled || working"
            @click="submit('resume')"
        >
            {{ $t('Resume review') }}
        </button>
        <button
            v-if="run.state === 'paused'"
            :disabled="working || disabled"
            class="text-sky-300 underline disabled:opacity-50"
            @click="finish"
        >
            {{ $t('End review') }}
        </button>
        <button
            v-if="run.mail_status === 'failed'"
            class="text-sky-300 underline"
            :disabled="working"
            @click="submit('retry-mail')"
        >
            {{ $t('Retry email') }}
        </button>
        <button
            v-if="!store.filters.user_id"
            class="text-sky-300 underline"
            :disabled="working"
            @click="$emit('dismiss')"
        >
            {{ $t('Dismiss') }}
        </button>
        <button v-else class="text-sky-300 underline" :disabled="working || busy" @click="$emit('clear')">
            {{ $t('Clear all filters') }}
        </button>
    </div>

    <dialog
        v-if="preview"
        ref="dialog"
        aria-labelledby="approval-title"
        @cancel.prevent="cancel"
        class="m-auto w-full max-w-lg rounded-xl border border-slate-600 bg-slate-800 p-6 text-slate-100 shadow-xl backdrop:bg-black/70"
    >
        <h2 id="approval-title" class="text-lg font-semibold break-words">
            {{ preview.was_trusted ? $t('Approve photos for') : $t('Trust') }}
            {{ photo?.user?.username || photo?.user?.name || 'contributor' }} (#{{ userId }}){{
                preview.was_trusted
                    ? '?'
                    : preview.total === 1
                      ? ' and approve one photo?'
                      : ' and approve up to ' + preview.total.toLocaleString() + ' photos?'
            }}
        </h2>
        <div v-if="sampleTags" class="mt-4 text-sm">
            <p class="mb-2 font-semibold">{{ $t('Review sample') }} #{{ photo.id }}</p>
            <img
                class="w-full max-h-[42dvh] object-contain bg-slate-950"
                :src="resolvePhotoUrl(photo.filename)"
                :alt="$t('Photo') + ' #' + photo.id"
                @load="sampleStatus = 'ready'"
                @error="sampleStatus = 'error'"
            />
            <p v-if="sampleStatus === 'error'" role="alert" class="text-amber-200">
                {{ $t('Original unavailable. Open another photo to review this contributor.') }}
            </p>
            <p v-for="tag in sampleTags" :key="tag.id" class="break-words">
                {{ tag.quantity }}× {{ describeTag(tag, $t) }}
                <span v-if="tag.pickedUp" class="text-emerald-300"> · {{ $t('Picked up') }}</span>
            </p>
        </div>
        <div class="my-4 space-y-3 text-sm leading-6 text-slate-300">
            <p class="font-semibold text-amber-200">
                {{ $t('This includes deselected photos and photos outside the current country filter.') }}
            </p>
            <p>
                Your filters match {{ store.photos.total.toLocaleString() }}
                {{ store.photos.total === 1 ? $t('photo') : $t('photos') }}. This covers up to
                <strong class="text-white"
                    >{{ preview.total.toLocaleString() }} pending public
                    {{ preview.total === 1 ? $t('photo') : $t('photos') }}</strong
                >
                {{
                    $t(
                        'across every page, country, state and date. Photos that change before approval will be skipped.'
                    )
                }}
            </p>
            <p v-if="!preview.was_trusted">
                {{
                    $t(
                        'Trust starts with the first approval. Future eligible tags will be approved automatically. Removing trust later won’t undo approvals.'
                    )
                }}
            </p>
            <p>{{ $t('We’ll send one email with the final count if any photos are approved.') }}</p>
        </div>
        <div class="flex justify-end gap-3 text-sm font-medium">
            <button
                ref="cancelButton"
                autofocus
                class="rounded-md bg-slate-700 px-4 py-2"
                :disabled="working"
                @click="cancel"
            >
                {{ $t('Cancel') }}
            </button>
            <button
                class="rounded-md bg-emerald-700 px-4 py-2 text-white disabled:opacity-50"
                :disabled="working || disabled || !canConfirm"
                @click="submit('confirm')"
            >
                {{ preview.was_trusted ? $t('Approve up to') : $t('Trust & approve up to') }}
                {{ preview.total.toLocaleString() }}
            </button>
        </div>
    </dialog>
</template>

<script setup>
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { describeTag } from '@/composables/tagging/useTagSearch';
import { useContributorApproval } from '@/composables/useContributorApproval';

const props = defineProps({
    busy: Boolean,
    userId: Number,
    photo: Object,
    sampleTags: Array,
    photoReady: Boolean,
    disabled: Boolean,
});
const emit = defineEmits(['busy', 'clear', 'completed', 'dismiss']);
const {
    store,
    dialog,
    cancelButton,
    preview,
    sampleStatus,
    canConfirm,
    working,
    pollError,
    run,
    pauseReasons,
    cancel,
    finish,
    submit,
} = useContributorApproval(props, emit);
defineExpose({ open: () => submit('preview') });
</script>
