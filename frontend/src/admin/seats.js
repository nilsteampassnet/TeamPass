// Decisions of the part that tells how many seats of the extension are taken.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/**
 * Bars of the seats, against the quota.
 *
 * @param {Array<{date: string, seats_used: number|null, seats_quota: number|null}>} points From the licence server, a day each
 * @returns {{bars: Array<{date: string, used: number|null, height: number}>, quota: number|null}} Heights in percent of the
 *          drawing. `quota` is where the last quota known stands. No bar when no day was recorded
 */
export function seatsOf (points) {
  if (!points.some(({ seats_used: used }) => used !== null)) return { bars: [], quota: null }
  const last = points.reduce((quota, point) => point.seats_quota ?? quota, null)
  const top = Math.max(1, last ?? 0, ...points.map(({ seats_used: used }) => used ?? 0)) * 1.2
  return {
    bars: points.map(({ date, seats_used: used }) => ({ date, used, height: (used ?? 0) / top * 100 })),
    quota: last === null ? null : last / top * 100
  }
}
