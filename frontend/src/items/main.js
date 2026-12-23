import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createItemsFlow, createItemsState } from './flow.js'
import { isDirty } from './form.js'
import { socketUrl } from './live.js'
import { createNotices } from './notice.js'
import { reduceImage, sendFile } from './upload.js'
import { createCodec, get, post, postForm } from '../shared/server.js'
import { decodeEntities, toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
for (const key of Object.keys(config.texts)) {
  config.texts[key] = toText(config.texts[key])
}
for (const entry of config.menu.flat()) {
  entry.label = toText(entry.label)
}

// Same cookie as the classic pages, which follow the system until the user chooses
if (!/(?:^|; )teampass_theme=/.test(document.cookie)) {
  document.documentElement.classList.toggle('dark', window.matchMedia('(prefers-color-scheme: dark)').matches)
}

const store = window.store
const shell = { toast: null, confirmLeave: null }
const notices = createNotices(() => shell.toast)
window.toastr = notices.toastr
window.TRANSLATIONS_CLIPBOARD = {
  clipboard_cleared: config.texts.clipboard_cleared,
  unable_to_clear_clipboard: config.texts.unable_to_clear_clipboard,
  clipboard_unsafe: config.texts.clipboard_unsafe,
  clipboard_clear_now: config.texts.clipboard_clear_now
}

const fromBase64 = value => {
  const bytes = Uint8Array.from(atob(String(value ?? '')), character => character.charCodeAt(0))
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes)
  } catch (error) {
    // Values written before the Unicode versions of TeamPass
    return new TextDecoder('windows-1252').decode(bytes)
  }
}

const toBase64 = value => {
  let binary = ''
  for (const byte of new TextEncoder().encode(value)) {
    binary += String.fromCharCode(byte)
  }
  return btoa(binary)
}

// Same fair draw for every value: the last numbers of the range would come out more often
const random = below => {
  const limit = Math.floor(2 ** 32 / below) * below
  const draw = new Uint32Array(1)
  do {
    crypto.getRandomValues(draw)
  } while (draw[0] >= limit)
  return draw[0] % below
}

// The measure of the classic page and of the server, too heavy to load before a form is open
let measureScript = null
const loadMeasure = () => {
  measureScript ??= new Promise(resolve => {
    const script = document.createElement('script')
    script.src = config.strengthScript
    script.onload = script.onerror = resolve
    document.head.append(script)
  })
  return measureScript
}
const measure = password => {
  try {
    // Beyond this length the measure is slow and changes nothing
    const { score, guesses } = window.zxcvbn(password.slice(0, 100))
    return { score, bits: Math.round(Math.log2(guesses)) }
  } catch (error) {
    // Not loaded
    return { score: -1, bits: 0 }
  }
}

// An upload refused by the server carries its reason in the body
const upload = async (file, fields, progress, wanted) => {
  try {
    return await sendFile(postForm, await reduceImage(file, config.settings.imageLimits), file.name, fields, progress, wanted)
  } catch (error) {
    if (error.answer) {
      try {
        error.reason = JSON.parse(error.answer).error.message
      } catch (unreadable) {
        // Not an answer of TeamPass
      }
    }
    throw error
  }
}

// Scripts of the classic page: the cards are encrypted the same way on both, and the clipboard is
// shared with it
/* global ClipboardCleaner */
const cards = config.cards && window.tpPaymentCards && {
  tools: window.tpPaymentCards,
  passkeys: window.tpWebauthnLogin,
  crypto: window.crypto,
  // Sent even while the page is being left
  lock: data => {
    fetch('sources/payment_cards.queries.php', {
      method: 'POST',
      body: new URLSearchParams({ key: config.sessionKey, data: JSON.stringify(data) }),
      keepalive: true
    }).catch(() => {})
  },
  copy: async (value, clearAfter) => {
    try {
      const text = value.then(number => new Blob([number], { type: 'text/plain' }))
      await navigator.clipboard.write([new ClipboardItem({ 'text/plain': text })])
      ClipboardCleaner.recordCopy(clearAfter)
      return true
    } catch (error) {
      return false
    }
  }
}

