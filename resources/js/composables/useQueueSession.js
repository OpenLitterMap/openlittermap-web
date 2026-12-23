import { watch } from 'vue';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useUserStore } from '@stores/user/index.js';
import { useModalStore } from '@/stores/modal';

export function useQueueSession({
    currentIndex,
    missingPhotoId,
    drafts,
    draftLabels,
    excluded,
    approvalBusy,
    panel,
    searchKey,
}) {
    const adminStore = useAdminQueueStore();
    const userStore = useUserStore();
    const modalStore = useModalStore();
    let reviewerId = adminStore.reviewerId;

    const reopenChallenge = () => {
        modalStore.showModal({ type: 'TwoFactor', title: 'Two-factor verification', action: 'required' });
    };

    function resetReviewer() {
        drafts.clearDrafts();
        excluded.value.clear();
        missingPhotoId.value = null;
        currentIndex.value = 0;
    }

    adminStore.$onAction(({ name, args }) => {
        if (name !== 'clear') return;
        draftLabels.value = {};
        approvalBusy.value = false;
        panel.value = '';
        searchKey.value++;
        if (args[0] !== 'two_factor_required') {
            resetReviewer();
            reviewerId = null;
        }
    });

    watch(
        () => userStore.user?.id,
        (id, previous) => {
            if (previous && id !== previous) adminStore.clear('unauthenticated');
        },
        { flush: 'sync' }
    );

    // Clear before the new reviewer's photos are hydrated, even across a challenge.
    watch(
        () => adminStore.reviewerId,
        (id) => {
            if (!id) return;
            if (reviewerId && reviewerId !== id) {
                resetReviewer();
                searchKey.value++;
            }
            reviewerId = id;
        },
        { flush: 'sync' }
    );

    return { reopenChallenge };
}
