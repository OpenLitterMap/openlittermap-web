<template>
    <div v-if="adminStore.queueLock" class="flex-1 bg-gray-900 p-8 text-white text-center">
        <button v-if="adminStore.queueLock === 'required'" class="underline" @click="reopenChallenge">
            {{ $t('Verify your identity to resume review') }}
        </button>
        <span v-else>{{ $t('Admin access required.') }}</span>
    </div>
    <ReviewOverview
        v-else-if="adminStore.onDashboard"
        landing
        v-model:search="contributorSearch"
        :filters="adminStore.activeFilters"
        :context="adminStore.filterContext"
        @total="adminStore.stats.total_pending = $event"
        @review="reviewSelection"
    />
    <main v-else class="review-queue flex flex-col min-h-0 flex-1 bg-gray-900 text-white">
        <button
            v-if="gridSession && !gridOpen && !draftPhotoId"
            class="bg-slate-800 px-4 py-2 text-sm text-sky-200 hover:bg-slate-700"
            :disabled="busy"
            @click="returnToGrid"
        >
            ← {{ $t('Back to photo grid') }}
        </button>
        <AdminQueueHeader
            v-if="!gridOpen"
            v-model:panel="panel"
            :photo="currentPhoto"
            :pending-count="adminStore.pendingCount"
            :position="position"
            :total="adminStore.photos.total"
            :current-page="adminStore.photos.current_page"
            :last-page="adminStore.photos.last_page"
            :user-id="adminStore.filters.user_id"
            :username="appliedUsername"
            :filter-count="Object.keys(adminStore.activeFilters).length"
            :can-go-prev="canGoPrev"
            :can-go-next="canGoNext"
            :busy="busy"
            :overview-disabled="queueBusy"
            :has-edits="hasEdits"
            :conflict="conflict"
            :photo-ready="photoReady"
            @remove-user="setUser(null)"
            @navigate="navigate"
            @jump="goToPage"
            @submit="submitReview"
            @discard="discardDraft()"
            @reset-tags="handleResetTags"
            @delete="handleDelete"
        >
            <AdminQueueFilters
                :filters="filterForm"
                :countries="adminStore.countries"
                :countries-status="adminStore.countriesStatus"
                :states="adminStore.states"
                :states-status="adminStore.statesStatus"
                :labels="filterLabels"
                :busy="busy"
                @retry-countries="adminStore.fetchCountries()"
                @retry-states="adminStore.fetchStates()"
                @update-filter="handleFilterUpdate"
                @apply="applyFilters"
                @reset="resetFilters"
            />
        </AdminQueueHeader>

        <ReviewCatalogueNotice
            v-if="currentPhoto && (!gridOpen || catalogueStatus === 'error')"
            :status="catalogueStatus"
            @retry="loadCatalogue"
        />
        <ReviewShortcuts v-if="panel === 'shortcuts'" @close="panel = ''" />

        <ReviewOverview
            v-if="panel === 'dashboard'"
            v-model:search="contributorSearch"
            :filters="adminStore.activeFilters"
            :read-only="busy"
            :initial-country="dashboardSelection ? adminStore.filterContext.country : null"
            :context="adminStore.filterContext"
            @close="panel = ''"
            @total="adminStore.stats.total_pending = $event"
            @review="reviewSelection"
        />

        <ContributorApproval
            v-if="statusUser"
            :key="statusUser + '-' + adminStore.reviewerId"
            ref="approval"
            :user-id="statusUser"
            :photo-ready="photoReady"
            :photo="currentPhoto"
            :busy="busy"
            :disabled="!!approvalBlock"
            @busy="approvalBusy = $event"
            @completed="completeRun"
            @dismiss="adminStore.dismissRun()"
            @clear="resetFilters"
        />

        <ContributorGrid
            v-if="gridSession && photos.length && !draftPhotoId"
            v-show="gridOpen"
            :key="adminStore.filters.user_id + '-' + adminStore.photos.current_page"
            :page="adminStore.photos"
            :scope="filterChips.map((chip) => chip.label).join(' · ')"
            :busy="busy"
            :blocked="
                approvalBlock ||
                (catalogueStatus === 'loading' || catalogueStatus === 'error'
                    ? $t('Load the tag catalogue to review this page.')
                    : '')
            "
            :can-approve="!!approvalUser && !['running', 'paused'].includes(activeRun?.state)"
            :dirty-ids="drafts.dirtyIds.value"
            @back="panel = 'dashboard'"
            @edit="openGridPhoto"
            @page="goToPage"
            @accept="acceptPage"
            @all="openGridPhoto(0, true)"
        />
        <div v-if="adminStore.loading && !(gridOpen && photos.length)" class="m-auto text-slate-400" role="status">
            {{ $t('Loading photos…') }}
        </div>
        <div v-else-if="adminStore.filterError" class="m-auto p-4 text-center" role="alert">
            {{ adminStore.filterError }}
            <button class="underline ml-3" :disabled="busy" @click="resetFilters">{{ $t('Clear all filters') }}</button>
        </div>
        <div v-else-if="adminStore.photosError" class="m-auto" role="alert">
            {{ $t('Could not load the review queue.') }}
            <button class="underline ml-2" @click="retryPhoto">{{ $t('Retry') }}</button>
            <button class="underline ml-3" :disabled="busy" @click="resetFilters">{{ $t('Clear all filters') }}</button>
        </div>
        <div v-else-if="!gridOpen && missingPhotoId && photos.length" class="m-auto text-center" role="alert">
            <p>{{ $t('Photo #{id} is no longer on this page.', { id: missingPhotoId }) }}</p>
            <button class="underline text-sky-300" :disabled="busy" @click="missingPhotoId = null">
                {{ $t('Continue review') }}
            </button>
        </div>
        <div v-else-if="!photos.length" class="m-auto text-center" role="status">
            <h2 class="text-xl font-semibold mb-2">
                {{
                    dashboardSelection || draftPhotoId ? $t('No photos match this selection') : $t('No pending photos')
                }}
            </h2>
            <button
                v-if="drafts.dirtyIds.value.includes(draftPhotoId ?? Number(adminStore.filters.photo_id))"
                class="underline text-amber-200 mr-3"
                @click="discardDraft(draftPhotoId ?? Number(adminStore.filters.photo_id))"
            >
                {{ $t('Discard unavailable draft') }}
            </button>
            <button
                v-if="dashboardSelection && !draftPhotoId"
                class="mr-3 text-sky-300 underline"
                :disabled="queueBusy"
                @click="panel = 'dashboard'"
            >
                {{ $t('Back to dashboard') }}
            </button>
            <button
                v-if="Object.keys(adminStore.activeFilters).length && !activeRun"
                class="text-sky-300 underline"
                :disabled="busy"
                @click="resetFilters"
            >
                {{ $t('Clear all filters') }}
            </button>
        </div>
        <div
            v-else-if="!gridOpen && currentPhoto"
            class="panes grid min-h-0 flex-1"
            :class="{ collapsed: editorCollapsed }"
            :inert="busy"
        >
            <QueuePhotoViewer
                :key="currentPhoto.id"
                ref="viewer"
                show-map
                show-shortcuts
                :can-skip="canGoNext"
                @retry="retryPhoto"
                @skip="navigate('next')"
                v-model:magnifier="magnifier"
                :photo="currentPhoto"
                @shortcuts="panel = 'shortcuts'"
            />
            <aside class="flex min-h-0 min-w-0 flex-col border-l border-slate-700" :aria-label="$t('Tag review')">
                <button
                    class="editor-toggle bg-slate-800 px-3 py-2 text-sm text-sky-200"
                    :aria-expanded="!editorCollapsed"
                    @click="editorCollapsed = !editorCollapsed"
                >
                    {{ editorCollapsed ? $t('Show tags') : $t('Hide tags') }}
                </button>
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
                            >{{ currentPhoto.user_pending?.toLocaleString() }} {{ $t('pending') }}</span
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
                            {{ currentPhoto.user_pending?.toLocaleString() }} {{ $t('pending overall') }}
                        </p>
                        <button
                            class="mt-3 text-sky-300 hover:underline"
                            :disabled="busy"
                            @click="setUser(currentPhoto.user_id)"
                        >
                            {{ $t('Review this user') }}
                        </button>
                        <p v-if="hasOtherFilters" class="text-xs text-slate-400">
                            {{ $t('Keeps your current filters') }}
                        </p>
                        <template
                            v-if="
                                approvalUser === currentPhoto.user_id &&
                                !['running', 'paused'].includes(activeRun?.state)
                            "
                        >
                            <button
                                class="mt-3 block w-full rounded-md bg-emerald-700 px-3 py-2 font-semibold hover:bg-emerald-600 disabled:opacity-50"
                                :disabled="busy || !!approvalBlock || !photoReady"
                                @click="openApproval"
                            >
                                {{ currentPhoto.user?.is_trusted ? $t('Approve all') : $t('Trust & approve all') }}
                            </button>
                            <p class="mt-2 text-xs text-slate-300">
                                {{
                                    $t(
                                        'Covers all pending photos for this contributor, even outside your filters. We’ll send one summary email if any are approved.'
                                    )
                                }}
                            </p>
                            <p v-if="approvalBlock || !photoReady" class="mt-2 text-xs text-amber-200">
                                {{ approvalBlock || $t('Check the photo and its tags before starting a bulk review.') }}
                            </p>
                        </template>
                    </div>
                </div>
                <DraftConflict v-if="conflict" :drafts="drafts" class="review-conflict" />
                <TagEditor
                    v-else
                    compact
                    class="flex-1"
                    :key="currentPhoto.id"
                    :inert="catalogueStatus === 'loading' || catalogueStatus === 'error'"
                    :search-key="searchKey"
                    :editor="drafts"
                />
            </aside>
        </div>
        <ReviewProgress
            :ids="drafts.dirtyIds.value"
            :current-id="gridOpen ? null : currentPhoto?.id"
            :counts="counts"
            :busy="busy"
            @jump="openDraft"
            :draft-photo-id="draftPhotoId"
            @clear-draft-filter="clearDraftFilter"
        >
            <button
                v-for="chip in filterChips"
                :key="chip.key"
                :disabled="busy"
                class="rounded-full bg-sky-900 px-2 py-1 text-sky-100"
                @click="removeFilter(chip.key)"
            >
                {{ chip.label }} ×
            </button>
        </ReviewProgress>
    </main>
