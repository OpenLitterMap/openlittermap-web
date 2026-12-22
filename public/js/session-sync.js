// Shared by the Vue app and the standalone Horizon and Pulse dashboards.
(() => {
    const key = 'olm:logout'; // Keep the channel and storage key shared with older tabs.
    const eventName = 'olm:session-ended';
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

    function announce() {
        try {
            localStorage.setItem(key, String(Date.now()));
        } catch {
            // Live tabs can still receive the broadcast when storage is disabled.
        }
        channel?.postMessage(null);
    }

    function receiveChange() {
        if (ended) return;
        ended = true; // Run the same cleanup without broadcasting the change back.
        window.dispatchEvent(new Event(eventName));
        window.location.replace('/');
    }

    // The legacy GET /logout already redirected this tab home.
    if (document.currentScript.hasAttribute('data-logged-out')) announce();
    const initial = marker();
    window.addEventListener(eventName, () => {
        document.documentElement.hidden = true;
        if (ended) return;
        ended = true;
        announce();
    });
    window.addEventListener('storage', (event) => {
        if (event.key === key && event.newValue !== null) receiveChange();
    });
    // Frozen tabs can miss both messages while in the back-forward cache.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && marker() !== initial) receiveChange();
    });
})();
