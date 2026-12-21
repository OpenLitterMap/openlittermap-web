<script setup>
import { usePhotosStore } from '@/stores/photos';
import { useUserStore } from '@/stores/user';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import UploadViews from '@/components/Tagging/UploadViews.vue';
import { switchView } from '@/stores/photos/selection';
import ExportDrawer from '@/components/ExportDrawer.vue';

const store = usePhotosStore();
const userStore = useUserStore();

const exporting = ref(false);
const exportError = ref('');
const drawerOpen = ref(false);
const drawerQueued = ref(false);

const userEmail = computed(() => userStore.user?.email ?? '');

const toggleDrawer = () => {
    if (drawerOpen.value) {
        drawerOpen.value = false;
        drawerQueued.value = false;
        exportError.value = '';
    } else {
        drawerOpen.value = true;
    }
};

const onDrawerCancel = () => {
    drawerOpen.value = false;
    drawerQueued.value = false;
    exportError.value = '';
};

const exportCsv = async ({ layout, format }) => {
    exporting.value = true;
    exportError.value = '';

    try {
        const params = { dateField: 'datetime', layout, format };
        if (filters.value.dateFrom) params.fromDate = filters.value.dateFrom;
        if (filters.value.dateTo) params.toDate = filters.value.dateTo;

        await axios.get('/api/user/profile/download', { params });
        drawerQueued.value = true;
    } catch (err) {
        if (err?.response?.status === 429) {
            const retry = err.response.headers?.['retry-after'];
            exportError.value = retry
                ? `Too many exports — try again in ${retry}s.`
                : 'Too many exports — try again in a moment.';
        } else {
            exportError.value = 'Export failed. Please try again.';
        }
    } finally {
        exporting.value = false;
    }
};

const emit = defineEmits(['apply']);
const filters = ref({ ...store.currentFilters });
watch(
    () => store.currentFilters,
    (current) => {
        filters.value = { ...current };
    }
);
const totalPhotos = computed(() => store.stats.totalPhotos);
const totalTags = computed(() => store.stats.totalTags);
const taggedPercentage = computed(() => store.stats.taggedPercentage);

const applyFilters = () => emit('apply', { ...filters.value, perPage: Number(filters.value.perPage) });

// Cycle picked up: all -> true -> false -> all
const cyclePickedUp = () => {
    const states = ['all', 'true', 'false'];
    const currentIndex = states.indexOf(filters.value.pickedUp);
    filters.value.pickedUp = states[(currentIndex + 1) % states.length];
    applyFilters();
};
</script>

