import { computed, onUnmounted, ref, watch } from 'vue';

export function useQueueNavigation(store, busy, fetchPage, { stayAtEnd = false } = {}) {
    const currentIndex = ref(0);
    const photos = computed(() => store.photos.data);
    const missingPhotoId = ref(null);
    const currentPhoto = computed(() => (missingPhotoId.value ? null : photos.value[currentIndex.value]));
    const lastIndex = computed(() => Math.max(0, photos.value.length - 1));
    const canGoPrev = computed(() => currentIndex.value > 0 || store.photos.current_page > 1);
    const canGoNext = computed(
        () => currentIndex.value < lastIndex.value || store.photos.current_page < store.photos.last_page
    );
    const position = computed(() => {
        const page = store.photos;
        return currentPhoto.value ? (page.from ?? (page.current_page - 1) * page.per_page + 1) + currentIndex.value : 0;
    });

    // A draft lookup is temporary. Keep the queue URL, filters and original page intact.
    const draftPhotoId = computed(() => store.draftFocus?.id);
    function jumpDraft(id) {
        if (busy.value) return;
        const index = photos.value.findIndex((photo) => photo.id === id);
        if (index >= 0) {
            missingPhotoId.value = null;
            currentIndex.value = index;
            return;
        }
        store.draftFocus = { id, page: store.draftFocus?.page ?? store.photos.current_page };
        currentIndex.value = 0;
        return fetchPage(1);
    }

    function clearDraftFilter() {
        if (busy.value || !store.draftFocus) return;
        const { page } = store.draftFocus;
        store.draftFocus = null;
        return goToPage(page);
    }
    onUnmounted(() => {
        store.draftFocus = null;
    });

    function clampIndex() {
        currentIndex.value = Math.min(currentIndex.value, lastIndex.value);
    }

    watch(
        () => store.photos,
        (page, previous) => {
            // Only refreshes follow a photo by ID. Filters, paging and completed reviews choose a new row.
            const id = missingPhotoId.value ?? previous.data[currentIndex.value]?.id;
            missingPhotoId.value = null;
            if (page.preserveSelection && id) {
                const index = page.data.findIndex((photo) => photo.id === id);
                if (index >= 0) {
                    currentIndex.value = index;
                    return;
                }
                // Keep the ID even while a failed refresh has cleared the rows. A retry may find it again.
                missingPhotoId.value = id;
            }
            if (stayAtEnd && store.submitting && page.current_page < previous.current_page)
                currentIndex.value = lastIndex.value;
            else clampIndex();
        }
    );

    function retryPhoto() {
        if (busy.value) return;
        const page = store.photos;
        if (store.photosError && !page.preserveSelection) return goToPage(page.current_page);
        return fetchPage(page.current_page, { preserveSelection: true });
    }

    async function goToPage(page, last = false) {
        if (busy.value || !(await fetchPage(page))) return false;
        currentIndex.value = last ? lastIndex.value : 0;
        return true;
    }

    async function handleNavigation(direction) {
        const next = direction === 'next';
        if (busy.value || !(next ? canGoNext : canGoPrev).value) return false;
        const step = next ? 1 : -1;
        if (currentIndex.value === (next ? lastIndex.value : 0)) {
            return goToPage(store.photos.current_page + step, !next);
        }
        missingPhotoId.value = null;
        currentIndex.value += step;
        return true;
    }

    return {
        currentIndex,
        photos,
        currentPhoto,
        missingPhotoId,
        canGoPrev,
        canGoNext,
        position,
        clampIndex,
        handleNavigation,
        goToPage,
        retryPhoto,
        draftPhotoId,
        jumpDraft,
        clearDraftFilter,
    };
}