const placeOf = () => {
  const query = new URLSearchParams(window.location.search)
  const number = name => Number.parseInt(query.get(name), 10) || 0
  const folder = number('group')
  return history.state?.tpItems ?? { folder, item: number('id'), itemFolder: folder, query: '' }
}

const collator = new Intl.Collator(document.documentElement.lang || undefined, { numeric: true, sensitivity: 'base' })
const codec = createCodec(config.encrypted)
const state = reactive(createItemsState(config))
const flow = createItemsFlow(state, config, {
  get,
  post,
  codec,
  toText,
  decodeEntities,
  fromBase64,
  toBase64,
  random,
  measure,
  upload,
  postFile: (url, fields, name, file) => {
    const form = new FormData()
    for (const [key, value] of Object.entries(fields)) {
      form.append(key, value)
    }
    form.append(name, file)
    return postForm(url, form)
  },
  cards,
  language: document.documentElement.lang || undefined,
  confirmLeave: () => shell.confirmLeave(),
  // csrfprotector.js only completes XMLHttpRequest, which stops with the page
  sendLast: (type, data) => {
    const token = window.CSRFP ? { [window.CSRFP.CSRFP_TOKEN]: window.CSRFP._getAuthKey() } : {}
    fetch('sources/items.queries.php', {
      method: 'POST',
      headers: token,
      body: new URLSearchParams({ type, key: config.sessionKey, data: codec.encode(data, config.sessionKey) }),
      keepalive: true
    }).catch(() => {})
  },
  wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)),
  compare: collator.compare,
  copy: (value, clearAfter) => window.tpClipboardCopy(value, clearAfter),
  notify: notices.notify,
  navigate: url => window.location.assign(url),
  reload: () => window.location.reload(),
  // The client of the classic pages, which connects again by itself
  connectLive: ({ url, token }) => {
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
  },
  setAddress: (place, push) => {
    const query = new URLSearchParams({ page: 'items' })
    const folder = place.item > 0 ? place.itemFolder || place.folder : place.folder
    if (folder > 0) query.set('group', folder)
    if (place.item > 0) query.set('id', place.item)
    history[push ? 'pushState' : 'replaceState']({ tpItems: place }, '', 'index.php?' + query)
  },
  // Shared with the classic page: both open the folder used last
  rememberedFolder: () => Number(store.get('teampassApplication')?.selectedFolder) || 0,
  rememberFolder: id => store.update('teampassApplication', {}, saved => { saved.selectedFolder = id }),
  // Shared with the classic page too
  rememberedScope: () => {
    try {
      return window.localStorage.getItem('tpQuickAccessScope')
    } catch (error) {
      return null
    }
  },
  rememberScope: scope => {
    try {
      window.localStorage.setItem('tpQuickAccessScope', scope)
    } catch (error) {
      // Private browsing: the tab is not remembered
    }
  },
  now: () => Date.now(),
  setTimeout: (callback, delay) => window.setTimeout(callback, delay),
  clearTimeout: timer => window.clearTimeout(timer)
})

createApp(App, { config, state, flow, shell, loadMeasure, measure }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// Done by whichever page comes first after the sign-in
const saveLocation = () => {
  if (store.get('teampassUser')?.location_stored === 1) {
    return
  }
  post('sources/main.queries.php', {
    type: 'save_user_location',
    type_category: 'action_user',
    data: codec.encode({ user_id: config.user.id, action: 'perform' }, config.sessionKey),
    key: config.sessionKey
  }).then(() => {
    store.update('teampassUser', {}, user => { user.location_stored = 1 })
  }).catch(() => {})
}

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
const begin = async () => {
  setInterval(flow.tick, 1000)
  // A link opened with an address wins over what the browser kept in its history
  await flow.start(placeOf())
  window.addEventListener('popstate', () => flow.restore(placeOf()))
  window.addEventListener('pagehide', () => flow.form.abandon())
  window.addEventListener('pagehide', () => { if (state.cards.open) flow.cards.close() })
  window.addEventListener('beforeunload', event => {
    if (isDirty(state.form)) {
      event.preventDefault()
    }
  })
  saveLocation()
}
if (document.readyState === 'complete') {
  begin()
} else {
  window.addEventListener('load', begin, { once: true })
}
