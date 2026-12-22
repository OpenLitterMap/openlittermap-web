<template>
    <header class="review-bar">
        <div class="flex min-w-0 items-center gap-2">
            <div class="relative" data-queue-popover>
                <button
                    class="control"
                    :aria-expanded="panel === 'filters'"
                    @click="toggle('filters')"
                    :disabled="busy"
                >
                    <AdjustmentsHorizontalIcon class="size-5" /> {{ $t('Filters') }}
                    <span v-if="filterCount" class="rounded bg-sky-400/20 px-1.5 text-sky-200">{{ filterCount }}</span>
                </button>
                <div v-if="panel === 'filters'" class="popover left-0 w-80">
                    <slot />
                </div>
            </div>
            <button
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg px-1 py-2 text-slate-300 hover:bg-slate-700 disabled:opacity-50"
                :disabled="overviewDisabled"
                aria-haspopup="dialog"
                :title="$t('Open pending review dashboard')"
                @click="toggle('dashboard')"
            >
                <ChartBarIcon class="size-4 text-amber-300" />
                <template v-if="pendingCount != null">
                    <strong class="text-amber-300 tabular-nums">{{ pendingCount.toLocaleString() }}</strong>
                    {{ $t('pending') }}
                </template>
                <span v-else>{{ $t('Dashboard') }}</span>
            </button>
            <button
                v-if="userId"
                class="flex min-w-0 items-center gap-1 rounded-full bg-sky-900 px-2 py-1 text-xs text-sky-100 hover:bg-sky-800 disabled:opacity-60"
                :disabled="busy"
                :title="userLabel"
                :aria-label="$t('Remove user filter')"
                @click="$emit('remove-user')"
            >
                <span v-if="username" class="truncate">User · @{{ username }}</span>
                <span class="shrink-0">{{ username ? '(#' + userId + ')' : 'User · #' + userId }}</span>
                <span aria-hidden="true">×</span>
            </button>
        </div>

        <div class="flex items-center gap-1">
            <button
                class="control"
                @click="$emit('navigate', 'prev')"
                :disabled="busy || !canGoPrev"
                :title="$t('Previous (J or left arrow)')"
            >
                <ChevronLeftIcon class="size-4" /> {{ $t('Prev') }} <kbd>J</kbd>
            </button>
            <div class="relative" data-queue-popover>
                <button
                    class="control position"
                    :aria-expanded="panel === 'jump'"
                    :title="$t('Jump to page')"
                    @click="toggle('jump')"
                    :disabled="busy || lastPage <= 1"
                >
                    {{ position.toLocaleString() }} of {{ total.toLocaleString() }}
                    <ChevronDownIcon v-if="lastPage > 1" class="size-4 text-slate-400" />
                </button>
                <form v-if="panel === 'jump'" class="popover left-1/2 -translate-x-1/2 w-56 p-4" @submit.prevent="jump">
                    <label class="block text-slate-300 mb-2" for="queue-page"
                        >Page 1 to {{ lastPage.toLocaleString() }}</label
                    >
                    <div class="flex gap-2">
                        <input
                            id="queue-page"
                            ref="pageField"
                            v-model.number="page"
                            type="number"
                            min="1"
                            :max="lastPage"
                            required
                            class="w-full min-w-0 rounded bg-slate-700 px-3"
                        />
                        <button class="control">{{ $t('Go') }}</button>
                    </div>
                </form>
            </div>
            <button
                class="control"
                @click="$emit('navigate', 'next')"
                :disabled="busy || !canGoNext"
                :title="$t('Next (K or right arrow)')"
            >
                {{ $t('Next') }} <kbd>K</kbd> <ChevronRightIcon class="size-4" />
            </button>
        </div>

        <div class="photo-actions" role="group" :aria-label="$t('Photo actions')">
            <button v-if="hasEdits" class="control" :disabled="busy" @click="$emit('discard')">
                {{ $t('Discard draft') }}
            </button>
            <button
                class="control primary"
                :class="{ edited: hasEdits }"
                :disabled="actionsDisabled || !photoReady"
                @click="$emit('submit', hasEdits)"
            >
                <CheckIcon class="size-5" /> {{ hasEdits ? $t('Save & approve') : $t('Approve photo') }}
                <kbd>{{ hasEdits ? 'E' : 'A' }}</kbd>
            </button>
            <button class="control delete" :disabled="actionsDisabled" @click="$emit('delete')">
                <TrashIcon class="size-4" /> {{ $t('Delete photo') }} <kbd>D</kbd>
            </button>
            <button class="control" aria-keyshortcuts="R" :disabled="actionsDisabled" @click="$emit('reset-tags')">
                <ArrowPathIcon class="size-4" /> {{ $t('Reset tags') }} <kbd>R</kbd>
            </button>
        </div>
    </header>
