<template>
    <form class="grid grid-cols-2 gap-3 p-4" @submit.prevent="$emit('apply')">
        <!-- Country -->
        <div class="col-span-2">
            <label for="filter-country_id" class="block text-xs text-gray-400 mb-1">{{ $t('Country') }}</label>
            <select
                id="filter-country_id"
                :value="filters.missing_location === 'country' ? 'unknown' : (filters.country_id ?? '')"
                @change="$emit('update-filter', 'country_id', $event.target.value)"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            >
                <option value="">{{ $t('All countries') }}</option>
                <option value="unknown">{{ $t('Unknown country') }}</option>
                <option v-for="country in countryOptions" :key="country.id" :value="country.id">
                    {{ country.country }}{{ countLabel(country, countriesStatus) }}
                </option>
            </select>
            <p v-if="countriesStatus === 'error'" role="alert" class="mt-1 text-xs text-amber-200">
                {{ $t('Couldn’t refresh countries.') }}
                <button type="button" class="underline" @click="$emit('retry-countries')">{{ $t('Retry') }}</button>
            </p>
        </div>

        <div v-if="filters.country_id" class="col-span-2">
            <label for="filter-state_id" class="block text-xs text-gray-400 mb-1">{{ $t('State / region') }}</label>
            <select
                id="filter-state_id"
                :value="filters.missing_location === 'state' ? 'unknown' : (filters.state_id ?? '')"
                :disabled="statesStatus === 'loading'"
                @change="$emit('update-filter', 'state_id', $event.target.value)"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 disabled:opacity-60"
            >
                <option value="">{{ $t('All states') }}{{ countLabel(selectedCountry, countriesStatus) }}</option>
                <option value="unknown">{{ $t('Unknown state') }}</option>
                <option v-for="state in stateOptions" :key="state.id" :value="state.id">
                    {{ state.state }}{{ countLabel(state, statesStatus) }}
                </option>
            </select>
            <p v-if="statesStatus === 'loading'" role="status" class="mt-1 text-xs">{{ $t('Loading states…') }}</p>
            <p v-else-if="statesStatus === 'error'" role="alert" class="mt-1 text-xs text-amber-200">
                {{ $t('Couldn’t load states. Counts unavailable.') }}
                <button type="button" class="underline" @click="$emit('retry-states')">{{ $t('Retry') }}</button>
            </p>
            <p v-else-if="!stateOptions.length" role="status" class="mt-1 text-xs">{{ $t('No states available') }}</p>
        </div>

        <!-- Photo ID -->
        <div>
            <label for="filter-photo_id" class="block text-xs text-gray-400 mb-1">{{ $t('Photo ID') }}</label>
            <input
                type="number"
                min="1"
                id="filter-photo_id"
                :value="filters.photo_id"
                @input="$emit('update-filter', 'photo_id', $event.target.value)"
                :placeholder="$t('e.g. 12345')"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- User ID -->
        <div>
            <label for="filter-user_id" class="block text-xs text-gray-400 mb-1">{{ $t('User ID') }}</label>
            <input
                type="number"
                min="1"
                id="filter-user_id"
                :value="filters.user_id"
                @input="$emit('update-filter', 'user_id', $event.target.value)"
                :placeholder="$t('e.g. 42')"
                class="min-w-0 w-full bg-gray-700 text-white text-sm rounded px-3 py-2 border border-gray-600 focus:outline-none focus:border-blue-500"
            />
        </div>

        <!-- Date From -->
        <div>
            <label for="filter-date_from" class="block text-xs text-gray-400 mb-1">{{ $t('Date From (UTC)') }}</label>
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
            <label for="filter-date_to" class="block text-xs text-gray-400 mb-1">{{ $t('Date To (UTC)') }}</label>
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
                :disabled="busy"
                class="flex-1 bg-blue-600 text-white text-sm font-medium rounded px-3 py-2 hover:bg-blue-500 transition-colors"
            >
                {{ $t('Apply') }}
            </button>
            <button
                type="button"
                :disabled="busy"
                @click="$emit('reset')"
                class="flex-1 bg-gray-600 text-white text-sm font-medium rounded px-3 py-2 hover:bg-gray-500 transition-colors"
            >
                {{ $t('Clear all filters') }}
            </button>
        </div>
    </form>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    filters: { type: Object, required: true },
    countries: { type: Object, required: true },
    states: { type: Array, required: true },
    countriesStatus: String,
    statesStatus: String,
    labels: Object,
    busy: Boolean,
});

defineEmits(['update-filter', 'apply', 'reset', 'retry-countries', 'retry-states']);

// A successful options response omits locations whose last pending photo has gone.
function options(rows, type) {
    const id = Number(props.filters[type + '_id']);
    if (!id || rows.some((row) => row.id === id)) return rows;
    const label = props.labels[type];
    const name = label?.id === id ? label[type] : '#' + id;
    return [...rows, { id, [type]: name, total: 0 }];
}

const countryOptions = computed(() =>
    options(
        Object.values(props.countries).filter((row) => row.id),
        'country'
    )
);
const stateOptions = computed(() => options(props.states, 'state'));
const selectedCountry = computed(() => countryOptions.value.find((row) => row.id === Number(props.filters.country_id)));
const countLabel = (row, status) => (row && status === 'ready' ? ' (' + row.total + ')' : '');
</script>
