<template>
    <div class="p-6">
        <p v-if="mode === 'setup'" class="text-white/60 text-sm text-center">
            Two-factor authentication has not been set up for this account yet. Please ask the site operator to enrol
            you.
        </p>

        <form v-else class="space-y-4 text-center" @submit.prevent="submit">
            <p class="text-white/60 text-sm">Enter the 6-digit code from your authenticator app.</p>

            <p v-if="error" class="text-red-400 text-sm">{{ error }}</p>

            <input
                ref="input"
                v-model="code"
                class="w-full bg-white/5 border border-white/20 rounded-lg px-4 py-2.5 text-white text-center tracking-widest placeholder-white/30 focus:outline-none focus:border-emerald-500/50 focus:ring-1 focus:ring-emerald-500/50"
                placeholder="123456"
                inputmode="numeric"
                autocomplete="one-time-code"
                type="text"
                required
                @input="error = ''"
            />

            <button
                class="w-full px-6 py-2.5 rounded-lg text-white font-medium transition-colors"
                :class="
                    processing ? 'bg-white/10 text-white/30 cursor-not-allowed' : 'bg-emerald-500 hover:bg-emerald-400'
                "
                :disabled="processing"
            >
                Verify
            </button>
        </form>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useToast } from 'vue-toastification';
import { useModalStore } from '@/stores/modal';
import { useAdminQueueStore } from '@/stores/adminQueue';
import { useRoute } from 'vue-router';

const route = useRoute();
const modalStore = useModalStore();
const toast = useToast();

// 'required' reloads the page data, 'verify' only confirms the factor works
const mode = computed(() => modalStore.action);

const input = ref(null);
const code = ref('');
const error = ref('');
const processing = ref(false);

const submit = async () => {
    processing.value = true;
    error.value = '';

    const submittedMode = mode.value;

    try {
        await axios.post('/api/admin/two-factor/challenge', { code: code.value });

        modalStore.hideModal();

        if (submittedMode === 'required') {
            if (route.name === 'AdminQueue') {
                await useAdminQueueStore().resumeQueue();
            } else {
                window.location.reload();
            }
        } else {
            toast.success('Authenticator verified.');
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Something went wrong. Please try again.';
        code.value = '';
    } finally {
        processing.value = false;
    }
};

onMounted(() => input.value?.focus());
</script>
