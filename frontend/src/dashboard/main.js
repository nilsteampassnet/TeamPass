import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createDashboardFlow, createDashboardState } from './flow.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, post } from '../shared/server.js'
import { decodeEntities, toText } from '../shared/text.js'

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

// The filters last as long as the tab, for the way back from an item. Shared with the classic page.
const FILTERS = 'tpDashboardFilters'
const remembered = () => {
  try {
    return JSON.parse(window.sessionStorage.getItem(FILTERS))
  } catch (error) {
    return null
  }
}

const state = reactive(createDashboardState(config, remembered()))
const flow = createDashboardFlow(state, config, {
  post,
  codec: createCodec(config.encrypted),
  toText,
  decodeEntities,
  notify: notices.notify,
  navigate: url => window.location.assign(url),
  remember: filters => {
    try {
      window.sessionStorage.setItem(FILTERS, JSON.stringify(filters))
    } catch (error) {
      // Private browsing: the filters are not remembered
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
  flow.start()
} else {
  window.addEventListener('load', flow.start, { once: true })
}
window.setInterval(flow.tick, 1000)
// Shown again by the back button as it was: the item may have been fixed meanwhile
window.addEventListener('pageshow', event => {
  if (event.persisted && !state.scan.running) {
    flow.start()
  }
})
