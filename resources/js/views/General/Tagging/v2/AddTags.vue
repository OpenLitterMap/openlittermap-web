<template>
    <div class="h-[calc(100vh-73px)] bg-gradient-to-br from-slate-900 via-blue-900 to-emerald-900 flex flex-col overflow-hidden">
        <!-- Success flash overlay -->
        <transition name="flash">
            <div v-if="showSuccessFlash" class="absolute inset-0 z-40 pointer-events-none border-2 border-emerald-400/60 rounded-xl" />
        </transition>

        <!-- Onboarding step indicator -->
        <div v-if="onboarding" class="px-4">
            <StepIndicator :current-step="3" />
        </div>

        <!-- Enhanced Header with integrated actions and XP display -->
        <TaggingHeader
            :current-photo="currentPhoto"
            :photos="paginatedPhotos"
            :current-index="currentPhotoIndex"
            :tags="activeTags"
            :xp-preview="calculateXP"
            :submitting="isSubmitting"
            :has-unresolved-tags="hasUnresolvedTags"
            :is-edit-mode="isEditMode"
            @navigate="handleNavigation"
            @skip="skipPhoto"
            @clear="clearAllTags"
            @submit="submitTags"
        />

        <!-- Main Content Area -->
        <div class="flex-1 overflow-hidden relative">
            <!-- Empty state (no untagged photos) -->
            <div v-if="!hasPhotos && !imageLoading" class="flex items-center justify-center h-full">
                <div class="text-center max-w-md px-6">
                    <div class="w-16 h-16 mx-auto mb-6 bg-emerald-500/20 border border-emerald-500/30 rounded-2xl flex items-center justify-center">
                        <svg class="w-8 h-8 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <h2 class="text-xl font-semibold text-white mb-2">{{ $t('All photos tagged!') }}</h2>
                    <p class="text-white/50 text-sm mb-6">{{ $t('Upload more photos or review your tagged photos.') }}</p>
                    <div class="flex items-center justify-center gap-3">
                        <router-link to="/upload" class="px-4 py-2 bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 rounded-lg text-sm font-medium hover:bg-emerald-500/30 transition-colors">
                            {{ $t('Upload Photos') }}
                        </router-link>
                        <router-link to="/uploads" class="px-4 py-2 bg-white/5 text-white/60 border border-white/10 rounded-lg text-sm font-medium hover:bg-white/10 transition-colors">
                            {{ $t('My Photos') }}
                        </router-link>
                    </div>
                </div>
            </div>

            <!-- Two-panel layout -->
            <div v-else class="flex flex-col lg:flex-row p-4 lg:p-6 gap-4 lg:gap-6 h-full overflow-hidden">
                <!-- Left Panel: Photo Viewer (50-60%) -->
                <div class="lg:w-[55%] h-[35vh] lg:h-full flex-shrink-0">
                    <PhotoViewer
                        show-delete
                        :photo-src="currentPhotoSrc"
                        :loading="imageLoading"
                        :deleting="isDeleting"
                        @image-loaded="imageLoading = false"
                        @delete="deletePhoto"
                    />
                </div>

                <!-- Right Panel: Tag Panel (40-50%) -->
                <div class="lg:w-[45%] flex-1 min-h-0 flex flex-col overflow-hidden">
                    <!-- Search Section -->
                    <div class="space-y-3 mb-4 flex-shrink-0">
                        <!-- Learn about tagging prompt -->
                        <div
                            v-if="showTaggingHelp"
                            class="bg-blue-500/10 border border-blue-500/20 rounded-lg px-4 py-2 flex items-center justify-between"
                        >
                            <a
                                href="/faq/tagging"
                                target="_blank"
                                class="flex items-center gap-2 text-blue-400 hover:text-blue-300 text-sm"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                                    />
                                </svg>
                                {{ $t('Learn about tagging') }}
                            </a>
                            <button @click="hideTaggingHelp" class="text-white/30 hover:text-white/60 transition-colors">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>

                        <!-- Onboarding quick-select chips -->
                        <OnboardingChips
                            v-if="onboarding && hasPhotos"
                            @add-tag="handleTagSelection"
                        />

                        <!-- Reassurance copy during onboarding -->
                        <p v-if="onboarding && activeTags.length > 0" class="mb-2 text-xs text-emerald-400/70">
                            One tag is enough to get started. You can always edit later.
                        </p>
                    </div>
                    <TagEditor
                        ref="searchRef"
                        upload
                        :editor="editor"
                        :has-photos="hasPhotos"
                        class="flex-1"
                    >
                        <!-- Quick suggestions -->
                        <div v-if="recentTags.length > 0 && hasPhotos">
                            <span class="text-xs text-white/40 mr-2">{{ $t('Recent:') }}</span>
                            <div class="flex flex-wrap gap-2 mt-1">
                                <button
                                    v-for="tag in recentTags"
                                    :key="tag.id"
                                    @click="handleTagSelection(tag)"
                                    class="text-xs px-2 py-1 bg-white/5 text-white/60 border border-white/10 rounded hover:bg-white/10 transition-colors"
                                >
                                    {{ tag.type === 'type' ? tag.label + ' ' + tag.objectLabel : (tag.label || formatKey(tag.key)) }}
                                    <span v-if="tag.categoryKey" class="text-white/30">· {{ tag.categoryLabel || formatKey(tag.categoryKey) }}</span>
                                </button>
                            </div>
                        </div>
                    </TagEditor>

                    <!-- Confirm button (sticky bottom of tag panel) -->
                    <div class="flex-shrink-0 pt-3 mt-auto">
                        <button
                            @click="submitTags"
                            :disabled="!canSubmit"
                            class="w-full py-3 bg-emerald-500 hover:bg-emerald-600 disabled:bg-white/5 disabled:text-white/20 disabled:border-white/10 text-white font-semibold rounded-xl transition-all flex items-center justify-center gap-2 text-sm"
                        >
                            <template v-if="!isSubmitting">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                {{ isEditMode ? (activeTags.length === 0 ? $t('Clear All Tags') : $t('Update Tags')) : $t('Confirm Tags') }}
                                <span v-if="activeTags.length > 0" class="text-emerald-200/80 text-xs">({{ activeTags.length }})</span>
                            </template>
                            <template v-else>
                                <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                                </svg>
                                {{ $t('Saving...') }}
                            </template>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Keyboard shortcuts hint -->
        <div class="absolute bottom-4 left-4 z-30">
            <button
                @click="showShortcuts = !showShortcuts"
                class="w-7 h-7 bg-white/5 border border-white/10 rounded-lg flex items-center justify-center text-white/30 hover:text-white/60 hover:bg-white/10 transition-colors text-xs font-mono"
                :title="$t('Keyboard shortcuts')"
            >?</button>
            <div
                v-if="showShortcuts"
                class="absolute bottom-9 left-0 bg-slate-800/95 backdrop-blur border border-white/10 rounded-xl p-4 text-xs space-y-1.5 w-56 max-w-[calc(100vw-2rem)] shadow-xl"
            >
                <p class="text-white/50 text-[10px] font-semibold uppercase tracking-widest mb-2">{{ $t('Keyboard shortcuts') }}</p>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Confirm tags') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">Enter</kbd></div>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Focus search') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">/</kbd></div>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Clear search') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">Esc</kbd></div>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Previous photo') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">J / ←</kbd></div>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Next photo') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">K / →</kbd></div>
                <div class="flex justify-between"><span class="text-white/60">{{ $t('Set quantity') }}</span><kbd class="text-white/40 bg-white/5 px-1.5 py-0.5 rounded font-mono">1–9</kbd></div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useToast } from 'vue-toastification';
