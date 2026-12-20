<template>
    <div
        class="team-bar bg-gray-800 border-b border-gray-700 px-3 py-2 flex flex-wrap gap-2 items-center justify-between flex-shrink-0"
    >
        <!-- Left: Info -->
        <div class="flex items-center gap-4">
            <div class="text-sm">
                <span class="text-yellow-400 font-semibold">{{ pendingCount }}</span>
                <span class="text-gray-300"> {{ $t('pending') }}</span>
            </div>

            <div v-if="photo" class="flex items-center gap-3 text-sm text-gray-300">
                <span>
                    {{ $t('Photo') }} <span class="text-white font-mono">#{{ photo.id }}</span>
                </span>
                <span v-if="photo.user">
                    {{ $t('by') }} <span class="text-gray-300">{{ photo.user.name }}</span>
                </span>
            </div>
        </div>

        <!-- Center: Navigation -->
        <div class="flex items-center gap-2">
            <button
                @click="$emit('navigate', 'prev')"
                :disabled="submitting || !canGoPrev"
                class="px-3 py-1.5 text-sm bg-gray-700 text-white rounded hover:bg-gray-600 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="$t('Previous (J / ArrowLeft)')"
            >
                <span class="hidden sm:inline text-gray-500 text-xs mr-1">J</span> {{ $t('Prev') }}
            </button>
            <span class="text-gray-300 text-sm"> {{ totalOnPage ? currentIndex + 1 : 0 }} / {{ totalOnPage }} </span>
            <button
                @click="$emit('navigate', 'next')"
                :disabled="submitting || !canGoNext"
                class="px-3 py-1.5 text-sm bg-gray-700 text-white rounded hover:bg-gray-600 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="$t('Next / Skip (K / S / ArrowRight)')"
            >
                {{ $t('Next') }} <span class="hidden sm:inline text-gray-500 text-xs ml-1">K</span>
            </button>
        </div>

        <!-- Right: Actions -->
        <div class="flex items-center gap-2">
            <button
                v-if="!hasEdits && !photo?.is_public"
                @click="$emit('submit', false)"
                :disabled="!photoReady || !photo?.new_tags?.length || submitting || conflict"
                class="px-4 py-1.5 text-sm font-medium bg-green-600 text-white rounded hover:bg-green-500 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="
                    photo && !photo.new_tags?.length
                        ? $t('Add tags before approving this photo.')
                        : $t('Approve photo (A)')
                "
            >
                {{ submitting ? $t('Working...') : $t('Approve photo') }}
                <span class="hidden sm:inline text-green-300 text-xs ml-1">A</span>
            </button>
            <button
                v-else-if="hasEdits"
                @click="$emit('submit', true)"
                :disabled="!photoReady || submitting || conflict"
                class="px-4 py-1.5 text-sm font-medium bg-blue-600 text-white rounded hover:bg-blue-500 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="photo?.is_public ? $t('Save changes (E)') : $t('Save & approve (E)')"
            >
                {{ photo?.is_public ? $t('Save changes') : $t('Save & approve') }}
                <span class="hidden sm:inline text-blue-300 text-xs ml-1">E</span>
            </button>
            <button
                v-if="hasEdits"
                :disabled="submitting"
                class="px-3 py-1.5 text-sm bg-gray-700 text-white rounded hover:bg-gray-600"
                @click="$emit('discard')"
            >
                {{ $t('Discard draft') }}
            </button>
            <button
                v-if="photo?.team_approved_at && !hasEdits"
                @click="$emit('revoke')"
                :disabled="!photo || submitting || conflict"
                class="px-4 py-1.5 text-sm font-medium bg-amber-600 text-white rounded hover:bg-amber-500 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="$t('Revoke Approval (R)')"
            >
                {{ $t('Revoke') }}
                <span class="hidden sm:inline text-amber-300 text-xs ml-1">R</span>
            </button>
            <button
                @click="$emit('delete')"
                :disabled="!photo || submitting || conflict"
                class="px-4 py-1.5 text-sm font-medium bg-red-600 text-white rounded hover:bg-red-500 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
                :title="$t('Delete (D)')"
            >
                {{ $t('Delete') }}
                <span class="hidden sm:inline text-red-300 text-xs ml-1">D</span>
            </button>
        </div>
    </div>
</template>

<script setup>
defineProps({
    photo: {
        type: Object,
        default: null,
    },
    pendingCount: {
        type: Number,
        default: 0,
    },
    currentIndex: {
        type: Number,
        default: 0,
    },
    totalOnPage: {
        type: Number,
        default: 0,
    },
    canGoPrev: {
        type: Boolean,
        default: false,
    },
    canGoNext: {
        type: Boolean,
        default: false,
    },
    submitting: {
        type: Boolean,
        default: false,
    },
    conflict: Boolean,
    photoReady: Boolean,
    hasEdits: {
        type: Boolean,
        default: false,
    },
});

defineEmits(['navigate', 'submit', 'discard', 'revoke', 'delete']);
</script>
<style scoped>
@container (max-width: 1000px) {
    .team-bar > div {
        flex-wrap: wrap;
        gap: 4px;
    }
    button {
        padding: 5px;
        font-size: 12px;
    }
    .team-bar > div:first-child > div:nth-child(2) {
        display: none;
    }
}
</style>
