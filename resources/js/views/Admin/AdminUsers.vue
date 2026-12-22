<template>
    <div class="min-h-screen bg-gradient-to-br from-slate-900 via-blue-900 to-emerald-900 text-white">
        <div class="max-w-7xl mx-auto px-6 py-6 space-y-6">
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-semibold">User Management</h1>
                <div class="flex items-center gap-3 text-sm text-white/60">
                    {{ rangeLabel }}
                    <div v-if="adminStore.users.last_page > 1" class="flex gap-1">
                        <button
                            type="button"
                            aria-label="Previous page"
                            :disabled="page <= 1"
                            :class="pageButtonClass"
                            @click="fetchPage(page - 1)"
                        >
                            ‹
                        </button>
                        <button
                            type="button"
                            aria-label="Next page"
                            :disabled="page >= adminStore.users.last_page"
                            :class="pageButtonClass"
                            @click="fetchPage(page + 1)"
                        >
                            ›
                        </button>
                    </div>
                </div>
            </div>

            <!-- Stats cards: each one applies its filter -->
            <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
                <button
                    v-for="card in cards"
                    :key="card.label"
                    type="button"
                    class="text-left bg-white/5 border rounded-xl px-4 py-3 transition-colors hover:bg-white/10"
                    :class="card.active ? 'border-emerald-400/60' : 'border-white/10'"
                    @click="card.apply"
                >
                    <div class="text-xs text-white/60 uppercase tracking-wider">{{ card.label }}</div>
                    <div class="text-2xl font-bold" :class="card.color">{{ card.value.toLocaleString() }}</div>
                    <div class="text-xs text-white/40">{{ card.hint }}</div>
                </button>
            </div>

            <!-- Filters -->
            <div class="flex flex-wrap items-center gap-3">
                <input
                    v-model="search"
                    type="text"
                    placeholder="Search name, username, or email..."
                    class="flex-1 min-w-[240px]"
                    :class="controlClass"
                    @input="debouncedFetch"
                />

                <select v-model="filters.role" :class="controlClass" @change="apply()">
                    <option value="">Any role</option>
                    <option value="superadmin">Superadmin</option>
                    <option value="admin">Admin</option>
                    <option value="helper">Helper</option>
                    <option value="school_manager">School manager</option>
                    <option value="none">No role</option>
                </select>

                <select v-model="filters.trust_filter" :class="controlClass" @change="apply()">
                    <option value="">Any trust</option>
                    <option value="trusted">Trusted</option>
                    <option value="untrusted">Untrusted</option>
                </select>

                <select v-model="filters.verified" :class="controlClass" @change="apply()">
                    <option value="">Any account status</option>
                    <option value="true">Account verified</option>
                    <option value="false">Not verified</option>
                </select>

                <select v-model="filters.has_photos" :class="controlClass" @change="apply()">
                    <option value="">Any photos</option>
                    <option value="true">Has photos</option>
                    <option value="false">No photos</option>
                </select>

                <button type="button" :class="toggleClass(filters.has_pending)" @click="toggle('has_pending')">
                    Has pending
                </button>

                <button type="button" :class="toggleClass(filters.flagged)" @click="toggle('flagged')">
                    Flagged usernames
                </button>

                <select
                    :value="filters.joined || (customRange ? 'custom' : '')"
                    aria-label="Joined"
                    :class="controlClass"
                    @change="setJoined($event.target.value)"
                >
                    <option value="">Joined any time</option>
                    <option v-for="(label, period) in joinedPeriods" :key="period" :value="period">
                        Joined in the {{ label }}
                    </option>
                    <option value="custom">Joined between…</option>
                </select>

                <label v-if="customRange" class="flex items-center gap-2 text-xs text-white/60">
                    <input v-model="filters.joined_from" type="date" :class="controlClass" @change="apply()" />
                    to
                    <input v-model="filters.joined_to" type="date" :class="controlClass" @change="apply()" />
                </label>

                <button
                    v-if="hasFilters"
                    type="button"
                    class="text-sm text-emerald-400 hover:text-emerald-300 transition-colors"
                    @click="clearFilters"
                >
                    Clear filters
                </button>
            </div>

            <!-- What the list is filtered by -->
            <div v-if="chips.length > 0" class="flex flex-wrap items-center gap-2">
                <button
                    v-for="chip in chips"
                    :key="chip.key"
                    type="button"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs rounded-full bg-emerald-500/15 border border-emerald-400/40 text-emerald-200 hover:bg-emerald-500/25 transition-colors"
                    :aria-label="`Remove filter: ${chip.label}`"
                    @click="chip.remove"
                >
                    {{ chip.label }}
                    <span aria-hidden="true" class="text-emerald-200/60">×</span>
                </button>
            </div>

            <!-- Table: stays on screen while a new page loads -->
            <div
                v-if="adminStore.users.data.length > 0"
                class="overflow-x-auto rounded-xl border border-white/10 bg-white/5 transition-opacity"
                :class="{ 'opacity-50': adminStore.usersLoading }"
                :inert="adminStore.usersLoading || null"
            >
                <table class="w-full">
                    <thead class="text-xs text-white/60 uppercase tracking-wider border-b border-white/10">
                        <tr>
                            <th class="px-4 py-3 text-left">User</th>
                            <th
                                v-for="column in sortableColumns"
                                :key="column.key"
                                class="px-4 py-3"
                                :class="column.align"
                                :aria-sort="
                                    sortBy !== column.key ? 'none' : sortDir === 'desc' ? 'descending' : 'ascending'
                                "
                            >
                                <button
                                    type="button"
                                    class="uppercase tracking-wider hover:text-white focus:outline-none focus-visible:text-emerald-300"
                                    :class="{ 'text-white': sortBy === column.key }"
                                    @click="sortColumn(column.key)"
                                >
                                    {{ column.label }}
                                    <span :class="{ 'text-white/30': sortBy !== column.key }">
                                        {{ sortBy !== column.key ? '↕' : sortDir === 'desc' ? '↓' : '↑' }}
                                    </span>
                                </button>
                            </th>
                            <th class="px-4 py-3 text-center">Trust</th>
                            <th class="px-4 py-3 text-left">Roles</th>
                        </tr>
                    </thead>
                    <tbody>
                        <UserRow
                            v-for="user in adminStore.users.data"
                            :key="user.id"
                            :user="user"
                            @refresh="fetchPage(page)"
                        />
                    </tbody>
                </table>
            </div>

            <div v-else-if="adminStore.usersError" class="text-center py-12 text-white/60">
                The users could not be loaded.
                <button type="button" class="text-emerald-400 hover:text-emerald-300" @click="fetchPage(page)">
                    Try again
                </button>
            </div>

            <div v-else class="text-center py-12 text-white/40">
                {{ adminStore.usersLoading ? 'Loading users...' : 'No users found.' }}
                <button
                    v-if="!adminStore.usersLoading && hasFilters"
                    type="button"
                    class="text-emerald-400 hover:text-emerald-300"
                    @click="clearFilters"
                >
                    Clear filters
                </button>
            </div>

            <!-- Pagination -->
            <div v-if="adminStore.users.last_page > 1" class="flex items-center justify-between">
                <div class="text-sm text-white/60">Page {{ page }} of {{ adminStore.users.last_page }}</div>
                <div class="flex gap-2">
                    <button type="button" :disabled="page <= 1" :class="pageButtonClass" @click="fetchPage(page - 1)">
                        Previous
                    </button>
                    <button
                        type="button"
                        :disabled="page >= adminStore.users.last_page"
                        :class="pageButtonClass"
                        @click="fetchPage(page + 1)"
                    >
                        Next
                    </button>
                </div>
            </div>
        </div>

        <!-- Confirmation for row actions. A native dialog keeps focus inside it and closes on Escape. -->
        <dialog
            ref="dialogElement"
            aria-labelledby="confirm-title"
            class="w-full max-w-md rounded-xl border border-white/10 bg-slate-900 p-0 text-white shadow-xl backdrop:bg-black/60"
            @click.self="dialogElement.close()"
            @close="resolveDialog(dialogElement.returnValue === 'confirm')"
        >
            <form method="dialog" class="p-6">
                <h2 id="confirm-title" class="text-lg font-semibold">{{ dialog.title }}</h2>
                <p class="mt-2 text-sm text-white/70">{{ dialog.message }}</p>
                <div class="mt-6 flex justify-end gap-3">
                    <button value="cancel" :class="pageButtonClass">Cancel</button>
                    <button
                        value="confirm"
                        class="px-3 py-1.5 text-sm font-medium rounded-lg bg-emerald-500 text-white hover:bg-emerald-400"
                    >
                        {{ dialog.confirmLabel }}
                    </button>
                </div>
            </form>
        </dialog>
    </div>
