<template>
    <section class="contributor-grid min-h-0 flex-1 overflow-y-auto" :aria-busy="busy">
        <header class="md:sticky top-0 z-10 border-b border-slate-700 bg-gray-900 px-4 py-3">
            <div class="mx-auto flex max-w-screen-2xl flex-wrap items-center gap-3">
                <div class="mr-auto min-w-0">
                    <h1 class="truncate font-semibold">
                        {{ first.user?.username ? '@' + first.user.username : $t('Contributor') }} · #{{
                            first.user_id
                        }}
                    </h1>
                    <p class="text-sm text-slate-300 tabular-nums">
                        {{ page.from }}–{{ page.from + rows.length - 1 }} {{ $t('of') }} {{ page.total }}
                        <span v-if="scope"> · {{ scope }}</span>
                        · {{ first.user_pending }} {{ $t('worldwide') }}
                    </p>
                </div>
                <template v-if="canApprove">
                    <button class="control bg-emerald-700 hover:bg-emerald-600" :disabled="!canAccept" @click="accept">
                        <CheckIcon class="size-4" />
                        {{ $t('Accept selected') }} ({{ selected.length }}/{{ rows.length }})
                    </button>
                    <button
                        class="control ring-1 ring-amber-400/50 text-amber-200"
                        :disabled="busy || !!blocked || !!wholeBlock || sampleIndex < 0"
                        @click="emit('all', sampleIndex)"
                    >
                        {{ first.user?.is_trusted ? $t('Approve all') : $t('Trust & approve all') }}
                        {{ first.user_pending }}
                    </button>
                </template>
            </div>
            <div class="mx-auto mt-2 flex max-w-screen-2xl flex-wrap items-center gap-2 text-sm text-slate-300">
                <p class="mr-auto">
                    {{ $t('Click a photo to enlarge it.') }}
                    <span v-if="canApprove && first.user_pending > page.total" class="text-amber-200">
                        {{ $t('Whole-user approval includes') }} {{ first.user_pending - page.total }}
                        {{ $t('outside this selection.') }}
                    </span>
                </p>
                <button
                    v-if="missing.length"
                    class="control"
                    :disabled="busy"
                    @click="missing.forEach((row) => loadOriginal(row.key))"
                >
                    {{ $t('Load missing originals') }} ({{ missing.length }})
                </button>
                <template v-if="page.last_page > 1">
                    <button
                        class="control"
                        :disabled="busy || page.current_page === 1"
                        @click="emit('page', page.current_page - 1)"
                    >
                        {{ $t('Previous') }}
                    </button>
                    <span class="tabular-nums">{{ page.current_page }} / {{ page.last_page }}</span>
                    <button
                        class="control"
                        :disabled="busy || page.current_page === page.last_page"
                        @click="emit('page', page.current_page + 1)"
                    >
                        {{ $t('Next') }}
                    </button>
                </template>
            </div>
            <div v-if="canApprove && !busy" role="status" class="mx-auto max-w-screen-2xl text-sm text-amber-200">
                <p v-if="blocked">{{ blocked }}</p>
                <p v-else-if="issues">{{ issues }}</p>
                <p v-if="wholeBlock">{{ $t('Approve all') }} · {{ wholeBlock }}</p>
            </div>
        </header>
        <div class="mx-auto grid max-w-screen-2xl grid-cols-2 items-start gap-3 p-4 md:grid-cols-3 lg:grid-cols-5">
            <article
                v-for="({ photo, tags, valid, key, ready, checked, draft }, index) in rows"
                :key="key"
                class="overflow-hidden rounded-xl border bg-slate-800"
                :class="!ready ? 'border-amber-400' : checked && canApprove ? 'border-emerald-500' : 'border-slate-600'"
            >
                <button
                    class="block w-full text-left hover:text-sky-300 focus-visible:ring-2 focus-visible:ring-inset"
                    :disabled="busy || !photo.filename"
                    @click="enlarge(index)"
                >
                    <span class="relative grid aspect-square place-items-center bg-slate-950">
                        <img
                            v-if="source(photo, key)"
                            :key="source(photo, key)"
                            class="absolute size-full object-contain"
                            :src="resolvePhotoUrl(source(photo, key))"
                            :alt="$t('Enlarge photo') + ' #' + photo.id"
                            @load="loaded.add(key)"
                            @error="imageFailed(key)"
                        />
                        <span v-else class="text-sm text-slate-400">{{ $t('Preview unavailable') }}</span>
                        <span
                            v-if="draft"
                            class="absolute left-2 top-2 rounded bg-amber-200 px-2 py-1 text-xs text-gray-900"
                            >{{ $t('Draft') }}</span
                        >
                    </span>
                    <span class="flex flex-wrap justify-between gap-1 px-3 pt-2 text-xs">
                        <span>#{{ photo.id }}</span>
                        <span class="text-slate-400">{{ photo.created_at?.slice(0, 10) }}</span>
                        <span class="w-full truncate">{{
                            photo.country_relation?.country || $t('Unknown country')
                        }}</span>
                    </span>
                </button>
                <div class="p-3 text-sm">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <label
                            v-if="canApprove"
                            class="flex items-center gap-1.5"
                            :class="ready ? 'cursor-pointer' : 'text-slate-400'"
                        >
                            <input
                                type="checkbox"
                                class="size-4 rounded accent-emerald-500"
                                :aria-label="$t('Select photo') + ' #' + photo.id"
                                :disabled="busy || !ready"
                                :checked="checked"
                                @change="emit('toggle', photo.id)"
                            />
                            {{ checked ? $t('Selected') : $t('Select') }}
                        </label>
                        <button
                            class="edit text-sky-300 underline"
                            :disabled="busy"
                            :aria-label="$t('Edit photo') + ' #' + photo.id"
                            @click="emit('edit', photo.id)"
                        >
                            {{ $t('Edit') }}
                        </button>
                    </div>
                    <button
                        v-if="(!photo.preview_url || failed.has(key)) && !originals.has(key) && photo.filename"
                        class="mb-2 text-sky-300 underline"
                        :disabled="busy"
                        @click="loadOriginal(key)"
                    >
                        {{ $t('Load original') }}
                    </button>
                    <p v-if="failed.has(key) && originals.has(key)" class="text-amber-200">
                        {{ $t('Original unavailable') }}
                    </p>
                    <p v-if="!valid" class="text-amber-200">{{ $t('Check tags in editor') }}</p>
                    <ul class="space-y-1 break-words">
                        <li v-for="tag in expanded.has(key) ? tags : tags.slice(0, 3)" :key="tag.id">
                            <strong class="text-sky-200">{{ tag.quantity }}×</strong> {{ describeTag(tag, $t) }}
                            <span v-if="tag.pickedUp" class="text-emerald-300"> · {{ $t('Picked up') }}</span>
                        </li>
                    </ul>
                    <button
                        v-if="tags.length > 3"
                        class="mt-2 text-sky-300"
                        :aria-expanded="expanded.has(key)"
                        @click="expanded.has(key) ? expanded.delete(key) : expanded.add(key)"
                    >
                        {{ expanded.has(key) ? $t('Show fewer') : '+' + (tags.length - 3) + ' ' + $t('more tags') }}
                    </button>
                </div>
            </article>
        </div>
        <dialog
            v-if="peek"
            ref="preview"
            class="m-auto max-w-[95vw] rounded-xl bg-slate-900 p-3 text-white backdrop:bg-black/80"
            :aria-label="$t('Photo preview') + ' #' + peek.photo.id"
            @close="peek = null"
            @click.self="preview.close()"
        >
            <div class="mb-2 flex items-center justify-between gap-4">
                <strong>#{{ peek.photo.id }}</strong>
                <button
                    class="control ml-auto"
                    :disabled="busy"
                    @click="
                        preview.close();
                        emit('edit', peek.photo.id);
                    "
                >
                    {{ $t('Edit') }}
                </button>
                <button class="control" autofocus @click="preview.close()">{{ $t('Close') }}</button>
            </div>
            <img
                v-if="!peek.failed"
                class="max-h-[75dvh] max-w-full object-contain"
                :src="resolvePhotoUrl(peek.photo.filename)"
                :alt="$t('Photo') + ' #' + peek.photo.id"
                @error="peek.failed = true"
            />
            <p v-else role="alert">{{ $t('Original unavailable') }}</p>
            <p v-for="tag in peek.tags" :key="tag.id" class="mt-1 break-words text-sm">
                {{ tag.quantity }}× {{ describeTag(tag, $t) }}
                <span v-if="tag.pickedUp" class="text-emerald-300"> · {{ $t('Picked up') }}</span>
            </p>
        </dialog>
    </section>
