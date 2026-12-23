// Items linked to a Linux server (LAPR): what the page shows of the link, and the change of the
// password asked by hand. The change runs in the background on the server: the page only follows it.

const ACCOUNTS = 'sources/lapr_accounts.queries.php'
const DELAY = 2000
// About ten minutes, as on the classic page
const MAX_CHECKS = 300

/**
 * The server only gives the account and the servers to the users who manage them.
 *
 * @param {object} raw Relations of the item (key "lapr" of the details)
 * @param {function(string): string} decode Entity decoder
 * @returns {{managed: boolean, credential: boolean, status: string, servers: string[], account: object|null}}
 */
export function readLapr (raw, decode) {
  const account = raw?.managed_account
  const text = value => decode(value ?? '')
  const withDetail = (name, detail) => detail === '' ? name : `${name} (${detail})`
  return {
    managed: raw?.is_managed === true,
    credential: raw?.is_credential === true,
    status: text(account?.status),
    servers: (raw?.credential_endpoints ?? []).map(server => withDetail(text(server.label), text(server.ssh_username))),
    account: raw?.can_manage === true && Number(account?.id) > 0
      ? {
          id: Number(account.id),
          user: text(account.username),
          server: withDetail(text(account.endpoint_label), text(account.hostname)),
          policy: text(account.policy_label),
          next: text(account.next_rotation_at),
          scheduled: raw.scheduler_enabled === true,
          paused: account.endpoint_status === 'disabled',
          unavailable: !['active', 'disabled'].includes(account.endpoint_status),
          teampassHost: account.is_self_target === true,
          canRotate: account.status === 'active' && ['active', 'disabled'].includes(account.endpoint_status)
        }
      : null
  }
}

/**
 * @param {string} status Status of the managed account
 * @returns {string} Color of its mark
 */
export function laprColor (status) {
  return { active: 'success', error: 'error' }[status] ?? 'neutral'
}

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @param {object} actions Functions of actions.js
 * @returns {{rotate: function(): Promise<void>}}
 */
export function createRotations (state, config, env, page, actions) {
  const { texts } = config

  // These notices come long after the click: they wait for the user
  const fail = message => env.notify('error', message, texts.close, () => {})

  const failure = answer => {
    if (answer.message_code === 'MANUAL_RESYNC_REQUIRED') return texts.lapr_manual_resync_required
    if (answer.error_code === 'ERR_HOSTKEY_MISMATCH') return texts.lapr_hostkey_mismatch_blocked
    if (answer.error_code === 'ERR_ENDPOINT_PAUSED') return texts.lapr_rotation_cancelled_endpoint_paused
    return texts.lapr_rotation_failed + (answer.error_code ? ` (${env.toText(answer.error_code)})` : '')
  }

  // The end of the task, or null when it lasts too long
  const waitForEnd = async taskId => {
    for (let checks = 0; checks < MAX_CHECKS; checks++) {
      await env.wait(DELAY)
      try {
        const answer = await page.ask('rotation_status', { task_id: taskId }, {}, ACCOUNTS)
        if (answer.finished === true) {
          return answer
        }
      } catch (error) {
        // A lost answer does not stop the change on the server: only a refusal ends the wait
        if (error.answer || page.isOver(error)) {
          throw error
        }
      }
    }
    return null
  }

  const follow = async (id, taskId) => {
    state.rotating.push(id)
    try {
      const end = await waitForEnd(taskId)
      if (end === null) {
        env.notify('warning', texts.lapr_rotation_status_timeout)
      } else if (end.success === true) {
        env.notify('success', texts.lapr_rotation_success)
      } else {
        fail(failure(end))
      }
    } catch (error) {
      page.report(error)
    }
    state.rotating = state.rotating.filter(other => other !== id)
    if (state.item?.id === id && state.form === null) {
      await page.reloadItem()
    }
  }

  const rotate = async () => {
    let started = null
    await actions.perform(async dialog => {
      const { id, lapr: { account } } = dialog.item
      const answer = await page.ask(
        'start_rotation', { id: account.id, confirm_endpoint_paused: account.paused ? 1 : 0 }, {}, ACCOUNTS
      )
      actions.finish(dialog, texts.lapr_rotation_in_progress, 'info')
      started = { id, task: Number(answer.task_id) }
    })
    if (started) {
      await follow(started.id, started.task)
    }
  }

  return { rotate }
}
