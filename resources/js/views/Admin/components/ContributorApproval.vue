<template>
    <div v-if="run" class="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 bg-slate-800 px-3 py-2 text-sm">
        <span role="status" class="tabular-nums">
            <strong
                >#{{ userId }} ·
                {{ run.state === 'paused' ? 'Paused' : run.state === 'completed' ? 'Complete' : 'Reviewing' }}</strong
            >
            · {{ (run.approved + run.skipped).toLocaleString() }} of {{ run.total.toLocaleString() }} checked ·
            {{ run.approved.toLocaleString() }} approved · {{ run.skipped.toLocaleString() }} skipped
            <template v-if="run.state === 'completed'"> · Email {{ run.mail_status }}</template>
        </span>
        <span v-if="run.state === 'paused'" class="text-amber-200">
            {{ pauseReasons[run.pause_reason] }} {{ run.granted_trust ? 'Trust was granted.' : '' }}
            {{ run.approved ? 'Earlier approvals still apply.' : '' }}
        </span>
        <span v-if="run.mail_status === 'unknown'" class="text-amber-200"
            >Check provider records before resending.</span
        >
        <span v-if="pollError" class="text-amber-200">Reconnecting…</span>
        <button
            v-if="run.state === 'paused' && run.admin_id === store.reviewerId"
            class="text-sky-300 underline disabled:opacity-50"
            :disabled="disabled || working"
            @click="submit('resume')"
        >
            Resume review
        </button>
        <button
            v-if="run.state === 'paused'"
            :disabled="working || disabled"
            class="text-sky-300 underline disabled:opacity-50"
            @click="finish"
        >
            End review
        </button>
        <button
            v-if="run.mail_status === 'failed'"
            class="text-sky-300 underline"
            :disabled="working"
            @click="submit('retry-mail')"
        >
            Retry email
        </button>
        <button
            v-if="!store.filters.user_id"
            class="text-sky-300 underline"
            :disabled="working"
            @click="$emit('dismiss')"
        >
            Dismiss
        </button>
        <button v-else class="text-sky-300 underline" :disabled="working || busy" @click="$emit('clear')">
            Clear all filters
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
            {{ preview.was_trusted ? 'Approve photos for' : 'Trust' }}
            {{ photo?.user?.username || photo?.user?.name || 'contributor' }} (#{{ userId }}){{
                preview.was_trusted
                    ? '?'
                    : preview.total === 1
                      ? ' and approve one photo?'
                      : ' and approve up to ' + preview.total.toLocaleString() + ' photos?'
            }}
        </h2>
        <div class="my-4 space-y-3 text-sm leading-6 text-slate-300">
            <p>
                Your filters match {{ store.photos.total.toLocaleString() }}
                {{ store.photos.total === 1 ? 'photo' : 'photos' }}. This covers up to
                <strong class="text-white"
                    >{{ preview.total.toLocaleString() }} pending public
                    {{ preview.total === 1 ? 'photo' : 'photos' }}</strong
                >
                across every page, country, state and date. Photos that change before approval will be skipped.
            </p>
            <p v-if="!preview.was_trusted">
                Trust starts with the first approval. Future eligible tags will be approved automatically. Removing
                trust later won’t undo approvals.
            </p>
            <p>We’ll send one email with the final count if any photos are approved.</p>
        </div>
        <div class="flex justify-end gap-3 text-sm font-medium">
            <button
                ref="cancelButton"
                autofocus
                class="rounded-md bg-slate-700 px-4 py-2"
                :disabled="working"
                @click="cancel"
            >
                Cancel
            </button>
            <button
                class="rounded-md bg-emerald-700 px-4 py-2 text-white disabled:opacity-50"
                :disabled="working || disabled"
                @click="submit('confirm')"
            >
                {{ preview.was_trusted ? 'Approve up to' : 'Trust & approve up to' }}
                {{ preview.total.toLocaleString() }}
            </button>
        </div>
    </dialog>
</template>

<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { useToast } from 'vue-toastification';
import { useAdminStore } from '@stores/admin.js';

