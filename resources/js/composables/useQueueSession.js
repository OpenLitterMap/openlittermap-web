import { watch } from 'vue';
import { useToast } from 'vue-toastification';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useUserStore } from '@stores/user/index.js';
import { useModalStore } from '@/stores/modal';

export function useQueueSession({
    currentIndex,
    currentPhoto,
    drafts,
    draftLabels,
    approvalBusy,
    panel,
    searchKey,
    recoverEmptyLookup,
}) {
    const adminStore = useAdminQueueStore();
    const userStore = useUserStore();
    const modalStore = useModalStore();
    const toast = useToast();
    let reviewerId = adminStore.reviewerId;
    let resumePhotoId = null;

    const reopenChallenge = () => {
        modalStore.showModal({ type: 'TwoFactor', title: 'Two-factor verification', action: 'required' });
    };

    adminStore.$onAction(({ name, args, after }) => {
        if (name === 'resumeQueue') {
            after((loaded) => {
                if (loaded) recoverEmptyLookup();
            });
        }
        if (name !== 'clear') return;
        draftLabels.value = {};
        approvalBusy.value = false;
        panel.value = '';
        searchKey.value++;
        if (args[0] === 'two_factor_required') {
            resumePhotoId ??= currentPhoto.value?.id;
        } else {
            drafts.clearDrafts();
            reviewerId = resumePhotoId = null;
            currentIndex.value = 0;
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
                drafts.clearDrafts();
                searchKey.value++;
                resumePhotoId = null;
                currentIndex.value = 0;
            }
            reviewerId = id;
        },
        { flush: 'sync' }
    );

    watch(
        () => adminStore.photos,
        (page) => {
            if (!adminStore.reviewerId) return;
            if (resumePhotoId) {
                const index = page.data.findIndex((photo) => photo.id === resumePhotoId);
                if (index < 0 && drafts.dirtyIds.value.includes(resumePhotoId)) {
                    toast.warning(`Photo #${resumePhotoId} is no longer on this page. Its draft was not submitted.`);
                }
                currentIndex.value = Math.max(0, index);
                resumePhotoId = null;
            }
        }
    );

    return { reopenChallenge };
}