</template>

<script setup>
import { useI18n } from 'vue-i18n';
import ReviewProgress from '@/components/Review/ReviewProgress.vue';
import DraftConflict from '@/components/Review/DraftConflict.vue';
import { useReviewProgress } from '@/composables/useReviewProgress';
import { useReviewCatalogue, useReviewDrafts, useReviewSubmission } from '@/composables/useReviewDrafts.js';
import { useQueueNavigation } from '@/composables/useQueueNavigation';
import { useReviewShortcuts } from '@/composables/useReviewShortcuts';
import { useAdminQueueFilters } from '@/composables/useAdminQueueFilters';
import { useQueueSession } from '@/composables/useQueueSession';
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import { useUserStore } from '@stores/user/index.js';
import { useToast } from 'vue-toastification';
import { useAdminQueueStore } from '@stores/adminQueue.js';
import { useTagsStore } from '@stores/tags/index.js';

import ReviewShortcuts from './components/ReviewShortcuts.vue';
import ContributorGrid from './components/ContributorGrid.vue';
import ReviewOverview from './components/ReviewOverview.vue';
import ContributorApproval from './components/ContributorApproval.vue';
import AdminQueueHeader from './components/AdminQueueHeader.vue';
import AdminQueueFilters from './components/AdminQueueFilters.vue';
import ReviewCatalogueNotice from '@/components/Review/ReviewCatalogueNotice.vue';
import QueuePhotoViewer from '@/components/Review/QueuePhotoViewer.vue';
import { ChevronDownIcon, UserCircleIcon } from '@heroicons/vue/24/outline';
import TagEditor from '@/components/Tagging/TagEditor.vue';