import { hydrateReviewTags, buildReviewPayload } from '@/composables/tagging/tagSerializer';
import { useTagEditor } from '@/composables/tagging/useTagEditor';
import { formatKey } from '@/composables/tagging/useTagSearch';
import { usePhotosStore } from '@stores/photos/index.js';
import { useTagsStore } from '@stores/tags/index.js';
import { useUserStore } from '@stores/user/index.js';

import TaggingHeader from './components/TaggingHeader.vue';
import TagEditor from '@/components/Tagging/TagEditor.vue';
import PhotoViewer from './components/PhotoViewer.vue';

import StepIndicator from '@/components/onboarding/StepIndicator.vue';
import OnboardingChips from '@/components/onboarding/OnboardingChips.vue';
import { calculateTotalXp, getToastSummary } from '@/composables/tagging/xpCalculator';

const props = defineProps({
    onboarding: {
        type: Boolean,
        default: false,
    },
});

const { t } = useI18n();
const toast = useToast();
const route = useRoute();
const router = useRouter();

// Stores
const photosStore = usePhotosStore();
const tagsStore = useTagsStore();
const userStore = useUserStore();

// User's default picked_up preference (items_remaining=false means picked_up=true)
const defaultPickedUp = computed(() => {
    const val = userStore.user?.picked_up;
    if (val === true || val === 1) return true;
    if (val === false || val === 0) return false;
    return null;
});

