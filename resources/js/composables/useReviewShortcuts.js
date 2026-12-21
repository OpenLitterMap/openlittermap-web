import { nextTick, onMounted, onUnmounted, watch } from 'vue';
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
    actions.z = actions.m;
    actions.arrowleft = actions.j;
    actions.s = actions.arrowright = actions.k;

    const isEditing = (field) => field?.matches('input, textarea, select') || field?.isContentEditable;
    let interrupted = false;
    function resumeShortcuts() {
        interrupted = false;
    }

    // A refresh can remove a field (e.g. on conflict). Remaining letters are still text,
    // even though the browser now sends them to the document body.
    watch([currentPhoto, busy], async () => {
        const field = document.activeElement;
        if (!isEditing(field) || !field.closest('[data-tag-editor]')) return;
        await nextTick();
        if (!field.isConnected && document.activeElement === document.body) interrupted = true;
    });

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
        if (interrupted) {
            if (key !== 'escape' && key !== '/') return;
            resumeShortcuts();
        }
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
        if (panel?.value || isEditing(document.activeElement)) return;
        if (key === '?' && panel) {
            event.preventDefault();
            panel.value = 'shortcuts';
            return;
        }
        if (!currentPhoto.value || conflict.value || !Object.hasOwn(actions, key)) return;
        event.preventDefault();
        actions[key]();
    }
    onMounted(() => {
        window.addEventListener('keydown', keydown);
        window.addEventListener('pointerdown', resumeShortcuts, true);
        window.addEventListener('focusin', resumeShortcuts);
    });
    onUnmounted(() => {
        window.removeEventListener('keydown', keydown);
        window.removeEventListener('pointerdown', resumeShortcuts, true);
        window.removeEventListener('focusin', resumeShortcuts);
    });
}
