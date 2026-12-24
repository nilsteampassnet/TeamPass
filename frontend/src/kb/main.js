import './main.css'
import { createApp, markRaw, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createKbFlow, createKbState, isDirty } from './flow.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, post, postForm } from '../shared/server.js'
import { connectLive } from '../shared/socket.js'
import { decodeEntities, toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
for (const key of Object.keys(config.texts)) {
  config.texts[key] = toText(config.texts[key])
}

// Same cookie as the classic pages, which follow the system until the user chooses
if (!/(?:^|; )teampass_theme=/.test(document.cookie)) {
  document.documentElement.classList.toggle('dark', window.matchMedia('(prefers-color-scheme: dark)').matches)
}

// Given by the components once they are there
const shell = { toast: null, confirmLeave: null, readContent: null }
const notices = createNotices(() => shell.toast)
const codec = createCodec(config.encrypted)
const state = reactive(createKbState(config))
const flow = createKbFlow(state, config, {
  post,
  postFile: (url, fields, name, file) => {
    const form = new FormData()
    for (const [key, value] of Object.entries(fields)) {
      form.append(key, value)
    }
    form.append(name, file)
    return postForm(url, form)
  },
  codec,
  toText,
  decodeEntities,
  // Same writing as the classic page, so that a category typed on both is the same one
  cleanText: value => window.DOMPurify.sanitize(value, { USE_PROFILES: { html: false } }),
  raw: markRaw,
  readContent: () => shell.readContent(),
  confirmLeave: () => shell.confirmLeave(),
  // csrfprotector.js only completes XMLHttpRequest, which stops with the page
  sendLast: (type, data) => {
    const token = window.CSRFP ? { [window.CSRFP.CSRFP_TOKEN]: window.CSRFP._getAuthKey() } : {}
    fetch('sources/kb.queries.php', {
      method: 'POST',
      headers: token,
      body: new URLSearchParams({ type, key: config.sessionKey, data: codec.encode(data, config.sessionKey) }),
      keepalive: true
    }).catch(() => {})
  },
  notify: notices.notify,
  connectLive,
  setAddress: (id, push) => {
    history[push ? 'pushState' : 'replaceState'](null, '', 'index.php?page=kb' + (id > 0 ? '&id=' + id : ''))
  },
  navigate: url => window.location.assign(url),
  now: () => Date.now()
})

createApp(App, { config, state, flow, shell, notify: notices.notify }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

const articleOfAddress = () => Number.parseInt(new URLSearchParams(window.location.search).get('id'), 10) || 0

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
const begin = () => {
  flow.start(articleOfAddress())
  window.setInterval(flow.tick, 1000)
  window.addEventListener('popstate', () => flow.restore(articleOfAddress()))
  window.addEventListener('pagehide', flow.abandon)
  window.addEventListener('beforeunload', event => {
    if (isDirty(state.form)) {
      event.preventDefault()
    }
  })
}
if (document.readyState === 'complete') {
  begin()
} else {
  window.addEventListener('load', begin, { once: true })
}