// State
const currentPhotoIndex = ref(0);

const tagsByPhoto = ref({}); // { [photoId]: Tag[] }
const recentTags = ref([]);
const imageLoading = ref(true);
const isSubmitting = ref(false);
const showTaggingHelp = ref(true);
const isEditMode = ref(false);
const editPhotoId = ref(null);
const showShortcuts = ref(false);
const showSuccessFlash = ref(false);
const isDeleting = ref(false);
const searchRef = ref(null);

// Computed
const paginatedPhotos = computed(() => photosStore.paginated);
const currentPhoto = computed(() => paginatedPhotos.value?.data?.[currentPhotoIndex.value]);
const currentPhotoSrc = computed(() => currentPhoto.value?.filename);
const hasPhotos = computed(() => !!currentPhoto.value);

// Get current photo's tags
const activeTags = computed(() => {
    const photoId = currentPhoto.value?.id;
    if (!photoId) return [];
    return tagsByPhoto.value[photoId] || [];
});

// Progress tracking
const untaggedTotal = computed(() => photosStore.untaggedStats.leftToTag ?? paginatedPhotos.value?.total ?? 0);
const taggedCount = computed(() => {
    const initial = photosStore.untaggedStats.totalPhotos ?? 0;
    return Math.max(0, initial - untaggedTotal.value);
});
const progressPercent = computed(() => {
    const total = photosStore.untaggedStats.totalPhotos ?? 0;
    if (total === 0) return 0;
    return Math.min(100, (taggedCount.value / total) * 100);
});

// XP preview excludes upload credit.
const calculateXP = computed(() => {
    if (!hasPhotos.value) return 0;
    return calculateTotalXp(activeTags.value);
});

// Validation: check if any object tag is missing its CLO id
const hasUnresolvedTags = computed(() => {
    return activeTags.value.some((tag) => tag.unresolved || (tag.object && !tag.cloId));
});

const canSubmit = computed(() => {
    if (!currentPhoto.value || isSubmitting.value || hasUnresolvedTags.value) return false;
    if (activeTags.value.length === 0 && !isEditMode.value) return false;
    return true;
});


// Helper to ensure photo has an array in tagsByPhoto
const ensurePhotoTags = () => {
    const photoId = currentPhoto.value?.id;
    if (!photoId) return null;
    if (!tagsByPhoto.value[photoId]) {
        tagsByPhoto.value[photoId] = [];
    }
    return photoId;
};

// Initialize
onMounted(async () => {
    const tagsPromise = tagsStore.objects.length === 0
        ? tagsStore.GET_ALL_TAGS()
        : Promise.resolve();

    // Check for specific photo (photo query param)
    const photoIdParam = route.query.photo;
    if (photoIdParam) {
        // Edit mode needs tags for CLO lookups — await tags first
        await tagsPromise;

        editPhotoId.value = parseInt(photoIdParam);

        const photo = await photosStore.GET_SINGLE_PHOTO(editPhotoId.value);
        if (photo?.team_approved_at) {
            toast.info(t('Only a school reviewer can edit an approved photo.'));
            return router.replace('/uploads');
        }
        if (photo) {
            // Set up the store with just this photo
            photosStore.paginated = {
                data: [photo],
                current_page: 1,
                last_page: 1,
                per_page: 1,
                total: 1,
            };
            photosStore.photos = [photo];

            // Only enter edit mode if photo already has tags (replace vs add)
            if (photo.new_tags?.length > 0) {
                isEditMode.value = true;
                tagsByPhoto.value[photo.id] = hydrateReviewTags(photo, tagsStore);
            }
        }
    } else {
        // Normal mode: load tags and photos in parallel
        await Promise.all([
            tagsPromise,
            photosStore.fetchUntaggedData(1, { tagged: false }),
        ]);
    }

    // If no photos available after fetch, stop showing loading state
    if (!currentPhoto.value) {
        imageLoading.value = false;
    }

    const stored = localStorage.getItem('recentTags');
    if (stored) {
        // Filter out stale entries from before category disambiguation was added
        const parsed = JSON.parse(stored).filter((t) => t.type !== 'object' || t.cloId);
        recentTags.value = parsed.slice(0, 5);
        localStorage.setItem('recentTags', JSON.stringify(recentTags.value));
    }

    const hideHelp = localStorage.getItem('hideTaggingHelp');
    if (hideHelp === 'true') {
        showTaggingHelp.value = false;
    }

    document.addEventListener('keydown', handleKeyDown);
});

