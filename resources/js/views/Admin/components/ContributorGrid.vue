<template>
    <section class="contributor-grid min-h-0 flex-1 overflow-y-auto" :aria-busy="busy">
        <header class="md:sticky top-0 z-10 border-b border-slate-700 bg-gray-900 px-4 py-3">
            <div class="mx-auto flex max-w-screen-2xl flex-wrap items-center gap-3">
                <button class="control" :disabled="busy" @click="emit('back')">
                    <ArrowLeftIcon class="size-4" /> {{ $t('Back to contributors') }}
                </button>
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
                        {{ rows.length === 1 ? $t('Accept this photo') : $t('Accept these') + ' ' + rows.length }}
                    </button>
                    <button
                        class="control ring-1 ring-amber-400/50 text-amber-200"
                        :disabled="busy || !!blocked"
                        @click="emit('all')"
                    >
                        {{ first.user?.is_trusted ? $t('Approve all') : $t('Trust & approve all') }}
                        {{ first.user_pending }}
                    </button>
                </template>
            </div>
            <div class="mx-auto mt-2 flex max-w-screen-2xl flex-wrap items-center gap-2 text-sm text-slate-300">
                <p class="mr-auto">
                    {{ $t('Open a photo to edit its tags.') }}
                    <span v-if="canApprove && first.user_pending > page.total" class="text-amber-200">
                        {{ $t('Whole-user approval includes') }} {{ first.user_pending - page.total }}
                        {{ $t('outside this selection.') }}
                    </span>
                </p>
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
            <p
                v-if="canApprove && !busy && !canAccept"
                role="status"
                class="mx-auto mt-1 max-w-screen-2xl text-sm text-amber-200"
            >
                {{ blocked || $t('Check all images and resolve incomplete tags before accepting this page.') }}
            </p>
        </header>
        <div class="mx-auto grid max-w-screen-2xl grid-cols-2 items-start gap-3 p-4 md:grid-cols-3 lg:grid-cols-5">
            <article
                v-for="({ photo, tags, valid, key }, index) in rows"
                :key="key"
                class="overflow-hidden rounded-xl border border-slate-700 bg-slate-800"
            >
                <button
                    class="block w-full text-left hover:text-sky-300 focus-visible:ring-2 focus-visible:ring-inset"
                    :disabled="busy"
                    @click="emit('edit', index)"
                >
                    <span class="relative grid aspect-square place-items-center bg-slate-950">
                        <img
                            v-if="source(photo, key)"
                            :key="source(photo, key)"
                            class="absolute size-full object-contain"
                            :src="resolvePhotoUrl(source(photo, key))"
                            :alt="$t('Edit photo') + ' #' + photo.id"
                            @load="loaded.add(key)"
                            @error="
                                failed.add(key);
                                loaded.delete(key);
                            "
                        />
                        <span v-else class="text-sm text-slate-400">{{ $t('Preview unavailable') }}</span>
                        <span
                            v-if="dirtyIds.includes(photo.id)"
                            class="absolute left-2 top-2 rounded bg-amber-200 px-2 py-1 text-xs text-gray-900"
                            >{{ $t('Draft') }}</span
                        >
                    </span>
                    <span class="flex flex-wrap justify-between gap-1 px-3 pt-2 text-xs">
                        <span>#{{ photo.id }}</span>
                        <span class="text-slate-400">{{ photo.created_at?.slice(0, 10) }}</span>
                    </span>
                </button>
                <div class="p-3 text-sm">
                    <button
                        v-if="(!photo.preview_url || failed.has(key)) && !originals.has(key) && photo.filename"
                        class="mb-2 text-sky-300 underline"
                        :disabled="busy"
                        @click="
                            originals.add(key);
                            failed.delete(key);
                        "
                    >
                        {{ $t('Load original') }}
                    </button>
                    <p v-if="!valid" class="text-amber-200">{{ $t('Check tags in editor') }}</p>
                    <ul class="space-y-1 break-words">
                        <li v-for="tag in expanded.has(key) ? tags : tags.slice(0, 3)" :key="tag.id">
                            <strong class="text-sky-200">{{ tag.quantity }}×</strong> {{ label(tag) }}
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
    </section>
</template>

<script setup>
import { computed, reactive } from 'vue';
import { ArrowLeftIcon, CheckIcon } from '@heroicons/vue/24/outline';
import { useTagsStore } from '@stores/tags/index.js';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { hydrateReviewTags } from '@/composables/tagging/tagSerializer';
import { formatKey } from '@/composables/tagging/useTagSearch';
import { isUnresolvedTag } from '@/composables/tagging/catalogue';

const props = defineProps({
    page: Object,
    scope: String,
    busy: Boolean,
    canApprove: Boolean,
    blocked: String,
    dirtyIds: Array,
});
const emit = defineEmits(['back', 'edit', 'page', 'accept', 'all']);
const catalogue = useTagsStore();
const loaded = reactive(new Set());
const failed = reactive(new Set());
const originals = reactive(new Set());
const expanded = reactive(new Set());
const first = computed(() => props.page.data[0]);
const rows = computed(() =>
    props.page.data.map((photo) => {
        const tags = hydrateReviewTags(photo, catalogue);
        const valid = !!photo.page_revision && tags.length > 0 && !tags.some(isUnresolvedTag);
        return { photo, tags, valid, key: photo.id + '-' + photo.page_revision };
    })
);
const canAccept = computed(
    () =>
        !props.busy &&
        !props.blocked &&
        props.canApprove &&
        rows.value.every(({ valid, key }) => valid && loaded.has(key))
);

function source(photo, key) {
    if (failed.has(key)) return null;
    return originals.has(key) ? photo.filename : photo.preview_url;
}

function label(tag) {
    return [
        formatKey(tag.object?.key),
        tag.key,
        formatKey(tag.typeKey),
        formatKey(tag.material?.key),
        tag.brand?.key,
        ...tag.materials.map((m) => formatKey(m.key)),
        ...tag.brands.map((b) => b.key + (b.quantity > 1 ? ' ×' + b.quantity : '')),
        ...tag.customTags,
    ]
        .filter(Boolean)
        .join(' · ');
}

function accept() {
    if (!canAccept.value) return;
    const n = rows.value.length;
    const selection = n === 1 ? 'this photo' : `these ${n} photos`;
    if (
        window.confirm(
            `Accept ${selection} for user #${first.value.user_id}? Trust will stay unchanged. No email will be sent.`
        )
    ) {
        emit('accept');
    }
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
