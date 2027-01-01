// Notifications and quick access: two lists kept by the server and shared with the classic page.
// Like flow.js, this file never touches the DOM.

const MAIN = 'sources/main.queries.php'
const SCOPES = ['recent', 'frequent', 'starred']

/**
 * Turn a stored notification into what the page shows.
 *
 * @param {object} row Row of notifications_list
 * @param {object} texts Texts of the page
 * @param {function(string): string} decode Entity decoder
 * @returns {object|null} null for a type the page does not know
 */
export function readNotification (row, texts, decode) {
  const payload = row.payload ?? {}
  const number = key => Number.parseInt(payload[key], 10) || 0
  const shown = {
    security_nudge: () => ({
      title: texts.notification_theme_security,
      detail: texts.notification_type_security_nudge.replace('%s', number('total')),
      link: 'index.php?page=dashboard'
    }),
    user_keys_ready: () => ({ title: texts.notification_theme_keys, detail: texts.notification_type_user_keys_ready }),
    task_completed: () => {
      const subject = decode(payload.item_label || payload.task_type)
      const status = payload.status === 'failed' ? texts.notification_type_task_failed : texts.notification_type_task_completed
      return {
        title: payload.item_label ? texts.notification_theme_item_encryption : texts.notification_theme_task,
        detail: subject ? `${subject} — ${status}` : status
      }
    },
    folder_permission_changed: () => ({
      title: texts.notification_theme_permission, detail: texts.notification_type_folder_permission_changed
    }),
    local_password_expiring: () => {
      const days = number('days_remaining')
      return {
        title: texts.notification_theme_password,
        detail: days <= 0
          ? texts.notification_type_local_password_expired
          : days === 1
            ? texts.notification_type_local_password_expires_tomorrow
            : texts.notification_type_local_password_expiring.replace('%s', days),
        link: 'index.php?page=profile'
      }
    },
    kb_article_created: () => ({
      title: texts.notification_theme_kb,
      detail: texts.notification_type_kb_article_created.replace('%s', () => decode(payload.label)),
      link: 'index.php?page=kb' + (number('kb_id') > 0 ? '&id=' + number('kb_id') : '')
    }),
    new_device_login: () => ({
      title: texts.notification_theme_sign_in,
      detail: texts.notification_type_new_device_login.replace(
        '%s', () => [decode(payload.browser) || texts.new_device_unknown_browser, decode(payload.ip)].filter(Boolean).join(' — ')
      ),
      link: 'index.php?page=profile'
    })
  }
  if (!Object.hasOwn(shown, row.type)) {
    return null
  }
  return { link: '', ...shown[row.type](), id: Number(row.id), date: Number(row.created_at) || 0, read: Number(row.is_read) === 1 }
}

/**
 * @param {number} date Seconds
 * @param {number} now Seconds
 * @param {string} language Language of the page
 * @returns {string} Such as "2 hours ago", '' without a date
 */
export function relativeTime (date, now, language) {
  if (!date) {
    return ''
  }
  const seconds = Math.max(0, Math.round(now - date))
  const [unit, size] = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]
    .find(one => seconds >= one[1]) ?? ['second', 1]
  return new Intl.RelativeTimeFormat(language, { numeric: 'auto' }).format(-Math.floor(seconds / size), unit)
}

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @returns {object} Actions of the two panels
 */
export function createPanels (state, config, env, page) {
  const { texts, settings } = config
  const { bell, quick } = state
  let bellRequest = 0
  let quickRequest = 0

  const ask = (type, data = null) => page.ask(type, data, { type_category: 'action_user' }, MAIN)

  // ---------------------------------------------------------------- notifications

  const loadBell = async () => {
    if (!settings.notifications) {
      return
    }
    const turn = ++bellRequest
    try {
      const answer = await ask('notifications_list')
      if (turn === bellRequest) {
        bell.unread = Number(answer.unread) || 0
        bell.rows = (answer.rows ?? []).map(row => readNotification(row, texts, env.decodeEntities)).filter(Boolean)
      }
    } catch (error) {
      // Asked again two minutes later
    }
  }

  const markRead = async data => {
    // An older list must not bring back what was just read
    bellRequest++
    try {
      const answer = await ask('notifications_mark_read', data)
      bell.unread = Number(answer.unread) || 0
      for (const row of bell.rows) {
        row.read ||= data.all === true || data.ids.includes(row.id)
      }
    } catch (error) {
      page.report(error)
    }
  }

  const readAll = () => markRead({ all: true })

  const openNotification = async row => {
    if (!row.read) {
      await markRead({ ids: [row.id] })
    }
    if (row.link) {
      env.navigate(row.link)
    }
  }

  // ---------------------------------------------------------------- quick access

  const loadQuick = async scope => {
    const turn = ++quickRequest
    if (scope !== quick.scope) {
      quick.rows = []
    }
    quick.scope = scope
    quick.loading = true
    quick.problem = ''
    try {
      const raw = await env.post(MAIN, {
        type: 'refresh_list_items_seen',
        type_category: 'action_user',
        data: env.codec.encode({ scope }, config.sessionKey),
        key: config.sessionKey
      })
      const answer = page.read(raw, text => JSON.parse(text))
      if (answer.error !== '') {
        throw new Error(env.toText(answer.error))
      }
      if (turn === quickRequest) {
        quick.rows = Object.values(answer.html_json ?? {}).map(row => ({
          id: Number(row.id),
          folder: Number(row.tree_id),
          label: String(row.label),
          login: String(row.login ?? ''),
          path: String(row.folder ?? ''),
          icon: String(row.icon ?? ''),
          metric: Number(row.metric) || 0
        }))
      }
    } catch (error) {
      if (turn === quickRequest && !page.isOver(error)) {
        quick.rows = []
        quick.problem = texts.server_answer_error
      }
    }
    if (turn === quickRequest) {
      quick.loading = false
    }
  }

  const openQuick = () => {
    const last = env.rememberedScope()
    quick.open = true
    return loadQuick(SCOPES.includes(last) && (last !== 'starred' || settings.favorites) ? last : 'recent')
  }

  const chooseScope = scope => {
    env.rememberScope(scope)
    return loadQuick(scope)
  }

  const closeQuick = () => {
    quick.open = false
  }

  return { loadBell, readAll, openNotification, openQuick, chooseScope, closeQuick }
}
