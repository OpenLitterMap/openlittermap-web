<template>
    <div v-if="adminStore.queueLock" class="flex-1 bg-gray-900 p-8 text-white text-center">
        <button v-if="adminStore.queueLock === 'required'" class="underline" @click="reopenChallenge">
            Verify your identity to resume review
        </button>
        <span v-else>Admin access required.</span>
    </div>
    <main v-else class="review-queue flex flex-col min-h-0 flex-1 bg-gray-900 text-white">
        <AdminQueueHeader
            v-model:panel="panel"
            :photo="currentPhoto"
            :pending-count="adminStore.pendingCount"
            :position="position"
            :total="adminStore.photos.total"
            :current-page="adminStore.photos.current_page"
            :last-page="adminStore.photos.last_page"
            :filter-count="Object.keys(adminStore.activeFilters).length"
            :can-go-prev="canGoPrev"
            :can-go-next="canGoNext"
            :busy="busy"
            :has-edits="hasEdits"
            :conflict="conflict"
            @navigate="handleNavigation"
            @jump="goToPage"
            @submit="submitReview"
            @discard="discardDraft"
            @reset-tags="handleResetTags"
            @delete="handleDelete"
        >
            <AdminQueueFilters
                :filters="filterForm"
                :countries="adminStore.countries"
                @update-filter="handleFilterUpdate"
                @apply="applyFilters"
                @reset="resetFilters"
            />
        </AdminQueueHeader>

        <ContributorApproval
            v-if="approvalUser"
            :key="approvalUser + '-' + adminStore.reviewerId"
            ref="approval"
            :user-id="approvalUser"
            :photo="currentPhoto"
            :disabled="!!approvalBlock"
            @busy="approvalBusy = $event"
            @clear="resetFilters"
        />

        <div v-if="adminStore.loading" class="m-auto text-slate-400" role="status">Loading photos…</div>
        <div v-else-if="adminStore.photosError" class="m-auto" role="alert">
            Could not load the review queue.
            <button class="underline ml-2" @click="goToPage(adminStore.photos.current_page)">Retry</button>
            <button class="underline ml-3" @click="resetFilters">Clear filters</button>
        </div>
        <div v-else-if="!currentPhoto" class="m-auto text-center" role="status">
            <h2 class="text-xl font-semibold mb-2">No pending photos</h2>
            <button
                v-if="Object.keys(adminStore.activeFilters).length && !activeRun"
                class="text-sky-300 underline"
                @click="resetFilters"
            >
                Clear filters
            </button>
        </div>
        <div v-else class="panes grid min-h-0 flex-1" :inert="busy">
            <QueuePhotoViewer :key="currentPhoto.id" ref="viewer" :photo="currentPhoto" />
            <aside class="flex min-h-0 flex-col border-l border-slate-700" aria-label="Tag review">
                <div class="relative shrink-0" data-queue-popover>
                    <button
                        class="contributor flex w-full items-center gap-2 text-sm hover:bg-white/5"
                        :aria-expanded="panel === 'contributor'"
                        @click="panel = panel === 'contributor' ? '' : 'contributor'"
                    >
                        <UserCircleIcon class="size-6 shrink-0 text-slate-400" />
                        <strong class="truncate">{{
                            currentPhoto.user?.name || currentPhoto.user?.username || 'Contributor'
                        }}</strong>
                        <span class="text-slate-400">#{{ currentPhoto.user_id }}</span>
                        <span class="ml-auto whitespace-nowrap text-xs text-slate-300"
                            >{{ currentPhoto.user_pending?.toLocaleString() }} pending</span
                        >
                        <ChevronDownIcon class="size-4 shrink-0 text-slate-400" />
                    </button>
                    <div
                        v-if="panel === 'contributor'"
                        class="absolute z-20 mx-3 inset-x-0 bg-slate-800 shadow-xl ring-1 ring-white/15 rounded-lg p-4 text-sm"
                    >
                        <p class="break-words">
                            {{ currentPhoto.user?.username || 'No username' }} · #{{ currentPhoto.user_id }}
                        </p>
                        <p class="mt-1 text-slate-300">
                            {{ currentPhoto.user_pending?.toLocaleString() }} pending across all filters
                        </p>
                        <button class="mt-3 text-sky-300 hover:underline" @click="reviewContributor">
                            Review this user
                        </button>
                        <template
                            v-if="
                                approvalUser === currentPhoto.user_id &&
                                !['running', 'paused'].includes(activeRun?.state)
                            "
                        >
                            <button
                                class="mt-3 block w-full rounded-md bg-emerald-700 px-3 py-2 font-semibold hover:bg-emerald-600 disabled:opacity-50"
                                :disabled="busy || !!approvalBlock"
                                @click="openApproval"
                            >
                                {{ currentPhoto.user?.is_trusted ? 'Approve all' : 'Trust & approve all' }}
                            </button>
                            <p v-if="approvalBlock" class="mt-2 text-xs text-amber-200">{{ approvalBlock }}</p>
                        </template>
                    </div>
                </div>
                <div v-if="conflict" role="alert" class="p-4 text-amber-300">
                    This photo changed while you were editing. Discard the draft to review the latest saved tags.
                </div>
                <template v-else>
                    <div class="mx-3 shrink-0 queue-search">
                        <UnifiedTagSearch
                            :key="searchKey"
                            input-id="queue-search"
                            :autofocus="false"
                            :tags="searchableTags"
                            :brands="tagsStore.brands"
                            :materials="tagsStore.materials"
                            @tag-selected="handleTagSelection"
                            @custom-tag="handleCustomTag"
                            placeholder="Search tags to add…  ( / )"
                        />
                    </div>
                    <ActiveTagsList
                        :key="currentPhoto.id"
                        compact
                        :tags="activeTags"
                        :searchable-tags="searchableTags"
                        :brands="tagsStore.brands"
                        :materials="tagsStore.materials"
                        @update-quantity="updateTagQuantity"
                        @set-picked-up="setPickedUp"
                        @set-type="setTagType"
                        @add-detail="addTagDetail"
                        @remove-tag="removeTag"
                        @remove-detail="removeTagDetail"
                    />
                </template>
            </aside>
        </div>
    </main>
