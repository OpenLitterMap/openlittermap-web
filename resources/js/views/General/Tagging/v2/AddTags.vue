<template>
    <main class="upload-editor flex flex-col bg-slate-900 text-white">
        <StepIndicator v-if="onboarding" :current-step="3" />
        <TaggingHeader
            :current-photo="store.error ? null : current"
            :total="store.pagination.total"
            :position="position"
            :tags="tags"
            :xp-preview="xp"
            :is-edit-mode="tagged"
            :busy="busy"
            :onboarding="onboarding"
            @back="back"
            @navigate="navigate"
        >
            <UploadViews
                v-if="!onboarding"
                class="w-full lg:w-auto"
                :view="store.currentFilters.view"
                :count="store.leftToTag"
                :disabled="busy"
                @change="changeView"
            />
        </TaggingHeader>

        <div
            v-if="dirtyIds.length || filtered"
            class="flex gap-2 items-center px-4 py-1.5 overflow-x-auto whitespace-nowrap text-xs bg-slate-800"
        >
            <span v-if="filtered" class="max-w-[44vw] shrink-0 truncate" :title="filtered">{{ filtered }}</span>
            <button v-if="filtered" class="underline" :disabled="busy" @click="navigation.clearFilters()">
                {{ $t('Clear filters') }}
            </button>
            <span v-if="dirtyIds.length" class="text-amber-200">{{ $t('Unsaved') }}</span>
            <button
                v-for="id in dirtyIds"
                :key="id"
                class="rounded bg-white/10 px-2 py-1"
                :disabled="busy"
                @click="jump(id)"
            >
                #{{ id }}
            </button>
        </div>

        <div v-if="store.error || missing || !current" class="flex-1 grid place-content-center text-center gap-4 p-6">
            <p v-if="store.loading" role="status">{{ $t('Loading photos…') }}</p>
            <template v-else-if="store.error || missing">
                <p role="alert">
                    {{ store.error ? $t('Could not load photos.') : $t('Photo unavailable in this view.') }}
                </p>
                <button class="underline" @click="retry">{{ $t('Retry') }}</button>
                <button v-if="dirtyIds.includes(missing)" class="underline" @click="discard(missing)">
                    {{ $t('Discard draft') }}
                </button>
                <button v-if="!onboarding" class="underline" @click="navigation.clearFilters('all')">
                    {{ $t('All uploads') }}
                </button>
            </template>
            <template v-else>
                <h2 class="text-xl font-semibold">{{ emptyMessage }}</h2>
                <button
                    v-if="!onboarding && store.currentFilters.view !== 'all'"
                    class="underline"
                    @click="navigation.clearFilters('all')"
                >
                    {{ $t('All uploads') }}
                </button>
                <router-link :to="onboarding ? '/onboarding/upload' : '/upload'" class="text-emerald-300 underline">
                    {{ $t('Upload Photos') }}
                </router-link>
            </template>
        </div>

        <div v-else class="workspace" :aria-busy="busy">
            <div class="flex min-w-0 flex-col bg-[#0b111c]">
                <div
                    ref="heading"
                    tabindex="-1"
                    class="flex items-center flex-wrap justify-between px-4 pt-3 gap-2 text-slate-200 focus:outline-none"
                >
                    <PhotoStatus :photo="current" detail aria-live="polite" />
                    <button
                        v-if="!locked"
                        type="button"
                        class="flex gap-1 text-xs items-center text-red-300 hover:underline"
                        :disabled="busy || conflict"
                        @click="deletePhoto"
                    >
                        <TrashIcon class="size-4" />{{ $t('Delete photo') }}
                    </button>
                </div>
                <QueuePhotoViewer
                    ref="viewer"
                    :key="current.id + '-' + imageAttempt"
                    v-model:magnifier="magnifier"
                    :photo="current"
                    class="flex-1"
                    show-map
                    show-shortcuts
                    :can-skip="store.pagination.total > 1 && !busy"
                    @skip="navigate(1)"
                    @shortcuts="help.showModal()"
                    @retry="retryImage"
                />
                <div class="px-4 pb-3 flex flex-wrap gap-x-4 text-slate-300 text-xs">
                    <span v-if="current.datetime">{{ $t('Taken') }} {{ date(current.datetime) }}</span>
                    <span v-if="current.created_at">{{ $t('Uploaded') }} {{ date(current.created_at) }}</span>
                </div>
            </div>

            <section class="tag-panel flex flex-col min-w-0 gap-3 p-3 lg:p-5">
                <div v-if="catalogueError" class="text-amber-200" role="alert">
                    {{ $t('Could not load tags.') }}
                    <button class="underline" @click="loadCatalogue">{{ $t('Retry') }}</button>
                </div>
                <p v-else-if="!draft" role="status">{{ $t('Loading tags…') }}</p>
                <div v-else-if="locked || conflict" class="space-y-3 overflow-y-auto">
                    <p v-if="locked" class="text-amber-200">
                        {{ $t('Only a school reviewer can edit an approved photo.') }}
                    </p>
                    <p v-if="conflict" role="alert">
                        {{ $t('This photo changed. Compare the latest tags with your draft before continuing.') }}
                    </p>
                    <template v-for="group in comparison" :key="group.label">
                        <h3 class="font-semibold">{{ group.label }}</h3>
                        <p v-if="!group.rows.length">{{ $t('No tags') }}</p>
                        <p v-for="tag in group.rows" :key="tag.id" class="bg-white/5 rounded p-2 break-words">
                            {{ describe(tag) }}
                        </p>
                    </template>
                    <div v-if="dirty" class="flex flex-wrap gap-3">
                        <button class="underline" @click="discard(current.id)">{{ $t('Discard draft') }}</button>
                        <button v-if="!locked" class="underline" @click="keep">
                            {{ $t('Keep my draft') }}
                        </button>
                    </div>
                </div>
                <template v-else>
                    <p v-if="inconsistent" role="alert" class="text-amber-200 text-sm">
                        {{
                            tags.length
                                ? $t(
                                      'The saved tags and summary disagree. Review the cards before replacing the saved data.'
                                  )
                                : $t(
                                      'This photo has a summary but no saved tag cards. Add the tags again to repair it.'
                                  )
                        }}
                    </p>
                    <div v-if="dirty || draft.undo || tags.length" class="flex gap-2 items-center text-xs">
                        <span v-if="dirty" class="text-amber-200" role="status">{{ $t('Unsaved') }}</span>
                        <button v-if="draft.undo" class="underline" :disabled="busy" @click="undo">
                            {{ $t('Undo removal') }}
                        </button>
                        <button v-if="tags.length" class="ml-auto text-red-300" :disabled="busy" @click="clear">
                            {{ $t('Clear') }}
                        </button>
                    </div>
                    <TagEditor
                        :key="current.id"
                        upload
                        :editor="editor"
                        :search-key="searchKey"
                        :inert="busy"
                        class="flex-1"
                    >
                        <OnboardingChips v-if="onboarding" @add-tag="editor.handleTagSelection" />
                        <div
                            v-else-if="recent.length"
                            class="flex items-center overflow-x-auto gap-2 shrink-0 text-xs whitespace-nowrap text-slate-200"
                        >
                            <span>{{ $t('Recent') }}</span>
                            <button
                                v-for="item in recent"
                                :key="item.id"
                                class="bg-white/10 hover:bg-white/20 rounded-lg py-2 px-3"
                                @click="editor.handleTagSelection(item)"
                            >
                                {{
                                    item.type === 'type'
                                        ? item.label + ' ' + item.objectLabel
                                        : item.label || formatKey(item.key)
                                }}
                                <span v-if="item.categoryKey">
                                    · {{ item.categoryLabel || formatKey(item.categoryKey) }}</span
                                >
                            </button>
                        </div>
                    </TagEditor>
                    <div class="actions space-y-2 bg-slate-900">
                        <p v-if="unresolved" class="text-amber-300 text-sm">
                            {{ $t('Correct or remove the highlighted tags before saving.') }}
                        </p>
                        <p
                            v-else-if="(dirty || inconsistent) && current.review_on_edit && tags.length"
                            class="text-amber-200 text-sm"
                        >
                            {{ $t('Saving these edits removes the current verification.') }}
                        </p>
                        <p v-else-if="onboarding && tags.length" class="text-emerald-300 text-sm">
                            {{ $t('One tag is enough to get started. You can always edit later.') }}
                        </p>
                        <div class="flex items-center gap-3">
                            <label
                                v-if="!batch && store.pagination.total > 1 && tags.length"
                                class="flex items-center gap-2 text-sm"
                            >
                                <input
                                    v-model="advance"
                                    type="checkbox"
                                    class="size-4 accent-emerald-500"
                                    :disabled="busy"
                                />
                                {{ $t('Next after save') }}
                            </label>
                            <button
                                class="save flex-1 p-3 rounded-xl text-sm font-semibold disabled:opacity-50"
                                :class="tags.length ? 'bg-emerald-700 enabled:hover:bg-emerald-600' : 'bg-red-700'"
                                :disabled="!canSave"
                                @click="submit"
                            >
                                {{ saveLabel }}
                            </button>
                        </div>
                    </div>
                </template>
            </section>
        </div>

        <dialog ref="help" class="m-auto p-6 rounded-xl bg-slate-800 text-white backdrop:bg-black/50">
            <form method="dialog" class="flex justify-between gap-6 mb-3">
                <strong>{{ $t('Keyboard shortcuts') }}</strong>
                <button>{{ $t('Close') }}</button>
            </form>
            <p v-for="[key, text] in shortcuts" :key="key" class="flex justify-between gap-6 text-sm py-1">
                {{ $t(text) }}<kbd>{{ key }}</kbd>
            </p>
        </dialog>
    </main>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useToast } from 'vue-toastification';
