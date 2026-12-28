// Decisions of the part that tells where the licence of the extension stands.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/** Refusals of the licence server that nothing here can lift. */
const REFUSALS = { TRIAL_ALREADY_USED: 'already_used', PRODUCT_ALREADY_LICENSED: 'already_licensed', UNAUTHORIZED: 'unauthorized', LICENCE_REVOKED: 'revoked' }

/**
 * What is said of the licence, and what can be done.
 *
 * @param {object} panel From licenceBuildPanelViewModel(), licence.functions.php
 * @returns {{tone: string, title: string, help: string, act: string, write: string}} Names of texts. `act`: 'seats', 'ask',
 *          'confirm', 'carry' or ''. `write`: what comes before the address of TeamPass, '' when it is not needed
 */
export function standingOf (panel) {
  const say = (tone, title, help, act = '', write = '') => ({ tone, title, help, act, write })
  const { panel: where, licence } = panel
  if (where === 'granted') {
    if (licence.days_left !== null && licence.days_left < 0) return say('warning', 'pilot_licence_over', 'pilot_licence_over_help', 'seats', 'pilot_licence_write_more')
    return licence.trial
      ? say('success', 'pilot_licence_trial', 'pilot_licence_trial_help', 'seats', 'pilot_licence_write_more')
      : say('success', 'pilot_licence_active', 'pilot_licence_active_help', 'seats')
  }
  if (where === 'pending') return say('warning', 'pilot_licence_pending', 'pilot_licence_pending_help', 'confirm')
  if (where === 'refused') return say('error', 'licence_trial_refused_title', 'licence_trial_error_' + (REFUSALS[panel.status] ?? 'unexpected'), '', 'licence_trial_contact_sales')
  if (where === 'closed') return say('warning', 'pilot_licence_needed', 'licence_trial_error_disabled', '', 'pilot_licence_write_closed')
  if (where === 'invalid_fqdn') return say('warning', 'licence_trial_identity_unusable', panel.token_valid ? 'pilot_licence_no_name' : 'pilot_licence_no_key')
  if (where === 'unreachable') {
    // An answer that cannot be trusted is no ground to hand out a link
    if (panel.key_rotated) return say('error', 'pilot_licence_unread', 'licence_server_key_rotated')
    if (panel.untrusted) return say('error', 'pilot_licence_unread', 'licence_trial_error_untrusted')
    return panel.state === 'none'
      ? say('warning', panel.offline_link_sent_at > 0 ? 'pilot_licence_link_sent' : 'pilot_licence_unreachable', 'pilot_licence_unreachable_help', 'carry')
      : say('warning', 'pilot_licence_unreachable', 'pilot_licence_nothing_sent')
  }
  return say('info', 'pilot_licence_try', 'pilot_licence_try_help', 'ask')
}

/** @param {string} mail @returns {boolean} It looks like an address */
export const isMail = mail => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(mail)

/**
 * Same rule as licenceTrialRegistrableGuess(), licence_trial_logic.php: it warns, and never refuses.
 *
 * @param {string} mail Address
 * @param {string} domain Domain of this server
 * @returns {boolean} The address belongs to it
 */
export const isOurs = (mail, domain) => domain !== '' && mail.slice(mail.lastIndexOf('@') + 1).toLowerCase().replace(/\.+$/, '').split('.').slice(-2).join('.') === domain

/**
 * The address travels in the link: it is the one the licence server will answer to.
 *
 * @param {string} link Link made by the server
 * @param {string} mail Address typed
 * @returns {string} '' as long as the address is not one
 */
export function linkFor (link, mail) {
  if (!isMail(mail) || !link) return ''
  const built = new URL(link)
  built.searchParams.set('email', mail)
  return built.toString()
}

/**
 * @param {number} seconds Time left
 * @returns {string} Minutes and seconds
 */
export const clock = seconds => Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')
