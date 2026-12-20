import { computed, ref, watch } from 'vue';

export function useQueueNavigation(store, busy, fetchPage, { stayAtEnd = false } = {}) {
    const currentIndex = ref(0);
    const photos = computed(() => store.photos.data);
    const currentPhoto = computed(() => photos.value[currentIndex.value]);
    const lastIndex = computed(() => Math.max(0, photos.value.length - 1));
    const canGoPrev = computed(() => currentIndex.value > 0 || store.photos.current_page > 1);
    const canGoNext = computed(
        () => currentIndex.value < lastIndex.value || store.photos.current_page < store.photos.last_page
    );
    const position = computed(() => {
        const page = store.photos;
        return currentPhoto.value ? (page.from ?? (page.current_page - 1) * page.per_page + 1) + currentIndex.value : 0;
    });

    function clampIndex() {
        currentIndex.value = Math.min(currentIndex.value, lastIndex.value);
    }

    watch(
        () => store.photos,
        (page, previous) => {
            if (stayAtEnd && store.submitting && page.current_page < previous.current_page)
                currentIndex.value = lastIndex.value;
            else clampIndex();
        }
    );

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
        currentIndex.value += step;
        return true;
    }

    return {
        currentIndex,
        photos,
        currentPhoto,
        canGoPrev,
        canGoNext,
        position,
        clampIndex,
        handleNavigation,
        goToPage,
    };
}