</template>

<script setup>
import { ref, reactive, computed, provide, onMounted, onBeforeUnmount } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminUsersStore } from '@stores/adminUsers.js';
import UserRow from './components/UserRow.vue';

const adminStore = useAdminUsersStore();
const route = useRoute();
const router = useRouter();

const controlClass =
    'px-3 py-2 bg-white/5 border border-white/10 rounded-lg text-sm text-white placeholder-white/30 focus:outline-none focus:border-emerald-500/50 [&>option]:bg-slate-900';
const pageButtonClass =
    'px-3 py-1.5 text-sm bg-white/5 border border-white/10 rounded-lg hover:bg-white/10 disabled:opacity-40 disabled:cursor-not-allowed';
const toggleClass = (on) => [
    'px-3 py-2 border rounded-lg text-sm transition-colors',
    on
        ? 'bg-emerald-500/20 border-emerald-400/60 text-emerald-300'
        : 'bg-white/5 border-white/10 text-white/60 hover:text-white',
];

const sortableColumns = [
    { key: 'created_at', label: 'Joined', align: 'text-left' },
    { key: 'photos_count', label: 'Photos', align: 'text-right' },
    { key: 'xp', label: 'XP', align: 'text-right' },
    { key: 'pending_photos_count', label: 'Pending', align: 'text-center' },
];

