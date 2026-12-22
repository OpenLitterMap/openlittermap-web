<script setup>
import { computed } from 'vue';
import { usePhotosStore } from '@/stores/photos';
const emit = defineEmits(['page']);
const store = usePhotosStore();
const currentPage = computed(() => store.currentPage);
const lastPage = computed(() => store.lastPage);

const changePage = (page) => {
    if (page >= 1 && page <= lastPage.value) {
        emit('page', page);
    }
};

const paginationRange = computed(() => {
    const current = currentPage.value;
    const last = lastPage.value;
    const range = [];

    if (last <= 7) return Array.from({ length: last }, (_, i) => i + 1);
    const pages = [...new Set([1, current - 1, current, current + 1, last])].sort((a, b) => a - b);
    for (const page of pages) {
        if (page < 1 || page > last) continue;
        if (page > range.at(-1) + 1) range.push('...');
        range.push(page);
    }
    return range;
});
</script>

<template>
    <div v-if="lastPage > 1" class="flex flex-wrap justify-center items-center gap-2 my-6">
        <button
            @click="changePage(1)"
            :disabled="currentPage === 1"
            class="px-3 py-2 bg-gray-900 text-gray-200 border border-gray-700 rounded text-sm min-w-[40px] hover:bg-gray-800 hover:border-gray-600 transition-colors disabled:opacity-30 disabled:cursor-not-allowed"
        >
            {{ $t('First') }}
        </button>

        <button
            @click="changePage(currentPage - 1)"
            :disabled="currentPage === 1"
            class="px-3 py-2 bg-gray-900 text-gray-200 border border-gray-700 rounded text-sm min-w-[40px] hover:bg-gray-800 hover:border-gray-600 transition-colors disabled:opacity-30 disabled:cursor-not-allowed"
        >
            {{ $t('Previous') }}
        </button>

        <template v-for="(page, index) in paginationRange" :key="index">
            <span v-if="page === '...'" class="px-2 text-gray-500">...</span>
            <button
                v-else
                @click="changePage(page)"
                :aria-current="page === currentPage ? 'page' : undefined"
                class="px-3 py-2 border rounded text-sm min-w-[40px] transition-colors"
                :class="
                    page === currentPage
                        ? 'bg-blue-500 text-white border-blue-500'
                        : 'bg-gray-900 text-gray-200 border-gray-700 hover:bg-gray-800 hover:border-gray-600'
                "
            >
                {{ page }}
            </button>
        </template>

        <button
            @click="changePage(currentPage + 1)"
            :disabled="currentPage === lastPage"
            class="px-3 py-2 bg-gray-900 text-gray-200 border border-gray-700 rounded text-sm min-w-[40px] hover:bg-gray-800 hover:border-gray-600 transition-colors disabled:opacity-30 disabled:cursor-not-allowed"
        >
            {{ $t('Next') }}
        </button>

        <button
            @click="changePage(lastPage)"
            :disabled="currentPage === lastPage"
            class="px-3 py-2 bg-gray-900 text-gray-200 border border-gray-700 rounded text-sm min-w-[40px] hover:bg-gray-800 hover:border-gray-600 transition-colors disabled:opacity-30 disabled:cursor-not-allowed"
        >
            {{ $t('Last') }}
        </button>
    </div>
</template>
