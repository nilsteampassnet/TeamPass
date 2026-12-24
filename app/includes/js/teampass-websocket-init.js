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
 * @file      teampass-websocket-init.js
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * This file initializes the WebSocket connection and sets up
 * event handlers for real-time notifications in TeamPass.
 */

'use strict';

(function(window, $) {

  // Check if WebSocket client is available
  if (typeof TeamPassWebSocket === 'undefined') {
    tpWsDebug('[TeamPass WS Init] TeamPassWebSocket not loaded', 'warn')
    return
  }

  // Check if WebSocket is enabled (set by PHP)
  if (typeof window.TeamPassWebSocketEnabled === 'undefined' || !window.TeamPassWebSocketEnabled) {
    tpWsDebug('[TeamPass WS Init] WebSocket is disabled', 'log')
    return
  }

  // Language strings (injected by PHP via window.TeamPassWsLang)
  var L = window.TeamPassWsLang || {}

  // Check if we have an authentication token
  if (typeof window.TeamPassWebSocketToken === 'undefined' || !window.TeamPassWebSocketToken) {
    tpWsDebug('[TeamPass WS Init] No WebSocket token available', 'log')
    return
  }
  
  function getDefaultWsUrl () {
    return (window.location.protocol === 'https:' ? 'wss://' : 'ws://') + window.location.host + '/ws'
  }

  function normalizeWsUrl (rawUrl) {
    var urlStr = (typeof rawUrl === 'string' && rawUrl.trim() !== '') ? rawUrl.trim() : getDefaultWsUrl()

    // Support: host:port, /ws, ws://..., wss://...
    if (!/^wss?:\/\//i.test(urlStr)) {
      if (urlStr.charAt(0) === '/') {
        urlStr = (window.location.protocol === 'https:' ? 'wss://' : 'ws://') + window.location.host + urlStr
      } else {
        urlStr = (window.location.protocol === 'https:' ? 'wss://' : 'ws://') + urlStr
      }
    }

    try {
      var u = new URL(urlStr)

      // If TeamPass is served over HTTPS, WebSocket must be WSS
      if (window.location.protocol === 'https:' && u.protocol === 'ws:') {
        tpWsDebug('[TeamPass WS] ws:// forced to wss:// (HTTPS context) - ensure your WS server supports TLS or use a reverse proxy', 'warn')
        u.protocol = 'wss:'
      }

      // Reverse proxy route is /ws
      if (!u.pathname || u.pathname === '/') {
        u.pathname = '/ws'
      }

      // Keep consistent URL (avoid trailing slash issues)
      return u.toString().replace(/\/$/, '')
    } catch (e) {
      return getDefaultWsUrl()
    }
  }

  // Get WebSocket URL from PHP config (hardened)
  var wsUrl = normalizeWsUrl(window.TeamPassWebSocketUrl)

  // Create global instance with token authentication
  var tpWs = new TeamPassWebSocket({
    debug: window.TeamPassWebSocketDebug || false,
    url: wsUrl,
    token: window.TeamPassWebSocketToken,
    restoreSubscriptions: false,
  })

  // Store reference globally
  window.tpWebSocket = tpWs

  // Current folder tracking
  var currentFolderId = null
  var activeItemView = null
  var folderRefreshTimer = null
  var folderRefreshSequence = 0
  var activeKbView = null
  var kbSubscriptionRequested = false
  var folderSubscription = null
  var kbSubscription = null
  var hasConnected = false
  var connectionGeneration = 0
  var pageSuspended = false
  var waitingForNetwork = false
  var connectionFailure = null
  var connectionNoticeTimer = null
  var connectionToast = null

  // item_id -> time its creation was announced. An API client (the browser extension saving a
  // passkey) creates an item then updates it at once: that update refreshes without a 2nd toast.
  var announcedCreations = {}
  var CREATION_UPDATE_FOLD_MS = 15000

  /**
   * Initialize WebSocket connection
   */
  function init() {
    tpWs
      .onOpen(function() {
        tpWsDebug('[TeamPass WS] Connected to server', 'log')
        connectionFailure = null
        clearConnectionNotice()

        var restoring = hasConnected
        hasConnected = true
        if (currentFolderId) {
          subscribeToFolder(currentFolderId, restoring)
        }
        if (kbSubscriptionRequested) {
          subscribeToKb(restoring)
        }
        if (restoring && $) {
          $(document).trigger('teampass:realtime:restored')
        }

        // Show subtle connection indicator
        updateConnectionStatus(true)
      })
      .onClose(function(event) {
        tpWsDebug('[TeamPass WS] Disconnected - ' + event.code, 'log')
        connectionGeneration++
        updateConnectionStatus(false)
        folderSubscription = null
        kbSubscription = null
        folderRefreshSequence++
        if (folderRefreshTimer !== null) {
          clearTimeout(folderRefreshTimer)
          folderRefreshTimer = null
        }
        if (activeItemView) activeItemView.registration = null
        if (activeKbView) activeKbView.registration = null

        if (!event.intentional && !pageSuspended && !connectionFailure) {
          scheduleConnectionNotice()
        }
      })
      .onReconnecting(function(attempt, delay) {
        tpWsDebug('[TeamPass WS] Reconnecting, attempt' + attempt, 'log')
      })
      .onError(function() {
        tpWsDebug('[TeamPass WS] Transport error', 'error')
      })

    // Set up event handlers
    setupEventHandlers()

    window.addEventListener('pagehide', function() {
      pageSuspended = true
      clearConnectionNotice()
      tpWs.disconnect()
    })
    window.addEventListener('pageshow', function(event) {
      if (!event.persisted) return
      pageSuspended = false
      if (connectionFailure) {
        showConnectionFailure()
      } else {
        connectWhenAvailable()
      }
    })
    window.addEventListener('online', function() {
      if (!pageSuspended && (!connectionFailure || connectionFailure.reason !== 'auth_failed') &&
          (waitingForNetwork || !tpWs.isConnectedNow())) {
        connectionFailure = null
        clearConnectionNotice()
        connectWhenAvailable(true)
      }
    })

    connectWhenAvailable()
  }

  function connectWhenAvailable(networkRestored) {
    waitingForNetwork = Boolean(window.navigator && window.navigator.onLine === false)
    if (waitingForNetwork) {
      updateConnectionStatus(false)
      scheduleConnectionNotice()
      return
    }
    var pending = networkRestored ? tpWs.resumeAfterNetworkChange() : tpWs.connect()
    pending.catch(function() {
      tpWsDebug('[TeamPass WS] Initial connection failed', 'error')
    })
  }

  function scheduleConnectionNotice() {
    if (connectionNoticeTimer !== null || connectionToast) return
    connectionNoticeTimer = setTimeout(function() {
      connectionNoticeTimer = null
      if (!pageSuspended && !tpWs.isConnectedNow() && !connectionFailure) {
        connectionToast = showNotification('warning', L.realtime_connection_lost, L.reconnecting)
      }
    }, 5000)
  }

  function clearConnectionNotice() {
    if (connectionNoticeTimer !== null) {
      clearTimeout(connectionNoticeTimer)
      connectionNoticeTimer = null
    }
    if (connectionToast && typeof toastr !== 'undefined') toastr.clear(connectionToast)
    connectionToast = null
  }

  /**
   * Set up handlers for various WebSocket events
   */
  function setupEventHandlers() {
    // Items list re-rendered (folder reload, live refresh): the fresh rows no
    // longer carry the injected presence badges — re-apply them from state.
    if (typeof $ !== 'undefined') {
      $(document).on('teampass:items:rendered', function() {
        rehydratePresenceIndicators()
      })
    }

    tpWs.on('connected', function(data) {
      if (data && data.user_id) {
        window.TeamPassCurrentUserId = parseInt(data.user_id, 10)
      }
      window.tpRefreshFavorites?.()
    })

    tpWs.on('user_favorites_changed', function() {
      window.tpRefreshFavorites?.(true)
    })

    // Item events
    tpWs.on('item_created', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        showNotification('success', L.new_item, '"' + escapeStoredLabel(data.label) + '" ' + L.item_created_by + ' ' + escapeHtml(data.created_by))
        announcedCreations[parseInt(data.item_id)] = Date.now()
        refreshItemsList()
      }
    })

    tpWs.on('item_updated', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        // Only the first update following the creation is folded
        var createdAt = announcedCreations[parseInt(data.item_id)]
        delete announcedCreations[parseInt(data.item_id)]
        if (createdAt === undefined || Date.now() - createdAt > CREATION_UPDATE_FOLD_MS) {
          showNotification('info', L.item_updated, '"' + escapeStoredLabel(data.label) + '" ' + L.item_updated_by + ' ' + escapeHtml(data.updated_by))
        }
        refreshItemsList()

        // If the updated item is currently being viewed, reload its details
        var currentItem = typeof store !== 'undefined' ? store.get('teampassItem') : null
        if (currentItem && parseInt(currentItem.id) === parseInt(data.item_id)) {
          // Detect if the user is actively editing this item (.form-item visible = not hidden)
          var isEditing = typeof $ !== 'undefined' && !$('.form-item').hasClass('hidden')
          if (isEditing) {
            // Warn without reloading to avoid losing unsaved changes
            toastr.remove()
            var conflictTemplate = L.item_modified_while_editing ||
              'This item was just modified by {USER}. Save or discard your changes before reloading.'
            // Keep the author visible even if a translation lost the {USER} token
            if (conflictTemplate.indexOf('{USER}') === -1) {
              conflictTemplate += ' ({USER})'
            }
            toastr.warning(
              escapeHtml(conflictTemplate)
                .replace('{USER}', function() { return escapeHtml(data.updated_by) }),
              L.conflict_warning || 'Edit conflict',
              { timeOut: 0, closeButton: true }
            )
          } else if (typeof window.refreshItemDetails === 'function') {
            toastr.remove()
            toastr.info(
              (L.item_reloading || 'Item was modified by another user and is being reloaded') +
              ' <i class="fa-solid fa-circle-notch fa-spin ml-1"></i>',
              '',
              { timeOut: 0 }
            )
            window.refreshItemDetails(parseInt(data.item_id))
          }
        }
      }
    })

    tpWs.on('folder_items_changed', function(data) {
      var folderId = Number(data.folder_id)
      if (!Number.isInteger(folderId) || folderId <= 0 || folderId !== currentFolderId) return

      var subscription = folderSubscription
      var sequence = ++folderRefreshSequence
      function stillSubscribed() {
        return folderId === currentFolderId && subscription === folderSubscription
      }
      function folderIsCurrent() {
        return stillSubscribed() && sequence === folderRefreshSequence
      }
      clearTimeout(folderRefreshTimer)
      folderRefreshTimer = setTimeout(function() {
        folderRefreshTimer = null
        if (!folderIsCurrent()) return
        showNotification('info', L.item_updated, escapeHtml(L.folder_items_changed || 'Items in this folder have changed.'))
        refreshItemsList(stillSubscribed, folderId)
        // Editors stop advertising presence. The page knows which item is still open.
        if (typeof window.refreshOpenFolderItem === 'function') {
          window.refreshOpenFolderItem(folderId, folderIsCurrent)
        }
      }, 150)
    })

    tpWs.on('item_deleted', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        showNotification('warning', L.item_deleted, '"' + escapeStoredLabel(data.label) + '" ' + L.item_deleted_by + ' ' + escapeHtml(data.deleted_by))
        refreshItemsList()
      }
    })

    tpWs.on('item_copied', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        showNotification('success', L.new_item,
          '"' + escapeStoredLabel(data.label) + '" ' + (L.item_copied_by || 'copied by') + ' ' + escapeHtml(data.copied_by))
        refreshItemsList()
      }
    })

    // Edition lock events
    tpWs.on('item_edition_started', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        showEditionLockIndicator(data.item_id, data)
      }
      // Track locked items globally
      if (!window.tpLockedItems) window.tpLockedItems = {}
      window.tpLockedItems[data.item_id] = normalizeUserIdentity(data)
      // If this item is currently open in the detail panel, show lock there too
      showEditionLockInDetailView(data.item_id, data)
    })

    tpWs.on('item_edition_stopped', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        removeEditionLockIndicator(data.item_id)
      }
      // Remove from global tracking
      if (window.tpLockedItems) {
        delete window.tpLockedItems[data.item_id]
      }
      // Remove from detail panel if visible
      removeEditionLockFromDetailView(data.item_id)
      // Notify user if they previously tried to edit this item
      if (window.tpBlockedEditItemId && window.tpBlockedEditItemId === data.item_id) {
        showNotification('success',
          L.item_now_available || 'Item available',
          (L.item_edition_released || 'Item is now available for editing') +
          ' (' + escapeHtml(getUserDisplayName(data)) + ')'
        )
        window.tpBlockedEditItemId = null
      }
    })

    tpWs.on('item_viewers_changed', function(data) {
      if (parseInt(data.folder_id) === parseInt(currentFolderId)) {
        setItemViewers(data.item_id, data.viewers || [])
      }
      updateItemViewersInDetailView(data.item_id, data.viewers || [])
    })

    // Knowledge base events
    tpWs.on('kb_created', function(data) {
      if (typeof $ !== 'undefined') {
        $(document).trigger('teampass:kb:refresh', [data])
      }
    })

    tpWs.on('kb_updated', function(data) {
      if (typeof $ !== 'undefined') {
        $(document).trigger('teampass:kb:refresh', [data])
        $(document).trigger('teampass:kb:updated', [data])
      }
    })

    tpWs.on('kb_deleted', function(data) {
      if (typeof $ !== 'undefined') {
        $(document).trigger('teampass:kb:refresh', [data])
        $(document).trigger('teampass:kb:deleted', [data])
      }
    })

    tpWs.on('kb_edition_started', function(data) {
      if (!window.tpLockedKbs) window.tpLockedKbs = {}
      window.tpLockedKbs[data.kb_id] = normalizeUserIdentity(data)
      showKbEditionLockIndicator(data.kb_id, data)
      showKbEditionLockInViewer(data.kb_id, data)
    })

    tpWs.on('kb_edition_stopped', function(data) {
      if (window.tpLockedKbs) {
        delete window.tpLockedKbs[data.kb_id]
      }
      removeKbEditionLockIndicator(data.kb_id)
      removeKbEditionLockFromViewer(data.kb_id)
      if (window.tpBlockedEditKbId && window.tpBlockedEditKbId === data.kb_id) {
        showNotification('success',
          L.kb_now_available || 'Knowledge article available',
          (L.kb_edition_released || 'Knowledge article is now available for editing') +
          ' (' + escapeHtml(getUserDisplayName(data)) + ')'
        )
        window.tpBlockedEditKbId = null
      }
    })

    tpWs.on('kb_viewers_changed', function(data) {
      setKbViewers(data.kb_id, data.viewers || [])
    })

    // Item moved event
    tpWs.on('item_moved', function(data) {
      var fromFolder = parseInt(data.from_folder_id)
      var toFolder = parseInt(data.to_folder_id)
      var current = parseInt(currentFolderId)

      if (fromFolder === current) {
        // Remove item row from the source folder view
        if (typeof $ !== 'undefined') {
          $('#list-item-row_' + data.item_id).remove()

          // If the moved item is currently open in the detail panel, warn and close it
          var $container = $('#items-details-container')
          if (!$container.hasClass('hidden') &&
              parseInt($container.data('id')) === parseInt(data.item_id)) {
            $container.find('.edition-lock-detail-badge').remove()
            $container.find('.item-view-detail-badge').remove()
            toastr.remove()
            toastr.warning(
              '"' + escapeStoredLabel(data.label) + '" ' + (L.item_moved_away || 'has been moved to another folder by') + ' ' + escapeHtml(data.moved_by),
              L.item_moved || 'Item moved',
              { timeOut: 6000, progressBar: true }
            )
            // Navigate back to the list view
            $('.but-back-to-list').first().click()
          } else {
            showNotification('info',
              L.item_moved || 'Item moved',
              '"' + escapeStoredLabel(data.label) + '" ' + (L.item_moved_by || 'moved by') + ' ' + escapeHtml(data.moved_by)
            )
          }
        }
      }

      if (toFolder === current) {
        // An item arrived in the folder we are viewing: refresh the list
        refreshItemsList()
      }
    })

    // Folder events
    tpWs.on('folder_created', function(data) {
      showNotification('success', L.new_folder, '"' + escapeStoredLabel(data.title) + '" ' + L.folder_created)
      refreshFolderTree()
    })

    tpWs.on('folder_updated', function(data) {
      showNotification('info', L.folder_updated, '"' + escapeStoredLabel(data.title) + '" ' + L.folder_has_been_updated)
      refreshFolderTree()
    })

    tpWs.on('folder_deleted', function(data) {
      showNotification('warning', L.folder_deleted, L.folder_has_been_deleted)
      refreshFolderTree()
    })

    tpWs.on('folder_permission_changed', function(data) {
      showNotification('info', L.permissions_changed, L.folder_permissions_changed)
      // May need to refresh accessible folders
      if (typeof refreshUserFolders === 'function') {
        refreshUserFolders()
      }
    })

    // Field schema events (admin operations: add/edit/delete categories and fields)
    tpWs.on('fields_updated', function(data) {
      showNotification('info',
        L.fields_updated || 'Fields updated',
        (L.fields_schema_changed || 'Field definitions were modified by') + ' ' + escapeHtml(data.changed_by || '')
      )
      // Signal items.js.php to refresh custom fields on next item open
      if (typeof $ !== 'undefined') {
        $(document).trigger('teampass:fields:updated', [data])
      }
    })

    // User events
    tpWs.on('user_keys_ready', function(data) {
      showNotification('success', L.account_ready, L.account_operational)
      // Refresh page to show full interface
      if (typeof window.location.reload === 'function') {
        setTimeout(function() {
          window.location.reload()
        }, 2000)
      }
    })

    // Task progress events
    tpWs.on('task_progress', function(data) {
      updateTaskProgress(data)
    })

    tpWs.on('task_completed', function(data) {
      handleTaskCompleted(data)
    })

    // Session events
    tpWs.on('session_expired', function(data) {
      window.tpWsSessionExpired = true
      folderRefreshSequence++
      folderSubscription = null
      showNotification('error', L.session_expired, escapeHtml(data.reason || L.please_reconnect))
      setTimeout(function() {
        window.location.href = 'includes/core/logout.php?session_expired=1'
      }, 2000)
    })

    // System events
    tpWs.on('system_maintenance', function(data) {
      showNotification('warning', L.maintenance, escapeHtml(data.message))
    })

    tpWs.on('reconnect_failed', function(failure) {
      connectionFailure = failure
      if (!pageSuspended) showConnectionFailure()
    })

  }

  function showConnectionFailure() {
    clearConnectionNotice()
    var message = L.unable_to_reconnect
    if (connectionFailure.reason === 'auth_failed') message = L.connection_auth_failed || message
    if (connectionFailure.reason === 'max_connections') message = L.connection_limit_reached || message
    if (typeof toastr !== 'undefined') {
      connectionToast = toastr.error(
        escapeHtml(message) + ' <button type="button" class="btn btn-sm btn-light">' +
          escapeHtml(L.click_to_reload || 'Reload the page') + '</button>',
        escapeHtml(L.connection_lost),
        { timeOut: 0, extendedTimeOut: 0, closeButton: true, tapToDismiss: false, escapeHtml: false,
          // The global setting makes toastr return nothing while the same notice is still fading out.
          preventDuplicates: false }
      )
      connectionToast.on('click', 'button.btn-light', function() { window.location.reload() })
    } else {
      showNotification('error', L.connection_lost, message)
    }
  }

  // Retry only idempotent requests refused because the server could not check authorization.
  function retryAuthorization(send, isCurrent, maxRetries = Infinity) {
    var generation = connectionGeneration
    var attempts = 0
    var delay = 1000
    function current() {
      return generation === connectionGeneration && tpWs.isConnectedNow() && isCurrent()
    }
    function attempt() {
      return send().catch(function(error) {
        if (!error || error.error_code !== 'auth_unavailable' || !current() || attempts >= maxRetries) {
          throw error
        }
        attempts++
        return new Promise(function(resolve) { setTimeout(resolve, delay) })
          .then(function() {
            if (!current()) throw error
            delay = Math.min(30000, delay * 2)
            return attempt()
          })
      })
    }
    return attempt()
  }

  /**
   * Subscribe to a folder for real-time updates
   */
  function subscribeToFolder(folderId, restoring) {
    folderId = Number(folderId)
    if (!Number.isInteger(folderId) || folderId <= 0) return

    if (activeItemView && parseInt(activeItemView.folderId) !== parseInt(folderId)) {
      stopItemView()
    }

    // Unsubscribe from previous folder and clear its lock indicators
    if (currentFolderId && currentFolderId !== folderId) {
      folderSubscription = null
      var previousFolderId = currentFolderId
      retryAuthorization(function() {
        return tpWs.unsubscribeFromFolder(previousFolderId)
      }, function() {
        return currentFolderId !== previousFolderId
      }, 10).catch(function() {})
      if (window.tpLockedItems) {
        Object.keys(window.tpLockedItems).forEach(function(itemId) {
          removeEditionLockIndicator(itemId)
          removeEditionLockFromDetailView(itemId)
        })
        window.tpLockedItems = {}
      }
      if (window.tpViewingItems) {
        Object.keys(window.tpViewingItems).forEach(function(itemId) {
          removeItemViewIndicator(itemId)
          removeItemViewFromDetailView(itemId)
        })
        window.tpViewingItems = {}
      }
    }

    currentFolderId = folderId
    if (!tpWs.isConnectedNow() || (folderSubscription && folderSubscription.pending)) return
    var subscription = { pending: true }
    folderSubscription = subscription

    retryAuthorization(function() {
      return tpWs.subscribeToFolder(folderId)
    }, function() {
      return folderSubscription === subscription
    })
      .then(function(response) {
        if (folderSubscription !== subscription) return
        subscription.pending = false
        tpWsDebug('[TeamPass WS] Subscribed to folder ' + folderId, 'log')
        // Sync initial lock state: show badges for items already locked in this folder
        if (response && Array.isArray(response.locked_items)) {
          if (window.tpLockedItems) {
            Object.keys(window.tpLockedItems).forEach(function(itemId) {
              removeEditionLockIndicator(itemId)
              removeEditionLockFromDetailView(itemId)
            })
          }
          window.tpLockedItems = {}
          response.locked_items.forEach(function(lock) {
            window.tpLockedItems[lock.item_id] = normalizeUserIdentity(lock)
            showEditionLockIndicator(lock.item_id, lock)
          })
        }
        if (response && Array.isArray(response.viewing_items)) {
          if (window.tpViewingItems) {
            Object.keys(window.tpViewingItems).forEach(function(itemId) {
              removeItemViewIndicator(itemId)
              removeItemViewFromDetailView(itemId)
            })
          }
          window.tpViewingItems = {}
          response.viewing_items.forEach(function(itemView) {
            setItemViewers(itemView.item_id, itemView.viewers || [])
          })
        }
        var viewedItem = activeItemView && activeItemView.folderId === folderId ? activeItemView : null
        if (viewedItem) sendStartItemView(viewedItem)
        // Check the open card before recording another item detail view.
        if (restoring) {
          var stillSubscribed = function() { return folderSubscription === subscription }
          refreshItemsList(stillSubscribed, folderId)
          if (typeof window.refreshOpenFolderItem === 'function') {
            window.refreshOpenFolderItem(folderId, stillSubscribed)
          }
        }
      })
      .catch(function() {
        if (folderSubscription !== subscription) return
        folderSubscription = null
        tpWsDebug('[TeamPass WS] Failed to subscribe to folder', 'error')
      })
  }

  /**
   * Subscribe to the global knowledge base channel for real-time updates.
   */
  function subscribeToKb(restoring) {
    kbSubscriptionRequested = true
    if (!tpWs.isConnectedNow() || kbSubscription || typeof tpWs.subscribeToKb !== 'function') return
    var subscription = {}
    kbSubscription = subscription

    retryAuthorization(function() {
      return tpWs.subscribeToKb()
    }, function() {
      return kbSubscription === subscription
    })
      .then(function(response) {
        if (kbSubscription !== subscription) return
        tpWsDebug('[TeamPass WS] Subscribed to knowledge base channel', 'log')

        if (response && Array.isArray(response.locked_kbs)) {
          if (window.tpLockedKbs) {
            Object.keys(window.tpLockedKbs).forEach(function(kbId) {
              removeKbEditionLockIndicator(kbId)
              removeKbEditionLockFromViewer(kbId)
            })
          }
          window.tpLockedKbs = {}
          response.locked_kbs.forEach(function(lock) {
            window.tpLockedKbs[lock.kb_id] = normalizeUserIdentity(lock)
            showKbEditionLockIndicator(lock.kb_id, lock)
            showKbEditionLockInViewer(lock.kb_id, lock)
          })
        }

        if (response && Array.isArray(response.viewing_kbs)) {
          if (window.tpViewingKbs) {
            Object.keys(window.tpViewingKbs).forEach(function(kbId) {
              removeKbViewIndicator(kbId)
              removeKbViewFromViewer(kbId)
            })
          }
          window.tpViewingKbs = {}
          response.viewing_kbs.forEach(function(kbView) {
            setKbViewers(kbView.kb_id, kbView.viewers || [])
          })
        }

        if (activeKbView) {
          sendStartKbView(activeKbView)
        }
        if (restoring && $ && !$('#kb-editor-card:not(.hidden)').length) {
          $(document).trigger('teampass:kb:refresh')
          if (activeKbView) {
            $(document).trigger('teampass:kb:updated', [{ kb_id: activeKbView.kbId }])
          }
        }
      })
      .catch(function() {
        if (kbSubscription !== subscription) return
        kbSubscription = null
        tpWsDebug('[TeamPass WS] Failed to subscribe to knowledge base channel', 'error')
      })
  }

  /**
   * Update connection status indicator
   */
  function updateConnectionStatus(connected) {
    var indicator = document.getElementById('ws-connection-status')
    if (!indicator) {
      // Create indicator if it doesn't exist
      indicator = document.createElement('span')
      indicator.id = 'ws-connection-status'
      indicator.style.cssText = 'position:fixed;bottom:10px;right:10px;width:10px;height:10px;' +
        'border-radius:50%;opacity:0.7;z-index:9999;transition:background-color 0.3s;'

      document.body.appendChild(indicator)
    }

    indicator.style.backgroundColor = connected ? '#28a745' : '#dc3545'
    indicator.title = connected ? (L.realtime_connected || 'Real-time: connected') : (L.realtime_disconnected || 'Real-time: disconnected')
  }

  /**
   * Show notification using Toastr or fallback
   */
  function showNotification(type, title, message, timeOut = 10000) {
    if (typeof toastr !== 'undefined') {
      return toastr[type](message, title, { timeOut: timeOut, extendedTimeOut: 3000, progressBar: true })
    } else if (typeof alertify !== 'undefined') {
      alertify[type === 'error' ? 'error' : type === 'warning' ? 'warning' : 'success'](title + ': ' + message)
    } else {
      tpWsDebug('[TeamPass WS] Notification UI is unavailable', 'log')
    }
  }

  /**
   * Refresh items list in current view
   */
  function refreshItemsList(isCurrent, folderId) {
    // Try to call existing TeamPass refresh function
    if (typeof window.refreshVisibleItems === 'function') {
      window.refreshVisibleItems(isCurrent, folderId)
    } else if (typeof window.loadItems === 'function') {
      window.loadItems()
    } else if (typeof $ !== 'undefined' && $('#items-list').length) {
      // Trigger a custom event that pages can listen to
      $(document).trigger('teampass:items:refresh')
    }
  }

  /**
   * Refresh folder tree
   */
  function refreshFolderTree() {
    if (typeof window.refreshTree === 'function') {
      window.refreshTree()
    } else if (typeof $ !== 'undefined' && $('#jstree').length) {
      $('#jstree').jstree('refresh')
    } else {
      $(document).trigger('teampass:folders:refresh')
    }
  }

  /**
   * Update task progress UI
   */
  function updateTaskProgress(data) {
    // Numeric id only: the value is written into an id attribute below.
    var progressId = 'task-progress-' + (parseInt(data.task_id, 10) || 0)

    // Try to find existing progress bar
    var progressBar = document.getElementById(progressId)

    if (!progressBar && typeof $ !== 'undefined') {
      // Create progress notification if using Toastr
      if (typeof toastr !== 'undefined' && data.percent < 100) {
        toastr.info(
          '<div class="progress"><div class="progress-bar" id="' + progressId + '" style="width:' + (parseInt(data.percent, 10) || 0) + '%"></div></div>' +
          '<small>' + escapeHtml(data.task_type) + ': ' + escapeHtml(data.progress) + '/' + escapeHtml(data.total) + '</small>',
          L.progress || 'Progress',
          { timeOut: 0, extendedTimeOut: 0, closeButton: true }
        )
      }
    } else if (progressBar) {
      progressBar.style.width = data.percent + '%'
    }

    // Trigger custom event
    $(document).trigger('teampass:task:progress', [data])
  }

  /**
   * Handle task completion
   */
  function handleTaskCompleted(data) {
    var succeeded = data.status === 'completed'
    var isItemEncryption = data.task_type === 'Item encryption'
    var title = data.task_type || L.task || 'Task'
    var message = data.message || (succeeded ? (L.operation_completed || 'Operation completed') : (L.operation_failed || 'Operation failed'))
    if (isItemEncryption) {
      title = L.item_encryption || title
      message = (succeeded ? L.item_encryption_completed : L.item_encryption_failed) || message
    }

    showNotification(succeeded ? 'success' : 'error', escapeHtml(title), escapeHtml(message), 5000)

    // Auto-refresh item details when encryption task completes for the viewed item
    if (succeeded && isItemEncryption && data.item_id && typeof window.refreshItemDetails === 'function') {
      var currentItem = typeof store !== 'undefined' ? store.get('teampassItem') : null
      if (currentItem && parseInt(currentItem.id, 10) === parseInt(data.item_id, 10)) {
        window.refreshItemDetails(data.item_id)
      }
    }

    // Trigger custom event
    $(document).trigger('teampass:task:completed', [data])
  }

  /**
   * Show lock indicator on an item row in the items list
   */
  function showEditionLockIndicator(itemId, userLogin) {
    if (typeof $ === 'undefined') return

    var $row = $('#list-item-row_' + itemId)
    if ($row.length === 0) return

    // Don't add duplicate indicator
    if ($row.find('.edition-lock-badge').length > 0) return

    var displayName = getUserDisplayName(userLogin)
    var badge = $('<span class="edition-lock-badge badge badge-warning ml-2" ' +
      'title="' + escapeAttribute((L.being_edited_by || 'Being edited by') + ' ' + displayName) + '">' +
      '<i class="fas fa-lock mr-1"></i>' + escapeHtml(displayName) +
      '</span>')

    $row.find('.list-item-row-description').first().after(badge)
  }

  /**
   * Remove lock indicator from an item row
   */
  function removeEditionLockIndicator(itemId) {
    if (typeof $ === 'undefined') return
    $('#list-item-row_' + itemId).find('.edition-lock-badge').remove()
  }

  /**
   * Show a lock indicator in the item detail panel (read-only view).
   * Displayed below the item title when another user is editing it.
   */
  function showEditionLockInDetailView(itemId, userLogin) {
    if (typeof $ === 'undefined') return
    var $container = $('#items-details-container')
    if ($container.hasClass('hidden')) return
    if (parseInt($container.data('id')) !== parseInt(itemId)) return
    // Don't add duplicate
    if ($container.find('.edition-lock-detail-badge').length > 0) return
    var displayName = getUserDisplayName(userLogin)
    var badge = $('<div class="edition-lock-detail-badge alert alert-warning py-1 px-2 mt-1 mb-0 ml-2 d-inline-block">' +
      '<i class="fas fa-lock mr-1"></i>' +
      (L.being_edited_by || 'Being edited by') + ' <strong>' + escapeHtml(displayName) + '</strong>' +
      '</div>')
    $('#card-item-label').after(badge)
  }

  /**
   * Remove the lock indicator from the item detail panel.
   */
  function removeEditionLockFromDetailView(itemId) {
    if (typeof $ === 'undefined') return
    var $container = $('#items-details-container')
    if (parseInt($container.data('id')) !== parseInt(itemId)) return
    $container.find('.edition-lock-detail-badge').remove()
  }

  function getCurrentUserId() {
    if (window.TeamPassCurrentUserId) {
      return parseInt(window.TeamPassCurrentUserId, 10)
    }
    if (typeof store !== 'undefined' && store.get('teampassUser')) {
      var user = store.get('teampassUser')
      return parseInt(user.id || user.user_id || user.userId || 0, 10)
    }
    return 0
  }

  function escapeHtml(value) {
    if (typeof $ === 'undefined') {
      return String(value || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    }
    return $('<span>').text(value || '').html()
  }

  /** Decode legacy storage entities once, then escape the label for Toastr HTML. */
  function escapeStoredLabel(value) {
    var decoder = document.createElement('template')
    var label = String(value ?? '').replace(/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/gi, function(entity) {
      // Only the matched entity reaches the inert template. Attribute parsing also
      // leaves an unknown named entity intact when it starts with a valid entity name.
      decoder.innerHTML = '<span data-entity="' + entity + '"></span>'
      return decoder.content.firstElementChild.getAttribute('data-entity')
    })
    return escapeHtml(label)
  }

  function escapeAttribute(value) {
    return escapeHtml(value).replace(/"/g, '&quot;').replace(/'/g, '&#39;')
  }

  function getUserDisplayName(user) {
    if (user && typeof user === 'object') {
      var displayName = user.user_display_name || user.display_name || user.full_name || ''
      if (!displayName && (user.user_name || user.name || user.user_lastname || user.lastname)) {
        displayName = ((user.user_name || user.name || '') + ' ' + (user.user_lastname || user.lastname || '')).replace(/\s+/g, ' ').trim()
      }
      return String(displayName || user.user_login || user.login || '').trim()
    }
    return String(user || '').trim()
  }

  function normalizeUserIdentity(user) {
    if (user && typeof user === 'object') {
      return {
        user_id: parseInt(user.user_id || user.id || 0, 10),
        user_login: String(user.user_login || user.login || ''),
        user_display_name: getUserDisplayName(user)
      }
    }

    var login = String(user || '').trim()
    return {
      user_id: 0,
      user_login: login,
      user_display_name: login
    }
  }

  function normalizeViewers(viewers) {
    var currentUserId = getCurrentUserId()
    var unique = {}

    ;(viewers || []).forEach(function(viewer) {
      var userId = parseInt(viewer.user_id || viewer.id || 0, 10)
      if (!userId || userId === currentUserId) return
      var identity = normalizeUserIdentity(viewer)
      unique[userId] = {
        user_id: userId,
        user_login: identity.user_login,
        user_display_name: identity.user_display_name
      }
    })

    return Object.keys(unique).map(function(userId) {
      return unique[userId]
    })
  }

  function buildViewerLabel(viewers) {
    if (viewers.length === 0) return ''
    if (viewers.length === 1) return getUserDisplayName(viewers[0])
    return getUserDisplayName(viewers[0]) + ' +' + (viewers.length - 1)
  }

  function setItemViewers(itemId, viewers) {
    itemId = parseInt(itemId, 10)
    if (!itemId) return

    var normalizedViewers = normalizeViewers(viewers)
    if (!window.tpViewingItems) window.tpViewingItems = {}

    if (normalizedViewers.length === 0) {
      delete window.tpViewingItems[itemId]
      removeItemViewIndicator(itemId)
      removeItemViewFromDetailView(itemId)
      return
    }

    window.tpViewingItems[itemId] = normalizedViewers
    showItemViewIndicator(itemId, normalizedViewers)
    updateItemViewersInDetailView(itemId, normalizedViewers)
  }

  function sendStartItemView(view) {
    if (!tpWs.isConnectedNow() || activeItemView !== view || view.registration) return
    var registration = {}
    view.registration = registration
    retryAuthorization(function() {
      return tpWs.send({
        action: 'start_item_view',
        data: { item_id: view.itemId, folder_id: view.folderId }
      })
    }, function() {
      return activeItemView === view && view.registration === registration
    }).catch(function() {
      if (view.registration === registration) {
        view.registration = null
        tpWsDebug('[TeamPass WS] Failed to start item view presence', 'warn')
      }
    })
  }

  function startItemView(itemId, folderId) {
    itemId = parseInt(itemId, 10)
    folderId = parseInt(folderId || currentFolderId, 10)
    if (!itemId || !folderId) return

    if (activeItemView &&
        parseInt(activeItemView.itemId) === itemId &&
        parseInt(activeItemView.folderId) === folderId) {
      sendStartItemView(activeItemView)
      return
    }

    var previousItemView = activeItemView
    var view = { itemId: itemId, folderId: folderId, registration: null }
    activeItemView = view

    var start = function() {
      sendStartItemView(view)
    }

    if (previousItemView && tpWs.isConnectedNow()) {
      tpWs.send({
        action: 'stop_item_view',
        data: {
          item_id: parseInt(previousItemView.itemId, 10),
          folder_id: parseInt(previousItemView.folderId, 10)
        }
      }).then(start, start)
    } else {
      start()
    }
  }

  function stopItemView(itemId) {
    itemId = itemId ? parseInt(itemId, 10) : null
    if (!activeItemView) return
    if (itemId && parseInt(activeItemView.itemId) !== itemId) return

    var previousItemView = activeItemView
    activeItemView = null

    if (!tpWs.isConnectedNow()) return
    tpWs.send({
      action: 'stop_item_view',
      data: {
        item_id: parseInt(previousItemView.itemId, 10),
        folder_id: parseInt(previousItemView.folderId, 10)
      }
    }).catch(function() {
      tpWsDebug('[TeamPass WS] Failed to stop item view presence', 'warn')
    })
  }

  /**
   * Show consultation presence on an item row in the items list.
   */
  function showItemViewIndicator(itemId, viewers) {
    if (typeof $ === 'undefined') return

    var $row = $('#list-item-row_' + itemId)
    if ($row.length === 0) return

    removeItemViewIndicator(itemId)

    var names = viewers.map(function(viewer) {
      return getUserDisplayName(viewer)
    })
    var label = buildViewerLabel(viewers)
    var badge = $('<span class="item-view-badge badge badge-success ml-2" ' +
      'title="' + escapeAttribute((L.item_viewed_by || 'Viewed by') + ' ' + names.join(', ')) + '">' +
      '<i class="fa-regular fa-eye mr-1"></i>' + escapeHtml(label) +
      '</span>')

    $row.find('.list-item-row-description').first().after(badge)
  }

  function removeItemViewIndicator(itemId) {
    if (typeof $ === 'undefined') return
    $('#list-item-row_' + itemId).find('.item-view-badge').remove()
  }

  /**
   * Re-apply presence badges (edition locks + viewers) on the current rows.
   *
   * An in-place items-list refresh redraws every row and wipes the injected
   * badges while the tracked state (tpLockedItems / tpViewingItems) is still
   * valid — rehydrate from that state instead of waiting for the next live
   * event. Triggered by 'teampass:items:rendered' from the items page.
   */
  function rehydratePresenceIndicators() {
    if (typeof $ === 'undefined') return
    if (window.tpLockedItems) {
      Object.keys(window.tpLockedItems).forEach(function(itemId) {
        showEditionLockIndicator(itemId, window.tpLockedItems[itemId])
      })
    }
    if (window.tpViewingItems) {
      Object.keys(window.tpViewingItems).forEach(function(itemId) {
        showItemViewIndicator(parseInt(itemId, 10), window.tpViewingItems[itemId])
      })
    }
  }

  function updateItemViewersInDetailView(itemId, viewers) {
    var normalizedViewers = normalizeViewers(viewers)
    if (normalizedViewers.length === 0) {
      removeItemViewFromDetailView(itemId)
      return
    }
    showItemViewInDetailView(itemId, normalizedViewers)
  }

  /**
   * Show consultation presence in the item detail panel.
   */
  function showItemViewInDetailView(itemId, viewers) {
    if (typeof $ === 'undefined') return
    var $container = $('#items-details-container')
    if ($container.hasClass('hidden')) return
    if (parseInt($container.data('id')) !== parseInt(itemId)) return

    removeItemViewFromDetailView(itemId)

    var names = viewers.map(function(viewer) {
      return getUserDisplayName(viewer)
    })
    var badge = $('<div class="item-view-detail-badge alert alert-success py-1 px-2 mt-1 mb-0 ml-2 d-inline-block">' +
      '<i class="fa-regular fa-eye mr-1"></i>' +
      (L.item_viewed_by || 'Viewed by') + ' <strong>' + escapeHtml(names.join(', ')) + '</strong>' +
      '</div>')
    var $lockBadge = $container.find('.edition-lock-detail-badge').last()
    if ($lockBadge.length > 0) {
      $lockBadge.after(badge)
    } else {
      $('#card-item-label').after(badge)
    }
  }

  function removeItemViewFromDetailView(itemId) {
    if (typeof $ === 'undefined') return
    var $container = $('#items-details-container')
    if (itemId && parseInt($container.data('id')) !== parseInt(itemId)) return
    $container.find('.item-view-detail-badge').remove()
  }

  function showKbEditionLockIndicator(kbId, userLogin) {
    if (typeof $ === 'undefined') return
    kbId = parseInt(kbId, 10)
    if (!kbId) return

    var $entry = $('.tp-kb-list-entry[data-kb-id="' + kbId + '"]').first()
    if ($entry.length === 0) return
    if ($entry.find('.kb-edition-lock-badge').length > 0) return

    var displayName = getUserDisplayName(userLogin)
    var badge = $('<span class="kb-edition-lock-badge badge badge-warning ml-2" ' +
      'title="' + escapeAttribute((L.being_edited_by || 'Being edited by') + ' ' + displayName) + '">' +
      '<i class="fas fa-lock mr-1"></i>' + escapeHtml(displayName) +
      '</span>')

    $entry.find('.tp-kb-list-entry-title').first().after(badge)
  }

  function removeKbEditionLockIndicator(kbId) {
    if (typeof $ === 'undefined') return
    $('.tp-kb-list-entry[data-kb-id="' + parseInt(kbId, 10) + '"]').find('.kb-edition-lock-badge').remove()
  }

  function showKbEditionLockInViewer(kbId, userLogin) {
    if (typeof $ === 'undefined') return
    var $viewer = $('#kb-viewer-card')
    if ($viewer.hasClass('hidden')) return
    if (parseInt($viewer.data('id')) !== parseInt(kbId)) return
    if ($viewer.find('.kb-edition-lock-detail-badge').length > 0) return

    var displayName = getUserDisplayName(userLogin)
    var badge = $('<span class="kb-edition-lock-detail-badge badge badge-warning mr-2">' +
      '<i class="fas fa-lock mr-1"></i>' +
      (L.being_edited_by || 'Being edited by') + ' <strong>' + escapeHtml(displayName) + '</strong>' +
      '</span>')

    $('#kb-viewer-author').before(badge)
  }

  function removeKbEditionLockFromViewer(kbId) {
    if (typeof $ === 'undefined') return
    var $viewer = $('#kb-viewer-card')
    if (kbId && parseInt($viewer.data('id')) !== parseInt(kbId)) return
    $viewer.find('.kb-edition-lock-detail-badge').remove()
  }

  function setKbViewers(kbId, viewers) {
    kbId = parseInt(kbId, 10)
    if (!kbId) return

    var normalizedViewers = normalizeViewers(viewers)
    if (!window.tpViewingKbs) window.tpViewingKbs = {}

    if (normalizedViewers.length === 0) {
      delete window.tpViewingKbs[kbId]
      removeKbViewIndicator(kbId)
      removeKbViewFromViewer(kbId)
      return
    }

    window.tpViewingKbs[kbId] = normalizedViewers
    showKbViewIndicator(kbId, normalizedViewers)
    showKbViewInViewer(kbId, normalizedViewers)
  }

  function showKbViewIndicator(kbId, viewers) {
    if (typeof $ === 'undefined') return

    var $entry = $('.tp-kb-list-entry[data-kb-id="' + kbId + '"]').first()
    if ($entry.length === 0) return

    removeKbViewIndicator(kbId)

    var names = viewers.map(function(viewer) {
      return getUserDisplayName(viewer)
    })
    var label = buildViewerLabel(viewers)
    var badge = $('<span class="kb-view-badge badge badge-success ml-2" ' +
      'title="' + escapeAttribute((L.kb_viewed_by || L.item_viewed_by || 'Viewed by') + ' ' + names.join(', ')) + '">' +
      '<i class="fa-regular fa-eye mr-1"></i>' + escapeHtml(label) +
      '</span>')

    var $lockBadge = $entry.find('.kb-edition-lock-badge').last()
    if ($lockBadge.length > 0) {
      $lockBadge.after(badge)
    } else {
      $entry.find('.tp-kb-list-entry-title').first().after(badge)
    }
  }

  function removeKbViewIndicator(kbId) {
    if (typeof $ === 'undefined') return
    $('.tp-kb-list-entry[data-kb-id="' + parseInt(kbId, 10) + '"]').find('.kb-view-badge').remove()
  }

  function showKbViewInViewer(kbId, viewers) {
    if (typeof $ === 'undefined') return
    var $viewer = $('#kb-viewer-card')
    if ($viewer.hasClass('hidden')) return
    if (parseInt($viewer.data('id')) !== parseInt(kbId)) return

    removeKbViewFromViewer(kbId)

    var names = viewers.map(function(viewer) {
      return getUserDisplayName(viewer)
    })
    var badge = $('<span class="kb-view-detail-badge badge badge-success mr-2">' +
      '<i class="fa-regular fa-eye mr-1"></i>' +
      (L.kb_viewed_by || L.item_viewed_by || 'Viewed by') + ' <strong>' + escapeHtml(names.join(', ')) + '</strong>' +
      '</span>')

    var $lockBadge = $viewer.find('.kb-edition-lock-detail-badge').last()
    if ($lockBadge.length > 0) {
      $lockBadge.after(badge)
    } else {
      $('#kb-viewer-author').before(badge)
    }
  }

  function removeKbViewFromViewer(kbId) {
    if (typeof $ === 'undefined') return
    var $viewer = $('#kb-viewer-card')
    if (kbId && parseInt($viewer.data('id')) !== parseInt(kbId)) return
    $viewer.find('.kb-view-detail-badge').remove()
  }

  function sendStartKbView(view) {
    if (!tpWs.isConnectedNow() || activeKbView !== view || view.registration) return
    var registration = {}
    view.registration = registration
    retryAuthorization(function() {
      return tpWs.send({ action: 'start_kb_view', data: { kb_id: view.kbId } })
    }, function() {
      return activeKbView === view && view.registration === registration
    }).catch(function() {
      if (view.registration === registration) {
        view.registration = null
        tpWsDebug('[TeamPass WS] Failed to start KB view presence', 'warn')
      }
    })
  }

  function startKbView(kbId) {
    kbId = parseInt(kbId, 10)
    if (!kbId) return

    if (activeKbView && parseInt(activeKbView.kbId) === kbId) {
      sendStartKbView(activeKbView)
      return
    }

    var previousKbView = activeKbView
    var view = { kbId: kbId, registration: null }
    activeKbView = view

    var start = function() {
      sendStartKbView(view)
    }

    if (previousKbView && tpWs.isConnectedNow()) {
      tpWs.send({
        action: 'stop_kb_view',
        data: {
          kb_id: parseInt(previousKbView.kbId, 10)
        }
      }).then(start, start)
    } else {
      start()
    }
  }

  function stopKbView(kbId) {
    kbId = kbId ? parseInt(kbId, 10) : null
    if (!activeKbView) return
    if (kbId && parseInt(activeKbView.kbId) !== kbId) return

    var previousKbView = activeKbView
    activeKbView = null

    if (!tpWs.isConnectedNow()) return
    tpWs.send({
      action: 'stop_kb_view',
      data: {
        kb_id: parseInt(previousKbView.kbId, 10)
      }
    }).catch(function() {
      tpWsDebug('[TeamPass WS] Failed to stop KB view presence', 'warn')
    })
  }

  /**
   * Refresh user folders after a permission change
   *
   * Triggers a custom jQuery event that items.js.php listens to.
   * This avoids scope/timing issues since items.js.php has direct
   * access to refreshVisibleFolders(), store, and jstree.
   */
  function refreshUserFolders() {
    if (typeof $ !== 'undefined') {
      $(document).trigger('teampass:permissions:refresh')
    }
  }

  // Expose functions globally
  window.tpWsSubscribeToFolder = subscribeToFolder
  window.tpWsShowNotification = showNotification
  window.tpWsShowEditionLock = showEditionLockIndicator
  window.tpWsRemoveEditionLock = removeEditionLockIndicator
  window.tpWsShowEditionLockDetail = showEditionLockInDetailView
  window.tpWsRemoveEditionLockDetail = removeEditionLockFromDetailView
  window.tpWsStartItemView = startItemView
  window.tpWsStopItemView = stopItemView
  window.tpWsSetItemViewers = setItemViewers
  window.tpWsRemoveItemView = removeItemViewIndicator
  window.tpWsRemoveItemViewDetail = removeItemViewFromDetailView
  window.tpWsSubscribeToKb = subscribeToKb
  window.tpWsShowKbEditionLock = showKbEditionLockIndicator
  window.tpWsRemoveKbEditionLock = removeKbEditionLockIndicator
  window.tpWsShowKbEditionLockDetail = showKbEditionLockInViewer
  window.tpWsRemoveKbEditionLockDetail = removeKbEditionLockFromViewer
  window.tpWsStartKbView = startKbView
  window.tpWsStopKbView = stopKbView
  window.tpWsSetKbViewers = setKbViewers
  window.tpWsRemoveKbView = removeKbViewIndicator
  window.tpWsRemoveKbViewDetail = removeKbViewFromViewer
  window.refreshUserFolders = refreshUserFolders

  // Initialize when DOM is ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init)
  } else {
    init()
  }

})(window, typeof jQuery !== 'undefined' ? jQuery : null);

function tpWsDebug(msg, logType = 'log') {
  if (debugJavascript) {
    logType === 'error' ? console.error(msg) : logType === 'warn' ? console.warn(msg) : console.log(msg)
  }
}