const { t } = useI18n();
const toast = useToast();
const userStore = useUserStore();

const adminStore = useAdminQueueStore();
const tagsStore = useTagsStore();

const approval = ref(null);
const approvalBusy = ref(false);
const approvalUser = computed(() =>
    adminStore.reviewerId && userStore.hasRole?.('superadmin') ? Number(adminStore.filters.user_id) || null : null
);
const activeRun = computed(() =>
    approvalUser.value && adminStore.approvalRun?.user_id === approvalUser.value ? adminStore.approvalRun : null
);
// A finished run can still report mail status after moving to the next contributor.
const statusUser = computed(() => {
    if (approvalUser.value) return approvalUser.value;
    const run = adminStore.approvalRun;
    return adminStore.reviewerId && userStore.hasRole?.('superadmin') && run?.state === 'completed'
        ? run.user_id
        : null;
});
const queueBusy = computed(
    () => !!adminStore.queueLock || adminStore.loading || adminStore.submitting || approvalBusy.value
);
const busy = computed(() => queueBusy.value || activeRun.value?.state === 'running');
const searchKey = ref(0);
const viewer = ref(null);
const editorCollapsed = ref(false);
const contributorSearch = ref('');
const editingGridPhoto = ref(false);
const gridSession = computed(
    () => adminStore.dashboardSelection && !!adminStore.filters.user_id && !adminStore.filters.photo_id
);
const gridOpen = computed(() => gridSession.value && !editingGridPhoto.value && !adminStore.draftFocus);
watch(
    () => adminStore.filters,
    () => {
        editingGridPhoto.value = false;
    }
);
const magnifier = ref({ enabled: false, size: 180, zoom: 2 });
const panel = ref('');
const dialogOpen = computed(() => adminStore.onDashboard || panel.value === 'dashboard' || panel.value === 'shortcuts');

