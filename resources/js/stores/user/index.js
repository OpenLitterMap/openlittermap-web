import { defineStore } from 'pinia';
import { requests } from './requests.js';

// Each reset creates a new version, even if the same account signs back in.
let nextSession = 0;

export const useUserStore = defineStore('user', {
    state: () => ({
        sessionVersion: ++nextSession,
        auth: false,
        countries: {},
        emailConfirmed: false,
        errorLogin: '',
        errors: {},
        geojson: {
            features: [],
        },
        helper: false,
        position: 0,
        photoPercent: 0,
        requiredXp: 0,
        tagPercent: 0,
        totalPhotos: 0,
        totalTags: 0,
        totalUsers: 0,
        unsubscribed: false,
        user: {},
    }),

    persist: { omit: ['sessionVersion'] },

    getters: {
        onboardingCompleted: (state) => !!state.user?.onboarding_completed_at,
        hasRole:
            (state) =>
            (...names) =>
                (state.user?.roles || []).some((role) => names.includes(role.name)),
    },

    actions: {
        clearErrorLogin() {
            this.errorLogin = '';
        },

        clearError(key) {
            if (this.errors?.[key]) {
                const next = { ...this.errors };
                delete next[key];
                this.errors = next;
            }
        },

        clearErrors() {
            this.errors = {};
        },

        beginSession() {
            this.sessionVersion = ++nextSession;
            return this.sessionVersion;
        },

        initUser(user) {
            // Replace the entire identity and persist it together, even immediately after a reset.
            this.$patch((state) => {
                state.sessionVersion = ++nextSession;
                state.user = user;
                state.auth = true;
            });
        },

        ...requests,
    },
});
