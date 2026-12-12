<template>
    <div class="min-h-screen bg-gradient-to-br from-slate-900 via-blue-900 to-emerald-900 text-white">
        <div class="max-w-7xl mx-auto px-6 py-6 space-y-6">
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-semibold">User Management</h1>
                <div class="text-sm text-white/60">{{ rangeLabel }}</div>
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

                <label class="flex items-center gap-2 text-xs text-white/60">
                    Joined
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

            <!-- Table: stays on screen while a new page loads -->
            <div
                v-if="adminStore.users.data.length > 0"
                class="overflow-x-auto rounded-xl border border-white/10 bg-white/5 transition-opacity"
                :class="{ 'opacity-50 pointer-events-none': adminStore.usersLoading }"
            >
                <table class="w-full">
                    <thead class="text-xs text-white/60 uppercase tracking-wider border-b border-white/10">
                        <tr>
                            <th class="px-4 py-3 text-left">User</th>
                            <th class="px-4 py-3 text-left">Email</th>
                            <th
                                v-for="column in sortableColumns"
                                :key="column.key"
                                class="px-4 py-3 cursor-pointer hover:text-white"
                                :class="column.align"
                                @click="sortColumn(column.key)"
                            >
                                {{ column.label }}
                                <span v-if="sortBy === column.key">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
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
            </div>

            <!-- Pagination -->
            <div v-if="adminStore.users.last_page > 1" class="flex items-center justify-between">
                <div class="text-sm text-white/60">
                    Page {{ adminStore.users.current_page }} of {{ adminStore.users.last_page }}
                </div>
                <div class="flex gap-2">
                    <button
                        type="button"
                        :disabled="adminStore.users.current_page <= 1"
                        :class="pageButtonClass"
                        @click="fetchPage(adminStore.users.current_page - 1)"
                    >
                        Previous
                    </button>
                    <button
                        type="button"
                        :disabled="adminStore.users.current_page >= adminStore.users.last_page"
                        :class="pageButtonClass"
                        @click="fetchPage(adminStore.users.current_page + 1)"
                    >
                        Next
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminStore } from '@stores/admin.js';
import UserRow from './components/UserRow.vue';

const adminStore = useAdminStore();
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
    joined_from: '',
    joined_to: '',
});

const filterKeys = Object.keys(emptyFilters());
const pick = (source) => Object.fromEntries(filterKeys.filter((key) => source[key]).map((key) => [key, source[key]]));

// Filters, sort and page live in the URL. The search text does not: it can hold an email address.
const search = ref('');
const filters = reactive({ ...emptyFilters(), ...pick(route.query) });
const sortBy = ref(route.query.sort_by || 'created_at');
const sortDir = ref(route.query.sort_dir || 'desc');
const page = ref(Number(route.query.page) || 1);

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
    apply();
};

const clearFilters = () => setOnly({});

const sortColumn = (column) => {
    sortDir.value = sortBy.value === column && sortDir.value === 'desc' ? 'asc' : 'desc';
    sortBy.value = column;
    apply();
};

const daysAgo = (days) => new Date(Date.now() - days * 86400000).toISOString().slice(0, 10);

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
            active: filters.joined_from === daysAgo(30) && filters.joined_to === '',
            apply: () => setOnly({ joined_from: daysAgo(30) }),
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
