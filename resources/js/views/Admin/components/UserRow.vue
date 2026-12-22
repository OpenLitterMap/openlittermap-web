<template>
    <tr class="border-b border-white/10 last:border-b-0 hover:bg-white/5 transition-colors">
        <td class="px-4 py-3">
            <div class="flex items-center gap-2">
                <template v-if="editingUsername">
                    <input
                        ref="usernameInput"
                        v-model="newUsername"
                        class="px-2 py-0.5 bg-white/5 border border-white/20 rounded text-sm text-white focus:outline-none focus:border-emerald-500/50"
                        @keyup.enter="saveUsername"
                        @keyup.escape="cancelEditUsername"
                    />
                    <button
                        type="button"
                        :disabled="busy"
                        class="text-xs text-emerald-400 hover:text-emerald-300 disabled:opacity-40"
                        @click="saveUsername"
                    >
                        Save
                    </button>
                    <button type="button" class="text-xs text-white/40 hover:text-white/70" @click="cancelEditUsername">
                        Cancel
                    </button>
                </template>
                <template v-else>
                    <span class="font-medium text-white">{{ user.username }}</span>
                    <span
                        v-if="user.username_flagged"
                        class="px-1.5 py-0.5 text-[10px] font-semibold rounded bg-amber-500/20 text-amber-400 border border-amber-500/40"
                    >
                        FLAGGED
                    </span>
                    <template v-if="isSuperadmin">
                        <button
                            v-if="user.username_flagged"
                            type="button"
                            :disabled="busy"
                            class="text-xs text-emerald-400 hover:text-emerald-300 disabled:opacity-40 whitespace-nowrap"
                            title="Accept this username as it is"
                            @click="markReviewed"
                        >
                            Mark reviewed
                        </button>
                        <button
                            type="button"
                            class="text-xs text-white/40 hover:text-white/70 transition-colors"
                            title="Edit username"
                            @click="startEditUsername"
                        >
                            Edit
                        </button>
                    </template>
                </template>
            </div>
            <div class="text-xs text-white/40">
                #{{ user.id }}<span v-if="user.name"> · {{ user.name }}</span>
            </div>
            <div class="text-xs text-white/60 break-all">{{ user.email }}</div>
        </td>
        <td class="px-4 py-3 text-sm text-white/60 whitespace-nowrap" :title="user.created_at">{{ joined }}</td>
        <td class="px-4 py-3 text-sm text-right text-white/70">{{ (user.photos_count ?? 0).toLocaleString() }}</td>
        <td class="px-4 py-3 text-sm text-right text-yellow-400 font-mono">{{ (user.xp ?? 0).toLocaleString() }}</td>
        <td class="px-4 py-3 text-sm text-center">
            <div class="flex items-center justify-center gap-2">
                <button
                    v-if="user.pending_photos > 0"
                    type="button"
                    class="text-amber-400 font-semibold underline decoration-amber-400/40 underline-offset-2 hover:decoration-amber-400"
                    :title="`Review ${user.username}'s pending photos in the queue`"
                    @click="openInQueue"
                >
                    {{ user.pending_photos }}
                </button>
                <span v-else class="text-white/30">0</span>

                <button
                    v-if="isSuperadmin && user.pending_photos > 0"
                    type="button"
                    :disabled="busy"
                    class="px-2 py-0.5 text-xs bg-emerald-500 text-white rounded hover:bg-emerald-400 disabled:opacity-40 transition-colors whitespace-nowrap"
                    @click="handleApproveAll"
                >
                    {{ approveLabel }}
                </button>
            </div>
        </td>
        <td class="px-4 py-3 text-center">
            <button
                type="button"
                :disabled="busy || !isSuperadmin"
                :class="[
                    user.is_trusted
                        ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/40'
                        : 'bg-white/5 text-white/60 border-white/10',
                    isSuperadmin ? 'hover:bg-white/10' : 'cursor-default',
                    { 'opacity-40': busy },
                ]"
                class="inline-flex items-center px-2 py-0.5 text-xs font-medium rounded-full border transition-colors"
                @click="handleTrustToggle"
            >
                {{ user.is_trusted ? 'Trusted' : 'Untrusted' }}
            </button>
        </td>
        <td class="px-4 py-3 text-sm">
            <div class="flex items-center gap-2">
                <span class="text-white/40">{{ user.roles.join(', ') || 'user' }}</span>
                <button
                    v-if="isSuperadmin"
                    type="button"
                    :disabled="busy"
                    :class="
                        isSchoolManager
                            ? 'bg-purple-500/20 text-purple-300 border-purple-500/40'
                            : 'bg-white/5 text-white/40 border-white/10 hover:text-white'
                    "
                    class="px-2 py-0.5 text-[10px] font-medium rounded border cursor-pointer disabled:opacity-40 transition-colors whitespace-nowrap"
                    :title="isSchoolManager ? 'Remove school manager role' : 'Grant school manager role'"
                    @click="handleToggleSchoolManager"
                >
                    {{ isSchoolManager ? 'School Manager' : '+ School' }}
                </button>
                <button
                    v-if="isSuperadmin && !isAdminUser"
                    type="button"
                    :disabled="busy"
                    class="px-2 py-0.5 text-[10px] font-medium rounded border bg-white/5 text-amber-400 border-amber-500/40 hover:bg-amber-500/20 cursor-pointer disabled:opacity-40 transition-colors whitespace-nowrap"
                    title="Login as this user"
                    @click="handleImpersonate"
                >
                    Login As
                </button>
            </div>
        </td>
    </tr>
