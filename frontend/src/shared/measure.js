// The measure of the classic pages and of the server, too heavy to load before a password is typed.

/**
 * @param {string} url Address of zxcvbn
 * @returns {{load: function(): Promise<void>, measure: function(string): {score: number, bits: number}}}
 */
export function createMeasure (url) {
  let script = null
  return {
    load: () => {
      script ??= new Promise(resolve => {
        const element = document.createElement('script')
        element.src = url
        element.onload = element.onerror = resolve
        document.head.append(element)
      })
      return script
    },
    measure: password => {
      try {
        // Beyond this length the measure is slow and changes nothing
        const { score, guesses } = window.zxcvbn(password.slice(0, 100))
        return { score, bits: Math.round(Math.log2(guesses)) }
      } catch (error) {
        // Not loaded
        return { score: -1, bits: 0 }
      }
    }
  }
}