</template>

<script setup>
import { computed, reactive, ref, nextTick } from 'vue';
import { useI18n } from 'vue-i18n';
import { CheckIcon } from '@heroicons/vue/24/outline';
import { useTagsStore } from '@stores/tags/index.js';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { hydrateReviewTags } from '@/composables/tagging/tagSerializer';
import { describeTag } from '@/composables/tagging/useTagSearch';
import { isUnresolvedTag } from '@/composables/tagging/catalogue';

const props = defineProps({
    page: Object,
    scope: String,
    busy: Boolean,
    canApprove: Boolean,
    blocked: String,
    dirtyIds: Array,
    wholeBlock: String,
    excluded: Set,
});
const emit = defineEmits(['edit', 'page', 'accept', 'all', 'toggle']);
const { t } = useI18n();
const preview = ref(null);
const peek = ref(null);

async function enlarge(index) {
    peek.value = { ...rows.value[index] };
    await nextTick();
    preview.value?.showModal();
}

const catalogue = useTagsStore();
const loaded = reactive(new Set());
const failed = reactive(new Set());
const originals = reactive(new Set());
const expanded = reactive(new Set());
const first = computed(() => props.page.data[0]);
const tiles = computed(() =>
    props.page.data.map((photo) => {
        const tags = hydrateReviewTags(photo, catalogue);
        const valid = !!photo.page_revision && tags.length > 0 && !tags.some(isUnresolvedTag);
        return { photo, tags, valid, key: photo.id + '-' + photo.page_revision };
    })
);
// Loading a preview or toggling a checkbox does not require rebuilding the tags.
const rows = computed(() =>
    tiles.value.map((tile) => {
        const draft = props.dirtyIds.includes(tile.photo.id);
        const ready = tile.valid && loaded.has(tile.key) && !draft;
        return { ...tile, draft, ready, checked: ready && !props.excluded.has(tile.photo.id) };
    })
);
const sampleIndex = computed(() => {
    const loadedIndex = rows.value.findIndex((row) => row.ready);
    // A missing thumbnail can still have a usable original.
    return loadedIndex >= 0 ? loadedIndex : rows.value.findIndex((row) => row.valid && !failed.has(row.key));
});
const missing = computed(() =>
    rows.value.filter(({ photo, key }) => !source(photo, key) && !originals.has(key) && photo.filename)
);
const selected = computed(() => rows.value.filter((row) => row.checked).map((row) => row.photo));
const canAccept = computed(() => !props.busy && !props.blocked && props.canApprove && selected.value.length > 0);
const issues = computed(() => {
    const tags = tiles.value.filter((row) => !row.valid).length;
    const images = tiles.value.filter(({ photo, key }) => !source(photo, key)).length;
    return [tags && t('Check tags') + ' (' + tags + ')', images && t('Missing previews') + ' (' + images + ')']
        .filter(Boolean)
        .join(' · ');
});

function source(photo, key) {
    if (failed.has(key)) return null;
    return originals.has(key) ? photo.filename : photo.preview_url;
}

function imageFailed(key) {
    failed.add(key);
    loaded.delete(key);
}

function loadOriginal(key) {
    originals.add(key);
    failed.delete(key);
}

function accept() {
    if (canAccept.value) emit('accept', selected.value);
}
</script>

<style scoped>
.control {
    @apply inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium disabled:opacity-40;
}
.control:not(.bg-emerald-700) {
    @apply bg-slate-800 hover:bg-slate-700;
}
</style>