</template>

<script setup>
import { ref, computed, inject, nextTick } from 'vue';
import { useRouter } from 'vue-router';
import { useAdminUsersStore } from '@stores/adminUsers.js';
import { useUserStore } from '@stores/user/index.js';

// Mirrors AdminUsersController::APPROVE_ALL_LIMIT
const APPROVE_ALL_LIMIT = 500;

const props = defineProps({
    user: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['refresh']);

const adminStore = useAdminUsersStore();
const userStore = useUserStore();
const router = useRouter();
const confirm = inject('confirm');

// Busy state belongs to this row, so acting on one user does not disable the others.
const busy = ref(false);

const editingUsername = ref(false);
const newUsername = ref('');
const usernameInput = ref(null);

const isSuperadmin = computed(() => userStore.hasRole('superadmin'));
const isSchoolManager = computed(() => props.user.roles.includes('school_manager'));
const isAdminUser = computed(() => props.user.roles.some((r) => ['admin', 'superadmin'].includes(r)));

const joined = computed(() =>
    new Date(`${props.user.created_at}T00:00:00`).toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    })
);

const openInQueue = () => {
    router.push({ path: '/admin/queue', query: { user_id: props.user.id } });
};

const approveLabel = computed(() =>
    props.user.pending_photos > APPROVE_ALL_LIMIT ? `Approve up to ${APPROVE_ALL_LIMIT}` : 'Approve photos only'
);

/**
 * Run a store action for this row, then reload the page of users.
 * It reloads after a failure too, so a refused action shows what changed underneath it.
 */
const run = async (action) => {
    busy.value = true;

    try {
        return await action();
    } finally {
        emit('refresh');
        busy.value = false;
    }
};

const startEditUsername = async () => {
    newUsername.value = props.user.username;
    editingUsername.value = true;
    await nextTick();
    usernameInput.value?.focus();
};

const cancelEditUsername = () => {
    editingUsername.value = false;
    newUsername.value = '';
};

const saveUsername = async () => {
    if (busy.value) {
        return;
    }

    if (!newUsername.value || newUsername.value === props.user.username) {
        cancelEditUsername();
        return;
    }

    if (await run(() => adminStore.updateUsername(props.user.id, newUsername.value))) {
        editingUsername.value = false;
    }
};

const markReviewed = () => run(() => adminStore.markUsernameReviewed(props.user.id));

const handleTrustToggle = async () => {
    const trusted = !props.user.is_trusted;

    const confirmed = await confirm({
        title: `${trusted ? 'Trust' : 'Untrust'} ${props.user.username}?`,
        message: trusted
            ? 'Their future uploads will be approved automatically. Photos already in the queue are not approved.'
            : 'Their future uploads will need admin review.',
        confirmLabel: trusted ? 'Trust user' : 'Untrust user',
    });

    if (confirmed) {
        run(() => adminStore.toggleTrust(props.user.id, trusted));
    }
};

const handleToggleSchoolManager = async () => {
    const enabling = !isSchoolManager.value;

    const confirmed = await confirm({
        title: `${enabling ? 'Grant school manager role to' : 'Remove school manager role from'} ${props.user.username}?`,
        message: enabling
            ? 'They will be able to create a school team, and they will be sent an invitation email.'
            : 'They will no longer be able to create school teams.',
        confirmLabel: enabling ? 'Grant role' : 'Remove role',
    });

    if (confirmed) {
        run(() => adminStore.toggleSchoolManager(props.user.id, enabling));
    }
};

const handleImpersonate = async () => {
    const confirmed = await confirm({
        title: `Log in as ${props.user.username}?`,
        message: 'You will leave the admin area and be taken to the homepage as this user.',
        confirmLabel: 'Log in as user',
    });

    if (!confirmed) {
        return;
    }

    busy.value = true;
    await adminStore.impersonateUser(props.user.id);
    busy.value = false;
};

const handleApproveAll = async () => {
    const confirmed = await confirm({
        title: `Approve ${props.user.username}'s pending photos?`,
        message:
            `The pending count was ${props.user.pending_photos} when this page loaded. ` +
            `This approves up to ${APPROVE_ALL_LIMIT} pending photos. ` +
            'Trust stays unchanged and no email is sent. You cannot undo this here.',
        confirmLabel: approveLabel.value,
    });

    if (confirmed) {
        run(() => adminStore.approveAllForUser(props.user.id));
    }
};
</script>
