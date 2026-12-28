import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import InstallApp from './InstallApp.vue'
import UpgradeApp from './UpgradeApp.vue'
import { createUpgradeFlow, createUpgradeState } from './flow.js'
import { createInstallFlow, createInstallState } from './install.js'
import { createPost } from './request.js'
import { toText } from '../shared/text.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
const browser = {
  fetch: (url, options) => window.fetch(url, options),
  setTimeout: (callback, delay) => window.setTimeout(callback, delay),
  clearTimeout: timer => window.clearTimeout(timer)
}
const leave = url => window.location.assign(url)

const upgrade = () => {
  const state = reactive(createUpgradeState(config))
  const flow = createUpgradeFlow(state, config, {
    post: createPost(browser),
    wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)),
    base64: { encode: text => btoa(text), decode: text => atob(text) },
    // Format read by step0 of upgrade_ajax.php and by the migration of the users
    encryptPassword: password => btoa(window.Aes.Ctr.encrypt(password, 'cpm', 128)),
    leave,
    toText
  })
  return { app: UpgradeApp, state, flow }
}

const install = () => {
  const state = reactive(createInstallState(config))
  const read = parsed => typeof parsed?.success === 'boolean' ? parsed : null
  const flow = createInstallFlow(state, config, { post: createPost(browser, { read, headers: { 'X-CSRF-Token': config.csrf ?? '' } }), leave, toText })
  return { app: InstallApp, state, flow }
}

const { app, state, flow } = config.assistant === 'install' ? install() : upgrade()
createApp(app, { config, state, flow }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// The server ends the request in progress, but nobody would send the next one. After a stop, the
// answers of the installation forms would be lost.
window.addEventListener('beforeunload', event => {
  if (state.running || (config.assistant === 'install' && state.stopped !== null)) {
    event.preventDefault()
  }
})
