import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { usePhotosStore } from '@/stores/photos';
import { destination, readSelection, selectionQuery, switchView } from '@/stores/photos/selection';

export function useUploadNavigation(onboarding, saving) {
    const route = useRoute();
    const router = useRouter();
    const store = usePhotosStore();
    const current = shallowRef(null);
    const missing = ref(null);
    const index = ref(0);
    const position = computed(() => (store.currentPage - 1) * store.pagination.per_page + index.value);
    let retryOptions;
    let writingUrl = false;
    let alive = true;

    async function select(offset) {
        index.value = offset;
        current.value = store.photos[offset] ?? null;
        missing.value = null;
        if (onboarding || !alive) return;
        const query = selectionQuery(store.currentFilters, store.currentPage, current.value?.id);
        const switchedView = query.view !== readSelection(route.query, true).filters.view;
        // Back steps through views. My uploads skips these entries to reach the original grid.
        const distance = router.options?.history.state.uploadGridDistance;
        const state = distance ? { uploadGridDistance: distance + Number(switchedView) } : {};
        writingUrl = true;
        try {
            if (switchedView) await router.push({ path: '/tag', query, state });
            else await router.replace({ path: '/tag', query, state });
        } finally {
            writingUrl = false;
        }
    }

    // One selection request for entry, view changes and writes. If a row leaves the
    // filter, its successor moves into the old slot. The last slot wraps to zero.
    async function load(options) {
        retryOptions = options;
        const { filters, page = 1, anchor, strict, offset = 0, advance = false } = options;
        if (!(await store.load({ filters, page, anchor })) || !alive) return false;
        const found = anchor ? store.photos.findIndex((p) => p.id === anchor) : -1;
        if (strict && anchor && found < 0) {
            if (options.fallbackAll) return jump(anchor);
            current.value = null;
            missing.value = anchor;
            return false;
        }
        if (!store.pagination.total) {
            if (page !== 1) return load({ filters });
            await select(0);
        } else {
            const target =
                found < 0 ? offset : (store.currentPage - 1) * store.pagination.per_page + found + Number(advance);
            const next = destination(store.pagination, target);
            if (next.page !== store.currentPage) return load({ filters, page: next.page, offset: target });
            await select(next.index);
        }
        return true;
    }

    function start() {
        const { filters, page, photo } = readSelection(onboarding ? {} : route.query, true);
        if (!onboarding && route.query.photo != null && !photo) {
            retryOptions = null;
            store.requestId++;
            store.loading = false;
            store.error = false;
            current.value = null;
            missing.value = true;
            return;
        }
        return load({ filters, page, anchor: photo, strict: true, offset: (page - 1) * filters.perPage });
    }

    function navigate(step) {
        if (store.loading || !current.value || store.pagination.total < 2) return;
        const offset = position.value + step;
        const next = destination(store.pagination, offset);
        if (next.page === store.currentPage) return select(next.index);
        return load({ filters: store.currentFilters, page: next.page, offset });
    }

    function changeView(view) {
        return load({ filters: switchView(store.currentFilters, view), anchor: current.value?.id });
    }

    function clearFilters(view = store.currentFilters.view) {
        const filters = { ...readSelection({}).filters, view, perPage: store.currentFilters.perPage };
        return load({ filters, anchor: current.value?.id });
    }

    function jump(id, preserveSelection = false) {
        const filters = preserveSelection
            ? store.currentFilters
            : { ...readSelection({}).filters, perPage: store.currentFilters.perPage };
        return load({ filters, anchor: id, strict: true, fallbackAll: preserveSelection });
    }

    function refresh(advance = false, deleted = false) {
        return load({
            filters: store.currentFilters,
            page: store.currentPage,
            anchor: deleted ? null : current.value?.id,
            offset: position.value,
            advance,
        });
    }

    function back() {
        const distance = router.options?.history.state.uploadGridDistance;
        if (distance) return router.go(-distance);
        const previous = window.history.state?.back;
        if (previous?.split('?')[0] === '/uploads') router.back();
        else router.replace({ path: '/uploads', query: selectionQuery(store.currentFilters, store.currentPage) });
    }

    onBeforeRouteUpdate(() => writingUrl || !saving.value);
    watch(
        () => route.fullPath,
        () => {
            if (!writingUrl && route.name === 'AddTags') start();
        }
    );
    onBeforeUnmount(() => {
        alive = false;
        store.requestId++;
    });
    return {
        current,
        missing,
        position,
        navigate,
        changeView,
        jump,
        refresh,
        back,
        start,
        clearFilters,
        retry: () => (retryOptions ? load(retryOptions) : start()),
    };
}
