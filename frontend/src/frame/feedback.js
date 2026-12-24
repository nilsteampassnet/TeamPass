// Opinion of the user about a page: a form outside TeamPass, opened with the page already named.

// Written in English in the form, whatever the language of the user: the answers are compared
export const OPINIONS = { good: 'I like it', fair: 'It is OK', bad: 'It gets in my way' }

const HIDDEN = 'tpFeedbackHidden'

/**
 * Address of the form. Nothing but the opinion, the name of the page and the version is written in it.
 *
 * @param {{url: string, version: string, entries: Object<string, string>}} form From uiV2Frame()
 * @param {string} page Name of the page in its address, without its parameters
 * @param {string} opinion Key of OPINIONS
 * @returns {string}
 */
export function feedbackAddress (form, page, opinion) {
  const url = new URL(form.url)
  const answers = { page, opinion: OPINIONS[opinion], version: form.version }
  for (const [name, value] of Object.entries(answers)) {
    // A question that is not in the form yet has no number
    if (form.entries[name] && value) {
      url.searchParams.set('usp', 'pp_url')
      url.searchParams.set('entry.' + form.entries[name], value)
    }
  }
  return url.href
}

/**
 * @param {Storage} storage
 * @returns {boolean} Whether the user hid the tab in this browser
 */
export function isTabHidden (storage) {
  try {
    return storage.getItem(HIDDEN) === '1'
  } catch (error) {
    return false
  }
}

/**
 * @param {Storage} storage
 * @param {boolean} hidden
 */
export function hideTab (storage, hidden) {
  try {
    hidden ? storage.setItem(HIDDEN, '1') : storage.removeItem(HIDDEN)
  } catch (error) {
    // Private browsing: until the next page
  }
}
