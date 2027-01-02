import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import ui from '@nuxt/ui/vite'
import license from 'rollup-plugin-license'

const path = relative => fileURLToPath(new URL(relative, import.meta.url))

// Pages of the new interface, built one after the other (package.json): the first one empties the
// output folder.
const PAGES = ['login', 'items', 'profile', 'search', 'favourites', 'kb', 'dashboard', 'renewal', 'export', 'import', 'admin', 'people', 'linux', 'setup']

const NOTICES = path('../public/dist/THIRD-PARTY.txt')
const SEPARATOR = '\n\n---\n\n'

// The icons are data, not a module the licence plugin can see: their notice is added by hand.
// Each page completes the notices of the previous ones.
const thirdPartyNotices = first => dependencies => {
  const notices = first || !existsSync(NOTICES)
    ? [
        'Third-party software bundled in the files of this folder.',
        'Name: Lucide icons (@iconify-json/lucide)\nLicense: ISC\nLicense Text:\n===\n\n' +
          readFileSync(path('./licenses/lucide.txt'), 'utf8').trim()
      ]
    : readFileSync(NOTICES, 'utf8').trim().split(SEPARATOR)
  return [...new Set([...notices, ...dependencies.map(dependency => dependency.text().trim())])].join(SEPARATOR) + '\n'
}

// File names are stable: the pages version their URL (uiV2AssetUrl()), and an upgrade that copies
// files over an installation leaves no orphan behind. No code splitting for the same reason: a
// chunk is imported without that version, and one importing login.js would start a second copy.
export default defineConfig(({ mode }) => {
  if (!PAGES.includes(mode)) {
    throw new Error('Run "npm run build": it builds every page')
  }
  const first = mode === PAGES[0]

  return {
    base: './',
    // Files copied as they are: boot.js, the only script the pages load before their application
    publicDir: path('./static'),
    plugins: [
      vue(),
      ui({
        router: false,
        colorMode: false,
        autoImport: { dts: false },
        components: { dts: false },
        ui: { colors: { primary: 'brand', neutral: 'zinc' } },
        icon: { clientBundle: { scan: { globInclude: [`src/${mode}/**/*.{vue,js}`, 'src/shared/*.{vue,js}', ...(mode === 'login' ? [] : ['src/frame/*.{vue,js}']), ...(mode === 'people' ? ['src/admin/*.{vue,js}'] : []), ...(['admin', 'people'].includes(mode) ? ['src/items/ColorPicker.vue'] : []), ...(mode === 'linux' ? ['src/admin/Command.vue'] : []), ...(['items', 'kb'].includes(mode) ? ['src/editor/*.{vue,js}'] : [])] } } }
      }),
      license({
        thirdParty: {
          includePrivate: false,
          output: { file: NOTICES, template: thirdPartyNotices(first) }
        }
      })
    ],
    build: {
      outDir: path('../public/dist'),
      emptyOutDir: first,
      modulePreload: false,
      rollupOptions: {
        input: { [mode]: path(`./src/${mode}/main.js`) },
        output: {
          entryFileNames: '[name].js',
          codeSplitting: false,
          assetFileNames: '[name][extname]'
        }
      }
    }
  }
})
