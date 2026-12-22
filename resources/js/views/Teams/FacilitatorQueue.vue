<template>
    <div class="facilitator h-[calc(100dvh-80px)] bg-gray-900 flex flex-col overflow-hidden">
        <!-- Header -->
        <FacilitatorQueueHeader
            v-if="photosStore.canManageSchool"
            :photo="showLoader ? null : currentPhoto"
            :pending-count="photosStore.pendingCount"
            :current-index="currentIndex"
            :total-on-page="photos.length"
            :can-go-prev="canGoPrev"
            :can-go-next="canGoNext"
            :submitting="busy"
            :photo-ready="photoReady"
            :has-edits="hasEdits"
            :conflict="conflict"
            @navigate="navigate"
            @submit="submitReview"
            @discard="discardDraft()"
            @revoke="handleRevoke"
            @delete="handleDelete"
        />

        <ReviewCatalogueNotice
            v-if="currentPhoto && photosStore.canManageSchool"
            :status="catalogueStatus"
            @retry="loadCatalogue"
        />

        <!-- First-time explainer banner -->
        <div
            v-if="photosStore.canManageSchool && showApprovalGuide"
            class="mx-2 mt-1 bg-blue-500/10 border border-blue-500/20 rounded-xl px-3 py-1 flex items-start gap-3"
        >
            <details class="flex-1 text-sm text-blue-300">
                <summary class="cursor-pointer">{{ $t('How to review school photos') }}</summary>
                <p class="mt-1 max-h-24 overflow-y-auto">
                    {{
                        $t(
                            'Photos from your students are private until you approve them. Review each photo, check the tags, then press A to approve. After editing tags, press E to save and approve. Use R to revoke approval or D to delete.'
                        )
                    }}
                </p>
            </details>
            <button
                :aria-label="$t('Dismiss guide')"
                class="text-blue-400/60 hover:text-blue-400 shrink-0"
                @click="dismissGuide"
            >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Loading -->
        <div v-if="showLoader" class="flex-1 flex items-center justify-center">
            <div class="text-gray-300">{{ $t('Loading photos...') }}</div>
        </div>

        <div v-else-if="photosStore.photosError" class="m-auto text-white">
            {{ $t('Could not load the review queue.') }}
            <button class="underline" @click="photosStore.refresh(teamId)">{{ $t('Retry') }}</button>
            <button class="underline ml-3" @click="resetFilters">{{ $t('Clear filters') }}</button>
        </div>

        <!-- Main content: 3-panel layout -->
        <div
            v-else-if="photosStore.canManageSchool"
            :inert="photosStore.submitting"
            class="flex-1 min-h-0 overflow-hidden"
        >
            <div class="team-panes flex h-full">
                <!-- Left: Filters sidebar -->
                <div class="team-filters w-56 flex-shrink-0 p-4 overflow-y-auto border-r border-gray-700">
                    <FacilitatorQueueFilters
                        :status="filterStatus"
                        :date-from="filterDateFrom"
                        :date-to="filterDateTo"
                        @update-status="handleStatusFilter"
                        @update-date-from="
                            filterDateFrom = $event;
                            reloadPhotos();
                        "
                        @update-date-to="
                            filterDateTo = $event;
                            reloadPhotos();
                        "
                        @reset="resetFilters"
                    />
                </div>

                <div v-if="missingPhotoId && photos.length" class="m-auto text-center" role="alert">
                    <p>{{ $t('Photo #{id} is no longer on this page.', { id: missingPhotoId }) }}</p>
                    <button class="underline text-sky-300" :disabled="busy" @click="missingPhotoId = null">
                        {{ $t('Continue review') }}
                    </button>
                </div>
                <!-- Empty state -->
                <div
                    v-else-if="photos.length === 0"
                    class="flex-1 flex flex-col items-center justify-center text-center px-4"
                >
                    <svg class="w-20 h-20 text-green-500 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            stroke-width="2"
                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                        />
                    </svg>
                    <h2 class="text-white text-xl font-semibold mb-2">{{ $t('No matching photos') }}</h2>
                    <button
                        v-if="drafts.dirtyIds.value.includes(draftPhotoId)"
                        class="underline text-amber-200"
                        @click="discardDraft(draftPhotoId)"
                    >
                        {{ $t('Discard unavailable draft') }}
                    </button>
                    <p class="text-gray-300">{{ $t('Try a different status or date range.') }}</p>
                    <button class="underline text-white" @click="resetFilters">{{ $t('Clear filters') }}</button>
                </div>

                <template v-else>
                    <!-- Center: Photo viewer -->
                    <QueuePhotoViewer
                        ref="viewer"
                        :key="currentPhoto.id"
                        v-model:magnifier="magnifier"
                        :photo="currentPhoto"
                        :can-skip="canGoNext"
                        @retry="retryPhoto"
                        @skip="navigate('next')"
                        class="flex-1 text-white"
                    />

                    <DraftConflict v-if="conflict" :drafts="drafts" class="w-[480px]" />
                    <TagEditor
                        v-else
                        :key="currentPhoto.id"
                        :inert="catalogueStatus === 'loading' || catalogueStatus === 'error'"
                        :search-key="searchKey"
                        :editor="drafts"
                        class="w-[480px] min-w-0 shrink-0 p-4"
                    />
                </template>
            </div>
        </div>

        <p v-else class="m-auto text-white" role="alert">{{ $t('School review access required.') }}</p>

        <ReviewProgress
            :ids="drafts.dirtyIds.value"
            :current-id="currentPhoto?.id"
            :counts="counts"
            :busy="busy"
            @jump="jumpDraft"
            :draft-photo-id="draftPhotoId"
            @clear-draft-filter="clearDraftFilter"
        >
        </ReviewProgress>

        <!-- Pagination -->
        <div
            v-if="photosStore.photos.last_page > 1"
            class="bg-gray-800 border-t border-gray-700 px-6 py-2 flex items-center justify-center gap-2 flex-shrink-0"
        >
            <button
                @click="goToPage(photosStore.photos.current_page - 1)"
                :disabled="busy || photosStore.photos.current_page <= 1"
                class="px-3 py-1 text-sm bg-gray-700 text-white rounded hover:bg-gray-600 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
            >
                {{ $t('Prev Page') }}
            </button>
            <span class="text-gray-300 text-sm">
                Page {{ photosStore.photos.current_page }} / {{ photosStore.photos.last_page }}
            </span>
            <button
                @click="goToPage(photosStore.photos.current_page + 1)"
                :disabled="busy || photosStore.photos.current_page >= photosStore.photos.last_page"
                class="px-3 py-1 text-sm bg-gray-700 text-white rounded hover:bg-gray-600 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
            >
                {{ $t('Next Page') }}
            </button>
        </div>
    </div>
