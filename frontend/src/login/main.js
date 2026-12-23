import '../shared/main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createLoginFlow, createLoginState } from './flow.js'
import { createCodec, post } from '../shared/server.js'
import { randomString } from '../shared/random.js'
import { toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
for (const key of Object.keys(config.texts)) {
  config.texts[key] = toText(config.texts[key])
}

const state = reactive(createLoginState(config))
const flow = createLoginFlow(state, config, {
  post,
  codec: createCodec(config.encrypted),
  store: window.store,
  sessionStore: window.sessionStorage,
  webauthn: () => window.tpWebauthnLogin,
  navigate: url => window.location.assign(url),
  toText,
  // Password derived from the provider identity, as load.js.php does
  hashUserId: id => window.CryptoJS.SHA256(id).toString().substring(0, 16),
  encodePassword: password => btoa(String.fromCharCode(...new TextEncoder().encode(password))),
  randomString,
  screenHeight: () => window.innerHeight,
  pageUrl: window.location.href,
  isVisible: () => document.visibilityState !== 'hidden',
  now: () => Date.now(),
  setInterval: (callback, delay) => window.setInterval(callback, delay),
  clearInterval: timer => window.clearInterval(timer)
})

createApp(App, { config, state, flow }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
const begin = () => {
  flow.start()
  setInterval(() => flow.prefetchChallenge(false), 30000)
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      flow.checkSessionKey()
      flow.prefetchChallenge(false)
    }
  })
  window.addEventListener('focus', () => flow.checkSessionKey())
  // Going back from an identity provider can restore this locked page from the browser cache
  window.addEventListener('pageshow', event => {
    if (event.persisted === true && state.leaving === true) {
      window.location.reload()
    }
  })
}
if (document.readyState === 'complete') {
  begin()
} else {
  window.addEventListener('load', begin, { once: true })
}
