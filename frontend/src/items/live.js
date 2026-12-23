// Live updates: what the other users do reaches the page through the WebSocket daemon.
// Like flow.js, this file never touches the DOM. The events only say what to read again: rights and
// contents always come from the usual handlers. Everything is done in tick(), once a second, so
// that a burst of events is read once.

const RETRY = 5000
const NOTICE = 5000

const nameOf = user => String(user.user_display_name || user.user_login || '').trim()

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
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @returns {{start: function(): void, tick: function(): Promise<void>}}
 */
export function createLive (state, config, env, page) {
  const { texts } = config
  const { live } = state
  let client = null
  let downSince = 0
  let wasConnected = false
  let busy = false
  // Folders followed on this connection: id => time of the next try, 0 when it is done
  let followed = new Map()
  let viewed = 0
  const wanted = { list: false, folders: false, item: false, bell: false }

  // ---------------------------------------------------------------- who does what

  const setLock = (id, folder, name) => {
    live.locks[id] = { folder, name }
  }

  const setViewers = (id, folder, viewers) => {
    const names = viewers.filter(viewer => Number(viewer.user_id) !== config.user.id).map(nameOf)
    if (names.length > 0) {
      live.viewers[id] = { folder, names }
    } else {
      delete live.viewers[id]
    }
  }

  const forget = folder => {
    for (const list of [live.locks, live.viewers]) {
      for (const id of Object.keys(list)) {
        if (folder === undefined || list[id].folder === folder) {
          delete list[id]
        }
      }
    }
  }

  // ---------------------------------------------------------------- events

  const itemChanged = (id, ...folders) => {
    wanted.item ||= id === state.openId || id === state.form?.id
    wanted.list ||= state.searching ? state.rows.some(row => row.id === id) : folders.includes(state.folderId)
  }

  const everything = () => {
    wanted.list = wanted.folders = wanted.item = wanted.bell = true
  }

  const onItem = data => itemChanged(Number(data.item_id), Number(data.folder_id))
  const onFolder = () => { wanted.folders = true }
  const onInbox = () => { wanted.bell = true }

  const events = {
    item_created: onItem,
    item_updated: onItem,
    item_deleted: onItem,
    item_copied: data => itemChanged(Number(data.new_item_id), Number(data.folder_id)),
    item_moved: data => {
      const id = Number(data.item_id)
      itemChanged(id, Number(data.from_folder_id), Number(data.to_folder_id))
      wanted.folders = true
      if (state.item?.id === id) {
        state.item.folder = Number(data.to_folder_id)
        viewed = 0
      }
    },
    folder_items_changed: data => {
      const folder = Number(data.folder_id)
      wanted.item ||= folder === state.item?.folder || (state.form?.id ?? 0) > 0
      wanted.list ||= state.searching ? state.rows.some(row => row.folder === folder) : folder === state.folderId
    },
    item_edition_started: data => {
      if (Number(data.user_id) !== config.user.id) {
        setLock(Number(data.item_id), Number(data.folder_id), nameOf(data))
      }
    },
    item_edition_stopped: data => { delete live.locks[Number(data.item_id)] },
    item_viewers_changed: data => setViewers(Number(data.item_id), Number(data.folder_id), data.viewers ?? []),
    folder_created: onFolder,
    folder_updated: onFolder,
    folder_deleted: onFolder,
    folder_permission_changed: () => {
      // The daemon drops what is no longer allowed, and may now accept what it refused
      followed = new Map()
      everything()
    },
    user_favorites_changed: () => { wanted.list = true },
    fields_updated: () => env.notify('info', texts.ws_fields_updated, texts.ws_click_to_reload, env.reload),
    task_completed: data => {
      onInbox()
      // The keys of the opened item are ready
      if (Number(data.item_id) === state.openId && state.item?.ready === false) {
        state.item.revision = ''
        wanted.item = true
      }
    },
    security_nudge: onInbox,
    user_keys_ready: onInbox,
    // The event concerns every browser of the account: the server tells whether this one is over
    session_expired: () => page.syncSession(),
    reconnect_failed: () => {
      live.failed = true
      page.syncSession()
    }
  }

  // ---------------------------------------------------------------- connection

  const start = () => {
    if (client !== null) {
      return
    }
    client = !config.live ? null : env.connectLive(config.live)
    if (client === null) {
      return
    }
    downSince = env.now()
    for (const [name, handler] of Object.entries(events)) {
      client.on(name, handler)
    }
    client.onOpen(() => {
      downSince = 0
      live.lost = live.failed = false
      if (wasConnected) {
        // Whatever happened meanwhile was not told
        everything()
      }
      wasConnected = true
    })
    client.onClose(() => {
      downSince ||= env.now()
      followed = new Map()
      viewed = 0
      forget()
    })
    client.connect().catch(() => {})
  }

  // Only a server that could not check the rights is worth another try
  const retryAt = error => error?.error_code === 'auth_unavailable' || error instanceof Error ? env.now() + RETRY : Infinity

  const follow = () => {
    const folders = new Set([state.searching ? 0 : state.folderId, state.item?.folder ?? 0])
    const current = followed
    for (const id of current.keys()) {
      if (!folders.has(id)) {
        current.delete(id)
        forget(id)
        client.unsubscribeFromFolder(id).catch(() => {})
      }
    }
    for (const id of folders) {
      if (id === 0 || page.folder(id)?.blocked === true || env.now() < (current.get(id) ?? 0) || current.get(id) === 0) {
        continue
      }
      current.set(id, 0)
      client.subscribeToFolder(id).then(answer => {
        if (current !== followed || !current.has(id)) return
        forget(id)
        for (const lock of answer.locked_items ?? []) {
          setLock(Number(lock.item_id), id, nameOf(lock))
        }
        for (const view of answer.viewing_items ?? []) {
          setViewers(Number(view.item_id), id, view.viewers ?? [])
        }
      }).catch(error => {
        if (current.has(id)) {
          current.set(id, retryAt(error))
        }
      })
    }
  }

  // Whoever modifies the item is told by the lock, not as a reader
  const showPresence = () => {
    const id = state.form === null && state.item && !state.item.denied ? state.item.id : 0
    if (id === viewed) {
      return
    }
    const previous = viewed
    viewed = id
    // Starting another view ends the one before
    client.send(id > 0
      ? { action: 'start_item_view', data: { item_id: id } }
      : { action: 'stop_item_view', data: { item_id: previous } }
    ).catch(() => {})
  }

  // ---------------------------------------------------------------- reading again

  const checkItem = async () => {
    const form = state.form
    const item = state.item
    const id = form !== null ? form.id : item?.id ?? 0
    if (id === 0 || (form === null && item.denied)) {
      return
    }
    const same = () => state.form === form && state.item === item
    let revision
    try {
      revision = (await page.ask('refreshItemAttachments', null, { id })).item_revision
    } catch (error) {
      if (error.answer?.view_unavailable !== true || !same()) {
        return
      }
      if (form !== null) {
        form.changed = texts.ws_item_unavailable
        return
      }
      page.closeItem()
      env.notify('warning', texts.ws_item_unavailable)
      return
    }
    if (!same()) {
      return
    }
    if (form !== null) {
      if (revision !== form.revision && !form.saving && form.sending === 0) {
        form.changed = texts.ws_item_draft_conflict
      }
    } else if (revision !== item.revision) {
      await page.reloadItem()
      env.notify('info', texts.ws_item_reloading)
    }
  }

  const free = {
    list: () => !state.listLoading,
    folders: () => state.foldersReady,
    // A window about the item keeps what it was opened with
    item: () => state.dialog === null && !state.itemLoading &&
      (state.form === null || (!state.form.loading && !state.form.saving && state.form.sending === 0)),
    bell: () => true
  }
  const work = {
    folders: page.refreshFolders,
    list: page.refreshList,
    item: checkItem,
    bell: page.loadBell
  }

  const tick = async () => {
    if (client === null) {
      return
    }
    live.lost = live.failed || (downSince > 0 && env.now() - downSince >= NOTICE)
    if (client.isConnectedNow()) {
      follow()
      showPresence()
    }
    if (busy) {
      return
    }
    busy = true
    try {
      for (const name of Object.keys(work)) {
        if (wanted[name] && free[name]()) {
          wanted[name] = false
          await work[name]()
        }
      }
    } catch (error) {
      // Read again with the next event
    } finally {
      busy = false
    }
  }

  return { start, tick }
}
