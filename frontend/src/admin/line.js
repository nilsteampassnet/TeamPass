// Goes to a setting on the page that holds it.

/**
 * Opens a page, which opens the step that holds the line, then shows the line once it is drawn.
 *
 * @param {object} state State of the control centre
 * @param {object} flow Its actions
 * @param {{page: string, id: string}} line Page, and rule or field on it
 */
export function goToLine (state, flow, { page, id }) {
  flow.go(page, { line: id })
  let tries = 30
  const look = () => {
    if (state.view !== page) return
    const line = document.getElementById('rule-' + id) ?? document.getElementById('field-' + id)
    if (!line) {
      if (tries-- > 0) window.setTimeout(look, 100)
      return
    }
    line.scrollIntoView({ block: 'center' })
    line.animate([{ boxShadow: '0 0 0 3px var(--ui-primary)', borderRadius: '8px' }, { boxShadow: '0 0 0 3px var(--ui-primary)', borderRadius: '8px', offset: 0.7 }, { boxShadow: '0 0 0 3px transparent', borderRadius: '8px' }], 2000)
  }
  window.setTimeout(look, 100)
}