<template>
    <div class="bg-white rounded-lg shadow-sm mb-6">
        <!-- Stats Row -->
        <div v-if="totalPhotos > 0" class="grid grid-cols-3 px-2 sm:px-6 py-2 border-b border-gray-100">
            <!-- Total Photos Column -->
            <div class="flex items-center justify-center">
                <div class="text-center">
                    <div class="text-xl font-semibold text-gray-900">
                        {{ totalPhotos.toLocaleString() }}
                    </div>
                    <div class="text-xs text-gray-500 uppercase tracking-wide mt-0.5">{{ $t('Total Photos') }}</div>
                </div>
            </div>

            <!-- Total Tags Column -->
            <div class="flex items-center justify-center">
                <div class="text-center">
                    <div class="text-xl font-semibold text-gray-900">
                        {{ totalTags.toLocaleString() }}
                    </div>
                    <div class="text-xs text-gray-500 uppercase tracking-wide mt-0.5">{{ $t('Total Tags') }}</div>
                </div>
            </div>

            <!-- Tagged Percentage Column -->
            <div class="flex items-center justify-center">
                <div class="text-center">
                    <div class="text-xl font-semibold text-gray-900">{{ taggedPercentage }}%</div>
                    <div class="text-xs text-gray-500 uppercase tracking-wide mt-0.5">{{ $t('Tagged') }}</div>
                </div>
            </div>
        </div>

        <div class="px-3 pt-3 sm:px-6 text-slate-800">
            <UploadViews
                :view="store.currentFilters.view"
                :count="store.leftToTag"
                :disabled="store.loading"
                @change="emit('apply', switchView(store.currentFilters, $event))"
            />
        </div>
        <div class="flex items-end gap-3 px-3 sm:px-6 py-4 flex-wrap">
            <!-- Picked Up Filter -->
            <div class="flex flex-col gap-1">
                <label class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{ $t('Picked Up') }}</label>
                <button
                    @click="cyclePickedUp"
                    class="px-3 py-1.5 text-xs font-medium border rounded transition-colors min-w-[90px]"
                    :class="{
                        'bg-gray-100 border-gray-300 text-gray-700': filters.pickedUp === 'all',
                        'bg-green-50 border-green-300 text-green-700': filters.pickedUp === 'true',
                        'bg-amber-50 border-amber-300 text-amber-700': filters.pickedUp === 'false',
                    }"
                >
                    {{
                        filters.pickedUp === 'all'
                            ? $t('All')
                            : filters.pickedUp === 'true'
                              ? $t('Picked Up')
                              : $t('Not Picked Up')
                    }}
                </button>
            </div>

            <!-- ID Filter -->
            <div class="flex flex-col gap-1">
                <label for="uploads-id" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('Photo ID')
                }}</label>
                <div class="flex gap-1">
                    <select
                        :aria-label="$t('Photo ID comparison')"
                        v-model="filters.idOperator"
                        class="w-10 px-1 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                    >
                        <option value="=">=</option>
                        <option value=">">></option>
                        <option value="<">&lt;</option>
                    </select>
                    <input
                        type="number"
                        id="uploads-id"
                        @keyup.enter="applyFilters"
                        v-model="filters.id"
                        placeholder="ID"
                        class="w-20 px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                    />
                </div>
            </div>

            <!-- Tag Filter -->
            <div class="flex flex-col gap-1">
                <label for="uploads-tag" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('Tag')
                }}</label>
                <input
                    id="uploads-tag"
                    @keyup.enter="applyFilters"
                    v-model="filters.tag"
                    placeholder="Enter tag"
                    class="w-32 px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
            </div>

            <!-- Custom Tag Filter -->
            <div class="flex flex-col gap-1">
                <label for="uploads-customTag" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('Custom Tag')
                }}</label>
                <input
                    id="uploads-customTag"
                    @keyup.enter="applyFilters"
                    v-model="filters.customTag"
                    placeholder="Enter custom tag"
                    class="w-32 px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
            </div>

            <!-- Date From -->
            <div class="flex flex-col gap-1">
                <label for="uploads-dateFrom" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('From Date')
                }}</label>
                <input
                    type="date"
                    id="uploads-dateFrom"
                    v-model="filters.dateFrom"
                    class="px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
            </div>

            <!-- Date To -->
            <div class="flex flex-col gap-1">
                <label for="uploads-dateTo" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('To Date')
                }}</label>
                <input
                    type="date"
                    id="uploads-dateTo"
                    v-model="filters.dateTo"
                    class="px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                />
            </div>

            <!-- Per Page -->
            <div class="flex flex-col gap-1">
                <label for="uploads-perPage" class="text-xs font-medium text-gray-600 uppercase tracking-wider">{{
                    $t('Per Page')
                }}</label>
                <select
                    id="uploads-perPage"
                    v-model="filters.perPage"
                    class="w-16 px-2 py-1.5 text-xs border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500"
                >
                    <option :value="25">25</option>
                    <option :value="50">50</option>
                    <option :value="100">100</option>
                </select>
            </div>

            <!-- Apply Button -->
            <button
                @click="applyFilters"
                class="px-4 py-1.5 bg-blue-500 hover:bg-blue-600 text-white text-xs font-medium rounded transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-1"
            >
                {{ $t('Apply') }}
            </button>

            <button class="px-3 py-1.5 text-sm text-slate-700 underline" @click="emit('apply', null)">
                {{ $t('Clear filters') }}
            </button>
            <!-- Export CSV Button (toggles drawer below) -->
            <button
                @click="toggleDrawer"
                class="px-4 py-1.5 bg-green-500 hover:bg-green-600 text-white text-xs font-medium rounded transition-colors focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-1"
                :class="{ 'ring-2 ring-green-500 ring-offset-1': drawerOpen }"
            >
                {{ $t('Export CSV') }}
            </button>
        </div>

        <!-- Export drawer (light theme) -->
        <ExportDrawer
            scope="user"
            theme="light"
            :open="drawerOpen"
            :queued="drawerQueued"
            :exporting="exporting"
            :photo-count="totalPhotos"
            :email="userEmail"
            @export="exportCsv"
            @cancel="onDrawerCancel"
        />

        <!-- Export error (only on failure — queued state lives inside the drawer) -->
        <div v-if="exportError" class="px-2 sm:px-6 py-2 border-t border-gray-100">
            <p class="text-xs text-red-600">{{ exportError }}</p>
        </div>
    </div>
</template>
