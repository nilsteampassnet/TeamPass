// Decisions of the bar that stays above a list. Nothing here touches the DOM, so the tests run in Node.

/** Part of the page the bar can take: beyond, the list would have no room left, as on a phone. */
const MOST = 0.55

/** @param {number} bar Height of the bar once folded @param {number} room Height of the page @returns {boolean} */
export const canPin = (bar, room) => room > 0 && bar <= room * MOST

/** @param {number} past Pixels scrolled past the bar @param {number} folds What it can give up @returns {number} What it gives up */
export const foldAt = (past, folds) => Math.max(0, Math.min(folds, past))
