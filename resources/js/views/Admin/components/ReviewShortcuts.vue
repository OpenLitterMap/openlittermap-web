<template>
    <dialog
        ref="dialog"
        aria-labelledby="shortcuts-title"
        class="m-auto w-[min(44rem,94vw)] max-h-[92dvh] rounded-2xl border border-slate-600 bg-gray-900 p-0 text-slate-100 shadow-2xl backdrop:bg-black/65"
        @cancel.prevent="emit('close')"
    >
        <header class="sticky top-0 flex items-center justify-between border-b border-slate-700 bg-gray-900 px-6 py-4">
            <h2 id="shortcuts-title" class="text-lg font-semibold">{{ $t('Keyboard shortcuts') }}</h2>
            <button
                autofocus
                class="flex items-center gap-1.5 rounded-lg bg-slate-700 px-3 py-2 text-sm hover:bg-slate-600 focus-visible:outline-sky-300"
                @click="emit('close')"
            >
                <XMarkIcon class="size-4" /> {{ $t('Close') }}
            </button>
        </header>
        <div class="grid gap-x-10 gap-y-5 px-6 py-5 sm:grid-cols-2">
            <section v-for="group in groups" :key="group.title">
                <h3 class="mb-2 text-sm font-semibold text-sky-300">{{ $t(group.title) }}</h3>
                <dl class="space-y-1.5 text-sm">
                    <div
                        v-for="[label, ...keys] in group.rows"
                        :key="label"
                        class="flex items-center justify-between gap-3"
                    >
                        <dt>{{ $t(label) }}</dt>
                        <dd class="flex shrink-0 gap-1">
                            <kbd
                                v-for="key in keys"
                                :key="key"
                                class="min-w-7 rounded-md border border-slate-600 bg-slate-800 px-1.5 py-0.5 text-center text-sm font-semibold"
                                >{{ key }}</kbd
                            >
                        </dd>
                    </div>
                </dl>
            </section>
        </div>
        <p class="border-t border-slate-700 px-6 py-4 text-sm text-slate-400">
            {{ $t('Review shortcuts pause while you type. Delete and reset ask for confirmation.') }}
        </p>
    </dialog>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { XMarkIcon } from '@heroicons/vue/24/outline';

const emit = defineEmits(['close']);
const dialog = ref(null);
const groups = [
    {
        title: 'Review',
        rows: [
            ['Approve photo', 'A'],
            ['Save edits and approve', 'E'],
            ['Delete photo', 'D'],
            ['Reset tags', 'R'],
        ],
    },
    {
        title: 'Photo viewer',
        rows: [
            ['Previous photo', 'J', '←'],
            ['Next photo', 'K', 'S', '→'],
            ['Fit zoomed photo', 'Esc'],
            ['Toggle magnifier', 'M', 'Z'],
            ['Adjust lens zoom', 'Scroll'],
            ['Resize lens', 'Shift + Scroll'],
        ],
    },
    {
        title: 'Tag editor',
        rows: [
            ['Focus tag search', '/'],
            ['Move through suggestions', '↑', '↓'],
            ['Select a tag or set quantity', 'Enter'],
            ['Clear search', 'Esc'],
        ],
    },
    {
        title: 'Queue controls',
        rows: [
            ['Show or hide shortcuts', '?'],
            ['Close a menu or dialog', 'Esc'],
            ['Apply filters or jump to page', 'Enter'],
        ],
    },
];

onMounted(() => dialog.value.showModal());
onBeforeUnmount(() => dialog.value.close());
</script>
