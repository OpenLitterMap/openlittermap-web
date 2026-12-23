import { useUserStore } from '@/stores/user';

export default function admin({ next, to }) {
    const userStore = useUserStore();

    if (
        !userStore.auth ||
        !userStore.hasRole('admin', 'superadmin') ||
        (to?.meta?.superadmin && !userStore.hasRole('superadmin'))
    ) {
        return next({ path: '/', replace: true });
    }

    // The response interceptor prompts for 2FA when a protected API request requires it.
    return next();
}
