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
 * @file      teampass-websocket.js
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Provides real-time communication between the TeamPass web interface
 * and the WebSocket server for live notifications and updates.
 */

'use strict';

(function(window) {

  /**
   * TeamPass WebSocket Client Class
   * @param {Object} options Configuration options
   */
  function TeamPassWebSocket(options) {
    options = options || {}

    // Configuration
    this.url = options.url ? options.url : this._getDefaultUrl();
    this.token = options.token || null
    this.reconnectInterval = options.reconnectInterval || 3000
    this.maxReconnectAttempts = options.maxReconnectAttempts || 10
    this.pingInterval = options.pingInterval || 25000
    this.requestTimeout = options.requestTimeout || 10000
    this.connectionTimeout = options.connectionTimeout || 10000
    this.restoreSubscriptions = options.restoreSubscriptions !== false
    this.debug = options.debug || false
    
    // State
    this.ws = null
    this.connectionAttempt = null
    this.reconnectAttempts = 0
    this.authRetryUsed = false
    this.reconnectTimer = null
    this.pingTimer = null
    this.isIntentionallyClosed = false
    this.isConnected = false
    this.subscriptions = new Set()
    this.pendingRequests = new Map()
    this.eventHandlers = new Map()

    // Default callbacks
    this._onOpen = function() {}
    this._onClose = function() {}
    this._onError = function() {}
    this._onReconnecting = function() {}
  }

  /**
   * Get default WebSocket URL based on current page location
   * @private
   */
  TeamPassWebSocket.prototype._getDefaultUrl = function() {
    var protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
    //FIX: port is missing
    return protocol + '//' + window.location.host + '/ws'
  }

  /**
   * Generate a unique request ID
   * @private
   */
  TeamPassWebSocket.prototype._generateRequestId = function() {
    return 'req_' + Math.random().toString(36).substring(2, 15) +
           Math.random().toString(36).substring(2, 15)
  }

  /**
   * Log debug messages
   * @private
   */
  TeamPassWebSocket.prototype._log = function(level, message, data) {
    if (!this.debug && level === 'debug') return

    var prefix = '[TeamPass WS]'
    var logFn = console.log

    if (level === 'error') logFn = console.error
    else if (level === 'warn') logFn = console.warn

    if (data) {
      logFn(prefix, message, data)
    } else {
      logFn(prefix, message)
    }
  }

  /**
   * Connect to the WebSocket server
   * @returns {Promise} Resolves when connected, rejects on error
   */
  TeamPassWebSocket.prototype.connect = function() {
    if (this.isConnectedNow()) {
      return Promise.resolve()
    }
    if (this.connectionAttempt) {
      return this.connectionAttempt.promise
    }
    if (this.ws) this.disconnect()

    this._clearReconnectTimer()
    this.isIntentionallyClosed = false
    var url = this.url
    if (this.token) {
      url += (url.indexOf('?') === -1 ? '?' : '&') + 'token=' + encodeURIComponent(this.token)
    }

    this._log('debug', 'Opening transport')
    var socket
    try {
      socket = new WebSocket(url)
    } catch (e) {
      this._log('error', 'Failed to create WebSocket')
      this._emit('reconnect_failed', { attempts: this.reconnectAttempts })
      return Promise.reject(new Error('Failed to create WebSocket'))
    }

    var self = this
    var attempt = { errorCode: null }
    attempt.promise = new Promise(function(resolve, reject) {
      attempt.resolve = resolve
      attempt.reject = reject
    })
    this.ws = socket
    this.connectionAttempt = attempt

    socket.onclose = function(event) {
      self._finishConnection(socket, { code: event.code, wasClean: event.wasClean })
    }
    socket.onerror = function(error) {
      if (self.ws !== socket) return
      self._log('error', 'WebSocket error')
      self._onError(error)
    }
    socket.onmessage = function(event) {
      if (self.ws === socket) self._handleMessage(event.data)
    }
    attempt.timeout = setTimeout(function() {
      if (self.connectionAttempt !== attempt) return
      try {
        self._finishConnection(socket, { code: 1006, wasClean: false }, 'Authentication timed out')
      } finally {
        socket.close()
      }
    }, this.connectionTimeout)
    return attempt.promise
  }

  /**
   * Finish the current socket and settle any unfinished authentication attempt.
   * @private
   */
  TeamPassWebSocket.prototype._finishConnection = function(socket, details, message) {
    if (this.ws !== socket) return

    var attempt = this.connectionAttempt
    var errorCode = attempt && attempt.errorCode
    var intentionallyClosed = this.isIntentionallyClosed
    this.ws = null
    this.connectionAttempt = null
    this.isConnected = false
    this._stopPingInterval()
    this._rejectPendingRequests(message || 'Connection closed')
    if (attempt) {
      clearTimeout(attempt.timeout)
      attempt.reject(new Error(errorCode || message || 'Connection closed before authentication'))
    }

    this._log('info', 'Disconnected', { code: details.code })
    details.intentional = intentionallyClosed
    try {
      this._onClose(details)
    } finally {
      if (!intentionallyClosed && !this.isIntentionallyClosed && !this.ws) {
        this._scheduleReconnect(errorCode)
      }
    }
  }

  /**
   * Disconnect from the WebSocket server
   */
  TeamPassWebSocket.prototype.disconnect = function() {
    this._log('debug', 'Disconnecting')
    this.isIntentionallyClosed = true
    this._clearReconnectTimer()
    this.reconnectAttempts = 0
    this.authRetryUsed = false

    var socket = this.ws
    if (!socket) return
    try {
      this._finishConnection(socket, { code: 1000, wasClean: true }, 'Disconnected by client')
    } finally {
      socket.close(1000)
    }
  }

  /**
   * Resume after the browser reports network availability, honoring any scheduled retry.
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.resumeAfterNetworkChange = function() {
    this.reconnectAttempts = 0
    if (this.reconnectTimer !== null) return Promise.resolve()
    return this.connect()
  }

  /**
   * Cancel the one pending automatic retry, if any.
   * @private
   */
  TeamPassWebSocket.prototype._clearReconnectTimer = function() {
    if (this.reconnectTimer !== null) {
      clearTimeout(this.reconnectTimer)
      this.reconnectTimer = null
    }
  }

  /**
   * Schedule a reconnection attempt
   * @private
   */
  TeamPassWebSocket.prototype._scheduleReconnect = function(errorCode) {
    var self = this

    if (this.reconnectTimer !== null) return
    if ((errorCode === 'auth_failed' && this.authRetryUsed) ||
        this.reconnectAttempts >= this.maxReconnectAttempts) {
      this._emit('reconnect_failed', { attempts: this.reconnectAttempts, reason: errorCode })
      return
    }

    this.reconnectAttempts++
    var backoff = Math.min(this.reconnectInterval * Math.pow(1.5, this.reconnectAttempts - 1), 30000)
    var delay = Math.min(30000, Math.round(backoff * (0.8 + Math.random() * 0.4)))
    if (errorCode === 'rate_limited') {
      // Allow the server's one-minute failed-auth window to elapse.
      delay += 60000
    } else if (errorCode === 'max_connections') {
      // Stale sockets may occupy the remaining slots until the heartbeat sweep.
      delay += 90000
    } else if (errorCode === 'auth_failed') {
      // Older servers also report this for a database error. Try once more.
      this.authRetryUsed = true
      delay += 5000
    }

    this._log('info', 'Reconnecting in ' + delay + 'ms (attempt ' + this.reconnectAttempts + ')')
    var timer = setTimeout(function() {
      if (self.reconnectTimer !== timer) return
      self.reconnectTimer = null
      if (!self.isIntentionallyClosed) {
        self.connect().catch(function() {})
      }
    }, delay)
    this.reconnectTimer = timer
    this._onReconnecting(this.reconnectAttempts, delay)
  }

  /**
   * Start the ping interval timer
   * @private
   */
  TeamPassWebSocket.prototype._startPingInterval = function() {
    var self = this
    this._stopPingInterval()

    this.pingTimer = setInterval(function() {
      if (self.isConnected) {
        self.send({ action: 'ping' }).catch(function() {
          // Ping failed, connection might be dead
        })
      }
    }, this.pingInterval)
  }

  /**
   * Stop the ping interval timer
   * @private
   */
  TeamPassWebSocket.prototype._stopPingInterval = function() {
    if (this.pingTimer) {
      clearInterval(this.pingTimer)
      this.pingTimer = null
    }
  }

  /**
   * Resubscribe to all channels after reconnection
   * @private
   */
  TeamPassWebSocket.prototype._resubscribe = function() {
    var self = this

    this.subscriptions.forEach(function(sub) {
      var parts = sub.split(':')
      var channel = parts[0]
      var id = parts[1] ? parseInt(parts[1], 10) : null

      if (channel === 'folder' && id) {
        self._sendSubscribe('folder', id).catch(function() {
          self._log('warn', 'Failed to resubscribe to folder')
        })
      } else if (channel === 'kb') {
        self._sendSubscribe('kb', null).catch(function() {
          self._log('warn', 'Failed to resubscribe to KB channel')
        })
      }
    })
  }

  /**
   * Reject all pending requests (on disconnect)
   * @private
   */
  TeamPassWebSocket.prototype._rejectPendingRequests = function(reason) {
    this.pendingRequests.forEach(function(pending) {
      clearTimeout(pending.timeout)
      pending.reject(new Error(reason))
    })

    this.pendingRequests.clear()
  }

  /**
   * Handle incoming WebSocket message
   * @private
   */
  TeamPassWebSocket.prototype._handleMessage = function(data) {
    var message

    try {
      message = JSON.parse(data)
    } catch (e) {
      this._log('error', 'Invalid JSON received')
      return
    }
    if (!message || typeof message.type !== 'string') return

    var attempt = this.connectionAttempt
    if (attempt) {
      if (message.type === 'connected' && !attempt.errorCode) {
        clearTimeout(attempt.timeout)
        this.connectionAttempt = null
        this.isConnected = true
        this.reconnectAttempts = 0
        this.authRetryUsed = false
        if (typeof message.reconnect_token === 'string' && message.reconnect_token) {
          this.token = message.reconnect_token
        }
        this._log('info', 'Authenticated')
        this._startPingInterval()
        attempt.resolve()
        if (this.restoreSubscriptions) this._resubscribe()
        this._emit('connected', message)
        this._onOpen()
      } else if (message.type === 'error') {
        if (['auth_failed', 'auth_unavailable', 'max_connections', 'rate_limited'].indexOf(message.error_code) !== -1) {
          attempt.errorCode = message.error_code
        }
        this._emit('server_error', message)
      }
      return
    }

    // Handle response to pending request
    if (message.request_id && this.pendingRequests.has(message.request_id)) {
      var pending = this.pendingRequests.get(message.request_id)
      this.pendingRequests.delete(message.request_id)
      clearTimeout(pending.timeout)

      if (message.type === 'error') {
        pending.reject(message)
      } else {
        pending.resolve(message)
      }
      return
    }

    // Handle server-initiated messages
    switch (message.type) {
      case 'event':
        this._emit(message.event, message.data)
        break

      case 'ping':
        // Respond to server ping with pong
        this._sendRaw({ action: 'pong', request_id: message.request_id })
        break

      case 'pong':
        // Server responded to our ping - connection is alive
        break

      case 'connected':
        // A server can refresh the credential without reopening the socket.
        if (typeof message.reconnect_token === 'string' && message.reconnect_token) {
          this.token = message.reconnect_token
        }
        break

      case 'error':
        this._log('error', 'Server error')
        this._emit('server_error', message)
        break

      default:
        this._log('debug', 'Unknown message type')
    }
  }

  /**
   * Send a message and wait for response
   * @param {Object} payload Message payload
   * @returns {Promise} Resolves with response, rejects on error/timeout
   */
  TeamPassWebSocket.prototype.send = function(payload) {
    var self = this

    if (!this.isConnectedNow()) {
      return Promise.reject(new Error('Not connected'))
    }

    var requestId = this._generateRequestId()
    payload.request_id = requestId

    return new Promise(function(resolve, reject) {
      var timeoutId = setTimeout(function() {
        if (self.pendingRequests.has(requestId)) {
          self.pendingRequests.delete(requestId)
          reject(new Error('Request timeout'))
        }
      }, self.requestTimeout)

      self.pendingRequests.set(requestId, {
        resolve: resolve,
        reject: reject,
        timeout: timeoutId
      })

      try {
        self._sendRaw(payload)
      } catch (e) {
        clearTimeout(timeoutId)
        self.pendingRequests.delete(requestId)
        reject(new Error('Failed to send WebSocket request'))
      }
    })
  }

  /**
   * Send raw message without waiting for response
   * @private
   */
  TeamPassWebSocket.prototype._sendRaw = function(payload) {
    if (this.ws && this.ws.readyState === WebSocket.OPEN) {
      this.ws.send(JSON.stringify(payload))
    }
  }

  /**
   * Send subscribe request
   * @private
   */
  TeamPassWebSocket.prototype._sendSubscribe = function(channel, id) {
    var data = {}
    if (channel === 'folder' && id) {
      data.folder_id = id
    }
    return this.send({ action: 'subscribe', channel: channel, data: data })
  }

  /**
   * Subscribe to a folder channel
   * @param {number} folderId Folder ID to subscribe to
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.subscribeToFolder = function(folderId) {
    var key = 'folder:' + folderId
    this.subscriptions.add(key)
    return this._sendSubscribe('folder', folderId)
  }

  /**
   * Unsubscribe from a folder channel
   * @param {number} folderId Folder ID to unsubscribe from
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.unsubscribeFromFolder = function(folderId) {
    var key = 'folder:' + folderId
    this.subscriptions.delete(key)
    return this.send({
      action: 'unsubscribe',
      channel: 'folder',
      data: { folder_id: folderId }
    })
  }

  /**
   * Subscribe to the knowledge base channel
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.subscribeToKb = function() {
    this.subscriptions.add('kb:0')
    return this._sendSubscribe('kb', null)
  }

  /**
   * Unsubscribe from the knowledge base channel
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.unsubscribeFromKb = function() {
    this.subscriptions.delete('kb:0')
    return this.send({
      action: 'unsubscribe',
      channel: 'kb',
      data: {}
    })
  }

  /**
   * Get connection status
   * @returns {Promise}
   */
  TeamPassWebSocket.prototype.getStatus = function() {
    return this.send({ action: 'get_status' })
  }

  /**
   * Register an event handler
   * @param {string} eventName Event name to listen for
   * @param {Function} handler Handler function
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.on = function(eventName, handler) {
    if (!this.eventHandlers.has(eventName)) {
      this.eventHandlers.set(eventName, [])
    }
    this.eventHandlers.get(eventName).push(handler)
    return this
  }

  /**
   * Remove an event handler
   * @param {string} eventName Event name
   * @param {Function} handler Handler function to remove
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.off = function(eventName, handler) {
    if (!this.eventHandlers.has(eventName)) return this

    var handlers = this.eventHandlers.get(eventName)
    var index = handlers.indexOf(handler)
    if (index > -1) {
      handlers.splice(index, 1)
    }
    return this
  }

  /**
   * Emit an event to registered handlers
   * @private
   */
  TeamPassWebSocket.prototype._emit = function(eventName, data) {
    var self = this

    // Call specific event handlers
    var handlers = this.eventHandlers.get(eventName) || []
    handlers.forEach(function(handler) {
      try {
        handler(data)
      } catch (e) {
        self._log('error', 'Event handler error')
      }
    })

    // Call wildcard handlers
    var wildcardHandlers = this.eventHandlers.get('*') || []
    wildcardHandlers.forEach(function(handler) {
      try {
        handler(eventName, data)
      } catch (e) {
        self._log('error', 'Wildcard handler error')
      }
    })
  }

  /**
   * Set connection open callback
   * @param {Function} callback
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.onOpen = function(callback) {
    this._onOpen = callback
    return this
  }

  /**
   * Set connection close callback
   * @param {Function} callback
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.onClose = function(callback) {
    this._onClose = callback
    return this
  }

  /**
   * Set error callback
   * @param {Function} callback
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.onError = function(callback) {
    this._onError = callback
    return this
  }

  /**
   * Set reconnecting callback
   * @param {Function} callback Called with (attemptNumber, delayMs)
   * @returns {TeamPassWebSocket} this (for chaining)
   */
  TeamPassWebSocket.prototype.onReconnecting = function(callback) {
    this._onReconnecting = callback
    return this
  }

  /**
   * Check if currently connected
   * @returns {boolean}
   */
  TeamPassWebSocket.prototype.isConnectedNow = function() {
    return this.isConnected && this.ws && this.ws.readyState === WebSocket.OPEN
  }

  /**
   * Get list of current subscriptions
   * @returns {Array}
   */
  TeamPassWebSocket.prototype.getSubscriptions = function() {
    return Array.from(this.subscriptions)
  }

  // Export to window
  window.TeamPassWebSocket = TeamPassWebSocket

})(window);
