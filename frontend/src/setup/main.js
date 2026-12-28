import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createUpgradeFlow, createUpgradeState } from './flow.js'
import { createPost } from './request.js'
import { toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
const state = reactive(createUpgradeState(config))
const flow = createUpgradeFlow(state, config, {
  post: createPost({
    fetch: (url, options) => window.fetch(url, options),
    setTimeout: (callback, delay) => window.setTimeout(callback, delay),
    clearTimeout: timer => window.clearTimeout(timer)
  }),
  wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)),
  base64: { encode: text => btoa(text), decode: text => atob(text) },
  // Format read by step0 of upgrade_ajax.php and by the migration of the users
  encryptPassword: password => btoa(window.Aes.Ctr.encrypt(password, 'cpm', 128)),
  leave: url => window.location.assign(url),
  toText
})

createApp(App, { config, state, flow }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// The scripts go on without this page, but nobody would start the next one
window.addEventListener('beforeunload', event => {
  if (state.running) {
    event.preventDefault()
  }
})
