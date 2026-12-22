import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { expect, it, vi } from 'vitest';

const script = readFileSync('public/js/session-sync.js', 'utf8');

function openTab({ redirected = false, storage = new Map(), broadcast = true } = {}) {
    const window = new EventTarget();
    const replace = vi.fn();
    const clear = vi.fn();
    window.location = { replace };
    window.addEventListener('olm:session-ended', clear);
    const document = { documentElement: { hidden: false }, currentScript: { hasAttribute: () => redirected } };
    const channel = { postMessage: vi.fn() };
    const localStorage = storage && { getItem: (key) => storage.get(key) ?? null, setItem: storage.set.bind(storage) };
    runInNewContext(script, {
        window,
        document,
        localStorage,
        Event,
        BroadcastChannel:
            broadcast &&
            function () {
                return channel;
            },
    });
    const emit = (type, props) => window.dispatchEvent(Object.assign(new Event(type), props));
    return { emit, channel, clear, replace, root: document.documentElement };
}

it('clears and hides the tab only once without rebroadcasting a received logout', () => {
    const tab = openTab();
    tab.emit('storage', { key: 'user', newValue: '{}' });
    expect(tab.clear).not.toHaveBeenCalled();
    tab.channel.onmessage({ data: 'logout' });
    tab.emit('storage', { key: 'olm:logout', newValue: '123' });
    expect(tab.root.hidden).toBe(true);
    expect(tab.clear).toHaveBeenCalledTimes(1);
    expect(tab.replace).toHaveBeenCalledExactlyOnceWith('/');
    expect(tab.channel.postMessage).not.toHaveBeenCalled();
});

it('receives a logout using storage alone', () => {
    const tab = openTab({ broadcast: false });
    tab.emit('storage', { key: 'olm:logout', newValue: '123' });
    expect(tab.replace).toHaveBeenCalledWith('/');
});

it('broadcasts even when local storage is unavailable', () => {
    const tab = openTab({ storage: null });
    tab.emit('olm:session-ended');
    expect(tab.channel.postMessage).toHaveBeenCalledExactlyOnceWith(null);
    expect(tab.clear).toHaveBeenCalledOnce();
});

it('still hides and clears the initiating tab when both notification methods are blocked', () => {
    const tab = openTab({ storage: null, broadcast: false });
    tab.emit('olm:session-ended');
    expect(tab.root.hidden).toBe(true);
    expect(tab.clear).toHaveBeenCalledOnce();
    expect(tab.replace).not.toHaveBeenCalled();
});

it('clears live and cached tabs on an identity change without sending logout or redirecting the initiator', () => {
    const storage = new Map();
    const source = openTab({ storage });
    const live = openTab({ storage });
    const cached = openTab({ storage });
    source.emit('olm:session-ended');
    source.channel.onmessage({ data: null });
    expect(source.root.hidden).toBe(true);
    expect(source.clear).toHaveBeenCalledOnce();
    expect(source.channel.postMessage).toHaveBeenCalledExactlyOnceWith(null);
    expect(source.replace).not.toHaveBeenCalled();
    live.channel.onmessage({ data: null });
    cached.emit('pageshow', { persisted: true });
    for (const tab of [live, cached]) {
        expect(tab.root.hidden).toBe(true);
        expect(tab.clear).toHaveBeenCalledOnce();
        expect(tab.replace).toHaveBeenCalledExactlyOnceWith('/');
        expect(tab.channel.postMessage).not.toHaveBeenCalled();
    }
});

it('detects a web logout missed while cached, without redirecting the landing page again', () => {
    const storage = new Map();
    const cached = openTab({ storage });
    cached.emit('pageshow', { persisted: true });
    expect(cached.replace).not.toHaveBeenCalled();
    const home = openTab({ storage, redirected: true });
    expect(home.replace).not.toHaveBeenCalled();
    expect(home.root.hidden).toBe(false);
    expect(home.channel.postMessage).toHaveBeenCalledExactlyOnceWith(null);
    cached.emit('pageshow', { persisted: true });
    expect(cached.replace).toHaveBeenCalledWith('/');
});