</template>

<script setup>
import { useI18n } from 'vue-i18n';
import ReviewProgress from '@/components/Review/ReviewProgress.vue';
import DraftConflict from '@/components/Review/DraftConflict.vue';
import { useReviewProgress } from '@/composables/useReviewProgress';
import { useReviewCatalogue, useReviewDrafts, useReviewSubmission } from '@/composables/useReviewDrafts.js';
import { useQueueNavigation } from '@/composables/useQueueNavigation';
import { useReviewShortcuts } from '@/composables/useReviewShortcuts';

import { ref, computed, onMounted } from 'vue';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useTagsStore } from '@stores/tags/index.js';
import { useToast } from 'vue-toastification';

import FacilitatorQueueHeader from './components/FacilitatorQueueHeader.vue';
import FacilitatorQueueFilters from './components/FacilitatorQueueFilters.vue';
import ReviewCatalogueNotice from '@/components/Review/ReviewCatalogueNotice.vue';
import QueuePhotoViewer from '@/components/Review/QueuePhotoViewer.vue';
import TagEditor from '@/components/Tagging/TagEditor.vue';

const { t } = useI18n();
const props = defineProps({
    teamId: {
        type: Number,
        required: true,
    },
    isLeader: {
        type: Boolean,
        default: false,
    },
    isSchoolTeam: {
        type: Boolean,
        default: false,
    },
});

const photosStore = useTeamPhotosStore();
const tagsStore = useTagsStore();
const toast = useToast();

const showLoader = computed(() => photosStore.loading && !photosStore.refreshing);
const busy = computed(() => photosStore.loading || photosStore.submitting || !photosStore.canManageSchool);
const searchKey = ref(0);

// ── Approval guide banner ──
const showApprovalGuide = ref(!localStorage.getItem(`approval-guide-dismissed-${props.teamId}`));
const dismissGuide = () => {
    showApprovalGuide.value = false;
    localStorage.setItem(`approval-guide-dismissed-${props.teamId}`, 'true');
};
const viewer = ref(null);
const magnifier = ref({ enabled: false, size: 180, zoom: 2 });

// Filter state
const filterStatus = ref('pending');
const filterDateFrom = ref('');
const filterDateTo = ref('');

// ─── Computed ──────────────────────────────────────────