onUnmounted(() => {
    document.removeEventListener('keydown', handleKeyDown);
});

// Keyboard shortcuts
const handleKeyDown = (event) => {
    // Ctrl/Cmd+Enter or bare Enter (when not in input): confirm tags
    if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
        event.preventDefault();
        if (activeTags.value.length > 0 && !hasUnresolvedTags.value) {
            submitTags();
        }
        return;
    }

    // All other shortcuts: skip if user is typing in a form field
    const target = event.target;
    const isInput = target.tagName === 'INPUT' || target.tagName === 'SELECT' || target.tagName === 'TEXTAREA';

    // Escape: clear search or close shortcuts panel
    if (event.key === 'Escape') {
        if (showShortcuts.value) {
            showShortcuts.value = false;
            return;
        }
        if (isInput) {
            target.blur();
            return;
        }
    }

    if (isInput) return;

    // Enter (bare, not in input): confirm tags
    if (event.key === 'Enter') {
        event.preventDefault();
        if (activeTags.value.length > 0 && !hasUnresolvedTags.value) {
            submitTags();
        }
        return;
    }

    // / : focus search
    if (event.key === '/') {
        event.preventDefault();
        const input = searchRef.value?.$el?.querySelector('input') || document.getElementById('unified-tag-search-input');
        input?.focus();
        return;
    }

    // J or ArrowLeft: previous photo
    if (event.key === 'j' || event.key === 'J' || event.key === 'ArrowLeft') {
        handleNavigation('prev');
        return;
    }

    // K or ArrowRight: next photo
    if (event.key === 'k' || event.key === 'K' || event.key === 'ArrowRight') {
        handleNavigation('next');
        return;
    }

    // 1-9: set quantity on last tag
    if (event.key >= '1' && event.key <= '9' && !event.ctrlKey && !event.metaKey) {
        if (activeTags.value.length > 0) {
            const photoId = currentPhoto.value?.id;
            if (photoId && tagsByPhoto.value[photoId]?.length > 0) {
                tagsByPhoto.value[photoId][tagsByPhoto.value[photoId].length - 1].quantity = parseInt(event.key);
            }
        }
    }
};

// Navigation
const handleNavigation = async (direction) => {
    if (direction === 'next') {
        if (currentPhotoIndex.value < paginatedPhotos.value.data.length - 1) {
            currentPhotoIndex.value++;
        } else if (paginatedPhotos.value.current_page < paginatedPhotos.value.last_page) {
            await photosStore.GET_USERS_PHOTOS(paginatedPhotos.value.current_page + 1, { tagged: false });
            currentPhotoIndex.value = 0;
        }
    } else {
        if (currentPhotoIndex.value > 0) {
            currentPhotoIndex.value--;
        } else if (paginatedPhotos.value.current_page > 1) {
            await photosStore.GET_USERS_PHOTOS(paginatedPhotos.value.current_page - 1, { tagged: false });
            currentPhotoIndex.value = paginatedPhotos.value.data.length - 1;
        }
    }
    // Only show loading skeleton if there's actually a photo to load
    imageLoading.value = !!currentPhoto.value;
};

const skipPhoto = () => {
    handleNavigation('next');
};

const deletePhoto = async () => {
    const photoId = currentPhoto.value?.id;
    if (!photoId || isDeleting.value) return;

    isDeleting.value = true;
    try {
        // Clear any pending tags for this photo
        delete tagsByPhoto.value[photoId];

        // DELETE_PHOTO handles metrics reversal, S3 cleanup, soft delete, toast, and refreshes photos
        await photosStore.DELETE_PHOTO(photoId);

        // Refresh user XP/level (non-blocking)
        userStore.REFRESH_USER();

        // Clamp index after the photo list is refreshed
        const newLength = paginatedPhotos.value?.data?.length || 0;
        if (newLength === 0) {
            currentPhotoIndex.value = 0;
        } else if (currentPhotoIndex.value >= newLength) {
            currentPhotoIndex.value = newLength - 1;
        }
        imageLoading.value = true;
    } catch (error) {
        // DELETE_PHOTO already shows error toast
        console.error('Failed to delete photo:', error);
    } finally {
        isDeleting.value = false;
    }
};

