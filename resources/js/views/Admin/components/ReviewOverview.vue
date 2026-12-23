<template>
    <component
        :is="landing ? 'main' : 'dialog'"
        :class="{ 'review-queue flex-1 min-h-0': landing }"
        ref="dialog"
        class="overview bg-gray-900 text-slate-100"
        aria-labelledby="overview-title"
        @cancel.prevent="emit('close')"
    >
        <div class="mx-auto max-w-6xl px-5 pb-10 sm:px-8">
            <header
                class="sticky top-0 z-10 bg-gray-900 flex flex-wrap items-center gap-3 border-b border-slate-700 py-5"
            >
                <ChartBarIcon class="size-6 text-amber-300" />
                <h1 id="overview-title" class="mr-auto text-xl font-semibold">{{ $t('Pending review') }}</h1>
                <span v-if="data" class="text-xs text-slate-400">Updated {{ data.as_of.slice(11, 16) }} UTC</span>
                <button class="control" :disabled="loading" @click="load">
                    <ArrowPathIcon class="size-4" /> {{ $t('Refresh') }}
                </button>
                <button v-if="!landing" class="control" autofocus @click="emit('close')">
                    <XMarkIcon class="size-4" /> {{ $t('Close') }}
                </button>
            </header>

            <div class="flex flex-wrap items-center gap-3 py-5">
                <p v-if="landing" class="text-sm text-slate-300">
                    {{
                        country
                            ? $t('Choose a contributor or region to start reviewing.')
                            : $t('Choose a country to see its contributors, or select a contributor directly.')
                    }}
                </p>
                <div v-else class="flex gap-1 rounded-lg bg-slate-950 p-1">
                    <button class="scope" :aria-pressed="!current" @click="selectScope(false)">
                        {{ $t('All pending') }}
                    </button>
                    <button class="scope" :aria-pressed="current" :disabled="!hasFilters" @click="selectScope(true)">
                        {{ $t('Current queue') }}
                    </button>
                </div>
                <button v-if="country" class="control" @click="country = null">
                    {{ country.name }} <XMarkIcon class="size-4" />
                </button>
                <button
                    v-if="data?.total"
                    class="control primary ml-auto"
                    :disabled="loading || readOnly"
                    @click="review()"
                >
                    Review {{ count(data.total) }} {{ data.total === 1 ? $t('photo') : $t('photos') }}
                    <ArrowRightIcon class="size-4" />
                </button>
            </div>
            <p v-if="current" class="mb-4 text-sm text-slate-300">{{ selectionLabel }}</p>
            <p v-else-if="hasFilters" class="mb-4 text-sm text-slate-400">
                {{ $t('Opening a review from All pending replaces your queue filters.') }}
            </p>

            <p v-if="readOnly" class="mb-4 text-sm text-amber-200" role="status">
                {{ $t('You can browse while the queue updates. Review actions will be available when it finishes.') }}
            </p>
            <p v-if="loading && data" role="status" class="mb-3 text-sm text-amber-200">
                {{ $t('Updating overview…') }}
            </p>
            <p v-if="loading && !data" role="status" class="p-12 text-center">{{ $t('Loading pending photos…') }}</p>
            <div v-else-if="!data" class="p-12 text-center" role="alert">
                {{ $t('Couldn’t load the overview.') }}
                <button class="ml-2 underline" @click="load">{{ $t('Retry') }}</button>
            </div>
            <p v-else-if="!data.total" class="p-12 text-center" role="status">
                {{ current || country ? $t('No photos match this selection.') : $t('No pending photos.') }}
            </p>
            <div v-else :aria-busy="loading" :inert="loading" :class="{ 'opacity-50': loading }">
                <dl class="grid grid-cols-2 gap-y-4 rounded-xl border border-slate-700 bg-gray-800 py-5 sm:grid-cols-5">
                    <div
                        v-for="metric in metrics"
                        :key="metric.label"
                        class="px-5 sm:border-l first:border-0 border-slate-700"
                    >
                        <dt class="text-sm text-slate-300">{{ metric.label }}</dt>
                        <dd class="mt-1 text-2xl font-semibold tracking-tight">{{ metric.value }}</dd>
                    </div>
                </dl>
                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <section>
                        <h2>{{ byState ? $t('States and regions') : $t('Countries') }}</h2>
                        <div class="labels grid-cols-[minmax(0,1fr)_4rem_4rem_1rem]">
                            <span>{{ byState ? $t('Select to review') : $t('Select to explore') }}</span>
                            <span class="text-right">{{ $t('People') }}</span
                            ><span class="text-right">{{ $t('Photos') }}</span>
                        </div>
                        <div class="max-h-96 overflow-auto">
                            <button
                                v-for="region in data.locations"
                                :key="region.id"
                                class="row grid-cols-[minmax(0,1fr)_4rem_4rem_1rem]"
                                :disabled="readOnly && (byState || !region.id)"
                                @click="selectLocation(region)"
                            >
                                <span class="truncate">{{
                                    region.name || (byState ? 'Unknown state' : 'Unknown country')
                                }}</span>
                                <span class="text-right text-slate-300">{{ count(region.people) }}</span>
                                <span class="text-right">{{ count(region.total) }}</span>
                                <ChevronRightIcon v-if="region.id && !byState" class="size-4 text-sky-300" />
                                <ArrowRightIcon v-else class="size-4 text-sky-300" />
                            </button>
                        </div>
                    </section>
                    <section aria-labelledby="contributors-heading">
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <h2 id="contributors-heading" class="gap-2">
                                {{ $t('Contributors') }}
                                <span class="rounded-full bg-slate-700 px-2 py-0.5" role="status">
                                    <template v-if="search.trim()"
                                        >{{ count(contributors.length) }} {{ $t('of') }}
                                        {{ count(data.contributors.length) }}</template
                                    >
                                    <template v-else>{{ count(data.contributors.length) }}</template>
                                </span>
                            </h2>
                            <div
                                role="group"
                                :aria-label="$t('Sort contributors')"
                                class="flex rounded-lg bg-slate-950 p-1"
                            >
                                <button class="sort" :aria-pressed="!oldestFirst" @click="sort = 'count'">
                                    <PhotoIcon class="size-4" /> {{ $t('Most photos') }}
                                </button>
                                <button class="sort" :aria-pressed="oldestFirst" @click="sort = 'oldest'">
                                    <ClockIcon class="size-4" /> {{ $t('Longest waiting') }}
                                </button>
                            </div>
                        </div>
                        <div class="relative">
                            <MagnifyingGlassIcon
                                class="pointer-events-none absolute left-3 top-3 size-4 text-slate-400"
                            />
                            <input
                                ref="searchInput"
                                v-model="search"
                                type="search"
                                :aria-label="$t('Search by username or user ID')"
                                :placeholder="$t('Search by username or ID')"
                                class="h-10 w-full rounded-lg border-slate-600 bg-slate-900 px-10 text-sm placeholder:text-slate-400 focus:border-sky-400 focus:ring-sky-400"
                            />
                            <button
                                v-if="search"
                                class="absolute inset-y-0 right-0 grid w-10 place-items-center text-slate-300 hover:text-white"
                                :aria-label="$t('Clear contributor search')"
                                @click="clearSearch"
                            >
                                <XMarkIcon class="size-5" />
                            </button>
                        </div>
                        <div class="labels grid-cols-[minmax(0,1fr)_6rem_3rem_1rem]">
                            <span>{{ $t('Contributor') }}</span>
                            <span :class="{ 'text-sky-300': oldestFirst }">{{
                                oldestFirst ? $t('Oldest upload') : $t('Latest upload')
                            }}</span>
                            <span class="text-right" :class="{ 'text-sky-300': !oldestFirst }">{{ $t('Photos') }}</span>
                        </div>
                        <div ref="contributorList" class="max-h-96 overflow-auto">
                            <p v-if="!contributors.length" role="status" class="py-3 text-sm text-slate-300">
                                {{ $t('No matching contributors.') }}
                            </p>
                            <button
                                v-for="user in contributors"
                                :key="user.id"
                                class="row grid-cols-[minmax(0,1fr)_6rem_3rem_1rem]"
                                :disabled="readOnly"
                                @click="review({ user_id: user.id })"
                            >
                                <span class="min-w-0">
                                    <span class="flex min-w-0 flex-wrap gap-x-1">
                                        <span v-if="user.username" class="truncate">@{{ user.username }}</span>
                                        <span class="text-slate-400">#{{ user.id }}</span>
                                    </span>
                                    <span class="block text-xs text-slate-400">
                                        <span
                                            v-if="user.is_trusted"
                                            class="mr-1 rounded bg-emerald-900 px-1 text-emerald-200"
                                            >{{ $t('Trusted') }}</span
                                        >
                                        {{ oldestFirst ? $t('Latest') : $t('Oldest') }}
                                        {{ shortDate(oldestFirst ? user.latest : user.oldest) }}
                                    </span>
                                </span>
                                <span :class="oldestFirst ? 'font-semibold text-sky-200' : 'text-slate-300'">{{
                                    shortDate(oldestFirst ? user.oldest : user.latest)
                                }}</span>
                                <span class="text-right" :class="{ 'font-semibold text-sky-200': !oldestFirst }">{{
                                    count(user.total)
                                }}</span>
                                <ArrowRightIcon class="size-4 text-sky-300" />
                            </button>
                        </div>
                    </section>
                    <section>
                        <h2>{{ $t('Upload age') }} <span>UTC</span></h2>
                        <button
                            v-for="age in data.ages"
                            :key="age.label"
                            class="row grid-cols-[6rem_1fr_4rem_1rem]"
                            :disabled="readOnly || !age.total"
                            @click="reviewAge(age)"
                        >
                            <span>{{ age.label }}</span>
                            <span class="h-2 overflow-hidden rounded-full bg-slate-700">
                                <span
                                    v-if="age.total"
                                    class="block h-full min-w-px rounded-full bg-amber-300"
                                    :style="{ width: (100 * age.total) / data.total + '%' }"
                                />
                            </span>
                            <span class="text-right">{{ count(age.total) }}</span>
                            <ArrowRightIcon class="size-4 text-slate-400" />
                        </button>
                        <p v-if="data.undated" class="note">{{ count(data.undated) }} without an upload date</p>
                        <p v-if="data.future" class="note">{{ count(data.future) }} with a future upload date</p>
                    </section>
                    <section>
                        <h2>{{ $t('Pending per contributor') }}</h2>
                        <table class="w-full text-right text-sm">
                            <thead class="text-slate-400">
                                <tr>
                                    <th>{{ $t('Full backlog') }}</th>
                                    <th>{{ $t('People') }}</th>
                                    <th>{{ $t('Matching photos') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="band in data.bands" :key="band.label">
                                    <td>{{ band.label }}</td>
                                    <td>{{ count(band.people) }}</td>
                                    <td>{{ count(band.total) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="current || country" class="note">
                            {{ $t('Groups use each person’s pending photos across all locations and dates.') }}
                        </p>
                        <p v-else class="note">
                            {{ count(data.bands[0].people) }}
                            {{ data.bands[0].people === 1 ? $t('contributor has') : $t('contributors have') }} one photo
                            left.
                        </p>
                    </section>
                </div>
            </div>
        </div>
    </component>
</template>

<script setup>
import { useI18n } from 'vue-i18n';
import { describeFilters } from '@stores/adminQueueFilters';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    ArrowPathIcon,
    ArrowRightIcon,
    ChartBarIcon,
    ChevronRightIcon,
    ClockIcon,
    MagnifyingGlassIcon,
    PhotoIcon,
    XMarkIcon,
} from '@heroicons/vue/24/outline';

const props = defineProps({
    filters: Object,
    context: Object,
    readOnly: Boolean,
    landing: Boolean,
});
const emit = defineEmits(['close', 'review', 'total']);
const dialog = ref(null);
const current = ref(false);
const country = defineModel('country', { type: Object, default: null });
const data = ref(null);
const search = defineModel('search', { type: String, default: '' });
const sort = defineModel('sort', { type: String, default: 'count' });
const oldestFirst = computed(() => sort.value === 'oldest');
const searchInput = ref(null);
const contributorList = ref(null);
function clearSearch() {
    search.value = '';
    searchInput.value.focus();
}
watch([search, sort], () => {
    if (contributorList.value) contributorList.value.scrollTop = 0;
});
const contributors = computed(() => {
    const query = search.value.trim().toLowerCase();
    const users = data.value.contributors.filter(
        ({ id, username }) =>
            !query ||
            String(id) === query ||
            '#' + id === query ||
            (username && ('@' + username.toLowerCase()).includes(query))
    );
    // The API already orders by count then ID. Keep that order for ties and put undated rows last.
    if (oldestFirst.value) users.sort((a, b) => (a.oldest || '9999').localeCompare(b.oldest || '9999'));
    return users;
});
const loading = ref(true);
const byState = ref(false);
const count = (value) => Number(value).toLocaleString();
const dateFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
});
const shortDate = (date) => (date ? dateFormat.format(new Date(date.slice(0, 10))) : 'Unknown');
const hasFilters = computed(() => Object.keys(props.filters).length > 0);
const selection = computed(() => ({
    ...(current.value ? props.filters : {}),
    ...(country.value ? { country_id: country.value.id } : {}),
}));
const { t } = useI18n();
const selectionLabel = computed(() =>
    describeFilters(props.filters, props.context, t)
        .map((chip) => chip.label)
        .join(' · ')
);
const metrics = computed(() => {
    const { total, people, ages, oldest } = data.value;
    const oldestRange = ages.find((age) => age.date_from === null);
    return [
        { label: t('Pending photos'), value: count(total) },
        { label: t('Contributors'), value: count(people) },
        {
            label: byState.value ? t('States and regions') : t('Countries'),
            value: count(data.value.locations.filter((region) => region.id).length),
        },
        { label: `Uploaded ${oldestRange.label} ago`, value: count(oldestRange.total) },
        { label: t('Oldest upload'), value: shortDate(oldest) },
    ];
});

function selectScope(filtered) {
    current.value = filtered;
    country.value = null;
}

function selectLocation(region) {
    if (!region.id) review({ missing_location: selection.value.country_id ? 'state' : 'country' });
    else if (selection.value.country_id) review({ state_id: region.id });
    else country.value = region;
}

function review(extra = {}) {
    if (loading.value || props.readOnly) return;
    emit('review', { ...selection.value, ...extra });
}

// Use the server's UTC boundaries even if the dashboard stays open across midnight.
function reviewAge(age) {
    const { date_from, date_to } = selection.value;
    review({
        date_from: date_from && (!age.date_from || date_from > age.date_from) ? date_from : age.date_from,
        date_to: date_to && date_to < age.date_to ? date_to : age.date_to,
    });
}

let request;
async function load() {
    request?.abort();
    dialog.value.scrollTop = 0;
    const controller = new AbortController();
    request = controller;
    loading.value = true;
    try {
        const params = { ...selection.value };
        if (props.landing && country.value) params.include_total = 0;
        const response = await axios.get('/api/admin/review-overview', {
            params,
            signal: controller.signal,
        });
        if (controller.signal.aborted) return;
        if (!Number.isInteger(response.data?.total) || !response.data?.as_of) throw new Error('Invalid overview');
        byState.value = !!selection.value.country_id;
        data.value = response.data;
        if (response.data.total_pending != null) emit('total', response.data.total_pending);
    } catch {
        if (!controller.signal.aborted) data.value = null;
    } finally {
        if (!controller.signal.aborted) loading.value = false;
    }
}

watch(hasFilters, (available) => {
    if (!available) current.value = false;
});
watch([selection, () => props.readOnly], ([next, locked], [previous]) => {
    if (next !== previous) search.value = '';
    if (next !== previous || !locked) load();
});
onMounted(() => {
    if (!props.landing) dialog.value.showModal();
    load();
});
onBeforeUnmount(() => {
    request?.abort();
    if (!props.landing) dialog.value.close();
});
</script>

<style scoped>
.overview {
    @apply m-0 w-full max-w-none max-h-none overflow-y-auto p-0 tabular-nums;
}
dialog.overview {
    @apply h-dvh;
}
.control,
.scope {
    @apply inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium disabled:opacity-50;
}
.control:not(.primary),
.scope[aria-pressed='true'] {
    @apply bg-slate-700 hover:bg-slate-600;
}
.primary {
    @apply bg-emerald-700 hover:bg-emerald-600;
}
section {
    @apply min-w-0 rounded-xl border border-slate-700 bg-gray-800 px-3 py-4 sm:px-5;
}
h2 {
    @apply flex items-center justify-between mb-3 font-semibold;
}
#contributors-heading {
    @apply mb-0;
}
#contributors-heading span {
    @apply font-medium text-slate-200;
}
.sort {
    @apply inline-flex items-center gap-1.5 rounded-md px-2 py-2 text-xs font-medium text-slate-300 hover:text-white;
}
.sort[aria-pressed='true'] {
    @apply bg-sky-900 text-sky-100;
}
input[type='search']::-webkit-search-cancel-button {
    display: none;
}
h2 span,
.note,
.labels {
    @apply text-xs font-normal text-slate-400;
}
.note {
    @apply mt-2;
}
.row,
.labels {
    @apply grid w-full items-center gap-2 py-2 text-left;
}
.row {
    @apply rounded text-sm enabled:hover:bg-slate-700 enabled:hover:text-sky-200 disabled:opacity-60;
}
th,
td {
    @apply py-2 font-normal first:text-left;
}
td {
    @apply border-t border-slate-700;
}
</style>
