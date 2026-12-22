import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { hydrateReviewTags } from './tagSerializer';
import { snapshot } from './tagSnapshot';

export function useUploadDrafts(current, catalogue, saving) {
    const { t } = useI18n();
    const entries = ref(new Map());
    const draft = computed(() => entries.value.get(current.value?.id));
    const tags = computed(() => draft.value?.tags ?? []);
    const changed = (entry) => snapshot(entry.tags) !== entry.original;
    const dirty = computed(() => !!draft.value && changed(draft.value));
    const dirtyIds = computed(() => [...entries.value].filter(([, entry]) => changed(entry)).map(([id]) => id));
    const conflict = computed(() => dirty.value && current.value.revision !== draft.value.revision);
    const saved = computed(() => (current.value ? hydrateReviewTags(current.value, catalogue) : []));

    function hydrate() {
        const photo = current.value;
        if (!photo || !catalogue.objects.length) return;
        const rows = hydrateReviewTags(photo, catalogue);
        entries.value.set(photo.id, {
            tags: rows,
            original: snapshot(rows),
            revision: photo.revision,
            undo: null,
        });
    }
    watch(
        [current, () => catalogue.objects.length],
        ([photo], [previous]) => {
            const old = entries.value.get(previous?.id);
            if (old && !changed(old)) entries.value.delete(previous.id);
            // A retried POST can return the exact edits already committed by the first request.
            if (photo && (!dirty.value || (conflict.value && snapshot(saved.value) === snapshot(tags.value))))
                hydrate();
        },
        { flush: 'sync' }
    );

    function markSaved() {
        // Keep the submitted cards mounted until the new selection is ready.
        draft.value.original = snapshot(tags.value);
        draft.value.undo = null;
    }

    function discard(id) {
        if (!window.confirm(t('Discard your unsaved edits?'))) return;
        entries.value.delete(id);
        if (id === current.value?.id) hydrate();
    }
    function keep() {
        if (
            !conflict.value ||
            !window.confirm(t('Keep editing your draft? Saving it will replace the latest saved tags.'))
        )
            return;
        draft.value.original = snapshot(saved.value);
        draft.value.revision = current.value.revision;
    }
    function remove(id) {
        const index = tags.value.findIndex((tag) => tag.id === id);
        if (index >= 0) draft.value.undo = { index, removed: tags.value.splice(index, 1) };
    }
    function clear() {
        draft.value.undo = { index: 0, removed: tags.value.splice(0) };
    }
    function undo() {
        const { index, removed } = draft.value.undo;
        tags.value.splice(index, 0, ...removed);
        draft.value.undo = null;
    }
    function warn(event) {
        if (!dirtyIds.value.length && !saving.value) return;
        event.preventDefault();
        event.returnValue = '';
    }
    onBeforeRouteLeave(
        () =>
            !saving.value && (!dirtyIds.value.length || window.confirm(t('Leave and discard all unsaved photo edits?')))
    );
    onMounted(() => window.addEventListener('beforeunload', warn));
    onUnmounted(() => window.removeEventListener('beforeunload', warn));
    return {
        tags,
        draft,
        dirty,
        dirtyIds,
        conflict,
        saved,
        markSaved,
        keep,
        discard,
        remove,
        clear,
        undo,
        forget: (id) => entries.value.delete(id),
        reset: () => entries.value.clear(),
    };
}
