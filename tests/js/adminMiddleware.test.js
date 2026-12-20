import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import admin from '@/router/middleware/admin';
import { useModalStore } from '@/stores/modal';
import { useUserStore } from '@/stores/user';

vi.mock('@/router/index.js', () => ({ default: {} }));

beforeEach(() => setActivePinia(createPinia()));
afterEach(() => vi.unstubAllGlobals());

it.each(['admin', 'superadmin'])('does not prompt an enrolled %s when enforcement is off', async (name) => {
    useUserStore().initUser({ roles: [{ name }] });
    const get = vi.fn().mockResolvedValue({ data: { required: false, enrolled: true, confirmed: false } });
    vi.stubGlobal('axios', { get });
    const next = vi.fn();

    await admin({ from: { path: '/' }, to: { path: '/admin/users' }, next });

    expect(next).toHaveBeenCalledWith();
    expect(useModalStore().show).toBe(false);
    expect(get).not.toHaveBeenCalled();
});

it.each([null, 'helper'])('redirects visitors without an admin role (%s) home', (name) => {
    if (name) useUserStore().initUser({ roles: [{ name }] });
    const next = vi.fn();

    admin({ next });

    expect(next).toHaveBeenCalledWith({ path: '/', replace: true });
});
