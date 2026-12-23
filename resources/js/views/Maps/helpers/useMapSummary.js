import { ref, watch } from 'vue';
import { mapRequestHeaders } from './pointsHelper.js';

export function useMapSummary(query, photoCount) {
    const totals = ref(null);
    const summaryError = ref(false);
    const retry = ref(0);
    let loadedQuery;
    let loadedCount;

    watch([query, photoCount, retry], async ([params, count], _, onCleanup) => {
        // Panning and pagination keep the last readout. Changing year clears it.
        if (!params && count > 0) return;
        if (params === loadedQuery && count === loadedCount) return;
        totals.value = null;
        loadedQuery = null;
        summaryError.value = false;
        if (!params) return;
        if (count === 0) {
            totals.value = { brands: 0, people: 0, teams: 0 };
            return;
        }

        const controller = new AbortController();
        onCleanup(() => controller.abort());
        try {
            const response = await fetch('/api/map/summary?' + params, {
                signal: controller.signal,
                headers: mapRequestHeaders(),
            });
            if (!response.ok) throw new Error('Summary unavailable');
            const result = await response.json();
            if (controller.signal.aborted) return;
            if (!['photos', 'brands', 'people', 'teams'].every(key => Number.isInteger(result[key]) && result[key] >= 0)) {
                throw new Error('Invalid map summary');
            }
            loadedQuery = params;
            loadedCount = count;
            totals.value = result;
        } catch {
            if (!controller.signal.aborted) summaryError.value = true;
        }
    }, { immediate: true });

    return { totals, summaryError, retrySummary: () => retry.value++ };
}
