// A tab opened before a deployment may still request a previous build's hashed files.
const marker = 'olm:chunk-retry';
const failedImport =
    /failed to fetch dynamically imported module|importing a module script failed|error loading dynamically imported module|unable to preload css|loading chunk .+ failed/i;

export function installChunkRecovery(router, browser = window) {
    router.onError((error, to) => {
        if (!to || !failedImport.test(error.message) || browser.navigator.onLine === false) return;
        const url = new URL(router.resolve(to.fullPath).href, browser.location.href);
        if (url.origin !== browser.location.origin) return;
        try {
            if (browser.sessionStorage.getItem(marker) === url.href) return;
            browser.sessionStorage.setItem(marker, url.href);
        } catch {
            // Without a persisted guard a missing chunk could cause a reload loop.
            return;
        }
        // Replacing an identical URL containing a fragment may only scroll the document.
        if (url.href === browser.location.href) browser.location.reload();
        else browser.location.replace(url.href);
    });

    router.afterEach((_to, _from, failure) => {
        if (failure) return;
        try {
            browser.sessionStorage.removeItem(marker);
        } catch {
            // Storage can be disabled.
        }
    });
}
