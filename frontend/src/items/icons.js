// Every free icon of FontAwesome, for those the quick choices of IconPicker do not hold. The
// catalogue and the search are those of the classic picker (public/assets/js/icon-picker.js).

const MAIN = 'sources/main.queries.php'

/**
 * @param {object} env post(), codec and catalog (window.TeampassIconCatalog)
 * @param {string} sessionKey Key of the exchanges with the server
 * @returns {object} load(), search() and normalize()
 */
export function createIconList (env, sessionKey) {
  let loading = null

  const read = async () => {
    const answer = env.codec.decode(
      await env.post(MAIN, { type: 'get_icon_catalog', type_category: 'action_utils', key: sessionKey }),
      sessionKey
    )
    if (answer.error !== false || !Array.isArray(answer.icons)) {
      throw new Error('no icon catalogue')
    }
    return env.catalog.entries(answer.icons)
  }

  // Asked once, and again after a failure
  const load = () => {
    loading = loading ?? read().catch(error => {
      loading = null
      throw error
    })
    return loading
  }

  return {
    load,
    /**
     * @param {Array<object>} entries Given by load()
     * @param {string} text What is typed
     * @returns {Array<{title: string, icons: Array<object>}>} Icons then brands, or the best matches
     */
    search (entries, text) {
      const tokens = env.catalog.tokens(text)
      const groups = tokens.length
        ? [{ title: '', icons: env.catalog.search(entries, tokens) }]
        : [
            { title: 'icon_picker_all', icons: entries.filter(entry => entry.style !== 'b') },
            { title: 'icon_picker_brands', icons: entries.filter(entry => entry.style === 'b') }
          ]
      return groups.filter(group => group.icons.length)
    },
    normalize: value => env.catalog.normalize(value)
  }
}
