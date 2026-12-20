import { useUserStore } from '@/stores/user';

export default function admin({ next }) {
    const userStore = useUserStore();

    if (!userStore.auth || !userStore.hasRole('admin', 'superadmin')) {
        return next({ path: '/', replace: true });
    }

    // The response interceptor prompts for 2FA when a protected API request requires it.
    return next();
}
