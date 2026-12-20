import { useI18n } from 'vue-i18n';
import { computed, onMounted, ref, shallowReactive, watch } from 'vue';
import { isUnresolvedTag } from './tagging/catalogue';
import { useTagEditor } from './tagging/useTagEditor';
import { hydrateReviewTags, buildReviewPayload } from './tagging/tagSerializer';

// Compare only persisted fields. A translated label or catalogue refresh is not an edit.
function snapshot(tags) {
    return JSON.stringify(
        tags.map((tag) => [
            tag.cloId,
            tag.typeId,
            tag.quantity,
            tag.pickedUp,
            tag.custom && tag.key,
            tag.brand?.id,
            tag.brand?.quantity,
            tag.material?.id,
            tag.brands.map((item) => [item.id, item.quantity ?? 1]),
            tag.materials.map((item) => item.id),
            tag.customTags,
        ])
    );
}

// Scoped to the mounted queue. Never persist drafts in Pinia or browser storage.
export function useReviewDrafts(currentPhoto, tagsStore) {
    const { t } = useI18n();
    const entries = shallowReactive(new Map());
    const current = computed(() => entries.get(currentPhoto.value?.id));
    const activeTags = computed(() => current.value?.tags.value ?? []);
    const hasEdits = computed(() => current.value?.dirty.value ?? false);
    const conflict = computed(() => hasEdits.value && current.value.revision !== currentPhoto.value.revision);
    const dirtyIds = computed(() =>
        [...entries.values()].filter((entry) => entry.dirty.value).map((entry) => entry.id)
    );
    const savedTags = computed(() => (conflict.value ? hydrateReviewTags(currentPhoto.value, tagsStore) : []));

    function hasContributorEdits(userId) {
        return dirtyIds.value.some((id) => entries.get(id).userId === userId);
    }

    function cleanupPhotoState(id) {
        entries.delete(id);
    }

    function clearDrafts() {
        entries.clear();
    }

    function hydrateCurrentPhoto() {
        const photo = currentPhoto.value;
        if (!photo || hasEdits.value) return;
        const saved = hydrateReviewTags(photo, tagsStore);
        setDraft(photo, ref(saved), saved);
    }

    function setDraft(photo, tags, saved) {
        const original = snapshot(saved);
        entries.set(photo.id, {
            id: photo.id,
            userId: photo.user_id,
            revision: photo.revision,
            tags,
            dirty: computed(() => original !== snapshot(tags.value)),
        });
    }

    function keepDraft() {
        const photo = currentPhoto.value;
        if (!conflict.value || !photo.revision) return;
        // Only a later, explicit save can replace tags. A further change will conflict again.
        if (!window.confirm(t('Keep editing your draft? Saving it will replace the latest saved tags.'))) return;
        setDraft(photo, current.value.tags, savedTags.value);
    }

    function discardDraft(id = currentPhoto.value?.id) {
        if (!entries.has(id) || !window.confirm(t('Discard your unsaved edits and use the latest saved tags?'))) return;
        cleanupPhotoState(id);
        if (id === currentPhoto.value?.id) hydrateCurrentPhoto();
    }

    watch(
        currentPhoto,
        (photo, previous) => {
            // Keep only dirty drafts when moving through a large backlog or locking the queue.
            if (previous && previous.id !== photo?.id) {
                const id = previous.id;
                if (!entries.get(id)?.dirty.value) cleanupPhotoState(id);
            }
            hydrateCurrentPhoto();
        },
        { immediate: true }
    );

    return {
        ...useTagEditor(activeTags, tagsStore, { canEdit: () => !!current.value }),
        dirtyIds,
        savedTags,
        hasEdits,
        hasContributorEdits,
        conflict,
        cleanupPhotoState,
        clearDrafts,
        hydrateCurrentPhoto,
        discardDraft,
        keepDraft,
    };
}

// Load independently of the photo request, so retrying the catalogue never changes the selection.
export function useReviewCatalogue(tagsStore, drafts) {
    const loading = ref(false);
    const catalogueStatus = computed(() => {
        if (loading.value) return 'loading';
        if (!tagsStore.objects.length) return 'error';
        return drafts.activeTags.value.some(isUnresolvedTag) ? 'unresolved' : 'ready';
    });

    async function loadCatalogue() {
        if (loading.value || tagsStore.objects.length) return;
        loading.value = true;
        try {
            await tagsStore.GET_ALL_TAGS();
            drafts.hydrateCurrentPhoto();
        } finally {
            loading.value = false;
        }
    }

    onMounted(loadCatalogue);
    return { catalogueStatus, loadCatalogue };
}

// A and E must obey the same rules as their corresponding buttons.
export function useReviewSubmission({ currentPhoto, photoReady, busy, drafts, save, approve, onSuccess, toast }) {
    return async function submitReview(editing) {
        const photo = currentPhoto.value;
        if (!photo || !photoReady.value || busy.value || drafts.conflict.value || editing !== drafts.hasEdits.value)
            return;
        let tags;
        if (editing) {
            try {
                tags = buildReviewPayload(drafts.activeTags.value);
            } catch (error) {
                toast.error(error.message);
                return;
            }
        }
        const success = editing ? await save(photo, tags) : await approve(photo);
        if (success) {
            drafts.cleanupPhotoState(photo.id);
            onSuccess(success, editing);
            drafts.hydrateCurrentPhoto();
        }
    };
}