</template>

<script setup>
import { useReviewDrafts, useReviewSubmission } from '@/composables/useReviewDrafts.js';
import { useModalStore } from '@/stores/modal';
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useUserStore } from '@stores/user/index.js';
import { useToast } from 'vue-toastification';
import { useRoute, useRouter } from 'vue-router';
import { useAdminStore } from '@stores/admin.js';
import { useTagsStore } from '@stores/tags/index.js';

import ContributorApproval from './components/ContributorApproval.vue';
import AdminQueueHeader from './components/AdminQueueHeader.vue';
import AdminQueueFilters from './components/AdminQueueFilters.vue';
import QueuePhotoViewer from './components/QueuePhotoViewer.vue';
import { ChevronDownIcon, UserCircleIcon } from '@heroicons/vue/24/outline';
import UnifiedTagSearch from '@/views/General/Tagging/v2/components/UnifiedTagSearch.vue';
import ActiveTagsList from '@/views/General/Tagging/v2/components/ActiveTagsList.vue';

const toast = useToast();
const userStore = useUserStore();
const route = useRoute();
const router = useRouter();
const adminStore = useAdminStore();
const tagsStore = useTagsStore();

const modalStore = useModalStore();
const approval = ref(null);
const approvalBusy = ref(false);
const approvalUser = computed(() =>
    adminStore.reviewerId && userStore.hasRole?.('superadmin') ? Number(adminStore.filters.user_id) || null : null
);
const activeRun = computed(() =>
    approvalUser.value && adminStore.approvalRun?.user_id === approvalUser.value ? adminStore.approvalRun : null
);
const busy = computed(
    () => adminStore.loading || adminStore.submitting || approvalBusy.value || activeRun.value?.state === 'running'
);
const currentIndex = ref(0);
const filterForm = ref({ ...adminStore.filters });
const searchKey = ref(0);
const viewer = ref(null);
const panel = ref('');

function closeOutside(event) {
    if (!event.target.closest?.('[data-queue-popover]')) panel.value = '';
}

// ─── Computed ──────────────────────────────────────────

const photos = computed(() => adminStore.photos.data || []);
const currentPhoto = computed(() => photos.value[currentIndex.value]);

const position = computed(() => {
    const page = adminStore.photos;
    return currentPhoto.value ? (page.from ?? (page.current_page - 1) * page.per_page + 1) + currentIndex.value : 0;
});