const props = defineProps({
    busy: Boolean,
    userId: Number,
    photo: Object,
    disabled: Boolean,
});
const emit = defineEmits(['busy', 'clear', 'completed', 'dismiss']);
const store = useAdminStore();
const toast = useToast();
const dialog = ref(null);
const cancelButton = ref(null);
const preview = ref(null);
const working = ref(false);
const pollError = ref(false);
const run = computed(() => (store.approvalRun?.user_id === props.userId ? store.approvalRun : null));
const url = `/api/admin/users/${props.userId}/photo-approvals`;
const pauseReasons = {
    trust_changed: 'Trust changed. Check the contributor’s account.',
    authority_revoked: 'The original reviewer no longer has access.',
    worker_failed: 'Processing failed.',
};

let disposed = false;
let timer;
let polling = false;
const reviewer = store.reviewerId;
const current = () =>
    !disposed &&
    reviewer === store.reviewerId &&
    !store.queueLock &&
    (Number(store.filters.user_id) === props.userId || (!store.filters.user_id && run.value?.state === 'completed'));

async function refresh(completed = false) {
    const loaded = store.fetchPhotos(store.photos.current_page);
    store.refreshLocations();
    if ((await loaded) && completed && current()) emit('completed');
}

function cancel() {
    if (working.value) return;
    dialog.value?.close();
    preview.value = null;
    emit('busy', false);
}

function finish() {
    const message = run.value.approved
        ? 'Earlier approvals will stand. We’ll send one email with the approved count.'
        : 'No photos were approved. No email will be sent.';
    if (window.confirm(`End this review and skip all remaining photos? ${message}`)) submit('finish');
}

async function submit(action) {
    if (working.value || !current() || (action !== 'retry-mail' && props.disabled)) return;
    if (action !== 'retry-mail' && Number(store.filters.user_id) !== props.userId) return;
    const photo = props.photo;
    const id = action === 'confirm' ? preview.value?.id : run.value?.id;
    const path = action === 'preview' ? action : `${id}/${action}`;
    working.value = true;
    emit('busy', true);
    try {
        const { data } = await axios.post(
            `${url}/${path}`,
            action === 'preview'
                ? { photo_id: photo.id, revision: photo.revision }
                : action === 'confirm'
                  ? { photo_id: photo.id }
                  : {}
        );
        if (!current()) return;
        if (action === 'preview') {
            if (!data.total) {
                toast.warning('No eligible photos remain. Trust was unchanged.');
                await refresh();
            } else if (data.photo_id === props.photo?.id && data.user_id === props.userId) {
                working.value = false;
                preview.value = data;
                await nextTick();
                dialog.value?.showModal();
                cancelButton.value?.focus();
            }
        } else {
            store.approvalRun = data;
            if (data.state === 'completed' && action !== 'retry-mail') await refresh(true);
        }
    } catch (error) {
        if (!current()) return;
        toast.error(
            error.response?.data?.message || 'Could not confirm the review status. Refresh the queue before retrying.'
        );
        // A lost response might follow a successful write. Only repeat the read.
        await refresh();
    } finally {
        working.value = false;
        if (action !== 'preview' || !preview.value) cancel();
    }
}

function schedulePoll() {
    clearTimeout(timer);
    if (disposed || polling || document.hidden) return;
    const previous = run.value;
    if (!previous || (previous.state !== 'running' && !['queued', 'sending'].includes(previous.mail_status))) return;
    timer = setTimeout(async () => {
        if (document.hidden || !current() || previous !== run.value) return;
        polling = true;
        try {
            const { data } = await axios.get(`${url}/${previous.id}`);
            if (document.hidden || !current() || previous !== run.value) return;
            pollError.value = false;
            store.approvalRun = data;
            if (previous.state === 'running' && data.state !== 'running') await refresh(data.state === 'completed');
        } catch (error) {
            if (!current() || previous !== run.value) return;
            if ([403, 404].includes(error.response?.status)) {
                store.approvalRun = null;
                return;
            }
            pollError.value = true;
        } finally {
            polling = false;
            schedulePoll();
        }
    }, 5000);
}
document.addEventListener('visibilitychange', schedulePoll);
watch(run, schedulePoll, { immediate: true });
watch(() => props.photo?.id, cancel);
onUnmounted(() => {
    disposed = true;
    document.removeEventListener('visibilitychange', schedulePoll);
    clearTimeout(timer);
    emit('busy', false);
});
defineExpose({ open: () => submit('preview') });
</script>
