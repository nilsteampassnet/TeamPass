// Data and decisions of the profile page: preferences, picture, password.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const USERS = 'sources/users.queries.php'
const MAIN = 'sources/main.queries.php'
const PICTURES = { 'image/png': 'png', 'image/jpeg': 'jpg' }
const PICTURE_SIZE = 10 * 1024 * 1024
const emptyPassword = () => ({ current: '', next: '', confirmation: '', problem: '', busy: false })

/**
 * @param {object} config Data written by app/core/profile_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createProfileState (config) {
  return {
    section: config.section,
    // What the server holds, and what the form shows
    saved: { ...config.values },
    values: { ...config.values },
    saving: false,
    picture: { ...config.picture, busy: false, asked: false },
    password: emptyPassword(),
    passwordSummary: config.passwordSummary,
    sessionLeft: sessionLeft(config)
  }
}

/**
 * What isPasswordStrong() of the server asks for, as far as the browser can tell.
 *
 * @param {string} password New password
 * @returns {boolean}
 */
export function followsRule (password) {
  // The server counts bytes
  return new TextEncoder().encode(password).length >= 8 &&
    /[A-Z]/.test(password) && /[a-z]/.test(password) && /[\d\W_]/.test(password)
}

/**
 * @param {object} state Reactive state, from createProfileState()
 * @param {object} config Data written by app/core/profile_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createProfileFlow (state, config, env) {
  const { texts } = config
  const client = createClient(state, config, env, USERS)
  const { ask, read, refuse, request, report } = client
  const own = { isprofileupdate: true }

  const isDirty = () => Object.keys(state.values).some(name => state.values[name] !== state.saved[name])

  const open = section => {
    state.section = section
    env.setSection(section)
  }

  const save = async () => {
    if (state.saving) {
      return
    }
    state.saving = true
    const sent = { ...state.values }
    try {
      const answer = await ask('user_profile_update', {
        name: sent.name.trim(),
        lastname: sent.lastname.trim(),
        email: sent.email.trim(),
        timezone: sent.timezone,
        language: sent.language,
        split_view_mode: sent.splitView ? '1' : '0',
        show_subfolders: sent.subfolders ? '1' : '0'
      }, own)
      const languageChanged = answer.language !== state.saved.language
      state.saved = {
        name: env.decodeEntities(answer.name),
        lastname: env.decodeEntities(answer.lastname),
        email: env.decodeEntities(answer.email),
        timezone: config.rights.timezone ? answer.timezone : sent.timezone,
        language: answer.language,
        splitView: Number(answer.split_view_mode) === 1,
        subfolders: Number(answer.show_subfolders) === 1
      }
      // What was typed while the answer was awaited stays in the form
      for (const name of Object.keys(sent)) {
        if (state.values[name] === sent[name]) {
          state.values[name] = state.saved[name]
        }
      }
      env.remember(answer)
      if (languageChanged && !isDirty()) {
        env.reload()
      } else {
        env.notify('success', texts.vault_saved)
      }
    } catch (error) {
      report(error)
    } finally {
      state.saving = false
    }
  }

  const changePassword = async () => {
    const { password } = state
    if (password.busy) {
      return
    }
    password.problem = password.current === '' || password.next === ''
      ? texts.password_cannot_be_empty
      : password.next !== password.confirmation
        ? texts.index_pw_error_identical
        : followsRule(password.next) ? '' : texts.password_policy_not_met
    if (password.problem !== '') {
      return
    }
    password.busy = true
    try {
      await ask('change_user_auth_password', {
        old_password: password.current,
        new_password: password.next,
        new_password_confirm: password.confirmation
      }, { type_category: 'action_password' }, MAIN)
      state.password = emptyPassword()
      state.passwordSummary = texts.me_password_changed_today
      env.passwordChanged()
      env.notify('success', texts.me_password_changed)
    } catch (error) {
      if (!client.isOver(error)) {
        password.problem = error.message
      }
      password.busy = false
    }
  }

  const sendPicture = async file => {
    if (state.picture.busy || !file) {
      return
    }
    if (!(file.type in PICTURES) || file.size === 0 || file.size > PICTURE_SIZE) {
      env.notify('error', texts.avatar_upload_hint)
      return
    }
    state.picture.busy = true
    try {
      const token = read(await request(() => env.post(MAIN, {
        type: 'save_token',
        type_category: 'action_system',
        size: 25,
        capital: true,
        secure: false,
        numeric: true,
        symbols: false,
        lowercase: true,
        reason: 'avatar_profile_upload',
        duration: 60,
        key: config.sessionKey
      })), text => JSON.parse(text)[0].token)
      const name = 'avatar.' + PICTURES[file.type]
      const answer = refuse(read(await request(async () => env.postFile('sources/upload.files.php', {
        // Required by the handler, which works with the session already open
        PHPSESSID: config.sessionKey,
        type_upload: 'upload_profile_photo',
        user_upload_token: token,
        name
      }, 'file', await env.reducePicture(file), name)), text => env.codec.decode(text, config.sessionKey)))
      state.picture.url = './assets/avatars/' + encodeURIComponent(answer.filename)
      state.picture.own = true
    } catch (error) {
      report(error)
    } finally {
      state.picture.busy = false
    }
  }

  const removePicture = async () => {
    if (state.picture.busy) {
      return
    }
    state.picture.busy = true
    try {
      await ask('user_profile_avatar_delete', {}, own)
      state.picture.url = ''
      state.picture.own = false
      env.notify('success', texts.avatar_deleted)
    } catch (error) {
      report(error)
    } finally {
      state.picture.busy = false
      state.picture.asked = false
    }
  }

  return {
    open,
    isDirty,
    // The page is not leaving on its own: what is typed would be lost
    mustAsk: () => !client.isLeaving() && (isDirty() || state.password.next !== ''),
    save,
    undo: () => { state.values = { ...state.saved } },
    changePassword,
    sendPicture,
    removePicture,
    extendSession: client.extendSession,
    tick: () => { client.tick() }
  }
}
