// Shared by the Vue app and the standalone Horizon and Pulse dashboards.
(() => {
    const key = 'olm:logout';
    let ended = false;
    let channel;
    try {
        channel = new BroadcastChannel(key);
        channel.onmessage = receiveChange;
    } catch {
        // Storage events also work in browsers without BroadcastChannel.
    }

    function marker() {
        try {
            return localStorage.getItem(key);
        } catch {
            return null;
        }
    }

    function announce(reason) {
        try {
            localStorage.setItem(key, reason + ':' + Date.now());
        } catch {
            // Live tabs can still receive the broadcast when storage is disabled.
        }
        channel?.postMessage(reason);
    }

    function hideSession() {
        ended = true;
        document.documentElement.hidden = true;
        window.dispatchEvent(new Event('olm:session-ended'));
    }

    function receiveChange() {
        if (ended) return;
        hideSession();
        window.location.replace('/');
    }

    // The legacy GET /logout already redirected this tab home.
    if (document.currentScript.hasAttribute('data-logged-out')) announce('logout');
    const initial = marker();
    // The initiating tab chooses its own destination. Other tabs return home to load the new identity.
    for (const reason of ['logout', 'identity-changed']) {
        window.addEventListener('olm:' + reason, () => {
            if (ended) return;
            announce(reason);
            hideSession();
        });
    }
    window.addEventListener('storage', (event) => {
        if (event.key === key && event.newValue !== null) receiveChange();
    });
    // Frozen tabs can miss both messages while in the back-forward cache.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && marker() !== initial) receiveChange();
    });
})();
