/**
 * Teampass - a collaborative passwords manager.
 * This file is part of the TeamPass project, distributed under the GNU GPL-3.0.
 * Copyright 2009-2026 Teampass.net. See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict');
const { webcrypto } = require('node:crypto');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

const source = readFileSync(require.resolve('../../public/assets/js/secure-clipboard-cleaner.js'), 'utf8');

function fixture({ shared = { text: '', storage: new Map() }, secure = true } = {}) {
    const timers = new Map();
    const writes = [];
    const toasts = new Set();
    const notifications = [];
    let active = true;
    let focused = true;
    let denyWrites = false;
    let nextTimer = 0;
    let holder;
    let button;

    class Element extends EventTarget {
        style = {};
        append() {}
        remove() { if (holder === this) holder = undefined; }
        select() {}
        setAttribute() {}
        setSelectionRange() {}
    }

    const document = Object.assign(new EventTarget(), {
        hasFocus: () => focused,
        hidden: false,
        createElement(tag) {
            const element = new Element();
            if (tag === 'button') button = element;
            return element;
        },
        getSelection: () => null,
        body: { appendChild(element) { holder = element; } },
        execCommand(command) {
            assert.equal(command, 'copy');
            if (!active || denyWrites) return false;
            const event = new Event('copy', { cancelable: true });
            let data;
            event.clipboardData = {
                setData(type, value) { assert.equal(type, 'text/plain'); data = value; }
            };
            const useSelection = this.dispatchEvent(event);
            shared.text = useSelection ? holder.value : data;
            return true;
        }
    });

    const window = Object.assign(new EventTarget(), {
        isSecureContext: secure,
        setTimeout(callback, delay) {
            timers.set(++nextTimer, { callback, delay });
            return nextTimer;
        },
        clearTimeout: id => timers.delete(id)
    });

    const context = vm.createContext({
        window, document, crypto: webcrypto,
        navigator: secure ? {
            clipboard: {
                async writeText(text) {
                    writes.push(text);
                    if (!active || denyWrites) throw new DOMException('Write refused', 'NotAllowedError');
                    shared.text = text;
                }
            }
        } : {},
        localStorage: {
            getItem: key => shared.storage.get(key) ?? null,
            setItem: (key, value) => shared.storage.set(key, value)
        },
        TRANSLATIONS_CLIPBOARD: {
            clipboard_unsafe: 'Clear the clipboard',
            clipboard_clear_now: 'Clear now',
            clipboard_cleared: 'Cleared',
            unable_to_clear_clipboard: 'Could not clear'
        },
        toastr: {
            warning(content) { toasts.add(content); return content; },
            clear: content => toasts.delete(content),
            success: message => notifications.push(message),
            error: message => notifications.push(message)
        }
    });
    vm.runInContext(source, context);

    return {
        copy: context.tpClipboardCopy,
        shared, writes, timers, toasts, notifications,
        canWrite: value => { active = value; },
        denyWrites: value => { denyWrites = value; },
        leaveAndReturn() {
            focused = false;
            window.dispatchEvent(new Event('blur'));
            focused = true;
        },
        hideAndReturn() {
            document.hidden = true;
            document.dispatchEvent(new Event('visibilitychange'));
            document.hidden = false;
        },
        async expire() {
            const pending = [...timers.values()];
            timers.clear();
            await Promise.all(pending.map(timer => timer.callback()));
        },
        async clearManually() {
            assert.ok(button);
            active = true;
            button.dispatchEvent(new Event('click'));
            await new Promise(resolve => setImmediate(resolve));
        },
        renderedButton: () => button
    };
}

test('a successful copy clears once at expiry when the browser permits writing', async () => {
    const tab = fixture();
    assert.equal(await tab.copy('fixture password', 30), true);
    assert.equal([...tab.timers.values()][0].delay, 30000);
    await tab.expire();
    assert.deepEqual(tab.writes, ['fixture password', '']);
    assert.equal(tab.shared.text, '');
    assert.deepEqual(tab.notifications, ['Cleared']);
    assert.equal(tab.toasts.size, 0);
});

test('a refused timed write offers a manual action with no repeated writes', async () => {
    const tab = fixture();
    await tab.copy('fixture password', 30);
    tab.canWrite(false);
    await tab.expire();
    assert.deepEqual(tab.writes, ['fixture password', '']);
    assert.equal(tab.timers.size, 0);
    assert.equal(tab.toasts.size, 1);
    assert.equal(tab.shared.text, 'fixture password');
    await tab.clearManually();
    assert.equal(tab.shared.text, '');
    assert.equal(tab.toasts.size, 0);
    assert.deepEqual(tab.notifications, ['Cleared']);
});

test('a newer login cancels the password timer in the same tab', async () => {
    const tab = fixture();
    await tab.copy('fixture password', 30);
    await tab.copy('fixture login');
    assert.equal(tab.timers.size, 0);
    await tab.expire();
    assert.equal(tab.shared.text, 'fixture login');
    assert.equal(tab.toasts.size, 0);
});

test('a newer copy in another tab prevents both an old timer and a stale manual action', async () => {
    const first = fixture();
    const second = fixture({ shared: first.shared });
    await first.copy('fixture password', 30);
    await second.copy('fixture login');
    await first.expire();
    assert.deepEqual(first.writes, ['fixture password']);
    assert.equal(first.toasts.size, 0);

    await first.copy('another fixture password', 30);
    first.canWrite(false);
    await first.expire();
    assert.ok(first.renderedButton());
    await second.copy('another fixture login');
    await first.clearManually();
    assert.equal(first.shared.text, 'another fixture login');
    assert.equal(first.toasts.size, 0);
    assert.deepEqual(first.notifications, []);
});

test('a failed replacement leaves the previous cleanup pending', async () => {
    const tab = fixture();
    await tab.copy('fixture password', 30);
    tab.denyWrites(true);
    assert.equal(await tab.copy('fixture login'), false);
    tab.denyWrites(false);
    await tab.expire();
    assert.equal(tab.shared.text, '');
    assert.deepEqual(tab.notifications, ['Cleared']);
});

test('returning to a tab after losing focus never clears a newer external copy automatically', async () => {
    for (const leave of ['leaveAndReturn', 'hideAndReturn']) {
        const tab = fixture();
        await tab.copy('fixture password', 30);
        tab[leave]();
        tab.shared.text = 'fixture copied elsewhere';
        await tab.expire();
        assert.deepEqual(tab.writes, ['fixture password']);
        assert.equal(tab.shared.text, 'fixture copied elsewhere');
        assert.equal(tab.toasts.size, 1);
    }
});

test('without the secure Clipboard API, the manual button can write an empty clipboard', async () => {
    const tab = fixture({ secure: false });
    assert.equal(await tab.copy('fixture password', 30), true);
    await tab.expire();
    assert.equal(tab.shared.text, 'fixture password');
    tab.denyWrites(true);
    await tab.clearManually();
    assert.equal(tab.shared.text, 'fixture password');
    assert.equal(tab.toasts.size, 1);
    assert.deepEqual(tab.notifications, ['Could not clear']);
    tab.denyWrites(false);
    await tab.clearManually();
    assert.equal(tab.shared.text, '');
    assert.equal(tab.toasts.size, 0);
    assert.deepEqual(tab.notifications, ['Could not clear', 'Cleared']);
});