const hideTaggingHelp = () => {
    showTaggingHelp.value = false;
    localStorage.setItem('hideTaggingHelp', 'true');
};

const editor = useTagEditor(activeTags, tagsStore, {
    canEdit: () => !isSubmitting.value && !!ensurePhotoTags(),
    incrementDuplicates: true,
    pickedUp: () => defaultPickedUp.value,
    onSelected: (selected) => updateRecentTags(selected),
});
const { handleTagSelection } = editor;

const updateRecentTags = (tag) => {
    const filtered = recentTags.value.filter((t) => t.id !== tag.id);
    recentTags.value = [tag, ...filtered].slice(0, 5);
    localStorage.setItem('recentTags', JSON.stringify(recentTags.value));
};

const clearAllTags = () => {
    const photoId = currentPhoto.value?.id;
    if (photoId) {
        tagsByPhoto.value[photoId] = [];
    }
};

// Submit tags
const submitTags = async () => {
    if (isSubmitting.value) return;
    if (!canSubmit.value) return;

    isSubmitting.value = true;
    const { id: photoId, lat: photoLat, lon: photoLon, school_team: schoolTeam } = currentPhoto.value;

    // Snapshot XP before tags are cleared
    const submittedXp = calculateXP.value;
    const submittedTags = [...activeTags.value];

    try {
        // Upload edits can clear the photo. Reviews require at least one observation.
        const tagsForUpload = submittedTags.length ? buildReviewPayload(submittedTags) : [];
        if (isEditMode.value) {
            await photosStore.REPLACE_TAGS({
                photoId: photoId,
                tags: tagsForUpload,
            });

            userStore.REFRESH_USER();
            router.push('/uploads');
        } else {
            const result = await photosStore.UPLOAD_TAGS({
                photoId: photoId,
                tags: tagsForUpload,
            });

            if (result && !result.success) {
                throw new Error(result.message || 'Failed to save tags');
            }

            // Refresh user XP/level (non-blocking)
            userStore.REFRESH_USER();

            if (result?.already_tagged) {
                toast.info(t('This photo was already tagged. No new tags were saved.'));
            } else if (schoolTeam) {
                toast.success(t('Tags saved. XP will be awarded after teacher approval.'));
            } else {
                toast.success(`+${submittedXp} XP earned\n${getToastSummary(submittedTags)}`, { timeout: 3000 });
            }

            // Clear only this photo's tags after successful submit
            delete tagsByPhoto.value[photoId];

            // Onboarding: set completion optimistically (avoids redirect loop
            // if REFRESH_USER hasn't returned before Celebration CTAs are clicked)
            if (props.onboarding) {
                if (userStore.user) {
                    userStore.user.onboarding_completed_at = new Date().toISOString();
                }
                router.push({ path: '/onboarding/complete', query: { photo: photoId, lat: photoLat, lon: photoLon } });
                return;
            }

            // If we came from a specific photo link, go back to uploads
            if (editPhotoId.value) {
                router.push('/uploads');
            } else {
                // Show success flash then auto-advance
                showSuccessFlash.value = true;
                setTimeout(() => { showSuccessFlash.value = false; }, 400);

                // UPLOAD_TAGS already reloaded photos — the tagged photo is removed
                // from the untagged list, so currentPhotoIndex now points to the next
                // photo. Just clamp if we were at the end.
                const newLength = paginatedPhotos.value?.data?.length || 0;
                if (newLength === 0) {
                    currentPhotoIndex.value = 0;
                } else if (currentPhotoIndex.value >= newLength) {
                    currentPhotoIndex.value = newLength - 1;
                }
                imageLoading.value = true;
            }
        }
    } catch (error) {
        console.error('Failed to submit tags:', error);
        const msg = error?.response?.data?.message || error?.response?.data?.errors?.tags?.[0] || error.message || 'Failed to save tags. Please try again.';
        toast.error(msg);
    } finally {
        isSubmitting.value = false;
    }
};

// Watch for photo changes
watch(currentPhotoSrc, () => {
    imageLoading.value = true;
});
</script>

<style scoped>
.flash-enter-active {
    animation: flash-in 0.4s ease-out;
}
.flash-leave-active {
    animation: flash-out 0.3s ease-in;
}
@keyframes flash-in {
    0% { opacity: 0; }
    30% { opacity: 1; }
    100% { opacity: 0; }
}
@keyframes flash-out {
    from { opacity: 0; }
    to { opacity: 0; }
}
</style>
