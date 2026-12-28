// What the analysis of the encryption keys found, told as what can be done about it.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/** Kinds of elements that have keys, in the order the repair walks them. */
export const SCOPES = ['items', 'fields', 'files', 'webauthn']

const sum = (rows, name) => rows.reduce((all, row) => all + Number(row[name] ?? 0), 0)

/**
 * @param {object} answer Answer of the analysis
 * @returns {{all: number, missing: number, here: number, other: number, owner: number, lost: number, sizes: Object<string, number>}}
 *   Elements read, keys missing, keys this repair gives back, then elements it cannot repair: with the keys of somebody
 *   else, by their owner, by nobody. `sizes`: shared elements by kind
 */
export const foundOf = answer => {
  const shared = Object.values(answer.analysis)
  const own = Object.values(answer.personal_analysis)
  const lost = sum(shared, 'lost')
  return {
    all: sum(shared, 'objects') + sum(own, 'objects'),
    missing: sum(shared, 'missing_pairs') + sum(own, 'repairable') + sum(own, 'needs_owner') + sum(own, 'unrecoverable'),
    here: Math.max(0, sum(shared, 'missing_pairs') - sum(shared, 'stuck_pairs')) + sum(own, 'repairable'),
    other: Math.max(0, sum(shared, 'unrecoverable') - lost),
    owner: sum(own, 'needs_owner'),
    lost: lost + sum(own, 'unrecoverable'),
    sizes: Object.fromEntries(SCOPES.map(scope => [scope, Number(answer.analysis[scope]?.objects ?? 0)]))
  }
}

/**
 * Elements the repair cannot reach, by what can be done. The personal ones are counted by owner, never named.
 *
 * @param {object} answer Details of the analysis
 * @param {Array<{id: number, name: string, login: string}>} sources Accounts whose keys can be used
 * @param {number} source Account whose keys are used now, 0 for the administrator
 * @returns {{other: Array<object>, owner: Array<object>, lost: Array<object>, cut: boolean}} `cut`: the lists are not complete
 */
export const listsOf = (answer, sources, source) => {
  const known = Object.fromEntries(sources.map(entry => [entry.login, entry]))
  const lists = { other: [], owner: [], lost: [], cut: [...Object.values(answer.details), ...Object.values(answer.personal_details)].some(({ total, objects }) => total > objects.length) }
  for (const [scope, { objects }] of Object.entries(answer.details)) {
    for (const { id, label, extra, key_holders: names, key_holders_count: n } of objects) {
      const holders = names === '' ? [] : names.split(', ').map(login => known[login] ?? { id: null, name: login })
      // What the chosen account opens is repaired here
      if (holders.some(holder => holder.id === source)) continue
      const line = { key: scope + id, scope, name: label, extra, holders: holders.slice(0, 3).map(({ name }) => name), more: Math.max(0, n - 3), use: holders.find(holder => holder.id !== null)?.id ?? null }
      lists[Number(n) > 0 ? 'other' : 'lost'].push(line)
    }
  }
  for (const { objects } of Object.values(answer.personal_details)) {
    for (const { owner_login: login, owner_can_read: canRead } of objects) {
      const list = lists[Number(canRead) === 1 ? 'owner' : 'lost']
      const line = list.find(entry => entry.owner === login)
      if (line) ++line.n
      else list.push({ key: 'own-' + login, owner: login, name: known[login]?.name ?? login, n: 1 })
    }
  }
  return lists
}

/**
 * @param {Object<string, number>} sizes Shared elements by kind
 * @param {string} scope Kind being walked
 * @param {number} checked Elements of this kind already checked
 * @returns {number} Part done, 0 to 100
 */
export const partOf = (sizes, scope, checked) => {
  const all = SCOPES.reduce((n, name) => n + sizes[name], 0)
  const before = SCOPES.slice(0, SCOPES.indexOf(scope)).reduce((n, name) => n + sizes[name], 0)
  return all === 0 ? 100 : Math.min(100, Math.round((before + Math.min(sizes[scope], checked)) / all * 100))
}