</template>

<script setup>
import { computed, ref, nextTick } from 'vue';
import {
    AdjustmentsHorizontalIcon,
    ArrowPathIcon,
    ChartBarIcon,
    CheckIcon,
    ChevronDownIcon,
    ChevronLeftIcon,
    ChevronRightIcon,
    TrashIcon,
} from '@heroicons/vue/24/outline';

const props = defineProps({
    photo: Object,
    pendingCount: Number,
    position: Number,
    total: Number,
    filterCount: Number,
    userId: [Number, String],
    username: String,
    currentPage: Number,
    lastPage: Number,
    canGoPrev: Boolean,
    canGoNext: Boolean,
    busy: Boolean,
    overviewDisabled: Boolean,
    hasEdits: Boolean,
    conflict: Boolean,
    photoReady: Boolean,
});
const actionsDisabled = computed(() => !props.photo || props.busy || props.conflict);
const userLabel = computed(() =>
    props.username ? 'User · @' + props.username + ' (#' + props.userId + ')' : 'User · #' + props.userId
);
const panel = defineModel('panel', { type: String });
const emit = defineEmits(['navigate', 'jump', 'submit', 'discard', 'reset-tags', 'delete', 'remove-user']);
const page = ref(1);
const pageField = ref(null);

function toggle(name) {
    panel.value = panel.value === name ? '' : name;
    if (panel.value === 'jump') {
        page.value = props.currentPage;
        nextTick(() => pageField.value?.focus());
    }
}

function jump() {
    if (!Number.isInteger(page.value) || page.value < 1 || page.value > props.lastPage) return;
    panel.value = '';
    emit('jump', page.value);
}
</script>

<style scoped>
.review-bar {
    @apply grid items-center shrink-0 border-b border-slate-700 bg-gray-800 text-sm font-medium text-slate-100;
    grid-template-columns: 1fr auto 1fr;
    gap: 8px;
    padding: 10px clamp(12px, 1.5vw, 24px);
}
.photo-actions {
    @apply flex items-center justify-self-end gap-2;
}
.control {
    @apply inline-flex justify-center items-center gap-2 whitespace-nowrap px-3 h-9 rounded-lg bg-slate-700 hover:bg-slate-600 disabled:opacity-40 disabled:cursor-not-allowed;
}
.position {
    @apply bg-transparent tabular-nums disabled:opacity-100;
}
.primary {
    @apply bg-emerald-600 hover:bg-emerald-500 text-white font-semibold;
}
.edited {
    @apply bg-blue-600 hover:bg-blue-500;
}
kbd {
    @apply text-xs text-current opacity-65 font-sans;
}
.popover {
    @apply absolute z-30 top-full mt-2 bg-gray-800 rounded-xl shadow-2xl ring-1 ring-white/15 overflow-auto;
    max-height: calc(100dvh - 200px);
}
.delete {
    @apply bg-red-950/60 text-red-200 ring-1 ring-inset ring-red-400/40 hover:bg-red-800 hover:text-white;
}
@media (max-width: 1250px) {
    kbd {
        display: none;
    }
    .control {
        padding-inline: 9px;
        gap: 4px;
    }
}
@media (max-width: 1140px) {
    .photo-actions svg {
        display: none;
    }
    .photo-actions {
        gap: 4px;
    }
}
@media (max-width: 999px) {
    .review-bar {
        grid-template-columns: 1fr auto;
    }
    .photo-actions {
        grid-column: 1 / -1;
    }
}
@media (max-width: 600px) {
    .review-bar {
        grid-template-columns: 1fr;
        justify-items: center;
        font-size: 12px;
    }
    .photo-actions {
        justify-self: center;
    }
    .control {
        padding-inline: 6px;
    }
}
@media (max-width: 600px) {
    .review-bar {
        padding: 5px 6px;
        gap: 4px;
        grid-template-columns: minmax(0, 1fr);
    }
    .review-bar > div {
        max-width: 100%;
    }
    .photo-actions {
        flex-wrap: wrap;
        justify-content: center;
    }
    .control {
        height: 32px;
    }
    .popover {
        position: fixed;
        top: 26dvh;
        left: 50%;
        transform: translateX(-50%);
        width: min(94vw, 22rem);
        max-height: 70dvh;
    }
}
</style>
