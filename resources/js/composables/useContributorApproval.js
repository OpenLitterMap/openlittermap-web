import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useToast } from 'vue-toastification';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useAdminApprovalsStore } from '@stores/adminApprovals.js';

export function useContributorApproval(props, emit) {
    const { t } = useI18n();
    const approvals = useAdminApprovalsStore();
    const store = useAdminQueueStore();
    const toast = useToast();
    const dialog = ref(null);
    const cancelButton = ref(null);
    const preview = ref(null);
    const sampleStatus = ref(null);
    const canConfirm = computed(() => props.photoReady && (!props.sampleTags || sampleStatus.value === 'ready'));
    const working = ref(false);
    const pollError = ref(false);
    const run = computed(() => (approvals.run?.user_id === props.userId ? approvals.run : null));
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
        (Number(store.filters.user_id) === props.userId ||
            (!store.filters.user_id && run.value?.state === 'completed'));

    async function refresh(completed = false) {
        const loaded = store.fetchPhotos(store.photos.current_page, { preserveSelection: !completed });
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
        if (action === 'preview' && !props.photoReady) return;
        if (action === 'confirm' && (!preview.value || !canConfirm.value)) return;
        if (action !== 'retry-mail' && Number(store.filters.user_id) !== props.userId) return;
        const photo = props.photo;
        const id = action === 'confirm' ? preview.value?.id : run.value?.id;
        const path = action === 'preview' ? action : `${id}/${action}`;
        working.value = true;
        emit('busy', true);
        try {
            const data = await approvals.submit(
                props.userId,
                path,
                action === 'preview'
                    ? { photo_id: photo.id, revision: photo.revision }
                    : action === 'confirm'
                      ? { photo_id: photo.id }
                      : {}
            );
            if (!current()) return;
            if (action === 'preview') {
                if (!data.total) {
                    toast.warning(t('No eligible photos remain. Trust was unchanged.'));
                    await refresh();
                } else if (data.photo_id === props.photo?.id && data.user_id === props.userId) {
                    working.value = false;
                    sampleStatus.value = null;
                    preview.value = data;
                    await nextTick();
                    dialog.value?.showModal();
                    cancelButton.value?.focus();
                }
            } else {
                approvals.run = data;
                if (data.state === 'completed' && action !== 'retry-mail') await refresh(true);
            }
        } catch (error) {
            if (!current()) return;
            toast.error(
                error.response?.data?.message ||
                    t('Could not confirm the review status. Refresh the queue before retrying.')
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
        if (!previous || (previous.state !== 'running' && !['queued', 'sending'].includes(previous.mail_status)))
            return;
        timer = setTimeout(async () => {
            if (document.hidden || !current() || previous !== run.value) return;
            polling = true;
            try {
                const data = await approvals.status(props.userId, previous.id);
                if (document.hidden || !current() || previous !== run.value) return;
                pollError.value = false;
                approvals.run = data;
                if (previous.state === 'running' && data.state !== 'running') await refresh(data.state === 'completed');
            } catch (error) {
                if (!current() || previous !== run.value) return;
                if ([403, 404].includes(error.response?.status)) {
                    approvals.run = null;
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
    return {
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
    };
}
