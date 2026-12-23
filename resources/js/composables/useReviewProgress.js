import { reactive, watch, onUnmounted } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { resolvePhotoUrl } from './usePhotoUrl';

export function useReviewProgress({
    drafts,
    photos,
    currentIndex,
    busy,
    handleNavigation,
    counters,
    preloadNext = () => true,
}) {
    const { t } = useI18n();
    const counts = reactive({ Approved: 0, Edited: 0, ...counters, Deleted: 0, Skipped: 0 });
    function submitted(result, editing) {
        if (result.leftQueue) return;
        if (editing) counts.Edited++;
        if (result === true || result.approved) counts.Approved++;
    }
    async function navigate(direction) {
        if ((await handleNavigation(direction)) && direction === 'next') counts.Skipped++;
    }
    const confirmLeave = () =>
        !drafts.dirtyIds.value.length || window.confirm(t('Leave review and discard all unsaved drafts?'));
    onBeforeRouteLeave(confirmLeave);
    function warn(event) {
        event.preventDefault();
        event.returnValue = true;
    }
    watch(
        () => drafts.dirtyIds.value.length > 0,
        (dirty) => {
            if (dirty) window.addEventListener('beforeunload', warn);
            else window.removeEventListener('beforeunload', warn);
        }
    );
    onUnmounted(() => window.removeEventListener('beforeunload', warn));

    // Only warm the next photo in the loaded page and release it on navigation or lock.
    watch(
        () => (busy.value || !preloadNext() ? null : photos.value[currentIndex.value + 1]?.filename),
        (filename, _, cleanup) => {
            if (!filename || navigator.connection?.saveData) return;
            const image = new Image();
            image.fetchPriority = 'low';
            image.src = resolvePhotoUrl(filename);
            cleanup(() => image.removeAttribute('src'));
        },
        { immediate: true }
    );

    return { counts, submitted, navigate, confirmLeave };
}
