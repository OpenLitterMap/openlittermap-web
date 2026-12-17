<template>
    <div class="h-[calc(100vh-80px)] bg-gray-900 flex flex-col overflow-hidden">
        <!-- Header -->
        <FacilitatorQueueHeader
            :photo="photosStore.loading ? null : currentPhoto"
            :pending-count="photosStore.pendingCount"
            :current-index="currentIndex"
            :total-on-page="photos.length"
            :can-go-prev="canGoPrev"
            :can-go-next="canGoNext"
            :submitting="busy"
            :has-edits="hasEdits"
            :conflict="conflict"
            @navigate="handleNavigation"
            @submit="submitReview"
            @discard="discardDraft"
            @revoke="handleRevoke"
            @delete="handleDelete"
        />

        <!-- First-time explainer banner -->
        <div
            v-if="showApprovalGuide"
            class="mx-4 mt-3 bg-blue-500/10 border border-blue-500/20 rounded-xl px-4 py-3 flex items-start gap-3"
        >
            <svg class="w-5 h-5 text-blue-400 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    stroke-width="2"
                    d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                />
            </svg>
            <p class="text-sm text-blue-300 flex-1">
                {{
                    $t(
                        'Photos from your students are private until you approve them. Review each photo, check the tags, then press A to approve. After editing tags, press E to save and approve. Use R to revoke approval or D to delete.'
                    )
                }}
            </p>
            <button class="text-blue-400/60 hover:text-blue-400 shrink-0" @click="dismissGuide">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Loading -->
        <div v-if="photosStore.loading" class="flex-1 flex items-center justify-center">
            <div class="text-gray-300">Loading photos...</div>
        </div>

        <div v-else-if="photosStore.photosError" class="m-auto text-white">
            Could not load the review queue.
            <button class="underline" @click="reloadPhotos">Retry</button>
            <button class="underline ml-3" @click="resetFilters">Clear filters</button>
        </div>

        <!-- Empty state -->
        <div v-else-if="photos.length === 0" class="flex-1 flex flex-col items-center justify-center text-center px-4">
            <svg class="w-20 h-20 text-green-500 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    stroke-width="2"
                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                />
            </svg>
            <h2 class="text-white text-xl font-semibold mb-2">Queue is clear!</h2>
            <p class="text-gray-300">No photos match the current filters.</p>
            <button class="underline text-white" @click="resetFilters">Clear filters</button>
        </div>

        <!-- Main content: 3-panel layout -->
        <div v-else :inert="busy" class="flex-1 overflow-hidden">
            <div class="flex h-full">
                <!-- Left: Filters sidebar -->
                <div class="w-56 flex-shrink-0 p-4 overflow-y-auto border-r border-gray-700">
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

                <!-- Center: Photo viewer -->
                <div class="flex-1 p-4 min-w-0">
                    <PhotoViewer
                        :photo-src="currentPhoto?.filename"
                        :loading="imageLoading"
                        @image-loaded="imageLoading = false"
                    />
                </div>

                <div v-if="conflict" role="alert" class="w-[480px] p-4 text-amber-300">
                    This photo changed while you were editing. Discard the draft to review the latest saved tags.
                </div>
                <div v-else class="w-[480px] flex-shrink-0 h-full flex flex-col overflow-hidden p-4">
                    <!-- Search -->
                    <div class="space-y-3 mb-4 flex-shrink-0">
                        <UnifiedTagSearch
                            v-model="searchQuery"
                            :tags="searchableTags"
                            :brands="tagsStore.brands"
                            :materials="tagsStore.materials"
                            @tag-selected="handleTagSelection"
                            @custom-tag="handleCustomTag"
                            placeholder="Search tags to add..."
                        />
                    </div>

                    <!-- Active tags list -->
                    <div class="flex-1 min-h-0">
                        <ActiveTagsList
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
                    </div>
                </div>
            </div>
        </div>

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
                Prev Page
            </button>
            <span class="text-gray-300 text-sm">
                Page {{ photosStore.photos.current_page }} / {{ photosStore.photos.last_page }}
            </span>
            <button
                @click="goToPage(photosStore.photos.current_page + 1)"
                :disabled="busy || photosStore.photos.current_page >= photosStore.photos.last_page"
                class="px-3 py-1 text-sm bg-gray-700 text-white rounded hover:bg-gray-600 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
            >
                Next Page
            </button>
        </div>
    </div>
</template>

<script setup>
import { useReviewDrafts, useReviewSubmission } from '@/composables/useReviewDrafts.js';
import { useModalStore } from '@/stores/modal';
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useTeamPhotosStore } from '@stores/teamPhotos.js';
import { useTagsStore } from '@stores/tags/index.js';
import { useToast } from 'vue-toastification';

import FacilitatorQueueHeader from './components/FacilitatorQueueHeader.vue';
import FacilitatorQueueFilters from './components/FacilitatorQueueFilters.vue';
import PhotoViewer from '@/views/General/Tagging/v2/components/PhotoViewer.vue';
import UnifiedTagSearch from '@/views/General/Tagging/v2/components/UnifiedTagSearch.vue';
import ActiveTagsList from '@/views/General/Tagging/v2/components/ActiveTagsList.vue';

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

