// Dates in words. The clock of the browser may be wrong: only the time spent on the page is read from it.

/** @param {{serverTime: number}} config Data written by the server for the page @returns {{day: function(number): string, moment: function(number): string, now: number}} */
export function createClock (config) {
  const language = document.documentElement.lang || undefined
  const opened = Date.now()
  return {
    day: seconds => new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' }),
    moment: seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' }),
    get now () { return config.serverTime + (Date.now() - opened) / 1000 }
  }
}
