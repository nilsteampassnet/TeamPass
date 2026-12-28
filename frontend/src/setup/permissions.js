// Last step: the permissions of the files, then the removal of the assistant (permissions.php).

const REASONS = {
  protected_writable: 'PHP can modify application code.',
  protected_web_owned: 'PHP owns application code and can restore write permission.',
  secret_web_owned: 'PHP owns the encryption key and can restore write permission.',
  runtime_not_readable: 'PHP cannot read or traverse this runtime path.',
  runtime_not_writable: 'PHP cannot write to this runtime path.',
  world_writable: 'Every system user can write to this path.',
  runtime_world_accessible: 'Other system users can access runtime data.',
  attachment_staging_mode: 'API attachment staging requires owner-only permissions (0700 for directories, 0600 for files).',
  attachment_staging_invalid: 'API attachment staging requires a real directory. Check the path manually.',
  secret_not_readable: 'PHP cannot read the encryption key.',
  secret_world_accessible: 'Other system users can access the encryption key.',
  secret_group_writable: 'The encryption key is writable by its group.',
  secret_writable: 'PHP can modify or replace the encryption key.',
  protected_not_readable: 'PHP cannot read application code.',
  group_writable: 'The group can write to a protected path.',
  required_path_missing: 'A required runtime directory is missing.',
  inspection_failed: 'The permissions could not be inspected.',
  instance_data_world_accessible: 'Other system users can access legacy instance data.'
}

const FAILED = 'The check did not complete. Look at the server logs and at the time limit of the requests, then try again.'
const ERRORS = {
  SETUP_SESSION_REQUIRED: 'Your session is no longer valid. Sign in to the assistant again.',
  SETUP_OPERATION_BUSY: 'Another setup or recovery operation is running. Wait for it to finish, then check again.',
  PERMISSIONS_REVIEW_REQUIRED: 'Permissions changed or problems remain. Correct them, then check again.',
  PERMISSIONS_MANUAL_ACK_REQUIRED: 'Confirm that you have reviewed the permissions yourself.',
  PERMISSIONS_AUDIT_LOG_UNAVAILABLE: 'The review could not be recorded. Check that PHP can write in storage/logs, then try again.'
}

export const createPermissionsState = () => ({
  busy: false,
  error: '',
  // passed, issues, manual, or '' before the first answer
  status: '',
  account: '',
  commands: '',
  findings: [],
  reviewed: false,
  finished: false,
  cleanup: ''
})

/**
 * @param {object} state Reactive object of createPermissionsState()
 * @param {string} flow install or upgrade
 * @param {string} csrf Token written by the server for this step
 * @param {function(string, object): Promise<object>} send Request with the token; the decoded answer
 */
export function createPermissionsFlow (state, flow, csrf, send) {
  const show = review => {
    const commands = Array.isArray(review.commands) ? review.commands : []
    Object.assign(state, {
      status: review.status,
      account: review.identity?.web_user ? `${review.identity.web_user}, group ${review.identity.web_group}` : '',
      commands: commands.length > 0 ? ['(', 'set -e', ...commands, ')'].join('\n') : '',
      findings: (Array.isArray(review.findings) ? review.findings : []).map(finding => ({
        path: finding.scope || finding.path,
        text: `${REASONS[finding.reason] ?? 'Look at it yourself.'} (${finding.actual_mode}; expected ${finding.expected})`
      }))
    })
  }

  const request = async action => {
    if (state.busy || state.finished) {
      return
    }
    state.busy = true
    state.error = ''
    try {
      const answer = await send(csrf, { flow, action, acknowledge_manual: state.reviewed ? '1' : '0' })
      if (answer.review) {
        show(answer.review)
      }
      if (answer.success !== true) {
        // A failed check never leaves an earlier success usable
        state.status = answer.review?.status ?? ''
        state.error = ERRORS[answer.error] ?? FAILED
      } else if (answer.finalized) {
        state.finished = true
        state.cleanup = answer.cleanup || ''
      }
    } catch {
      state.status = ''
      state.error = FAILED
    } finally {
      state.busy = false
    }
  }

  return {
    check: () => {
      state.reviewed = false
      return request('audit')
    },
    canFinish: () => !state.busy && !state.finished && (state.status === 'passed' || (state.status === 'manual' && state.reviewed)),
    finish: () => request('finalize')
  }
}