const modalStore = useModalStore();
const busy = computed(() => photosStore.loading || photosStore.submitting);
const currentIndex = ref(0);
const searchQuery = ref('');

// ── Approval guide banner ──
const showApprovalGuide = ref(!localStorage.getItem(`approval-guide-dismissed-${props.teamId}`));
const dismissGuide = () => {
    showApprovalGuide.value = false;
    localStorage.setItem(`approval-guide-dismissed-${props.teamId}`, 'true');
};
const imageLoading = ref(true);

// Filter state
const filterStatus = ref('pending');
const filterDateFrom = ref('');
const filterDateTo = ref('');

// ─── Computed ──────────────────────────────────────────

const photos = computed(() => photosStore.photos.data || []);
const currentPhoto = computed(() => photos.value[currentIndex.value]);

const canGoPrev = computed(() => currentIndex.value > 0 || photosStore.photos.current_page > 1);
const canGoNext = computed(
    () => currentIndex.value < photos.value.length - 1 || photosStore.photos.current_page < photosStore.photos.last_page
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

// ─── Init ──────────────────────────────────────────────

onMounted(async () => {
    photosStore.setFilter(filterStatus.value);
    await photosStore.fetchPhotos(props.teamId);

    if (tagsStore.objects.length === 0) {
        await tagsStore.GET_ALL_TAGS();
    }

    hydrateCurrentPhoto();
});

watch(photos, () => clampIndex());

watch(currentPhoto, () => {
    imageLoading.value = true;
    searchQuery.value = '';
});

// ─── Navigation ────────────────────────────────────────

const handleNavigation = async (direction) => {
    if (busy.value) return;
    if (direction === 'next') {
        if (currentIndex.value < photos.value.length - 1) {
            currentIndex.value++;
        } else if (photosStore.photos.current_page < photosStore.photos.last_page) {
            await goToPage(photosStore.photos.current_page + 1, false);
        }
    } else {
        if (currentIndex.value > 0) {
            currentIndex.value--;
        } else if (photosStore.photos.current_page > 1) {
            await goToPage(photosStore.photos.current_page - 1, true);
        }
    }
};

const goToPage = async (page, last = false) => {
    if (busy.value) return;
    if (await photosStore.fetchPhotos(props.teamId, page, photosStore.appliedParams)) {
        currentIndex.value = last ? Math.max(0, photos.value.length - 1) : 0;
    }
};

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
    photosStore.setFilter('pending');
    reloadPhotos();
};

const reloadPhotos = async () => {
    currentIndex.value = 0;
    await photosStore.fetchPhotos(props.teamId, 1, {
        date_from: filterDateFrom.value || undefined,
        date_to: filterDateTo.value || undefined,
    });
};

// ─── Actions ───────────────────────────────────────────

const submitReview = useReviewSubmission({
    currentPhoto,
    busy,
    drafts,
    toast,
    onSuccess: () => clampIndex(),
    approve: async (photo) => {
        const count = await photosStore.approvePhotos(props.teamId, [photo.id], photo.revision);
        if (count) toast.success('Photo approved');
        return count > 0;
    },
    save: (photo, tags) => photosStore.updateTagsAndApprove(props.teamId, photo.id, tags, photo.revision),
});

const handleRevoke = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    const photoId = currentPhoto.value.id;

    const count = await photosStore.revokePhotos(props.teamId, [photoId]);
    if (count > 0) {
        // Under All the refreshed photo stays selected. Its newly loaded draft must survive.
        toast.success('Photo revoked');
        clampIndex();
    }
};

const handleDelete = async () => {
    if (busy.value || conflict.value || !currentPhoto.value) return;
    const photoId = currentPhoto.value.id;

    const success = await photosStore.deletePhoto(props.teamId, photoId);
    if (success) {
        toast.success('Photo deleted');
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

// ─── Keyboard Shortcuts ───────────────────────────────

const isInputFocused = () => {
    const el = document.activeElement;
    if (!el) return false;
    const tag = el.tagName.toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || el.isContentEditable;
};

const handleKeydown = (e) => {
    if (isInputFocused() || modalStore.show || busy.value || !currentPhoto.value) return;
    if (e.repeat || e.altKey || e.ctrlKey || e.metaKey || e.isComposing || e.defaultPrevented) return;

    switch (e.key) {
        case 'a':
        case 'A':
            e.preventDefault();
            submitReview(false);
            break;

        case 'd':
        case 'D':
            e.preventDefault();
            if (window.confirm('Delete this photo?')) {
                handleDelete();
            }
            break;

        case 'e':
        case 'E':
            if (hasEdits.value) {
                e.preventDefault();
                submitReview(true);
            }
            break;

        case 'r':
        case 'R':
            e.preventDefault();
            if (window.confirm('Revoke approval on this photo?')) {
                handleRevoke();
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

        case 'Escape':
            e.preventDefault();
            searchQuery.value = '';
            break;
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});
</script>
