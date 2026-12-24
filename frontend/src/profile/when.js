const format = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' })

/**
 * @param {number|string|null} seconds Unix time
 * @returns {string} Date and time in the language of the page, '' when there is none
 */
export const when = seconds => Number(seconds) > 0 ? format.format(new Date(Number(seconds) * 1000)) : ''