import { TrashIcon } from '@heroicons/vue/24/outline';
import { usePhotosStore } from '@/stores/photos';
import { useTagsStore } from '@/stores/tags';
import { useUserStore } from '@/stores/user';
import { useModalStore } from '@/stores/modal';
import { buildReviewPayload } from '@/composables/tagging/tagSerializer';
import { useTagEditor } from '@/composables/tagging/useTagEditor';
import { formatKey } from '@/composables/tagging/useTagSearch';
import { isUnresolvedTag } from '@/composables/tagging/catalogue';
import { calculateTotalXp, getToastSummary } from '@/composables/tagging/xpCalculator';
import { useUploadNavigation } from '@/composables/tagging/useUploadNavigation';
import { useUploadDrafts } from '@/composables/tagging/useUploadDrafts';
import TaggingHeader from './components/TaggingHeader.vue';
import TagEditor from '@/components/Tagging/TagEditor.vue';
import PhotoStatus from '@/components/Tagging/PhotoStatus.vue';
import UploadViews from '@/components/Tagging/UploadViews.vue';
import QueuePhotoViewer from '@/components/Review/QueuePhotoViewer.vue';
import StepIndicator from '@/components/onboarding/StepIndicator.vue';
import OnboardingChips from '@/components/onboarding/OnboardingChips.vue';

