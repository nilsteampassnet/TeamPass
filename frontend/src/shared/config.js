import { toText } from './text.js'

/**
 * Data written by the server for the page. The language strings may hold markup: only text is kept.
 *
 * @returns {object}
 */
export function readConfig () {
  const config = JSON.parse(document.getElementById('tp-data').textContent)
  for (const texts of [config.texts, config.frame?.texts ?? {}]) {
    for (const key of Object.keys(texts)) {
      texts[key] = toText(texts[key])
    }
  }
  for (const entry of config.frame?.menu?.flat() ?? []) {
    entry.label = toText(entry.label)
  }
  return config
}
