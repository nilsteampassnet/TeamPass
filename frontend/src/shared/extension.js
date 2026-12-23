// The browser extension, reached through the messages of the page: same protocol as
// app/core/extension-autoconfig.js.php on the classic pages. Nothing here touches the DOM, except
// extensionBridge(), so the tests run in Node.

const PAGE = 'teampass-webapp'
const EXTENSION = 'teampass-extension'
const USERS = 'sources/users.queries.php'

/** @returns {object} What is known of the extension, to make reactive */
export const createExtensionState = () => ({
  // The extension answered, or was given up
  probed: false,
  detected: false,
  configured: false,
  // The computer's policy lets this server configure it without confirmation
  silent: false,
  busy: false,
  fileSaved: false
})

/**
 * @param {object} state Reactive state, from createExtensionState()
 * @param {object} page Texts and exchanges of the page: texts, ask, report, notify, bridge
 * @returns {{start: function(boolean): Promise<void>, configure: function(): Promise<void>, download: function(): Promise<void>}}
 */
export function createExtension (state, { texts, ask, report, notify, bridge }) {
  const waiting = new Map()

  const send = (type, more = {}) => {
    const requestId = bridge.id()
    bridge.send({ source: PAGE, type, requestId, ...more })
    return requestId
  }

  bridge.listen(data => {
    if (data?.source !== EXTENSION) {
      return
    }
    if (data.type === 'TP_EXT_PONG') {
      state.detected = true
      state.configured = data.configured === true
      state.silent = data.silent === true
    } else if (data.type === 'TP_EXT_APPLY_RESULT') {
      waiting.get(data.requestId)?.(data)
    }
  })

  // The extension joins the page once it is loaded: a first call can be missed
  const find = async (attempts, delay) => {
    for (let attempt = 0; attempt < attempts && !state.detected; attempt++) {
      send('TP_EXT_PING')
      await bridge.wait(delay)
    }
    state.probed = true
    return state.detected
  }

  // Without a confirmation window, the answer only comes once the extension has signed in
  const apply = async bundle => {
    const requestId = send('TP_EXT_APPLY_CONFIG', { bundle })
    const result = await Promise.race([
      new Promise(resolve => waiting.set(requestId, resolve)),
      bridge.wait(state.silent ? 30000 : 6000).then(() => null)
    ])
    waiting.delete(requestId)
    return result
  }

  const run = async action => {
    if (state.busy) {
      return
    }
    state.busy = true
    try {
      await action()
    } catch (error) {
      report(error)
    } finally {
      state.busy = false
    }
  }

  // Each bundle holds a new access of the user: only asked for once it can be delivered
  const bundle = async () => (await ask('build_extension_autoconfig', {}, {}, USERS)).bundle

  const configure = () => run(async () => {
    if (!await find(8, 150)) {
      notify('info', texts.extension_autoconfig_not_detected)
      return
    }
    const result = await apply(await bundle())
    if (result === null) {
      state.detected = false
      notify('warning', texts.extension_autoconfig_failed)
    } else if (result.ok !== true) {
      notify('error', result.error ? String(result.error) : texts.extension_autoconfig_failed)
    } else if (result.pending === true) {
      // The end of the story is told by the window of the extension
      notify('info', texts.extension_autoconfig_confirm_pending)
    } else {
      state.configured = true
      notify('success', texts.extension_autoconfig_success)
    }
  })

  const download = () => run(async () => {
    bridge.save('teampass-extension-config.json', JSON.stringify(await bundle(), null, 2))
    state.fileSaved = true
  })

  /**
   * Look for the extension, and offer to set it up once per browser session.
   *
   * @param {boolean} offered Whether the account may use the extension
   */
  const start = async offered => {
    if (!await find(6, 400) || state.configured || !offered || !bridge.isFirstTime()) {
      return
    }
    if (state.silent) {
      await configure()
    } else {
      notify('info', texts.extension_autoconfig_prompt, texts.extension_autoconfig_button, configure)
    }
  }

  return { start, configure, download }
}

/** @returns {object} The exchanges with the extension, in a browser */
export function extensionBridge () {
  return {
    id: () => 'tpext_' + Array.from(window.crypto.getRandomValues(new Uint32Array(2)), number => number.toString(36)).join(''),
    send: message => window.postMessage(message, window.location.origin),
    listen: callback => window.addEventListener('message', event => {
      if (event.source === window && event.origin === window.location.origin) {
        callback(event.data)
      }
    }),
    wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)),
    // Shared with the classic pages
    isFirstTime: () => {
      const isFirst = window.sessionStorage.getItem('tpExtAutoconfigPrompted') !== '1'
      window.sessionStorage.setItem('tpExtAutoconfigPrompted', '1')
      return isFirst
    },
    save: (name, text) => {
      const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }))
      const link = document.createElement('a')
      link.href = url
      link.download = name
      link.click()
      window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    }
  }
}
