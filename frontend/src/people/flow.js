// The pages of the accounts and of the reviews, out of the control centre: for those who manage people without being administrators.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createPilotFlow, createPilotState } from '../admin/flow.js'

/**
 * @param {object} config Data written by the server for the page
 * @returns {object}
 */
export const createPeopleState = config => createPilotState(config)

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
    const view = config.view === 'reviews' ? 'reviews' : 'accounts'
    await flow.go(view)
    if (!state.pages[view]) state.problem = config.texts.server_answer_error
  }
  return { ...flow, start, load: start }
}
