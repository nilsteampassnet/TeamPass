// What every page does before it can be used: read its data, follow the theme, reach the browser.

import { createApp, reactive } from 'vue'
import ui from '@nuxt/ui/vue-plugin'
import { createNotices } from './notice.js'
import { createCodec, post, postForBytes } from './server.js'
import { decodeEntities, toText } from './text.js'

/**
 * @param {object} App Component of the page
 * @param {function(object): object} createState State of the page, from the data written by the server
 * @param {function(object, object, object): object} createFlow Actions of the page, with `start` and `tick`
 * @param {function(object): object} more Extra access to the browser: `env` for the actions, `props` for the page
 * @returns {{state: object, flow: object}}
 */
export function startPage (App, createState, createFlow, more = () => ({})) {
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
  const { env = {}, props = {} } = more(config)
  const state = reactive(createState(config))
  const flow = createFlow(state, config, {
    post,
    postForBytes,
    codec: createCodec(config.encrypted),
    toText,
    decodeEntities,
    notify: notices.notify,
    navigate: url => window.location.assign(url),
    now: () => Date.now(),
    setTimeout: (callback, delay) => window.setTimeout(callback, delay),
    clearTimeout: timer => window.clearTimeout(timer),
    ...env
  })

  createApp(App, { config, state, flow, shell, ...props }).use(ui).mount('#app')
  document.documentElement.setAttribute('data-tp-started', '1')

  // Once csrfprotector.js has patched XMLHttpRequest, on DOMContentLoaded: a module script runs before
  if (document.readyState === 'complete') {
    flow.start()
  } else {
    window.addEventListener('load', flow.start, { once: true })
  }
  window.setInterval(flow.tick, 1000)
  return { state, flow }
}