const canGoPrev = computed(() => currentIndex.value > 0 || adminStore.photos.current_page > 1);
const canGoNext = computed(
    () => currentIndex.value < photos.value.length - 1 || adminStore.photos.current_page < adminStore.photos.last_page
);

const drafts = useReviewDrafts(currentPhoto, tagsStore);
const {
    activeTags,
    hasEdits,
    conflict,
    hydrateCurrentPhoto,
    cleanupPhotoState,
    discardDraft,
    searchableTags,
    handleTagSelection,
    handleCustomTag,
    updateTagQuantity,
    setPickedUp,
    setTagType,
    addTagDetail,
    removeTagDetail,
    removeTag,
} = drafts;

const approvalBlock = computed(() => {
    if (adminStore.loading || adminStore.submitting) return 'Wait for the queue to finish updating.';
    if (
        Object.keys(adminStore.filters).some(
            (key) => String(filterForm.value[key] ?? '') !== String(adminStore.filters[key] ?? '')
        )
    )
        return 'Apply or reset your filter changes first.';
    if (drafts.hasContributorEdits(approvalUser.value)) return 'Save or discard this contributor’s drafts first.';
    return '';
});

function openApproval() {
    if (busy.value || approvalBlock.value || approvalUser.value !== currentPhoto.value?.user_id) return;
    panel.value = '';
    approval.value?.open();
}

// ─── Init ──────────────────────────────────────────────

let reviewerId = adminStore.reviewerId;
let resumePhotoId = null;

const reopenChallenge = () => {
    modalStore.showModal({ type: 'TwoFactor', title: 'Two-factor verification', action: 'required' });
};

adminStore.$onAction(({ name, args }) => {
    if (name !== 'clear') return;
    approvalBusy.value = false;
    panel.value = '';
    searchKey.value++;
    if (args[0] === 'two_factor_required') {
        resumePhotoId ??= currentPhoto.value?.id;
    } else {
        drafts.clearDrafts();
        filterForm.value = {};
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
    (page, previous) => {
        if (!adminStore.reviewerId) return;
        if (resumePhotoId) {
            const index = page.data.findIndex((photo) => photo.id === resumePhotoId);
            if (index < 0 && drafts.tagsByPhoto.value[resumePhotoId]) {
                toast.warning(`Photo #${resumePhotoId} is no longer on this page. Its draft was not submitted.`);
            }
            currentIndex.value = Math.max(0, index);
            resumePhotoId = null;
        } else if (adminStore.submitting && page.current_page < previous.current_page) {
            // The final photo was removed from the last page. Stay at the end of the queue.
            currentIndex.value = Math.max(0, page.data.length - 1);
        } else {
            clampIndex();
        }
    }
);

onMounted(async () => {
    if (Number(route.query.user_id) > 0) {
        adminStore.showQueueForUser(Number(route.query.user_id));
    }

    filterForm.value = { ...adminStore.filters };
    await Promise.all([
        adminStore.fetchPhotos(),
        adminStore.fetchCountries(),
        tagsStore.objects.length === 0 ? tagsStore.GET_ALL_TAGS() : undefined,
    ]);

    hydrateCurrentPhoto();
});

// Close transient controls on navigation, keeping each photo’s draft.
watch(currentPhoto, () => {
    panel.value = '';
    searchKey.value++;
});

// ─── Navigation ────────────────────────────────────────

const handleNavigation = async (direction) => {
    if (busy.value) return;
    if (direction === 'next') {
        if (currentIndex.value < photos.value.length - 1) {
            currentIndex.value++;
        } else if (adminStore.photos.current_page < adminStore.photos.last_page) {
            await goToPage(adminStore.photos.current_page + 1, false);
        }
    } else {
        if (currentIndex.value > 0) {
            currentIndex.value--;
        } else if (adminStore.photos.current_page > 1) {
            await goToPage(adminStore.photos.current_page - 1, true);
        }
    }
};

const goToPage = async (page, last = false) => {
    if (busy.value) return;
    if (await adminStore.fetchPhotos(page)) {
        currentIndex.value = last ? Math.max(0, photos.value.length - 1) : 0;
    }
};

// ─── Actions ───────────────────────────────────────────

const submitReview = useReviewSubmission({
    currentPhoto,
    busy,
    drafts,
    toast,
    onSuccess: () => clampIndex(),
    approve: (photo) => adminStore.approvePhoto(photo.id, photo.revision),
    save: (photo, tags) => adminStore.updateTagsAndApprove(photo.id, tags, photo.revision),
});

const handleResetTags = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    panel.value = '';
    if (!window.confirm('Reset all tags and return this photo to the untagged queue?')) return;
    const photoId = currentPhoto.value.id;

    const success = await adminStore.resetTags(photoId, currentPhoto.value.revision);
    if (success) {
        cleanupPhotoState(photoId);
        clampIndex();
    }
};

const handleDelete = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    panel.value = '';
    if (!window.confirm('Delete this photo? This cannot be undone.')) return;
    const photoId = currentPhoto.value.id;

    const success = await adminStore.deletePhoto(photoId, currentPhoto.value.revision);
    if (success) {
        cleanupPhotoState(photoId);
        clampIndex();
    }
};