const props = defineProps({ onboarding: Boolean });
const { t } = useI18n();
const toast = useToast();
const router = useRouter();
const store = usePhotosStore();
const catalogue = useTagsStore();
const user = useUserStore();
const modal = useModalStore();
const saving = ref(false);
const busy = computed(() => saving.value || store.loading);
const navigation = useUploadNavigation(props.onboarding, saving);
const { current, missing, position, navigate, changeView, jump, back, retry } = navigation;
const drafts = useUploadDrafts(current, catalogue, saving);
const { tags, draft, dirty, dirtyIds, conflict, discard, keep, clear, undo } = drafts;
const viewer = ref(null);
const heading = ref(null);
const help = ref(null);
const searchKey = ref(0);
const imageAttempt = ref(0);
const magnifier = ref({ enabled: false, size: 180, zoom: 2 });
const advance = ref(false);
const catalogueError = ref(false);
const recent = ref([]);
const recentKey = 'recentTags:' + user.user.id;
const date = (value) => new Date(value).toLocaleDateString();
const tagged = computed(() => current.value?.summary != null);
const locked = computed(() => !!current.value?.team_approved_at);
const inconsistent = computed(() => tagged.value !== !!current.value?.new_tags?.length);
const batch = computed(() => props.onboarding || store.currentFilters.view === 'untagged');
const filtered = computed(() => {
    const f = store.currentFilters;
    return [
        f.id && '# ' + f.idOperator + ' ' + f.id,
        f.tag && t('Tag') + ' · ' + f.tag,
        f.customTag && t('Custom Tag') + ' · ' + f.customTag,
        f.pickedUp !== 'all' && (f.pickedUp === 'true' ? t('Picked up') : t('Still there')),
        f.dateFrom && t('From Date') + ' ' + f.dateFrom,
        f.dateTo && t('To Date') + ' ' + f.dateTo,
    ]
        .filter(Boolean)
        .join(' · ');
});
const emptyMessage = computed(() => {
    if (store.totalUploads === 0) return t("You haven't uploaded any photos yet.");
    if (filtered.value) return t('No matching uploads');
    if (batch.value && store.leftToTag === 0) return t('All photos tagged!');
    return store.currentFilters.view === 'all' ? t("You haven't uploaded any photos yet.") : t('No matching uploads');
});
const xp = computed(() => calculateTotalXp(tags.value));
const unresolved = computed(() => tags.value.some(isUnresolvedTag));
const canEdit = computed(() => !!draft.value && !busy.value && !locked.value && !conflict.value && !store.error);
const canSave = computed(
    () =>
        canEdit.value &&
        viewer.value?.ready &&
        !unresolved.value &&
        (inconsistent.value ? tags.value.length > 0 : dirty.value && (tagged.value || tags.value.length > 0))
);
const moveAfterSave = computed(
    () => batch.value || (advance.value && store.pagination.total > 1 && !!tags.value.length)
);
const saveLabel = computed(() => {
    if (saving.value) return t('Saving...');
    if (inconsistent.value) return t('Repair tags');
    if (tagged.value && !tags.value.length) return t('Clear All Tags');
    if (props.onboarding || (!tagged.value && !moveAfterSave.value)) return t('Confirm Tags');
    return moveAfterSave.value ? t('Save & next') : t('Save changes');
});
const comparison = computed(() => {
    const groups = [{ label: t('Saved tags'), rows: drafts.saved.value }];
    if (dirty.value) groups.push({ label: t('Your draft'), rows: tags.value });
    return groups;
});
function describe(tag) {
    return [
        tag.quantity +
            ' × ' +
            formatKey(tag.object?.key || tag.key || tag.material?.key || tag.brand?.key || 'unknown'),
        tag.categoryKey,
        tag.typeKey || tag.typeId,
        ...tag.brands.map((b) => b.key + ' × ' + (b.quantity ?? 1)),
        ...tag.materials.map((m) => m.key),
        ...tag.customTags,
        tag.pickedUp == null ? t('Unknown') : tag.pickedUp ? t('Picked up') : t('Still there'),
    ]
        .filter(Boolean)
        .join(' · ');
}

