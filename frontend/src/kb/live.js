// Live updates of the knowledge base: who writes, who reads, what changed. The events only say what
// to read again: rights and contents always come from the usual handler.

import { personName } from '../shared/socket.js'

const RETRY = 5000
const NOTICE = 5000

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/kb_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @returns {{start: function(): void, tick: function(): Promise<void>}}
 */
export function createLive (state, config, env, page) {
  const { texts } = config
  const { live } = state
  const wanted = { list: false, article: false }
  let client = null
  let downSince = 0
  let wasConnected = false
  let followed = false
  let retryAt = 0
  let viewed = 0
  let busy = false

  const setLock = lock => { live.locks[Number(lock.kb_id)] = personName(lock) }

  const setViewers = (id, viewers) => {
    const names = viewers.filter(viewer => Number(viewer.user_id) !== config.user.id).map(personName)
    if (names.length > 0) {
      live.viewers[id] = names
    } else {
      delete live.viewers[id]
    }
  }

  const changed = data => {
    wanted.list = true
    wanted.article ||= Number(data.kb_id) === state.article?.id
  }

  const events = {
    kb_created: changed,
    kb_updated: changed,
    kb_deleted: changed,
    kb_edition_started: data => {
      if (Number(data.user_id) !== config.user.id) {
        setLock(data)
      }
    },
    kb_edition_stopped: data => {
      const id = Number(data.kb_id)
      delete live.locks[id]
      // Whoever was refused the editor is told that it is free
      if (state.refusedId === id) {
        state.refusedId = 0
        env.notify('info', texts.kb_now_available, texts.kb_edition_released)
      }
    },
    kb_viewers_changed: data => setViewers(Number(data.kb_id), data.viewers ?? []),
    session_expired: () => page.syncSession(),
    reconnect_failed: () => {
      live.failed = true
      page.syncSession()
    }
  }

  const start = () => {
    client = config.live && client === null ? env.connectLive(config.live) : client
    if (client === null) {
      return
    }
    downSince = env.now()
    for (const [name, handler] of Object.entries(events)) {
      client.on(name, handler)
    }
    client.onOpen(() => {
      downSince = 0
      live.failed = live.lost = false
      // Whatever happened meanwhile was not told
      wanted.list = wanted.article = wasConnected
      wasConnected = true
    })
    client.onClose(() => {
      downSince ||= env.now()
      followed = false
      retryAt = viewed = 0
      live.locks = {}
      live.viewers = {}
    })
    client.connect().catch(() => {})
  }

  const follow = () => {
    if (followed || env.now() < retryAt) {
      return
    }
    followed = true
    client.subscribeToKb().then(answer => {
      live.locks = {}
      live.viewers = {}
      answer.locked_kbs?.forEach(setLock)
      answer.viewing_kbs?.forEach(view => setViewers(Number(view.kb_id), view.viewers ?? []))
    }).catch(() => {
      followed = false
      retryAt = env.now() + RETRY
    })
  }

  // Whoever modifies the article is told by the lock, not as a reader
  const showPresence = () => {
    const id = state.form === null ? state.article?.id ?? 0 : 0
    if (id === viewed) {
      return
    }
    const previous = viewed
    viewed = id
    client.send(id > 0
      ? { action: 'start_kb_view', data: { kb_id: id } }
      : { action: 'stop_kb_view', data: { kb_id: previous } }
    ).catch(() => {})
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
    if (wanted.list) {
      wanted.list = false
      await page.load()
    }
    // The editor keeps what it was opened with: nobody else can write meanwhile
    if (wanted.article && state.form === null && !state.commenting) {
      wanted.article = false
      await page.refreshArticle()
    }
    busy = false
  }

  return { start, tick }
}
