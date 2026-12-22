<template>
    <div class="bg-white/5 border-b border-white/10">
        <!-- Header - wraps on mobile -->
        <div class="px-4 py-2 md:px-6 md:py-3 flex flex-wrap items-center gap-2 md:gap-4">
            <button
                v-if="!onboarding"
                class="inline-flex items-center gap-1.5 font-semibold text-slate-100 text-sm hover:underline"
                :disabled="busy"
                @click="$emit('back')"
            >
                <Squares2X2Icon class="size-5" />{{ $t('My uploads') }}
            </button>
            <div class="flex items-center gap-1 ml-auto" v-if="currentPhoto">
                <button
                    :disabled="busy || total < 2"
                    :aria-label="$t('Previous photo')"
                    @click="$emit('navigate', -1)"
                    class="p-2 rounded-lg bg-white/10 disabled:opacity-40 enabled:hover:bg-white/20"
                >
                    <ChevronLeftIcon class="size-5" />
                </button>
                <span class="px-2 text-sm font-medium tabular-nums" aria-live="polite"
                    >{{ position + 1 }} {{ $t('of') }} {{ total }}</span
                >
                <button
                    :disabled="busy || total < 2"
                    :aria-label="$t('Next photo')"
                    @click="$emit('navigate', 1)"
                    class="p-2 rounded-lg bg-white/10 disabled:opacity-40 enabled:hover:bg-white/20"
                >
                    <ChevronRightIcon class="size-5" />
                </button>
            </div>

            <!-- Level -->
            <div v-if="currentPhoto" class="hidden lg:flex items-center gap-2">
                <div
                    class="bg-gradient-to-r from-yellow-500 to-amber-500 w-7 h-7 rounded-lg flex items-center justify-center flex-shrink-0"
                >
                    <span class="text-white font-bold text-xs">{{ userLevel }}</span>
                </div>
                <div>
                    <div class="text-white font-semibold text-sm">{{ $t('Lvl') }} {{ userLevel }}</div>
                    <div class="text-slate-300 text-xs truncate">{{ getLevelTitle() }}</div>
                </div>
            </div>

            <div class="hidden md:block h-8 w-px bg-white/10"></div>

            <!-- XP Bar - takes remaining space on desktop, full width on mobile -->
            <div
                v-if="currentPhoto && !currentPhoto.team_approved_at"
                class="flex-1 min-w-[200px] hidden md:flex flex-col gap-1 px-1 md:px-2 relative"
                @mouseenter="xpHover = true"
                @mouseleave="xpHover = false"
                @click="xpHover = !xpHover"
            >
                <div class="flex items-center justify-between text-xs">
                    <span class="text-slate-300"
                        >{{ tags.length }} {{ tags.length === 1 ? $t('tag') : $t('tags') }}</span
                    >
                    <span v-if="currentPhoto?.school_team" class="text-amber-300">
                        {{ $t('XP after teacher approval') }}
                    </span>
                    <span v-else class="text-slate-300 cursor-help">
                        {{ formatNumber(xpIntoLevel) }} / {{ formatNumber(xpRequired) }} XP
                        <span v-if="xpChange" :class="xpChange > 0 ? 'text-emerald-400' : 'text-red-400'">
                            {{ xpChange > 0 ? '+' : '' }}{{ xpChange }} XP
                        </span>
                        <span v-else-if="isEditMode">{{ $t('No XP change') }}</span>
                    </span>
                </div>
                <div class="relative h-1.5 bg-white/5 rounded-full overflow-hidden">
                    <div
                        class="absolute left-0 top-0 h-full bg-emerald-500 transition-all duration-500"
                        :style="{ width: existingXPProgress + '%' }"
                    />
                    <div
                        v-if="xpChange"
                        class="absolute top-0 h-full transition-all duration-500"
                        :class="xpChange > 0 ? 'bg-emerald-400/70' : 'bg-red-400'"
                        :style="{
                            left: Math.min(existingXPProgress, totalXPProgress) + '%',
                            width: Math.abs(totalXPProgress - existingXPProgress) + '%',
                        }"
                    />
                </div>

                <!-- XP Breakdown panel -->
                <transition
                    enter-active-class="transition ease-out duration-100"
                    enter-from-class="opacity-0 translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                    leave-active-class="transition ease-in duration-75"
                    leave-from-class="opacity-100 translate-y-0"
                    leave-to-class="opacity-0 translate-y-1"
                >
                    <div
                        v-if="xpHover && xpBreakdown.length > 0"
                        class="absolute top-full left-0 right-0 mt-1 z-20 bg-slate-800/95 backdrop-blur border border-white/10 rounded-lg p-3 shadow-xl"
                    >
                        <div class="text-xs font-semibold text-emerald-400 mb-2">
                            {{ $t('Tag total') }} · {{ xpPreview }} XP
                        </div>
                        <div class="space-y-1">
                            <div
                                v-for="(line, i) in xpBreakdown"
                                :key="i"
                                class="flex items-center justify-between text-xs"
                            >
                                <span :class="i === 0 ? 'text-white/50' : 'text-white/70'">{{ line.label }}</span>
                                <span class="text-emerald-400/80 tabular-nums ml-4">+{{ line.xp }}</span>
                            </div>
                        </div>
                    </div>
                </transition>
            </div>

            <div class="hidden md:block h-8 w-px bg-white/10"></div>

            <slot />
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useUserStore } from '@stores/user/index.js';
import { Squares2X2Icon, ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline';
import { getHeaderBreakdown } from '@/composables/tagging/xpCalculator';

const userStore = useUserStore();

const xpHover = ref(false);

const props = defineProps({
    currentPhoto: Object,
    total: Number,
    position: Number,
    onboarding: Boolean,
    tags: { type: Array, default: () => [] },
    xpPreview: { type: Number, default: 0 },
    busy: Boolean,
    isEditMode: { type: Boolean, default: false },
});

defineEmits(['navigate', 'back']);

// XP — uses LevelService threshold data from next_level accessor
const levelInfo = computed(() => userStore.user?.next_level || {});
const xpRequired = computed(() => levelInfo.value.xp_for_next || 1000);
const userLevel = computed(() => levelInfo.value.level || 1);
const xpIntoLevel = computed(() => levelInfo.value.xp_into_level || 0);

const xpChange = computed(() => {
    if (props.currentPhoto?.school_team) return 0;
    return props.xpPreview - (props.currentPhoto?.xp ?? 0);
});
const progress = (xp) => Math.min(100, Math.max(0, (xp / xpRequired.value) * 100));
const existingXPProgress = computed(() => progress(xpIntoLevel.value));
const totalXPProgress = computed(() => progress(xpIntoLevel.value + xpChange.value));

const xpBreakdown = computed(() => getHeaderBreakdown(props.tags));

const formatNumber = (num) => {
    if (num >= 10000) return (num / 1000).toFixed(0) + 'k';
    if (num >= 1000) return (num / 1000).toFixed(1) + 'k';
    return num.toString();
};

const getLevelTitle = () => {
    return userStore.user?.next_level?.title || 'Noob';
};
</script>