const editor = useTagEditor(tags, catalogue, {
    canEdit: () => canEdit.value,
    upload: true,
    pickedUp: () => (user.user.picked_up == null ? null : !!user.user.picked_up),
    onSelected(item) {
        recent.value = [item, ...recent.value.filter((t) => t.id !== item.id)].slice(0, 5);
        try {
            localStorage.setItem(recentKey, JSON.stringify(recent.value));
        } catch {
            /* Optional preferences */
        }
    },
});
editor.removeTag = drafts.remove;

async function loadCatalogue() {
    catalogueError.value = false;
    if (!catalogue.objects.length) catalogueError.value = !(await catalogue.GET_ALL_TAGS());
}
function retryImage() {
    if (busy.value) return;
    imageAttempt.value++;
    navigation.refresh();
}

async function submit() {
    if (!canSave.value) return;
    const photo = current.value;
    const version = user.sessionVersion;
    const rows = tags.value;
    if (!rows.length && !window.confirm(t('Remove all saved tags and return this photo to Not tagged yet?'))) return;
    if (inconsistent.value && !window.confirm(t('Replace the saved data with these tags and rebuild the summary?')))
        return;
    const next = moveAfterSave.value;
    saving.value = true;
    try {
        const payload = rows.length ? buildReviewPayload(rows) : [];
        const result = await store.saveTags(photo, payload);
        if (version !== user.sessionVersion) return;
        if (result.already_tagged) {
            toast.info(t('This photo was already tagged. No new tags were saved.'));
            await jump(photo.id, true);
            return;
        }
        if (!result.success) throw new Error(result.message || t('Could not save tags.'));
        drafts.markSaved();
        user.REFRESH_USER();
        if (props.onboarding) {
            user.user.onboarding_completed_at = new Date().toISOString();
            saving.value = false;
            await router.push({
                path: '/onboarding/complete',
                query: { photo: photo.id, lat: photo.lat, lon: photo.lon },
            });
            return;
        }
        if (photo.school_team) toast.success(t('Tags saved. XP will be awarded after teacher approval.'));
        else if (photo.summary == null && !inconsistent.value)
            toast.success('+' + calculateTotalXp(rows) + ' XP earned · ' + getToastSummary(rows));
        else toast.success(t('Changes saved'));
        if (!(await navigation.refresh(next))) toast.warning(t('Saved, but photos could not be refreshed.'));
    } catch (error) {
        if (version === user.sessionVersion) await writeError(error, photo);
    } finally {
        saving.value = false;
    }
}

