import { useUserStore } from '@/stores/user';
import { useModalStore } from '@/stores/modal';
import auth from './auth';

export default function admin({ to, from, next }) {
    const userStore = useUserStore();

    if (!userStore.auth) {
        return auth({ to, next });
    }

    if (!userStore.hasRole('admin', 'superadmin')) {
        return next({ path: '/' });
    }

    // A filter change only rewrites the query string of the same page.
    if (to.path === from.path) {
        return next();
    }

    axios
        .get('/api/admin/two-factor/status')
        .then(({ data }) => {
            // While enforcement is off, let enrolled admins test their factor. Once on, the 403 interceptor prompts.
            if (!data.required && data.enrolled && !data.confirmed) {
                useModalStore().showModal({ type: 'TwoFactor', title: 'Two-factor verification', action: 'verify' });
            }
        })
        .catch(() => {});

    return next();
}
