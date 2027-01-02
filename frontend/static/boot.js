// First script of every page of the new interface, copied as it is into public/dist/ (vite.config.js).
// It is a file and not a script written in the page, so that the Content-Security-Policy of these
// pages can refuse every inline script. No module here: it must run before the page is drawn.
(function (root) {
  // Colours of the outline drawn until the application starts (uiV2Boot()). Same choices as
  // frontend/src/shared/theme.js, which takes over. Only names of colours are read back.
  var saved = null
  try {
    saved = JSON.parse(localStorage.getItem('tpTheme'))
  } catch (error) {
    // Private browsing: the usual colours
  }
  var name = function (value, usual) {
    value = /^[a-z]+$/.test(value) ? value : usual
    return value === 'neutral' ? 'old-neutral' : value
  }
  if (!/(?:^|; )teampass_theme=/.test(document.cookie) && window.matchMedia('(prefers-color-scheme: dark)').matches) {
    root.classList.add('dark')
  }
  var dark = root.classList.contains('dark')
  var greys = name(saved && saved.neutral, 'zinc')
  var color = name(saved && saved.color, 'brand')
  var paint = function (part, value, shade) {
    root.style.setProperty('--tp-boot-' + part, 'var(--color-' + value + '-' + shade + ')')
  }
  paint('page', greys, dark ? 800 : 50)
  paint('bone', greys, dark ? 700 : 200)
  if (color === 'black') {
    paint('bar', greys, dark ? 800 : 900)
  } else {
    paint('bar', color, dark ? 900 : color === 'brand' ? 500 : 700)
  }

  // An application that does not start (old browser, blocked file) must never keep users from the
  // page: the link to the classic one is shown instead
  var showClassicPageLink = function () {
    var link = document.getElementById('tp-classic-page')
    if (link !== null && root.getAttribute('data-tp-started') !== '1') {
      link.hidden = false
    }
  }
  setTimeout(showClassicPageLink, 8000)
  // The error of a file that does not load is not sent up the page: it is caught on its way down
  document.addEventListener('error', function (event) {
    if (event.target instanceof HTMLScriptElement && event.target.hasAttribute('data-tp-app')) {
      showClassicPageLink()
    }
  }, true)
})(document.documentElement)
