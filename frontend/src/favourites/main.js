import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createFavouritesFlow, createFavouritesState } from './flow.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, post } from '../shared/server.js'
import { fromBase64, toText } from '../shared/text.js'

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

// The display chosen on the classic page is found again here, and the other way round
const SAVED = { sort: 'teampassFavoritesSort', view: 'teampassFavoritesView', group: 'teampassFavoritesGroup' }
const remembered = () => {
  try {
    return Object.fromEntries(Object.entries(SAVED).map(([name, key]) => [name, window.localStorage.getItem(key)]))
  } catch (error) {
    return {}
  }
}

const state = reactive(createFavouritesState(config, remembered()))
const flow = createFavouritesFlow(state, config, {
  post,
  codec: createCodec(config.encrypted),
  toText,
  fromBase64,
  copy: (value, clearAfter) => window.tpClipboardCopy(value, clearAfter),
  notify: notices.notify,
  navigate: url => window.location.assign(url),
  remember: display => {
    try {
      Object.entries(display).forEach(([name, value]) => window.localStorage.setItem(SAVED[name], value))
    } catch (error) {
      // Private browsing: the display is not remembered
    }
  },
  now: () => Date.now(),
  setTimeout: (callback, delay) => window.setTimeout(callback, delay),
  clearTimeout: timer => window.clearTimeout(timer)
})

createApp(App, { config, state, flow, shell }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
if (document.readyState === 'complete') {
  flow.load()
} else {
  window.addEventListener('load', flow.load, { once: true })
}
window.setInterval(flow.tick, 1000)
