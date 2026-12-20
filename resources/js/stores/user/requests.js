import { useModalStore } from '../modal/index.js';
import router from '../../router/index.js';

export const requests = {
    async CHECK_AUTH() {
        const version = this.sessionVersion;
        try {
            const { data } = await axios.get('/check-auth');
            if (version !== this.sessionVersion) return;
            if (!data.success) return this.$reset();
            this.auth = true;
            await this.REFRESH_USER();
        } catch {
            if (version === this.sessionVersion) this.$reset();
        }
    },

    // /**
    //  * When we log in, we need to dispatch a request to get the current user
    //  *
    //  * Also checks for auth on app load.
    //  */
    // async GET_CURRENT_USER() {
    //     await axios
    //         .get('/api/current-user')
    //         .then((response) => {
    //             console.log('get_current_user', response);
    //         })
    //         .catch((error) => {
    //             console.log('error.get_current_user', error);
    //         });
    // },

    /**
     * Log in via email or username
     */
    async LOGIN(payload) {
        const version = this.beginSession();
        try {
            const response = await axios.post('/api/auth/login', {
                identifier: payload.identifier,
                password: payload.password,
            });

            if (version !== this.sessionVersion) return;
            // Login regenerates the session, invalidating the old CSRF token.
            // Refresh the XSRF-TOKEN cookie so subsequent requests use the new token.
            await axios.get('/sanctum/csrf-cookie');
            if (version !== this.sessionVersion) return;

            const modalStore = useModalStore();
            modalStore.hideModal();

            this.initUser({
                ...response.data.user,
                xp: response.data.stats?.xp,
                next_level: response.data.level,
            });

            // New users go to onboarding; returning users go to intended route
            if (!this.onboardingCompleted) {
                router.push('/onboarding');
            } else {
                const intended = sessionStorage.getItem('intended_route');
                sessionStorage.removeItem('intended_route');
                router.push(intended || '/upload');
            }
        } catch (error) {
            if (version !== this.sessionVersion) return;
            if (error?.response?.status === 422) {
                this.errorLogin =
                    error.response.data.errors?.identifier?.[0] || error.response.data.message || 'Invalid credentials';
            } else if (error?.response?.status === 429) {
                this.errorLogin = 'Too many requests. Please try again later.';
            } else {
                this.errorLogin = 'Something went wrong. Please try again.';
            }
        }
    },

    /**
     * Log out and invalidate session
     */
    async LOGOUT_REQUEST() {
        try {
            await axios.post('/api/auth/logout');
        } catch (error) {
            if (error.response?.status !== 401) throw error;
        }
        this.endSession();
    },

    endSession() {
        this.$reset();
        window.dispatchEvent(new Event('olm:logout'));
        window.location.replace('/');
    },

    changeIdentity(destination) {
        this.$reset();
        window.dispatchEvent(new Event('olm:identity-changed'));
        window.location.replace(destination);
    },

    /**
     * Refresh user data (XP, level, position)
     */
    async REFRESH_USER() {
        if (!this.auth) return;
        const version = this.sessionVersion;
        try {
            const { data } = await axios.get('/api/user/profile/refresh');
            if (version !== this.sessionVersion || !this.auth || data.user?.id !== this.user?.id) return;
            this.user = {
                ...this.user,
                ...data.user,
                xp: data.stats.xp,
                next_level: data.level,
            };
        } catch (error) {
            // Silent — non-critical refresh
        }
    },

    /**
     * Register a new account via the API
     */
    async REGISTER(payload) {
        const version = this.beginSession();
        this.errors = {};

        try {
            const { data } = await axios.post('/api/auth/register', payload);

            if (version !== this.sessionVersion) return false;
            this.initUser(data.user ?? { id: data.user_id, email: data.email });

            return data;
        } catch (error) {
            if (version !== this.sessionVersion) return false;
            this.errors = error?.response?.data?.errors ?? {
                general: ['Something went wrong. Please try again.'],
            };
            return false;
        }
    },
};
