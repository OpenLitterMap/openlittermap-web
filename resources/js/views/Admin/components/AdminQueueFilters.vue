<template>
    <form class="grid grid-cols-2 gap-3 p-4" @submit.prevent="$emit('apply')">
        <!-- Country -->
        <div class="col-span-2">
            <label for="filter-country_id" class="block text-xs text-gray-400 mb-1">Country</label>
            <select
                id="filter-country_id"
                :value="filters.country_id ?? ''"
                @change="$emit('update-filter', 'country_id', $event.target.value)"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            >
                <option value="">All countries</option>
                <option v-for="(country, id) in countries" :key="id" :value="id">
                    {{ country.country }} ({{ country.total }})
                </option>
            </select>
        </div>

        <!-- Photo ID -->
        <div>
            <label for="filter-photo_id" class="block text-xs text-gray-400 mb-1">Photo ID</label>
            <input
                type="number"
                id="filter-photo_id"
                :value="filters.photo_id"
                @input="$emit('update-filter', 'photo_id', $event.target.value)"
                placeholder="e.g. 12345"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- User ID -->
        <div>
            <label for="filter-user_id" class="block text-xs text-gray-400 mb-1">User ID</label>
            <input
                type="number"
                id="filter-user_id"
                :value="filters.user_id"
                @input="$emit('update-filter', 'user_id', $event.target.value)"
                placeholder="e.g. 42"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- Date From -->
        <div>
            <label for="filter-date_from" class="block text-xs text-gray-400 mb-1">Date From (UTC)</label>
            <input
                type="date"
                id="filter-date_from"
                :value="filters.date_from"
                @input="$emit('update-filter', 'date_from', $event.target.value)"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- Date To -->
        <div>
            <label for="filter-date_to" class="block text-xs text-gray-400 mb-1">Date To (UTC)</label>
            <input
                type="date"
                id="filter-date_to"
                :value="filters.date_to"
                @input="$emit('update-filter', 'date_to', $event.target.value)"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- Action Buttons -->
        <div class="col-span-2 flex gap-2 pt-2">
            <button
                type="submit"
                class="flex-1 bg-blue-600 text-white text-sm font-medium rounded px-3 py-2 hover:bg-blue-500 transition-colors"
            >
                Apply
            </button>
            <button
                type="button"
                @click="$emit('reset')"
                class="flex-1 bg-gray-600 text-white text-sm font-medium rounded px-3 py-2 hover:bg-gray-500 transition-colors"
            >
                Reset
            </button>
        </div>
    </form>
</template>

<script setup>
defineProps({
    filters: {
        type: Object,
        required: true,
    },
    countries: {
        type: Object,
        default: () => ({}),
    },
});

defineEmits(['update-filter', 'apply', 'reset']);
</script>