const emptyFilters = () => ({
    role: '',
    trust_filter: '',
    verified: '',
    has_photos: '',
    has_pending: '',
    flagged: '',
    joined: '',
    joined_from: '',
    joined_to: '',
});

// Mirrors ListUsersRequest::JOINED_PERIODS
const joinedPeriods = {
    '24h': 'last 24 hours',
    '7d': 'last 7 days',
    '30d': 'last 30 days',
    '90d': 'last 90 days',
    '1y': 'last year',
};

const filterKeys = Object.keys(emptyFilters());
const pick = (source) => Object.fromEntries(filterKeys.filter((key) => source[key]).map((key) => [key, source[key]]));

// A hand-edited URL can repeat a parameter (an array) or spell a yes/no as 1 or 0.
const fromUrl = (key) => {
    const value = typeof route.query[key] === 'string' ? route.query[key] : '';

    return { 1: 'true', 0: 'false' }[value] ?? value;
};

// Filters, sort and page live in the URL. The search text does not: it can hold an email address.
const search = ref('');
const filters = reactive(Object.fromEntries(filterKeys.map((key) => [key, fromUrl(key)])));
const sortBy = ref(fromUrl('sort_by') || 'created_at');
const sortDir = ref(fromUrl('sort_dir') || 'desc');
const page = ref(Number(fromUrl('page')) || 1);

const customRange = ref(filters.joined_from !== '' || filters.joined_to !== '');

if (!['trusted', 'untrusted'].includes(filters.trust_filter)) {
    filters.trust_filter = '';
}

// The two on/off filters only ever mean "on".
for (const key of ['flagged', 'has_pending']) {
    if (filters[key] !== 'true') {
        filters[key] = '';
    }
}

const activeFilters = computed(() => pick(filters));
const hasFilters = computed(() => Object.keys(activeFilters.value).length > 0 || search.value !== '');

const rangeLabel = computed(() => {
    const { from, to, total } = adminStore.users;

    return total ? `Showing ${from}–${to} of ${total.toLocaleString()}` : '';
});

const fetchPage = async (number = 1) => {
    debouncedFetch.cancel();
    page.value = number;

    const query = { ...activeFilters.value, sort_by: sortBy.value, sort_dir: sortDir.value, page: number };

    router.replace({ query });
    await adminStore.fetchUsers({ ...query, per_page: 25, search: search.value || undefined });

    // The last row on a page can disappear after an action: fall back to the last page that exists.
    if (page.value === number && adminStore.users.current_page > adminStore.users.last_page) {
        fetchPage(adminStore.users.last_page);
    }
};

