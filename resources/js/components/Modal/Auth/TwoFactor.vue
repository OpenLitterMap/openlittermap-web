<template>
    <div class="p-6">
        <p v-if="mode === 'setup'" class="text-white/60 text-sm text-center">
            Two-factor authentication has not been set up for this account yet. Please ask the site operator to enrol
            you.
        </p>

        <form v-else class="space-y-4 text-center" @submit.prevent="submit">
            <p class="text-white/60 text-sm">
                {{
                    useRecovery
                        ? 'Enter one of your recovery codes.'
                        : 'Enter the 6-digit code from your authenticator app.'
                }}
            </p>

            <p v-if="error" class="text-red-400 text-sm">{{ error }}</p>

            <input
                ref="input"
                v-model="code"
                class="w-full bg-white/5 border border-white/20 rounded-lg px-4 py-2.5 text-white text-center tracking-widest placeholder-white/30 focus:outline-none focus:border-emerald-500/50 focus:ring-1 focus:ring-emerald-500/50"
                :placeholder="useRecovery ? 'Recovery code' : '123456'"
                :inputmode="useRecovery ? 'text' : 'numeric'"
                :autocomplete="useRecovery ? 'off' : 'one-time-code'"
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

            <button
                v-if="mode !== 'fresh'"
                type="button"
                class="text-xs text-white/40 hover:text-white/70 transition-colors"
                @click="toggleRecovery"
            >
                {{ useRecovery ? 'Use authenticator code instead' : 'Use a recovery code instead' }}
            </button>
        </form>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useToast } from 'vue-toastification';
import { useModalStore } from '@/stores/modal';

const modalStore = useModalStore();
const toast = useToast();

// 'required' reloads the page data, 'fresh' asks the admin to repeat the action, 'verify' only confirms the factor works
const mode = computed(() => modalStore.action);

const input = ref(null);
const code = ref('');
const error = ref('');
const processing = ref(false);
const useRecovery = ref(false);

const toggleRecovery = () => {
    useRecovery.value = !useRecovery.value;
    code.value = '';
    error.value = '';
    input.value?.focus();
};

const submit = async () => {
    processing.value = true;
    error.value = '';

    // A recovery code can never satisfy a fresh-code prompt, so never spend one on it.
    const submittedMode = mode.value;
    const field = useRecovery.value && submittedMode !== 'fresh' ? 'recovery_code' : 'code';

    try {
        await axios.post('/api/admin/two-factor/challenge', { [field]: code.value });

        modalStore.hideModal();

        if (submittedMode === 'required') {
            window.location.reload();
        } else if (submittedMode === 'fresh') {
            toast.success('Verified. Please repeat the action.');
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