function closeOutside(event) {
    if (dialogOpen.value) return;
    if (!event.target.closest?.('[data-queue-popover]')) panel.value = '';
}

// ─── Computed ──────────────────────────────────────────

const {
    currentIndex,
    photos,
    currentPhoto,
    missingPhotoId,
    position,
    canGoPrev,
    canGoNext,
    handleNavigation,
    goToPage,
    retryPhoto,
    draftPhotoId,
    jumpDraft,
    clearDraftFilter,
} = useQueueNavigation(adminStore, busy, (page, options) => fetchSelection(page, options), { stayAtEnd: true });
const {
    dashboardSelection,
    filterForm,
    appliedUsername,
    hasOtherFilters,
    draftLabels,
    filterLabels,
    hasFilterEdits,
    fetchSelection,
    continueReview,
    setUser,
    reviewSelection,
    applyFilters,
    resetFilters,
    handleFilterUpdate,
    filterChips,
    removeFilter,
} = useAdminQueueFilters({ currentIndex, panel, dialogOpen, busy, activeRun });

const drafts = useReviewDrafts(currentPhoto, tagsStore);
const { catalogueStatus, loadCatalogue } = useReviewCatalogue(
    tagsStore,
    drafts,
    () => !adminStore.onDashboard && !adminStore.queueLock
);
const photoReady = computed(() => !!viewer.value?.ready && catalogueStatus.value === 'ready');
const { counts, submitted, navigate } = useReviewProgress({
    drafts,
    photos,
    currentIndex,
    busy,
    preloadNext: () => !gridSession.value,
    handleNavigation,
    counters: { Reset: 0 },
});

const { hasEdits, conflict, cleanupPhotoState, discardDraft } = drafts;

const approvalBlock = computed(() => {
    if (draftPhotoId.value) return t('Clear the photo filter before starting a bulk review.');
    if (adminStore.loading || adminStore.submitting) return t('Wait for the queue to finish updating.');
    if (hasFilterEdits.value) return t('Apply or reset your filter changes first.');
    if (drafts.hasContributorEdits(approvalUser.value)) return t('Save or discard this contributor’s drafts first.');
    return '';
});

function completeRun() {
    editingGridPhoto.value = false;
    continueReview();
}

function returnToGrid() {
    editingGridPhoto.value = false;
    panel.value = '';
    missingPhotoId.value = null;
}

async function openGridPhoto(index, wholeUser = false) {
    if (busy.value || !photos.value[index] || !gridOpen.value) return;
    missingPhotoId.value = null;
    currentIndex.value = index;
    editorCollapsed.value = false;
    editingGridPhoto.value = true;
    if (wholeUser) {
        // Require an original and its tags before using the existing approval preview.
        await nextTick();
        panel.value = 'contributor';
    }
}

