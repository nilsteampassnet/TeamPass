// Actions on a folder: create, modify, copy, delete. The dialog is the one of actions.js, held in
// state.dialog. Like flow.js, this file never touches the DOM.

import { folderChoices } from './actions.js'
import { LEVELS } from './generator.js'
import { fold } from '../shared/text.js'

const FOLDERS = 'sources/folders.queries.php'

// Scores of roleAccessListScore(): below them the classic page refuses the action
const CAN_CHANGE = 20
const CAN_DELETE = 30

/** Same names as FOLDER_COLORS of app/sources/folder_list_logic.php: palettes of Tailwind CSS. */
export const FOLDER_COLORS = [
  'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo',
  'violet', 'purple', 'fuchsia', 'pink', 'rose'
]

/** A colour chosen freely, as folderColor() accepts it. */
export const isCustomColor = color => /^#[0-9a-f]{6}$/.test(color)

/**
 * @param {string} color Colour of a folder
 * @returns {object} Attributes that draw a text or an icon with it, none for the usual colour
 */
export const tint = color => {
  let shades = null
  if (FOLDER_COLORS.includes(color)) {
    shades = [`var(--color-${color}-600)`, `var(--color-${color}-400)`]
  } else if (isCustomColor(color)) {
    // Lightened on the dark theme, where a deep colour would not show
    shades = [color, `color-mix(in oklab, ${color} 65%, white)`]
  }
  return shades
    ? { class: 'text-(--tint) dark:text-(--tint-dark)', style: { '--tint': shades[0], '--tint-dark': shades[1] } }
    : {}
}

/**
 * @param {string} color Colour of a folder
 * @returns {object} The style of tint(), with the main colour of the page for the usual one
 */
export const tintStyle = color => tint(color).style ?? { '--tint': 'var(--ui-primary)', '--tint-dark': 'var(--ui-primary)' }

// An item has no colour of its own: its number gives it one, always the same. No red: it would tell a problem
const ITEM_COLORS = ['blue', 'violet', 'orange', 'emerald', 'fuchsia', 'cyan', 'amber']

/**
 * @param {number} id Item or user
 * @returns {string} Its colour, for tint()
 */
export const colorOf = id => ITEM_COLORS[id % ITEM_COLORS.length]

/**
 * Folders whose name holds every word of a text, under the folders that lead to them.
 *
 * @param {Array<object>} roots Tree of folders
 * @param {string} text What is typed
 * @returns {{folders: Array<object>, open: Array<number>}} Smaller tree, and the folders to unfold
 */
export function filterFolders (roots, text) {
  const words = fold(text).split(/\s+/).filter(Boolean)
  const open = []
  const keep = folders => folders.flatMap(folder => {
    const children = keep(folder.children)
    if (children.length > 0) {
      open.push(folder.id)
    }
    const title = fold(folder.title)
    return children.length > 0 || words.every(word => title.includes(word)) ? [{ ...folder, children }] : []
  })
  return { folders: keep(roots), open }
}

/**
 * @param {string} icon Icon of a folder
 * @returns {string} The same, or '' for the default one
 */
export function chosenIcon (icon) {
  return /^(?:fas|fa-solid) fa-folder$/.test(icon) ? '' : icon
}

/**
 * What the user can do on a folder. The server checks it again.
 *
 * @param {object} folder Folder, or undefined
 * @param {object} user User of the page
 * @param {number} access Level of access to the folder
 * @returns {{add: boolean, edit: boolean, copy: boolean, remove: boolean}}
 */
export function folderRights (folder, user, access) {
  const open = folder !== undefined && !folder.blocked && !folder.readOnly && !user.readOnly
  const managed = open && (folder.personal || user.managesFolders)
  // The top of the personal folders belongs to the account
  const own = managed && !(folder.personal && folder.parent === 0)
  return {
    add: managed,
    edit: own && access >= CAN_CHANGE,
    // A copy can go to the personal folder of a user who manages no shared folder
    copy: open && access >= CAN_CHANGE && !(folder.personal && folder.parent === 0),
    remove: own && access >= CAN_DELETE
  }
}

/**
 * Folders that can hold the folder of the dialog, the root included when it is allowed (value 0).
 *
 * @param {object} dialog Dialog
 * @param {Array<object>} roots Tree of folders
 * @param {object} user User of the page
 * @param {object} texts Texts of the page
 * @returns {Array<{label: string, value: number}>}
 */
export function parentChoices (dialog, roots, user, texts) {
  const editing = dialog.type === 'folder-edit'
  const { id, personal } = dialog.folder
  const choices = folderChoices(roots, editing ? dialog.parent : 0, {
    // A folder never goes from the shared ones to the personal ones, or back
    accepts: folder => (folder.personal || user.managesFolders) && (!editing || folder.personal === personal),
    without: dialog.type === 'folder-add' ? 0 : id
  })
  const root = {
    'folder-add': user.createsAtRoot,
    'folder-edit': (!personal && user.usesRoot) || dialog.parent === 0,
    'folder-copy': user.usesRoot
  }[dialog.type]
  if (root) {
    choices.unshift({ label: texts.root, value: 0 })
  }
  // The folder above may be hidden from the user
  if (editing && dialog.parent !== null && !choices.some(choice => choice.value === dialog.parent)) {
    choices.unshift({ label: texts.vault_folder_same_place, value: dialog.parent })
  }
  return choices
}

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @param {object} dialogs Functions of actions.js
 * @returns {object} Actions of the dialogs about folders
 */
