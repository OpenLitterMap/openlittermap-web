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
                    <AdjustmentsHorizontalIcon class="size-5" /> Filters
                    <span v-if="filterCount" class="rounded bg-sky-400/20 px-1.5 text-sky-200">{{ filterCount }}</span>
                </button>
                <div v-if="panel === 'filters'" class="popover left-0 w-80">
                    <slot />
                </div>
            </div>
            <button
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-lg px-1 py-2 text-slate-300 hover:bg-slate-700 disabled:opacity-50"
                :disabled="busy"
                aria-haspopup="dialog"
                title="Open pending review dashboard"
                @click="toggle('dashboard')"
            >
                <ChartBarIcon class="size-4 text-amber-300" />
                <strong class="text-amber-300 tabular-nums">{{ pendingCount.toLocaleString() }}</strong> pending
            </button>
            <button
                v-if="userId"
                class="flex min-w-0 items-center gap-1 rounded-full bg-sky-900 px-2 py-1 text-xs text-sky-100 hover:bg-sky-800 disabled:opacity-60"
                :disabled="busy"
                :title="userLabel"
                aria-label="Remove user filter"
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
                title="Previous (J or left arrow)"
            >
                <ChevronLeftIcon class="size-4" /> Prev <kbd>J</kbd>
            </button>
            <div class="relative" data-queue-popover>
                <button
                    class="control position"
                    :aria-expanded="panel === 'jump'"
                    title="Jump to page"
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
                        <button class="control">Go</button>
                    </div>
                </form>
            </div>
            <button
                class="control"
                @click="$emit('navigate', 'next')"
                :disabled="busy || !canGoNext"
                title="Next (K or right arrow)"
            >
                Next <kbd>K</kbd> <ChevronRightIcon class="size-4" />
            </button>
        </div>

        <div class="flex items-center gap-2">
            <button v-if="hasEdits" class="control" :disabled="busy" @click="$emit('discard')">Discard draft</button>
            <button
                class="control primary"
                :class="{ edited: hasEdits }"
                :disabled="!photo || busy || conflict"
                @click="$emit('submit', hasEdits)"
            >
                <CheckIcon class="size-5" /> {{ hasEdits ? 'Save & approve' : 'Approve photo' }}
                <kbd>{{ hasEdits ? 'E' : 'A' }}</kbd>
            </button>
            <div class="relative" data-queue-popover>
                <button
                    class="control"
                    aria-label="More photo actions"
                    :disabled="!photo || busy || conflict"
                    :aria-expanded="panel === 'more'"
                    @click="toggle('more')"
                >
                    <EllipsisHorizontalIcon class="size-5" />
                </button>
                <div v-if="panel === 'more'" class="popover right-0 w-48 p-1.5">
                    <button class="menu-action" @click="$emit('reset-tags')">
                        <ArrowPathIcon class="size-4" />Reset tags
                    </button>
                    <button class="menu-action text-red-300" @click="$emit('delete')">
                        <TrashIcon class="size-4" />Delete photo <kbd>D</kbd>
                    </button>
                </div>
            </div>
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
    EllipsisHorizontalIcon,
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
    hasEdits: Boolean,
    conflict: Boolean,
});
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
.review-bar > :last-child {
    justify-self: end;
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
.menu-action {
    @apply flex w-full items-center gap-3 p-2.5 rounded-lg hover:bg-slate-700;
}
@media (max-width: 1150px) {
    kbd {
        display: none;
    }
    .control {
        padding-inline: 9px;
        gap: 4px;
    }
}
</style>
