import { onMounted, onUnmounted } from 'vue';
import { useModalStore } from '@/stores/modal';

export function useReviewShortcuts({
    currentPhoto,
    busy,
    conflict,
    panel,
    dialogOpen,
    viewer,
    searchKey,
    submitReview,
    handleNavigation,
    handleDelete,
    resetOrRevoke,
}) {
    const modal = useModalStore();
    const actions = {
        a: () => submitReview(false),
        e: () => submitReview(true),
        d: handleDelete,
        r: resetOrRevoke,
        m: () => viewer.value?.toggleMagnifier(),
        '/': () => document.getElementById('queue-search')?.focus(),
        j: () => handleNavigation('prev'),
        k: () => handleNavigation('next'),
    };
    actions.arrowleft = actions.j;
    actions.s = actions.arrowright = actions.k;

    function keydown(event) {
        if (
            event.repeat ||
            event.altKey ||
            event.ctrlKey ||
            event.metaKey ||
            event.isComposing ||
            event.defaultPrevented
        )
            return;
        const key = event.key.toLowerCase();
        if (dialogOpen?.value) {
            if (key === 'escape' || (panel.value === 'shortcuts' && key === '?')) {
                event.preventDefault();
                panel.value = '';
            }
            return;
        }
        if (modal.show || busy.value) return;
        if (key === 'escape') {
            if (panel?.value) {
                const trigger = document.querySelector('.review-queue [data-queue-popover] > [aria-expanded=true]');
                panel.value = '';
                trigger?.focus();
            } else if (!viewer.value?.resetZoom()) {
                searchKey.value++;
            }
            event.preventDefault();
            return;
        }
        const target = document.activeElement;
        if (panel?.value || target?.matches('input, textarea, select') || target?.isContentEditable) return;
        if (key === '?' && panel) {
            event.preventDefault();
            panel.value = 'shortcuts';
            return;
        }
        if (!currentPhoto.value || conflict.value || !Object.hasOwn(actions, key)) return;
        event.preventDefault();
        actions[key]();
    }
    onMounted(() => window.addEventListener('keydown', keydown));
    onUnmounted(() => window.removeEventListener('keydown', keydown));
}
