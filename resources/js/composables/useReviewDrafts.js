import { computed, ref, watch } from 'vue';
import { hydrateReviewTags, buildReviewPayload, reviewSearchOptions } from './reviewTags.js';

// Scoped to the mounted queue. Never persist drafts in Pinia or browser storage.
export function useReviewDrafts(currentPhoto, tagsStore) {
    const searchableTags = computed(() => reviewSearchOptions(tagsStore));
    const tagsByPhoto = ref({});
    const originals = ref({});
    const activeTags = computed(() => tagsByPhoto.value[currentPhoto.value?.id] ?? []);
    const original = computed(() => originals.value[currentPhoto.value?.id]);
    const hasEdits = computed(() =>
        Boolean(original.value && original.value.json !== JSON.stringify(activeTags.value))
    );
    const conflict = computed(() => hasEdits.value && original.value.revision !== currentPhoto.value.revision);

    function hasContributorEdits(userId) {
        return Object.entries(originals.value).some(
            ([id, original]) => original.userId === userId && original.json !== JSON.stringify(tagsByPhoto.value[id])
        );
    }

    function cleanupPhotoState(id) {
        delete tagsByPhoto.value[id];
        delete originals.value[id];
    }

    function clearDrafts() {
        tagsByPhoto.value = {};
        originals.value = {};
    }

    function hydrateCurrentPhoto() {
        const photo = currentPhoto.value;
        if (!photo || hasEdits.value) return;
        const tags = hydrateReviewTags(photo, (category, object) => tagsStore.getCloId(category, object));
        tagsByPhoto.value[photo.id] = tags;
        originals.value[photo.id] = { json: JSON.stringify(tags), revision: photo.revision, userId: photo.user_id };
    }

    function discardDraft() {
        if (!currentPhoto.value || !window.confirm('Discard your unsaved edits and use the latest saved tags?')) return;
        cleanupPhotoState(currentPhoto.value.id);
        hydrateCurrentPhoto();
    }

    watch(
        currentPhoto,
        (photo, previous) => {
            // Keep only dirty drafts when moving through a large backlog or locking the queue.
            if (previous && previous.id !== photo?.id) {
                const id = previous.id;
                if (originals.value[id]?.json === JSON.stringify(tagsByPhoto.value[id])) cleanupPhotoState(id);
            }
            hydrateCurrentPhoto();
        },
        { immediate: true }
    );

    let nextTagId = 0;
    function appendTag(fields) {
        if (!currentPhoto.value || !original.value) return;
        activeTags.value.push({
            id: `new-${++nextTagId}`,
            quantity: 1,
            pickedUp: null,
            brands: [],
            materials: [],
            customTags: [],
            ...fields,
        });
    }

    function handleTagSelection(selected) {
        if (!selected?.raw) return;
        const { type, raw } = selected;
        if (type === 'object' || type === 'type') {
            appendTag({
                object: type === 'type' ? raw.object : raw,
                cloId: selected.cloId ?? null,
                categoryId: selected.categoryId ?? raw.category?.id ?? null,
                categoryKey: selected.categoryKey ?? raw.category?.key ?? null,
                typeId: selected.typeId ?? null,
                pickedUp: true,
            });
        } else if (type === 'brand' || type === 'material') {
            appendTag({ [type]: raw, type: `${type}-only` });
        }
    }

    function handleCustomTag(customTag) {
        appendTag({ custom: true, key: customTag.key });
    }

    function removeTag(tagId) {
        const index = activeTags.value.findIndex((tag) => tag.id === tagId);
        if (index >= 0) activeTags.value.splice(index, 1);
    }

    const updateTagQuantity = (tagId, quantity) => {
        const tag = activeTags.value.find((t) => t.id === tagId);
        if (tag) tag.quantity = Math.max(1, Math.min(100, quantity));
    };

    const setPickedUp = (tagId, value) => {
        const tag = activeTags.value.find((t) => t.id === tagId);
        if (tag) tag.pickedUp = value;
    };

    const setTagType = (tagId, typeId) => {
        const tag = activeTags.value.find((t) => t.id === tagId);
        if (tag) tag.typeId = typeId;
    };

    const addTagDetail = (tagId, detail) => {
        const tag = activeTags.value.find((t) => t.id === tagId);
        if (!tag) return;

        if (detail.type === 'brand') {
            if (!tag.brands) tag.brands = [];
            if (tag.brand?.id !== detail.value.id && !tag.brands.some((b) => b.id === detail.value.id)) {
                tag.brands.push(detail.value);
            }
        } else if (detail.type === 'material') {
            if (!tag.materials) tag.materials = [];
            if (tag.material?.id !== detail.value.id && !tag.materials.some((m) => m.id === detail.value.id)) {
                tag.materials.push(detail.value);
            }
        } else if (detail.type === 'custom') {
            if (!tag.customTags) tag.customTags = [];
            if (tag.key !== detail.value && !tag.customTags.includes(detail.value)) {
                tag.customTags.push(detail.value);
            }
        }
    };

    const removeTagDetail = (tagId, detail) => {
        const tag = activeTags.value.find((t) => t.id === tagId);
        if (!tag) return;

        if (detail.type === 'brand') {
            tag.brands = tag.brands?.filter((b) => b.id !== detail.value.id) || [];
        } else if (detail.type === 'material') {
            tag.materials = tag.materials?.filter((m) => m.id !== detail.value.id) || [];
        } else if (detail.type === 'custom') {
            tag.customTags = tag.customTags?.filter((c) => c !== detail.value) || [];
        }
    };

    return {
        searchableTags,
        handleTagSelection,
        handleCustomTag,
        updateTagQuantity,
        setPickedUp,
        setTagType,
        addTagDetail,
        removeTagDetail,
        removeTag,
        tagsByPhoto,
        activeTags,
        hasEdits,
        hasContributorEdits,
        conflict,
        cleanupPhotoState,
        clearDrafts,
        hydrateCurrentPhoto,
        discardDraft,
    };
}

// A and E must obey the same rules as their corresponding buttons.
export function useReviewSubmission({ currentPhoto, busy, drafts, save, approve, onSuccess, toast }) {
    return async function submitReview(editing) {
        const photo = currentPhoto.value;
        if (!photo || busy.value || drafts.conflict.value || editing !== drafts.hasEdits.value) return;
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
            onSuccess();
            drafts.hydrateCurrentPhoto();
        }
    };
}
