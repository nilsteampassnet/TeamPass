// Setup guide: the first things to do in TeamPass, each with the button that does it.
// Nothing here touches the DOM, so the tests run in Node.

import { pageAddress } from './panorama.js'

/**
 * @param {string[]} names Steps the user can follow, chosen by the server (uiV2Guide())
 * @param {object} settings Settings of the frame
 * @param {object} words Texts of the frame
 * @returns {Array<{name: string, icon: string, title: string, text: string, button: string, to: string, local: string}>}
 *   `button` is empty when there is nothing to open, `local` names what the passwords page does by itself
 */
export function guideSteps (names, settings, words) {
  const steps = {
    folder: {
      icon: 'i-lucide-folder', title: words.onboarding_folder_title, text: words.onboarding_folder_body,
      button: words.folders, to: pageAddress('folders')
    },
    item: {
      icon: 'i-lucide-key-round', title: words.onboarding_item_title, text: words.onboarding_item_body,
      button: words.vault_new_item, to: pageAddress('items', { action: 'new' }), local: 'newItem'
    },
    send: {
      icon: 'i-lucide-send', title: words.onboarding_send_title, text: words.onboarding_send_body,
      // Without the notes, a secret is only sent from an item
      button: settings.sendSecret ? words.secure_send_send_a_secret : '', to: pageAddress('items', { action: 'send' }), local: 'sendSecret'
    },
    import: {
      icon: 'i-lucide-upload', title: words.onboarding_import_title, text: words.onboarding_import_body,
      button: words.import, to: pageAddress('import')
    },
    extension: {
      icon: 'i-lucide-puzzle', title: words.onboarding_extension_title, text: words.onboarding_extension_body,
      button: words.onboarding_extension_cta, to: pageAddress('profile', { tab: 'extension' })
    }
  }
  return names.filter(name => steps[name]).map(name => ({ name, local: '', ...steps[name] }))
}

/**
 * Whether the guide opens by itself: at the first sign-in, on the passwords page, once.
 *
 * @param {{first: boolean}|null} guide Data of the server
 * @param {string} page Page being shown
 * @param {string} query Parameters of its address
 * @returns {boolean}
 */
export const opensByItself = (guide, page, query) =>
  guide?.first === true && page === 'items' && !new URLSearchParams(query).has('action')