async function writeError(error, photo) {
    toast.error(error.response?.data?.message || error.message || t('Changes could not be saved.'));
    if ([403, 404, 409].includes(error.response?.status)) await jump(photo.id, true);
}
async function deletePhoto() {
    if (!current.value || busy.value || locked.value || conflict.value) return;
    if (!window.confirm(t('Delete this photo and any draft? This will reverse XP and metrics and cannot be undone.')))
        return;
    const photo = current.value;
    const version = user.sessionVersion;
    saving.value = true;
    try {
        await store.deletePhoto(photo);
        if (version !== user.sessionVersion) return;
        drafts.forget(photo.id);
        user.REFRESH_USER();
        toast.success(t('Photo deleted'));
        if (!(await navigation.refresh(false, true))) toast.warning(t('Deleted, but photos could not be refreshed.'));
    } catch (error) {
        if (version === user.sessionVersion) await writeError(error, photo);
    } finally {
        saving.value = false;
    }
}

const shortcuts = [
    ['← / J', 'Previous photo'],
    ['→ / K', 'Next photo'],
    ['/', 'Focus search'],
    ['M / Z', 'Magnifier'],
    ['1–9', 'Set quantity'],
    ['Enter', 'Save tags'],
    ['Esc', 'Close or reset zoom'],
];
function keydown(event) {
    if (
        event.defaultPrevented ||
        event.isComposing ||
        event.repeat ||
        event.altKey ||
        modal.show ||
        busy.value ||
        help.value?.open ||
        !current.value ||
        store.error
    )
        return;
    const key = event.key.toLowerCase();
    const target = event.target;
    const typing = target.matches?.('input,textarea,select') || target.isContentEditable;
    if (event.ctrlKey || event.metaKey) {
        if (key === 'enter' && !target.closest?.('button,a') && !target.matches?.('[aria-expanded=true]')) {
            event.preventDefault();
            submit();
        }
        return;
    }
    if (key === 'escape') {
        if (target.matches?.('[aria-expanded=true]')) return;
        if (viewer.value?.resetZoom()) return;
        const open = document.querySelector('.upload-card .disclosure[aria-expanded=true]');
        if (open) {
            open.click();
            open.focus();
        } else {
            searchKey.value++;
            heading.value?.focus();
        }
        return;
    }
    if (typing) return;
    if (key === 'm' || key === 'z') return viewer.value?.toggleMagnifier();
    if (key === '?') return help.value.showModal();
    if (viewer.value?.zoom > 1) return;
    if (key === 'arrowleft' || key === 'j') return navigate(-1);
    if (key === 'arrowright' || key === 'k') return navigate(1);
    if (!canEdit.value) return;
    if (key === '/') {
        event.preventDefault();
        document.getElementById('unified-tag-search-input')?.focus();
    }
    if (target.closest?.('button,a,[role=button],summary')) return;
    if (key === 'enter') submit();
    if (/^[1-9]$/.test(key) && tags.value.length) tags.value.at(-1).quantity = Number(key);
}

watch(
    () => current.value?.id,
    async () => {
        await nextTick();
        heading.value?.focus({ preventScroll: true });
    }
);
watch([() => user.sessionVersion, () => user.user?.id], () => {
    drafts.reset();
    current.value = null;
    store.clearData();
    recent.value = [];
});
onMounted(() => {
    try {
        recent.value = JSON.parse(localStorage.getItem(recentKey) || '[]')
            .filter((item) => item.raw)
            .slice(0, 5);
    } catch {
        /* Ignore malformed preferences. */
    }
    window.scrollTo(0, 0);
    loadCatalogue();
    navigation.start();
    window.addEventListener('keydown', keydown);
});
onUnmounted(() => window.removeEventListener('keydown', keydown));
</script>

<style scoped>
.upload-editor {
    min-height: calc(100dvh - 73px);
}
.workspace {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: max(320px, 42dvh) minmax(440px, auto);
    flex: 1;
}
.tag-panel {
    max-height: max(520px, 78dvh);
}
.actions {
    position: sticky;
    bottom: 0;
    padding-bottom: env(safe-area-inset-bottom);
}
.tag-panel :deep([role='listbox']) {
    max-height: min(36dvh, 18rem);
}
.workspace :deep(.photo-viewport) {
    margin: 4px 12px 12px;
}
@media (max-width: 480px) {
    .workspace :deep(.basis-36) {
        flex-basis: 110px;
    }
    .workspace :deep(.viewer-tools) {
        gap: 4px;
    }
    .workspace :deep(.viewer-tools button) {
        padding-inline: 4px;
    }
}
@media (min-width: 1024px) and (min-height: 600px) {
    .upload-editor {
        height: calc(100dvh - 73px);
    }
    .workspace {
        grid-template-columns: minmax(0, 1fr) clamp(400px, 42%, 640px);
        grid-template-rows: minmax(0, 1fr);
        min-height: 0;
    }
    .tag-panel {
        min-height: 0;
        max-height: none;
    }
}
</style>
