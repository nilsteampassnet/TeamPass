import './main.css'
import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import App from './App.vue'
import { createProfileFlow, createProfileState } from './flow.js'
import { extensionBridge } from '../shared/extension.js'
import { createMeasure } from '../shared/measure.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, post, postForm } from '../shared/server.js'
import { decodeEntities, toText } from '../shared/text.js'
import { reduceImage } from '../shared/upload.js'

const config = JSON.parse(document.getElementById('tp-data').textContent)
for (const key of Object.keys(config.texts)) {
  config.texts[key] = toText(config.texts[key])
}

// Same cookie as the classic pages, which follow the system until the user chooses
if (!/(?:^|; )teampass_theme=/.test(document.cookie)) {
  document.documentElement.classList.toggle('dark', window.matchMedia('(prefers-color-scheme: dark)').matches)
}

const store = window.store
const shell = { toast: null }
const notices = createNotices(() => shell.toast)
// secure-clipboard-cleaner.js, shared with the classic pages, tells through it that it is done
window.toastr = notices.toastr
const strength = createMeasure(config.strengthScript)
const state = reactive(createProfileState(config))
const flow = createProfileFlow(state, config, {
  post,
  postFile: (url, fields, name, file, fileName) => {
    const form = new FormData()
    for (const [key, value] of Object.entries(fields)) {
      form.append(key, value)
    }
    form.append(name, file, fileName)
    return postForm(url, form)
  },
  // The server makes the same size: a photo of a phone is not sent whole
  reducePicture: file => reduceImage(file, { width: 256, height: 256, quality: 85 }),
  codec: createCodec(config.encrypted),
  toText,
  decodeEntities,
  notify: notices.notify,
  // Loaded when the administrator allows the passkeys
  passkeys: window.tpWebauthnLogin,
  bridge: extensionBridge(),
  wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)),
  navigate: url => window.location.assign(url),
  reload: () => window.location.reload(),
  setSection: section => history.replaceState(null, '', 'index.php?' + new URLSearchParams({ page: 'profile', tab: section })),
  // Read by the classic pages
  remember: answer => {
    store.update('teampassUser', {}, user => {
      Object.assign(user, {
        name: answer.name,
        lastname: answer.lastname,
        email: answer.email,
        user_name: answer.name,
        user_lastname: answer.lastname,
        user_email: answer.email,
        user_language: answer.language,
        user_timezone: answer.timezone,
        split_view_mode: Number(answer.split_view_mode),
        show_subfolders: Number(answer.show_subfolders)
      })
    })
    store.update('teampassApplication', {}, application => { application.jstreeForceRefresh = 1 })
  },
  passwordChanged: () => store.update('teampassUser', {}, user => { user.validite_pw = 1 }),
  now: () => Date.now()
})

createApp(App, { config, state, flow, shell, strength }).use(ui).mount('#app')
document.documentElement.setAttribute('data-tp-started', '1')

// Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
if (document.readyState === 'complete') {
  flow.start()
} else {
  window.addEventListener('load', flow.start, { once: true })
}
window.setInterval(flow.tick, 1000)
window.addEventListener('beforeunload', event => {
  if (flow.mustAsk()) {
    event.preventDefault()
  }
})