const clampIndex = () => {
    const len = photos.value.length;
    if (len === 0) {
        currentIndex.value = 0;
    } else if (currentIndex.value >= len) {
        currentIndex.value = len - 1;
    }
};

// ─── Filters ───────────────────────────────────────────

const handleFilterUpdate = (key, value) => {
    filterForm.value[key] = value || null;
};

const reviewContributor = () => {
    adminStore.resetFilters();
    filterForm.value = { ...adminStore.filters, user_id: currentPhoto.value.user_id };
    applyFilters();
};

const applyFilters = async () => {
    panel.value = '';
    adminStore.filters = { ...filterForm.value };
    currentIndex.value = 0;
    router.replace({ query: adminStore.filters.user_id ? { user_id: adminStore.filters.user_id } : {} });
    await adminStore.fetchPhotos(1);
};

const resetFilters = async () => {
    adminStore.resetFilters();
    filterForm.value = { ...adminStore.filters };
    await applyFilters();
};

// ─── Keyboard Shortcuts ───────────────────────────────

const isInputFocused = () => {
    const el = document.activeElement;
    if (!el) return false;
    const tag = el.tagName.toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || el.isContentEditable;
};

const handleKeydown = (e) => {
    if (
        modalStore.show ||
        busy.value ||
        e.repeat ||
        e.altKey ||
        e.ctrlKey ||
        e.metaKey ||
        e.isComposing ||
        e.defaultPrevented
    )
        return;
    if (e.key === 'Escape') {
        if (panel.value) {
            const trigger = document.querySelector('.review-queue [data-queue-popover] > [aria-expanded=true]');
            panel.value = '';
            trigger?.focus();
        } else if (!viewer.value?.resetZoom()) {
            searchKey.value++;
        }
        e.preventDefault();
        return;
    }
    if (panel.value || isInputFocused() || !currentPhoto.value || conflict.value) return;

    switch (e.key) {
        case '/':
            e.preventDefault();
            document.getElementById('queue-search')?.focus();
            break;
        case 'a':
        case 'A':
            e.preventDefault();
            submitReview(false);
            break;

        case 'd':
        case 'D':
            e.preventDefault();
            handleDelete();
            break;

        case 'e':
        case 'E':
            if (hasEdits.value) {
                e.preventDefault();
                submitReview(true);
            }
            break;

        case 's':
        case 'S':
        case 'ArrowRight':
        case 'k':
        case 'K':
            e.preventDefault();
            handleNavigation('next');
            break;

        case 'ArrowLeft':
        case 'j':
        case 'J':
            e.preventDefault();
            handleNavigation('prev');
            break;
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
    document.addEventListener('pointerdown', closeOutside);
    document.addEventListener('focusin', closeOutside);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
    document.removeEventListener('pointerdown', closeOutside);
    document.removeEventListener('focusin', closeOutside);
});
</script>

<style scoped>
.panes {
    grid-template-rows: minmax(0, 1fr);
    grid-template-columns: minmax(0, 1fr) clamp(340px, 30vw, 460px);
}
.contributor {
    padding: 14px 12px;
}
.queue-search :deep(input) {
    height: 40px;
    padding-block: 0;
}
.queue-search :deep([role='listbox']) {
    max-height: min(45dvh, 360px);
}
@media (max-height: 660px) {
    .contributor {
        padding-block: 8px;
    }
    .queue-search :deep(input) {
        height: 34px;
    }
    :deep(.review-tags h3) {
        padding-block: 5px;
    }
}
</style>
