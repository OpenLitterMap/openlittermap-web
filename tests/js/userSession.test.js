// @vitest-environment jsdom
import { createApp, nextTick } from 'vue';
import { createPinia } from 'pinia';
import persist from 'pinia-plugin-persistedstate';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useUserStore } from '@/stores/user';
import router from '@/router/index.js';

vi.mock('@/router/index.js', () => ({ default: { push: vi.fn() } }));

let store;
const admin = { id: 1, email: 'admin@example.test', roles: [{ name: 'superadmin' }] };
const member = { id: 2, email: 'member@example.test', roles: [] };
const profile = (user) => ({ data: { user, stats: { xp: 123 }, level: 2 } });
const persisted = () => JSON.parse(localStorage.getItem('user'));

beforeEach(() => {
    const pinia = createPinia().use(persist);
    createApp({}).use(pinia);
    store = useUserStore(pinia);
    store.initUser(admin);
    vi.stubGlobal('axios', { get: vi.fn(), post: vi.fn() });
});

afterEach(() => {
    store.$dispose();
    localStorage.clear();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

it('ignores a delayed profile response after logout, including in persisted state', async () => {
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const refresh = store.REFRESH_USER();
    await nextTick();
    expect(persisted().user.email).toBe(admin.email);
    store.$reset();
    pending.resolve(profile(admin));
    await refresh;
    await nextTick();
    expect(store.user).toEqual({});
    expect(persisted().user).toEqual({});
    expect(persisted().auth).toBe(false);
});

it('does not reauthenticate from a delayed check after logout', async () => {
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const check = store.CHECK_AUTH();
    store.$reset();
    pending.resolve({ data: { success: true } });
    await check;
    expect(store.auth).toBe(false);
    expect(axios.get).toHaveBeenCalledTimes(1);
});

it('drops an old refresh even if the same account has signed back in', async () => {
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise);
    const refresh = store.REFRESH_USER();
    store.$reset();
    store.initUser({ ...admin, email: 'updated@example.test' });
    pending.resolve(profile(admin));
    await refresh;
    await nextTick();
    expect(persisted().user.email).toBe('updated@example.test');
    expect(persisted()).not.toHaveProperty('sessionVersion');
});

it('keeps a successful login when an older guest check finishes last', async () => {
    store.$reset();
    const pending = Promise.withResolvers();
    axios.get.mockReturnValueOnce(pending.promise).mockResolvedValueOnce({});
    axios.post.mockResolvedValueOnce(profile(member));
    const check = store.CHECK_AUTH();
    await store.LOGIN({});
    pending.resolve({ data: { success: false } });
    await check;
    expect(store.auth).toBe(true);
    expect(store.user.id).toBe(member.id);
    expect(router.push).toHaveBeenCalledWith('/onboarding');
});

it('ignores profile and failed authentication responses from the previous identity', async () => {
    const first = Promise.withResolvers();
    const second = Promise.withResolvers();
    axios.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const check = store.CHECK_AUTH();
    const refresh = store.REFRESH_USER();
    store.initUser(member);
    first.reject(new Error('offline'));
    second.resolve(profile(admin));
    await Promise.all([check, refresh]);
    await nextTick();
    expect(store.auth).toBe(true);
    expect(persisted().user).toEqual(member);
});

it('rejects a mismatched profile and still applies a refresh for the active identity', async () => {
    axios.get.mockResolvedValueOnce(profile(member)).mockResolvedValueOnce(profile(admin));
    await store.REFRESH_USER();
    expect(store.user).toEqual(admin);
    await store.REFRESH_USER();
    expect(store.user.xp).toBe(123);
});

it.each(['LOGIN', 'REGISTER'])('ignores a late %s after the session is cleared', async (action) => {
    const pending = Promise.withResolvers();
    axios.post.mockReturnValueOnce(pending.promise);
    const attempt = store[action]({});
    store.$reset();
    pending.resolve(profile(admin));
    await attempt;
    expect(store.auth).toBe(false);
    expect(axios.get).not.toHaveBeenCalled();
    expect(router.push).not.toHaveBeenCalled();
});

it('does not finish login if the session changed while refreshing the CSRF cookie', async () => {
    const pending = Promise.withResolvers();
    axios.post.mockResolvedValueOnce(profile(admin));
    axios.get.mockReturnValueOnce(pending.promise);
    const login = store.LOGIN({});
    await Promise.resolve();
    expect(axios.get).toHaveBeenCalledWith('/sanctum/csrf-cookie');
    store.$reset();
    pending.resolve({});
    await login;
    expect(store.auth).toBe(false);
    expect(router.push).not.toHaveBeenCalled();
});