export function createFolderActions (state, config, env, page, dialogs) {
  const { texts, user } = config
  let levelRequest = 0

  const isOpen = dialog => state.dialog === dialog

  const ask = (type, data) => page.ask(type, data, {}, FOLDERS)

  // Levels saved by an old version may not be in the list: never ask for less
  const knownLevel = level => LEVELS.find(value => value >= level) ?? LEVELS.at(-1)

  // Rules of a folder: the strength it asks for, and where it really is
  const readRules = async (dialog, id) => {
    const turn = ++levelRequest
    dialog.loading = true
    try {
      const rules = await page.ask('get_complixity_level', null, { folder_id: id, item_id: '', context: '' })
      return turn === levelRequest && isOpen(dialog) ? rules : null
    } finally {
      if (turn === levelRequest) {
        dialog.loading = false
      }
    }
  }

  const followParent = async dialog => {
    if (!(dialog.target > 0)) {
      return
    }
    try {
      const rules = await readRules(dialog, dialog.target)
      if (rules && Number(rules.personal) !== 1) {
        dialog.level = Math.max(dialog.level, knownLevel(Number(rules.val) || 0))
      }
    } catch (error) {
      // The server checks the strength when the folder is saved
    }
  }

  const open = async (type, id = state.folderId) => {
    const folder = page.folder(id)
    levelRequest++
    state.dialog = {
      type,
      folder: { id: folder?.id ?? 0, title: folder?.title ?? '', personal: folder?.personal === true },
      busy: false,
      loading: false,
      problem: '',
      label: type === 'folder-edit' ? folder.title : type === 'folder-copy' ? texts.vault_copy_name.replace('#name#', () => folder.title) : '',
      // Where the folder is, null until it is known
      parent: null,
      target: null,
      level: LEVELS[0],
      icon: type === 'folder-edit' ? chosenIcon(folder.icon) : '',
      color: type === 'folder-edit' ? folder.color : '',
      subfolders: true,
      withItems: true,
      confirmed: false
    }
    const dialog = state.dialog
    if (type === 'folder-add') {
      dialog.target = folder && folderRights(folder, user, 0).add ? folder.id : null
      await followParent(dialog)
    } else if (type === 'folder-edit') {
      try {
        const rules = await readRules(dialog, id)
        if (rules) {
          dialog.level = knownLevel(Number(rules.val) || 0)
          dialog.parent = dialog.target = Number(rules.parentId) || 0
        }
      } catch (error) {
        if (!page.isOver(error)) {
          dialog.problem = error.message
        }
      }
    }
  }

  const chooseParent = async target => {
    const dialog = state.dialog
    dialog.target = target
    dialog.problem = ''
    if (dialog.type !== 'folder-copy') {
      await followParent(dialog)
    }
  }

  const isReady = dialog => dialog.label.trim() !== '' && dialog.target !== null && !dialog.loading

  const save = () => dialogs.perform(async dialog => {
    if (!isReady(dialog)) {
      return
    }
    const { id } = dialog.folder
    const data = { title: dialog.label.trim(), parentId: dialog.target, complexity: dialog.level, color: dialog.color }
    if (dialog.type === 'folder-add') {
      const answer = await ask('add_folder', { ...data, icon: dialog.icon, iconSelected: dialog.icon })
      dialogs.finish(dialog, texts.folder_created)
      await page.foldersChanged(Number(answer.newId))
      return
    }
    // Left out, the icons would go back to the default ones
    const before = page.folder(id)
    const kept = before && dialog.icon === chosenIcon(before.icon)
    await ask('update_folder', {
      id,
      ...data,
      icon: kept ? before.icon : dialog.icon,
      iconSelected: kept ? before.iconOpen : dialog.icon
    })
    dialogs.finish(dialog, texts.vault_saved)
    await page.foldersChanged()
  })

  const copy = () => dialogs.perform(async dialog => {
    if (!isReady(dialog)) {
      return
    }
    const answer = await ask('copy_folder', {
      source_folder_id: dialog.folder.id,
      target_folder_id: dialog.target,
      folder_label: dialog.label.trim(),
      copy_subdirectories: dialog.subfolders ? 1 : 0,
      copy_items: dialog.withItems ? 1 : 0
    })
    dialogs.finish(dialog, texts.vault_folder_copied)
    const missing = Object.values(answer.errorItems ?? {}).map(env.decodeEntities)
    if (missing.length > 0) {
      env.notify('warning', texts.vault_folder_copy_missing, missing.join(', '))
    }
    await page.foldersChanged()
  })

  const remove = () => dialogs.perform(async dialog => {
    if (!dialog.confirmed) {
      return
    }
    const answer = await ask('delete_folders', { selectedFolders: [dialog.folder.id] })
    dialogs.finish(dialog, texts.vault_deleted)
    // Its parent only takes the place of the displayed folder when that one is gone
    await page.foldersChanged(0, Number(answer.parent_id))
  })

  return { open, chooseParent, isReady, save, copy, remove }
}
