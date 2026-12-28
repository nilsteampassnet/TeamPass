// The pages of the accounts, of the rights, of the reviews, of the trash, of the connections and of the logs, out of the control centre: for those who manage people without being administrators.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createPilotFlow, createPilotState } from '../admin/flow.js'

const VIEWS = ['accounts', 'rights', 'reviews', 'trash', 'now', 'logs']
/** @param {string|undefined} view Asked by the server @returns {string} */
const viewOf = view => VIEWS.includes(view) ? view : 'accounts'

/**
 * @param {object} config Data written by the server for the page
 * @returns {object}
 */
export const createPeopleState = config => {
  const state = createPilotState(config)
  // The connections are a page of their own here only: the control centre shows them with its health
  for (const kept of ['pages', 'rules', 'fields']) state[kept].now = kept === 'pages' ? null : {}
  return { ...state, view: viewOf(config.view) }
}

/**
 * @param {object} state From createPeopleState()
 * @param {object} config Data written by the server for the page
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createPeopleFlow (state, config, env) {
  const flow = createPilotFlow(state, { ...config, handler: 'sources/crew.queries.php' }, env)
  // The briefing of the control centre is not read: this page stands alone
  const start = async () => {
    state.problem = ''
    const view = viewOf(config.view)
    await flow.go(view)
    if (!state.pages[view]) state.problem = config.texts.server_answer_error
  }
  return { ...flow, start, load: start }
}
