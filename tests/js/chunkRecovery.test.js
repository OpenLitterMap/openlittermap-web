// @vitest-environment jsdom
import { expect, it, vi } from 'vitest';
import { installChunkRecovery } from '@/router/chunkRecovery';

function setup() {
    const location = { href: 'https://example.test/global', origin: 'https://example.test', replace: vi.fn() };
    const router = { onError: vi.fn(), afterEach: vi.fn(), resolve: (href) => ({ href }) };
    const browser = { location, sessionStorage, navigator: { onLine: true } };
    installChunkRecovery(router, browser);
    const fail = (message, fullPath = '/upload?team=5#step') =>
        router.onError.mock.calls[0][0](new Error(message), { fullPath });
    return { fail, browser, replace: location.replace, finish: router.afterEach.mock.calls[0][0] };
}

it('retries the intended route once across reloads and rearms only after successful navigation', () => {
    const first = setup();
    first.fail('Failed to fetch dynamically imported module: /build/old.js');
    expect(first.replace).toHaveBeenCalledWith('https://example.test/upload?team=5#step');
    const retry = setup();
    retry.finish({}, {}, new Error('aborted'));
    retry.fail('Importing a module script failed.');
    expect(retry.replace).not.toHaveBeenCalled();
    retry.finish();
    retry.fail('error loading dynamically imported module');
    expect(retry.replace).toHaveBeenCalledOnce();
    retry.finish();
});

it('does not reload on application errors, external redirects, offline navigation or unavailable storage', () => {
    const { fail, replace, browser } = setup();
    fail('Cannot read properties of undefined');
    fail('Unable to preload CSS', '//example.org/path');
    browser.navigator.onLine = false;
    fail('Failed to fetch dynamically imported module');
    browser.navigator.onLine = true;
    browser.sessionStorage = null;
    fail('Failed to fetch dynamically imported module');
    expect(replace).not.toHaveBeenCalled();
});
