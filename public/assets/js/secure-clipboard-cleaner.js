/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * 
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * 
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * 
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      secure-clipboard-cleaner.js
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

class ClipboardCleaner {
    static pending = null;
    static storageKey = 'teampassClipboardCopy';
    static legacyCopyInProgress = false;

    constructor(duration, copyId) {
        this.copyId = copyId;
        this.canClearAutomatically = document.hasFocus() && !document.hidden;
        this.onBlur = () => { this.canClearAutomatically = false; };
        this.onVisibilityChange = () => {
            if (document.hidden) this.onBlur();
        };
        this.toast = null;
        this.clearing = false;
        window.addEventListener('blur', this.onBlur);
        document.addEventListener('visibilitychange', this.onVisibilityChange);
        this.timer = window.setTimeout(() => this.clear(), duration * 1000);
    }

    /**
     * Invalidate an older cleanup after a successful copy. Only a random
     * identifier is shared between TeamPass tabs.
     */
    static recordCopy(duration = 0) {
        this.pending?.cancel();
        let copyId = null;
        try {
            const id = crypto.getRandomValues(new Uint32Array(4)).join('-');
            localStorage.setItem(this.storageKey, id);
            copyId = id;
        } catch {
            // Cleanup can still be coordinated within this tab.
        }
        if (duration > 0) {
            this.pending = new ClipboardCleaner(duration, copyId);
        }
    }

    /**
     * Write text using the browser API, with a legacy fallback for a user action.
     */
    static async writeText(text, allowLegacy) {
        if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch {
                // A manual action can still use the legacy copy command.
            }
        }
        if (!allowLegacy) {
            return false;
        }

        const holder = document.createElement('textarea');
        const selection = document.getSelection();
        const previousRange = selection?.rangeCount ? selection.getRangeAt(0) : null;
        let emptyWritten = false;
        function writeEmpty(event) {
            if (event.clipboardData) {
                event.clipboardData.setData('text/plain', '');
                event.preventDefault();
                emptyWritten = true;
            }
        }

        try {
            this.legacyCopyInProgress = true;
            holder.value = text;
            holder.setAttribute('readonly', '');
            holder.style.position = 'fixed';
            holder.style.top = '-1000px';
            holder.style.opacity = '0';
            document.body.appendChild(holder);
            holder.select();
            holder.setSelectionRange(0, text.length);
            if (text === '') {
                document.addEventListener('copy', writeEmpty, {once: true});
            }
            const copied = document.execCommand('copy');
            return copied && (text !== '' || emptyWritten);
        } catch {
            return false;
        } finally {
            this.legacyCopyInProgress = false;
            document.removeEventListener('copy', writeEmpty);
            holder.value = '';
            holder.remove();
            if (previousRange) {
                selection.removeAllRanges();
                selection.addRange(previousRange);
            }
        }
    }

    /**
     * Check that a newer copy has not superseded this cleanup in another tab.
     */
    isCurrent() {
        if (ClipboardCleaner.pending !== this) {
            return false;
        }
        try {
            return this.copyId === null || localStorage.getItem(ClipboardCleaner.storageKey) === this.copyId;
        } catch {
            return true;
        }
    }

    /**
     * Clear once at expiry, or in response to the explicit manual action.
     */
    async clear(manual = false) {
        if (!this.isCurrent()) {
            this.cancel();
            return;
        }
        if (this.clearing) {
            return;
        }
        // After a blur another application may have copied something new.
        if (!manual && (!this.canClearAutomatically || !document.hasFocus())) {
            this.showManualClear();
            return;
        }

        this.clearing = true;
        const cleared = await ClipboardCleaner.writeText('', manual);
        this.clearing = false;
        if (!this.isCurrent()) {
            this.cancel();
            return;
        }
        if (cleared) {
            this.cancel();
            toastr.success(TRANSLATIONS_CLIPBOARD.clipboard_cleared, '', {
                timeOut: 2000, positionClass: 'toast-bottom-right', escapeHtml: true
            });
        } else if (manual) {
            toastr.error(TRANSLATIONS_CLIPBOARD.unable_to_clear_clipboard, '', {
                timeOut: 5000, positionClass: 'toast-bottom-right', escapeHtml: true
            });
        } else {
            this.showManualClear();
        }
    }

    /**
     * Offer a manual write after an automatic write was skipped or refused.
     */
    showManualClear() {
        const content = document.createElement('div');
        const message = document.createElement('p');
        message.textContent = TRANSLATIONS_CLIPBOARD.clipboard_unsafe;
        const button = document.createElement('button');
        button.type = 'button';
        button.id = 'manual-clear-btn';
        button.className = 'btn btn-warning';
        button.textContent = TRANSLATIONS_CLIPBOARD.clipboard_clear_now;
        button.addEventListener('click', () => this.clear(true));
        content.append(message, button);
        this.toast = toastr.warning(content, '', {
            timeOut: 0,
            extendedTimeOut: 0,
            positionClass: 'toast-bottom-right',
            tapToDismiss: false,
            preventDuplicates: false
        });
    }

    /**
     * Dismiss this cleanup without touching the clipboard.
     */
    cancel() {
        window.clearTimeout(this.timer);
        window.removeEventListener('blur', this.onBlur);
        document.removeEventListener('visibilitychange', this.onVisibilityChange);
        if (this.toast) {
            toastr.clear(this.toast, {force: true});
            this.toast = null;
        }
        if (ClipboardCleaner.pending === this) {
            ClipboardCleaner.pending = null;
        }
    }
}

window.addEventListener('storage', (event) => {
    const pending = ClipboardCleaner.pending;
    if (pending && (event.key === ClipboardCleaner.storageKey || event.key === null) && !pending.isCurrent()) {
        pending.cancel();
    }
});

function invalidateClipboardCleanup(event) {
    if (event.isTrusted && !ClipboardCleaner.legacyCopyInProgress) {
        ClipboardCleaner.recordCopy();
    }
}
document.addEventListener('copy', invalidateClipboardCleanup);
document.addEventListener('cut', invalidateClipboardCleanup);

/**
 * Copy a value and optionally schedule cleanup after the configured delay.
 *
 * @param {string} value
 * @param {number} clearAfter - Delay in seconds, or zero to disable cleanup.
 * @returns {Promise<boolean>}
 */
async function tpClipboardCopy(value, clearAfter = 0) {
    const copied = await ClipboardCleaner.writeText(String(value ?? ''), true);
    if (copied) {
        ClipboardCleaner.recordCopy(clearAfter);
    }
    return copied;
}
