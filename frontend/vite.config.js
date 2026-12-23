import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import ui from '@nuxt/ui/vite'
import license from 'rollup-plugin-license'

const path = relative => fileURLToPath(new URL(relative, import.meta.url))

// The icons are data, not a module the licence plugin can see: their notice is added by hand.
const thirdPartyNotices = dependencies => [
  'Third-party software bundled in the files of this folder.',
  ...dependencies.map(dependency => dependency.text()),
  'Name: Lucide icons (@iconify-json/lucide)\nLicense: ISC\nLicense Text:\n===\n\n' +
    readFileSync(path('./licenses/lucide.txt'), 'utf8').trim()
].join('\n\n---\n\n') + '\n'

// File names are stable: the pages version their URL (uiV2AssetUrl()), and an upgrade that copies
// files over an installation leaves no orphan behind. No code splitting for the same reason: a
// chunk is imported without that version, and one importing login.js would start a second copy.
export default defineConfig({
  base: './',
  plugins: [
    vue(),
    ui({
      router: false,
      colorMode: false,
      autoImport: { dts: false },
      components: { dts: false },
      ui: { colors: { primary: 'brand', neutral: 'zinc' } },
      icon: { clientBundle: { scan: true } }
    }),
    license({
      thirdParty: {
        includePrivate: false,
        output: { file: path('../public/dist/THIRD-PARTY.txt'), template: thirdPartyNotices }
      }
    })
  ],
  build: {
    outDir: path('../public/dist'),
    emptyOutDir: true,
    modulePreload: false,
    rollupOptions: {
      input: { login: path('./src/login/main.js') },
      output: {
        entryFileNames: '[name].js',
        codeSplitting: false,
        assetFileNames: '[name][extname]'
      }
    }
  }
})