function openDraft(id) {
    if (busy.value) return;
    if (gridOpen.value) editingGridPhoto.value = true;
    jumpDraft(id);
}

async function acceptPage() {
    if (
        !gridOpen.value ||
        busy.value ||
        approvalBlock.value ||
        !approvalUser.value ||
        activeRun.value?.state === 'paused'
    )
        return;
    const result = await adminStore.acceptPage();
    if (!result) return;
    counts.Approved += result.approved;
    counts.Skipped += result.skipped;
    currentIndex.value = 0;
    continueReview();
}

function openApproval() {
    if (busy.value || approvalBlock.value || !photoReady.value || approvalUser.value !== currentPhoto.value?.user_id)
        return;
    panel.value = '';
    approval.value?.open();
}

// ─── Init ──────────────────────────────────────────────

const { reopenChallenge } = useQueueSession({
    currentIndex,
    missingPhotoId,
    drafts,
    draftLabels,
    approvalBusy,
    panel,
    searchKey,
});

// Close transient controls on navigation, keeping each photo’s draft.
watch(
    () => adminStore.queueLock,
    (lock) => {
        if (lock) contributorSearch.value = '';
    }
);
watch(currentPhoto, () => {
    if (!dialogOpen.value) panel.value = '';
    searchKey.value++;
});

// ─── Actions ───────────────────────────────────────────

const submitReview = useReviewSubmission({
    photoReady,
    currentPhoto,
    busy,
    drafts,
    toast,
    onSuccess(result, editing) {
        submitted(result, editing);
        if (gridSession.value) returnToGrid();
        continueReview();
    },
    approve: (photo) => adminStore.approvePhoto(photo.id, photo.revision),
    save: (photo, tags) => adminStore.updateTagsAndApprove(photo.id, tags, photo.revision),
});

async function confirmPhotoAction(message, action, counter) {
    const photo = currentPhoto.value;
    if (busy.value || conflict.value || !photo) return;
    panel.value = '';
    if (!window.confirm(message)) return;
    const result = await action(photo.id, photo.revision);
    if (result) {
        if (!result.leftQueue) counts[counter]++;
        cleanupPhotoState(photo.id);
        if (gridSession.value) returnToGrid();
        continueReview();
    }
}

const handleResetTags = () =>
    confirmPhotoAction(t('Reset all tags and return this photo to the untagged queue?'), adminStore.resetTags, 'Reset');
const handleDelete = () =>
    confirmPhotoAction(t('Delete this photo? This cannot be undone.'), adminStore.deletePhoto, 'Deleted');

useReviewShortcuts({
    currentPhoto,
    busy,
    conflict,
    panel,
    dialogOpen: computed(() => gridOpen.value || dialogOpen.value),
    viewer,
    searchKey,
    submitReview,
    handleNavigation: navigate,
    handleDelete,
    resetOrRevoke: handleResetTags,
});

onMounted(() => {
    document.addEventListener('pointerdown', closeOutside);
    document.addEventListener('focusin', closeOutside);
});

onUnmounted(() => {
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
:deep(.queue-search input) {
    height: 40px;
    padding-block: 0;
}
:deep(.queue-search [role='listbox']) {
    max-height: min(45dvh, 360px);
}
@media (max-height: 660px) {
    .contributor {
        padding-block: 5px;
    }
    :deep(.queue-search input) {
        height: 34px;
    }
    :deep(.review-tags h3) {
        padding-block: 2px;
    }
    :deep(.review-list) {
        padding-bottom: 0;
    }
    :deep(.review-list > * + *) {
        margin-top: 4px;
    }
}
.editor-toggle {
    display: none;
}
@media (max-width: 767px) {
    .panes {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: minmax(0, 1fr) minmax(0, 1fr);
    }
    .panes.collapsed {
        grid-template-rows: minmax(0, 1fr) auto;
    }
    .collapsed aside > :not(.editor-toggle) {
        display: none;
    }
    .editor-toggle {
        display: block;
    }
    .contributor {
        padding-block: 6px;
    }
    :deep(.queue-search [role='listbox']) {
        max-height: 20dvh;
    }
    aside [data-queue-popover] > div {
        max-height: 26dvh;
        overflow-y: auto;
    }
}
</style>
