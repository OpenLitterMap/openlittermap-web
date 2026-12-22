<template>
    <dialog
        ref="dialog"
        aria-labelledby="team-photo-title"
        class="m-auto w-[min(42rem,94vw)] rounded-2xl bg-slate-900 p-0 text-white shadow-xl backdrop:bg-black/60"
        @click.self="close"
        @cancel.prevent="close"
    >
        <section class="flex max-h-[92dvh] flex-col overflow-hidden">
            <header class="flex items-center justify-between gap-3 px-5 py-3">
                <div>
                    <h2 id="team-photo-title" class="font-semibold">{{ $t('Photo') }} #{{ photo.id }}</h2>
                    <p class="text-sm text-slate-300">
                        <span v-if="photo.user?.name">{{ photo.user.name }} · </span>
                        <span v-if="photo.created_at">{{ formatDate(photo.created_at) }} · </span>
                        {{ photo.is_public ? $t('Published') : $t('Private') }}
                    </p>
                </div>
                <button
                    autofocus
                    :aria-label="$t('Close')"
                    class="rounded p-2 text-2xl leading-none hover:bg-white/10"
                    @click="close"
                >
                    ×
                </button>
            </header>

            <img
                v-if="photo.filename"
                :src="resolvePhotoUrl(photo.filename)"
                :alt="`Photo ${photo.id}`"
                class="w-full shrink-0 bg-black/40 object-contain"
                :class="editing ? 'h-[23dvh]' : 'h-[40dvh]'"
            />

            <TagEditor v-if="editing" :editor="drafts" :inert="busy || conflict" compact class="h-[44dvh] px-4 pt-3" />
            <div v-else class="overflow-y-auto px-5 py-3">
                <h3 class="font-semibold">{{ $t('Tags') }}</h3>
                <p v-if="!photo.new_tags?.length" class="py-2 text-sm text-slate-300">{{ $t('No tags yet.') }}</p>
                <ul class="divide-y divide-white/10 text-sm">
                    <li v-for="tag in photo.new_tags" :key="tag.id" class="py-2">
                        <span class="font-medium">{{ tag.quantity }} × {{ tagLabel(tag) }}</span>
                        <span v-if="tag.picked_up != null" class="text-slate-300">
                            · {{ Number(tag.picked_up) ? $t('Picked up') : $t('Still there') }}
                        </span>
                    </li>
                </ul>
            </div>

            <p v-if="conflict" role="alert" class="px-5 py-2 text-sm text-amber-300">
                {{ $t('This photo changed. Reopen it to review the latest tags.') }}
            </p>
            <p v-else-if="error" role="alert" class="px-5 py-2 text-sm text-amber-300">{{ error }}</p>
            <p v-else-if="editing" class="px-5 py-2 text-sm text-slate-300">
                {{
                    photo.is_public
                        ? $t('This photo will stay published.')
                        : $t('Saving tags keeps this photo private.')
                }}
            </p>
            <footer class="flex shrink-0 items-center gap-2 border-t border-white/10 px-4 py-3 text-sm">
                <button
                    v-if="canEdit && !editing"
                    :disabled="busy"
                    class="rounded-lg px-3 py-2 text-red-300 hover:bg-red-400/10"
                    @click="deletePhoto"
                >
                    {{ $t('Delete photo') }}
                </button>
                <button class="ml-auto rounded-lg px-3 py-2 hover:bg-white/10" :disabled="busy" @click="close">
                    {{ editing ? $t('Cancel') : $t('Close') }}
                </button>
                <button
                    v-if="canEdit"
                    :disabled="editing ? !canSave : busy"
                    class="rounded-lg bg-emerald-700 px-4 py-2 font-semibold hover:bg-emerald-600 disabled:opacity-50"
                    @click="editing ? save() : startEditing()"
                >
                    {{ editing ? $t('Save changes') : $t('Edit tags') }}
                </button>
            </footer>
        </section>
    </dialog>
</template>

<script setup>
import { useI18n } from 'vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useTeamPhotosStore } from '@/stores/teamPhotos';
import { useTagsStore } from '@stores/tags/index.js';
import { resolvePhotoUrl } from '@/composables/usePhotoUrl';
import { useReviewDrafts } from '@/composables/useReviewDrafts.js';
import { buildReviewPayload } from '@/composables/tagging/tagSerializer';
import TagEditor from '@/components/Tagging/TagEditor.vue';

const { t } = useI18n();
const props = defineProps({
    photo: { type: Object, required: true },
    teamId: { type: Number, required: true },
    canManageSchool: Boolean,
});
const emit = defineEmits(['close', 'saved', 'deleted']);
const dialog = ref(null);
onMounted(() => dialog.value.showModal());
onBeforeUnmount(() => dialog.value.close());

const store = useTeamPhotosStore();
const tagsStore = useTagsStore();
const canEdit = computed(() => props.canManageSchool);
const editing = ref(false);
const busy = ref(false);
const stale = ref(false);
const error = ref('');
const drafts = useReviewDrafts(
    computed(() => (editing.value ? props.photo : null)),
    tagsStore
);
const { hasEdits } = drafts;
const conflict = computed(() => stale.value || drafts.conflict.value);
const canSave = computed(() => canEdit.value && hasEdits.value && !conflict.value && !busy.value);

const formatDate = (date) => new Date(date).toLocaleString('en-IE', { dateStyle: 'medium', timeStyle: 'short' });

function tagLabel(tag) {
    const type = props.photo.summary?.keys?.types?.[tag.litter_object_type_id];
    const extras = (tag.extra_tags ?? []).map((extra) => {
        const name = extra.tag?.key ?? 'Unknown';
        if (extra.type !== 'brand') return name;
        return extra.quantity === tag.quantity ? name : `${name} (×${extra.quantity})`;
    });
    return [tag.category?.key, tag.object?.key, type, ...extras].filter(Boolean).join(' · ').replaceAll('_', ' ');
}

async function startEditing() {
    if (!canEdit.value || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        if (!tagsStore.objects.length) await tagsStore.GET_ALL_TAGS();
        if (!tagsStore.objects.length || !props.photo.revision || !Array.isArray(props.photo.new_tags)) {
            error.value = 'Could not load the tags. Refresh the photo and try again.';
            return;
        }
        editing.value = true;
    } finally {
        busy.value = false;
    }
}

async function save() {
    if (!canSave.value) return;
    error.value = '';
    busy.value = true;
    try {
        const tags = buildReviewPayload(drafts.activeTags.value);
        await store.updateTags(props.photo.id, tags, props.photo.revision);
        emit('saved');
    } catch (e) {
        if (e.response?.status === 409) {
            stale.value = true;
            await store.refresh(props.teamId);
        } else {
            error.value = e.response?.data?.message || e.message || 'Could not save your changes.';
        }
    } finally {
        busy.value = false;
    }
}

function close() {
    if (!busy.value && (!hasEdits.value || window.confirm(t('Discard your unsaved edits?')))) emit('close');
}

async function deletePhoto() {
    if (!canEdit.value || busy.value || !window.confirm(t('Delete this photo? This cannot be undone.'))) return;
    busy.value = true;
    const deleted = await store.deletePhoto(props.teamId, props.photo.id, props.photo.revision);
    emit(deleted ? 'deleted' : 'close');
    busy.value = false;
}
</script>
