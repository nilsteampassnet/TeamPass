import './main.css'
import { createApp, reactive, watch } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createSearchFlow, createSearchState } from './flow.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, get, post } from '../shared/server.js'
import { decodeEntities, fromBase64, toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
for (const key of Object.keys(config.texts)) {
  config.texts[key] = toText(config.texts[key])
}

// Same cookie as the classic pages, which follow the system until the user chooses
if (!/(?:^|; )teampass_theme=/.test(document.cookie)) {
  document.documentElement.classList.toggle('dark', window.matchMedia('(prefers-color-scheme: dark)').matches)
}

const shell = { toast: null }
const notices = createNotices(() => shell.toast)
// secure-clipboard-cleaner.js, shared with the classic pages, tells through it that it is done
window.toastr = notices.toastr
window.TRANSLATIONS_CLIPBOARD = {
  clipboard_cleared: config.texts.clipboard_cleared,
  unable_to_clear_clipboard: config.texts.unable_to_clear_clipboard,
  clipboard_unsafe: config.texts.clipboard_unsafe,
  clipboard_clear_now: config.texts.clipboard_clear_now
}

// Found again after a reload or a visit to an item, forgotten with the tab and by another account
const SAVED = 'tpSearch'
const remembered = () => {
  try {
    const saved = JSON.parse(window.sessionStorage.getItem(SAVED))
    return saved?.user === config.user.id ? saved : null
  } catch (error) {
    return null
  }
}

const state = reactive(createSearchState(config, remembered()))
const flow = createSearchFlow(state, config, {
  get,
  post,
  codec: createCodec(config.encrypted),
  toText,
  decodeEntities,
  fromBase64,
  copy: (value, clearAfter) => window.tpClipboardCopy(value, clearAfter),
  notify: notices.notify,
  navigate: url => window.location.assign(url),
  remember: search => {
    try {
      window.sessionStorage.setItem(SAVED, JSON.stringify({ ...search, user: config.user.id }))
    } catch (error) {
      // Private browsing: the search is not remembered
    }
  },
  now: () => Date.now(),
  setTimeout: (callback, delay) => window.setTimeout(callback, delay),
  clearTimeout: timer => window.clearTimeout(timer)
})

createApp(App, { config, state, flow, shell }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// On a phone the opened item covers the results: the Back button closes it
history.replaceState(null, '')
watch(() => state.openId > 0, opened => {
  if (opened && !history.state?.tpOpened) {
    history.pushState({ tpOpened: true }, '')
  } else if (!opened && history.state?.tpOpened) {
    history.back()
  }
})
window.addEventListener('popstate', () => {
  if (!history.state?.tpOpened) {
    flow.closeItem()
  }
})

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
if (document.readyState === 'complete') {
  flow.start()
} else {
  window.addEventListener('load', flow.start, { once: true })
}
window.setInterval(flow.tick, 1000)
