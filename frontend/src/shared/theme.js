// Look of the new pages: light or dark, colour, greys and corners. Kept by the browser.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

/** Colours of Tailwind CSS, next to the blue of TeamPass and to black. */
export const COLORS = [
  'brand', 'black', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue',
  'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose'
]
export const NEUTRALS = ['slate', 'gray', 'zinc', 'neutral', 'stone', 'taupe', 'mauve', 'mist', 'olive']
export const RADII = [0, 0.125, 0.25, 0.375, 0.5]
export const MODES = ['light', 'dark', 'system']
export const DEFAULTS = { color: 'brand', neutral: 'zinc', radius: 0.375 }

/**
 * @param {*} saved Value read back, whatever it holds
 * @returns {{color: string, neutral: string, radius: number}}
 */
export const restoreLook = saved => ({
  color: COLORS.includes(saved?.color) ? saved.color : DEFAULTS.color,
  neutral: NEUTRALS.includes(saved?.neutral) ? saved.neutral : DEFAULTS.neutral,
  radius: RADII.includes(saved?.radius) ? saved.radius : DEFAULTS.radius
})

/**
 * @param {object} state Reactive object, filled here: mode, dark, color, neutral, radius
 * @param {{primary: string, neutral: string}} colors Colours of Nuxt UI, which follows their changes
 * @param {object} env Access to the browser
 * @returns {{state: object, change: function(object): void, toggle: function(): void, reset: function(): void, isDefault: function(): boolean}}
 */
export function createTheme (state, colors, env) {
  const apply = () => {
    state.dark = state.mode === 'system' ? env.prefersDark() : state.mode === 'dark'
    // Black has no palette: main.css draws it with the greys
    colors.primary = state.color === 'black' ? state.neutral : state.color
    colors.neutral = state.neutral
    env.paint(state)
  }

  const change = values => {
    Object.assign(state, values)
    if (values.mode !== undefined) {
      env.writeMode(state.mode)
    }
    env.write({ color: state.color, neutral: state.neutral, radius: state.radius })
    apply()
  }

  const mode = env.readMode()
  Object.assign(state, restoreLook(env.read()), { mode: MODES.includes(mode) ? mode : 'system' })
  apply()
  env.onSystemChange(apply)

  return {
    state,
    change,
    toggle: () => change({ mode: state.dark ? 'light' : 'dark' }),
    reset: () => change({ ...DEFAULTS, mode: 'system' }),
    isDefault: () => state.mode === 'system' && Object.entries(DEFAULTS).every(([name, value]) => state[name] === value)
  }
}

const SAVED = 'tpTheme'

/**
 * @returns {object} The `env` of createTheme() in a browser
 */
export function themeBrowser () {
  const root = document.documentElement
  const system = window.matchMedia('(prefers-color-scheme: dark)')
  return {
    prefersDark: () => system.matches,
    onSystemChange: callback => system.addEventListener('change', callback),
    paint: ({ dark, color, radius }) => {
      root.classList.toggle('dark', dark)
      root.dataset.tpColor = ['brand', 'black'].includes(color) ? color : 'palette'
      root.style.setProperty('--ui-radius', radius + 'rem')
    },
    read: () => {
      try {
        return JSON.parse(window.localStorage.getItem(SAVED))
      } catch (error) {
        return null
      }
    },
    write: look => {
      try {
        window.localStorage.setItem(SAVED, JSON.stringify(look))
      } catch (error) {
        // Private browsing: the look lasts as long as the page
      }
    },
    // Same cookie as the classic pages, which follow the system without it
    readMode: () => /(?:^|; )teampass_theme=(dark|light)/.exec(document.cookie)?.[1] ?? 'system',
    writeMode: mode => {
      document.cookie = mode === 'system'
        ? 'teampass_theme=;max-age=0;secure'
        : `teampass_theme=${mode};max-age=31536000;secure`
    }
  }
}
