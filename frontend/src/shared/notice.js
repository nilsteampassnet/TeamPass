// The clipboard cleaner of the classic pages talks to toastr: give it the same four functions,
// backed by the notifications of the new interface.

const COLORS = { success: 'success', error: 'error', warning: 'warning', info: 'info' }
const ICONS = {
  success: 'i-lucide-check',
  error: 'i-lucide-circle-alert',
  warning: 'i-lucide-triangle-alert',
  info: 'i-lucide-info'
}

/**
 * @param {function(): object} toast Accessor to the toasts of Nuxt UI, available once mounted
 * @returns {{notify: function(string, string, string=, function(): void=, number=): void, toastr: object}}
 */
export function createNotices (toast) {
  const add = (kind, title, more = {}) => toast().add({ title, color: COLORS[kind], icon: ICONS[kind], ...more })

  return {
    // With an action, the second text is its button and the notice waits for the user, unless it has a duration
    notify: (kind, title, description = '', action = null, duration = 0) => {
      add(kind, title, action
        ? { duration, actions: [{ label: description, color: 'neutral', variant: 'outline', size: 'lg', onClick: action }] }
        : { description: description || undefined, duration: ['error', 'warning'].includes(kind) ? 6000 : 2500 })
    },
    toastr: {
      success: message => add('success', message, { duration: 2000 }),
      error: message => add('error', message),
      // The cleaner passes an element: a sentence and the button that empties the clipboard
      warning: content => {
        const button = content.querySelector('button')
        return add('warning', content.querySelector('p').textContent, {
          duration: 0,
          actions: [{
            label: button.textContent,
            color: 'warning',
            variant: 'outline',
            size: 'lg',
            onClick: event => {
              event?.stopPropagation()
              button.click()
            }
          }]
        }).id
      },
      clear: id => toast().remove(id)
    }
  }
}
