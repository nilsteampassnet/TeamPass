/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

/** Render and expire "New" badges using the server time captured on page load. */
function createNewBadges(label, serverTime) {
    const clockOffset = serverTime - Date.now()
    const now = () => Date.now() + clockOffset
    let timer

    function refresh() {
        clearTimeout(timer)
        const currentTime = now()
        let nextExpiry = Infinity
        document.querySelectorAll('[data-new-badge-expires-at]').forEach(badge => {
            const expiry = Number(badge.dataset.newBadgeExpiresAt) * 1000
            if (expiry <= currentTime) {
                badge.remove()
                return
            }
            if (badge.textContent === '') {
                badge.className = 'badge badge-primary ml-1'
                badge.textContent = label
            }
            nextExpiry = Math.min(nextExpiry, expiry)
        })
        if (Number.isFinite(nextExpiry)) {
            timer = setTimeout(refresh, nextExpiry - currentTime)
        }
    }

    document.addEventListener('visibilitychange', refresh)
    window.addEventListener('pageshow', refresh)

    return {
        html(expiresAt) {
            if (!Number.isSafeInteger(expiresAt) || expiresAt * 1000 <= now()) {
                return ''
            }
            return '<span data-new-badge-expires-at="' + expiresAt + '"></span>'
        },
        refresh
    }
}