const {
    currentIndex,
    photos,
    currentPhoto,
    missingPhotoId,
    canGoPrev,
    canGoNext,
    clampIndex,
    handleNavigation,
    goToPage,
    retryPhoto,
    draftPhotoId,
    jumpDraft,
    clearDraftFilter,
} = useQueueNavigation(photosStore, busy, (page, options) =>
    photosStore.fetchPhotos(props.teamId, page, photosStore.appliedParams, options)
);
const drafts = useReviewDrafts(currentPhoto, tagsStore);
const { catalogueStatus, loadCatalogue } = useReviewCatalogue(tagsStore, drafts);
const photoReady = computed(
    () => !!viewer.value?.ready && photosStore.canManageSchool && catalogueStatus.value === 'ready'
);
const { counts, submitted, navigate, confirmLeave } = useReviewProgress({
    drafts,
    photos,
    currentIndex,
    busy,
    handleNavigation,
    counters: { Revoked: 0 },
});
defineExpose({ confirmLeave });

const { hasEdits, conflict, cleanupPhotoState, discardDraft } = drafts;

// ─── Init ──────────────────────────────────────────────

onMounted(() => {
    photosStore.setFilter(filterStatus.value);
    photosStore.fetchPhotos(props.teamId);
});

// ─── Filters ──────────────────────────────────────────

const handleStatusFilter = (status) => {
    filterStatus.value = status;
    photosStore.setFilter(status);
    reloadPhotos();
};

const resetFilters = () => {
    filterStatus.value = 'pending';
    filterDateFrom.value = '';
    filterDateTo.value = '';
    photosStore.setFilter(filterStatus.value);
    reloadPhotos();
};

const reloadPhotos = async () => {
    photosStore.draftFocus = null;
    currentIndex.value = 0;
    await photosStore.fetchPhotos(props.teamId, 1, {
        date_from: filterDateFrom.value || undefined,
        date_to: filterDateTo.value || undefined,
    });
};

// ─── Actions ───────────────────────────────────────────

const submitReview = useReviewSubmission({
    currentPhoto,
    photoReady,
    busy,
    drafts,
    toast,
    onSuccess: submitted,
    approve: async (photo) => {
        if (photo.is_public) return false;
        if (!photo.new_tags?.length) {
            toast.info(t('Add tags before approving this photo.'));
            return false;
        }
        const count = await photosStore.approvePhotos(props.teamId, [photo.id], photo.revision);
        if (count) toast.success(t('Photo approved'));
        return count > 0;
    },
    save: (photo, tags) =>
        photosStore.updateTagsAndApprove(props.teamId, photo.id, tags, photo.revision, photo.is_public),
});

const handleRevoke = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    const { id, revision } = currentPhoto.value;

    if (!currentPhoto.value.team_approved_at || hasEdits.value) return;
    if (!window.confirm(t('Revoke approval on this photo? It will become private again.'))) return;
    const count = await photosStore.revokePhotos(props.teamId, [id], revision);
    if (count > 0) {
        // Under All the refreshed photo stays selected. Its newly loaded draft must survive.
        counts.Revoked++;
        toast.success(t('Photo revoked'));
        clampIndex();
    }
};

const handleDelete = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    const { id, revision } = currentPhoto.value;

    if (!window.confirm(t('Delete this photo? This cannot be undone.'))) return;
    const success = await photosStore.deletePhoto(props.teamId, id, revision);
    if (success) {
        counts.Deleted++;
        toast.success(t('Photo deleted'));
        cleanupPhotoState(id);
        clampIndex();
    }
};

useReviewShortcuts({
    currentPhoto,
    busy,
    conflict,
    viewer,
    searchKey,
    submitReview,
    handleNavigation: navigate,
    handleDelete,
    resetOrRevoke: handleRevoke,
});
</script>
<style scoped>
.facilitator {
    container-type: inline-size;
}
@container (max-width: 1000px) {
    .team-panes {
        flex-wrap: wrap;
    }
    .team-filters {
        width: 100%;
        height: 5rem;
        padding: 6px;
    }
    .team-filters :deep(> div) {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .team-filters :deep(> div > *) {
        margin-top: 0;
        flex-shrink: 0;
    }
    .team-filters :deep(h3) {
        display: none;
    }
    .team-filters :deep(.space-y-1) {
        display: flex;
    }
    .team-filters :deep(button) {
        margin-top: 0;
        width: auto;
    }
    .team-panes > :not(.team-filters) {
        height: calc(100% - 5rem);
    }
    .team-panes > :last-child {
        width: 45%;
    }
}
@container (max-width: 760px) {
    .team-panes {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: 5rem minmax(0, 1fr) minmax(0, 1fr);
    }
    .team-panes > :not(.team-filters) {
        width: 100%;
        height: 100%;
        padding: 4px;
    }
    .team-panes :deep(.tag-controls) {
        gap: 2px;
    }
}
</style>
