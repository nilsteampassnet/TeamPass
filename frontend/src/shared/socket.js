// Connection to the WebSocket daemon, through the client of the classic pages.

/**
 * Address of the daemon, from the setting of the administrator.
 *
 * @param {string} url '/ws' behind the reverse proxy, or ws://host:port
 * @param {{protocol: string, host: string}} location Address of the page
 * @returns {string}
 */
export function socketUrl (url, location) {
  const secure = location.protocol === 'https:'
  if (url.startsWith('/')) {
    return (secure ? 'wss://' : 'ws://') + location.host + url
  }
  try {
    const target = new URL(url)
    // The browser refuses an open connection from a secure page
    if (secure) {
      target.protocol = 'wss:'
    }
    if (target.pathname === '/') {
      target.pathname = '/ws'
    }
    return target.href
  } catch (error) {
    return socketUrl('/ws', location)
  }
}

/**
 * @param {object} user Person named by an event
 * @returns {string}
 */
export const personName = user => String(user.user_display_name || user.user_login || '').trim()

/**
 * The client of the classic pages, which connects again by itself.
 *
 * @param {{url: string, token: string}} access Written by the server for the page
 * @returns {object|null} Null when the script of the client is not there
 */
export function connectLive ({ url, token }) {
  if (!window.TeamPassWebSocket) {
    return null
  }
  const client = new window.TeamPassWebSocket({
    url: socketUrl(url, window.location), token, restoreSubscriptions: false
  })
  const resume = () => client.resumeAfterNetworkChange().catch(() => {})
  window.addEventListener('pagehide', () => client.disconnect())
  window.addEventListener('pageshow', event => { if (event.persisted) resume() })
  window.addEventListener('online', resume)
  return client
}