const apply = () => fetchPage(1);

const debouncedFetch = _.debounce(apply, 300);

const toggle = (key) => {
    filters[key] = filters[key] ? '' : 'true';
    apply();
};

const setOnly = (changes) => {
    Object.assign(filters, emptyFilters(), changes);
    search.value = '';
    customRange.value = false;
    apply();
};

// A rolling period and a custom date range are alternatives: choosing one clears the other.
const setJoined = (value) => {
    customRange.value = value === 'custom';
    Object.assign(filters, { joined: customRange.value ? '' : value, joined_from: '', joined_to: '' });
    apply();
};

const clearFilters = () => setOnly({});

const sortColumn = (column) => {
    sortDir.value = sortBy.value === column && sortDir.value === 'desc' ? 'asc' : 'desc';
    sortBy.value = column;
    apply();
};

const chipLabels = {
    role: (value) => (value === 'none' ? 'No role' : `Role: ${value.replace('_', ' ')}`),
    trust_filter: (value) => (value === 'trusted' ? 'Trusted' : 'Untrusted'),
    verified: (value) => (value === 'true' ? 'Account verified' : 'Not verified'),
    has_photos: (value) => (value === 'true' ? 'Has photos' : 'No photos'),
    has_pending: () => 'Has pending photos',
    flagged: () => 'Flagged username',
    joined: (value) => `Joined in the ${joinedPeriods[value] ?? value}`,
    joined_from: (value) => `Joined from ${value}`,
    joined_to: (value) => `Joined to ${value}`,
};

const chips = computed(() => {
    const list = Object.entries(activeFilters.value).map(([key, value]) => ({
        key,
        label: chipLabels[key](value),
        remove: () => {
            filters[key] = '';
            apply();
        },
    }));

    if (search.value) {
        list.push({
            key: 'search',
            label: `Search: ${search.value}`,
            remove: () => {
                search.value = '';
                apply();
            },
        });
    }

    return list;
});

// One confirmation dialog for the page; rows ask through it and wait for the answer.
// Cancel comes first, so it has the focus when the dialog opens.
const dialogElement = ref(null);
const dialog = ref({});
let resolveDialog = () => {};

provide('confirm', (options) => {
    dialog.value = options;
    dialogElement.value.returnValue = '';
    dialogElement.value.showModal();

    return new Promise((resolve) => (resolveDialog = resolve));
});

const cards = computed(() => {
    const stats = adminStore.stats;

    return [
        {
            label: 'Users',
            value: stats.total_users,
            hint: `${stats.users_today} today`,
            color: 'text-white',
            active: !hasFilters.value,
            apply: clearFilters,
        },
        {
            label: 'New, 30 days',
            value: stats.users_last_30_days,
            hint: `${stats.users_last_7_days} in the last 7`,
            color: 'text-emerald-400',
            active: filters.joined === '30d',
            apply: () => setOnly({ joined: '30d' }),
        },
        {
            label: 'Not verified',
            value: stats.unverified_users,
            hint: 'account not verified',
            color: 'text-white',
            active: filters.verified === 'false',
            apply: () => setOnly({ verified: 'false' }),
        },
        {
            label: 'Flagged names',
            value: stats.flagged_usernames,
            hint: 'need review',
            color: stats.flagged_usernames > 0 ? 'text-amber-400' : 'text-white/40',
            active: filters.flagged === 'true',
            apply: () => setOnly({ flagged: 'true' }),
        },
        {
            label: 'With pending photos',
            value: stats.users_with_pending,
            hint: `${stats.queue_total.toLocaleString()} photos in the queue`,
            color: stats.users_with_pending > 0 ? 'text-amber-400' : 'text-white/40',
            active: filters.has_pending === 'true',
            apply: () => setOnly({ has_pending: 'true' }),
        },
    ];
});

onBeforeUnmount(() => debouncedFetch.cancel());

onMounted(() => {
    adminStore.fetchStats();
    fetchPage(page.value);
});
</script>
