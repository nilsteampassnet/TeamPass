<script setup>
// Bar at the top of every signed-in page: way to the other pages, account, end of the session.
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, useSlots, watch } from 'vue'
import Panorama from './Panorama.vue'
import ThemePanel from './ThemePanel.vue'
import { createPanorama, createPanoramaState, pageAddress } from './panorama.js'
import { createNotices } from '../shared/notice.js'
import { createCodec, post } from '../shared/server.js'
import { decodeEntities, fromBase64, toText } from '../shared/text.js'
import { createTheme, themeBrowser } from '../shared/theme.js'

const props = defineProps({
  config: { type: Object, required: true },
  // Seconds left before the end of the session
  sessionLeft: { type: Number, required: true },
  extendSession: { type: Function, required: true },
  // Name of the page in its address
  page: { type: String, required: true },
  // The passwords page has no other name than the one given here
  title: { type: String, default: '' },
  // More parameters of the address of the classic page
  classic: { type: Object, default: () => ({}) },
  name: { type: String, default: '' },
  // Given by the page that changes it, the one of the session otherwise
  picture: { type: String, default: null },
  // What the page does by itself when the panorama asks for it
  local: { type: Object, default: () => ({}) }
})
const slots = useSlots()
const { config } = props
const { settings, texts: words } = config.frame

const notices = createNotices(() => toast)
const toast = useToast()
// secure-clipboard-cleaner.js, shared with the classic pages, tells through them that it is done
window.toastr ??= notices.toastr
window.TRANSLATIONS_CLIPBOARD ??= {
  clipboard_cleared: words.clipboard_cleared,
  unable_to_clear_clipboard: words.unable_to_clear_clipboard,
  clipboard_unsafe: words.clipboard_unsafe,
  clipboard_clear_now: words.clipboard_clear_now
}

const theme = createTheme(reactive({}), useAppConfig().ui.colors, themeBrowser())
const themeOpen = ref(false)

const pageName = props.title || words.frame_passwords
// The first page of an administrator is another one
const home = config.frame.menu ? words.frame_passwords : words.me_home

// ---- panorama
const COUNT = 'tpExpired'
const state = reactive(createPanoramaState())
const panorama = config.frame.menu && createPanorama(state, config, {
  post,
  codec: createCodec(config.encrypted),
  toText,
  decodeEntities,
  fromBase64,
  copy: (value, clearAfter) => window.tpClipboardCopy(value, clearAfter),
  notify: notices.notify,
  navigate: url => window.location.assign(url),
  // Forgotten with the tab
  rememberedCount: () => {
    try {
      return JSON.parse(window.sessionStorage.getItem(COUNT))
    } catch (error) {
      return null
    }
  },
  rememberCount: count => {
    try {
      window.sessionStorage.setItem(COUNT, JSON.stringify(count))
    } catch (error) {
      // Private browsing: asked again on the next page
    }
  },
  now: () => Date.now(),
  setTimeout: (callback, delay) => window.setTimeout(callback, delay),
  clearTimeout: timer => window.clearTimeout(timer)
})

const bar = ref(null)
const view = ref(null)
const top = ref(0)
const setInert = inert => {
  for (const element of bar.value.parentElement.children) {
    if (element !== bar.value) element.inert = inert
  }
}
const measure = () => { top.value = bar.value?.getBoundingClientRect().bottom ?? 0 }
let moving = false
const open = () => {
  if (state.open || moving) return
  measure()
  setInert(true)
  panorama.open()
}
const close = async () => {
  if (!state.open || moving) return
  moving = true
  await view.value?.leave()
  panorama.close()
  setInert(false)
  moving = false
  document.getElementById('all-pages')?.focus({ preventScroll: true })
}
// What the page opens takes the focus itself
const closeAtOnce = () => {
  panorama.close()
  setInert(false)
}
const local = Object.fromEntries(Object.entries(props.local).map(([name, action]) => [name, (...values) => {
  closeAtOnce()
  return action(...values)
}]))

const onKey = event => {
  if (state.open && event.key === 'Escape' && !event.defaultPrevented) {
    close()
  } else if (!slots.search && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    state.open ? close() : open()
  }
}
// Shown again by the back button as it was left
const onShow = event => {
  if (event.persisted && state.open) closeAtOnce()
}
const count = () => window.setTimeout(panorama.count, 1000)
onMounted(() => {
  if (!panorama) return
  window.addEventListener('keydown', onKey)
  window.addEventListener('pageshow', onShow)
  // Once csrfprotector.js has patched XMLHttpRequest, and after the requests of the page
  if (document.readyState === 'complete') {
    count()
  } else {
    window.addEventListener('load', count, { once: true })
  }
})
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey)
  window.removeEventListener('pageshow', onShow)
})

// ---- account
const fullName = computed(() => props.name || config.user.name)
const face = computed(() => props.picture ?? config.frame.picture)
const initials = computed(() => fullName.value.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase())
const account = computed(() => [
  [{ label: fullName.value, type: 'label' }],
  [
    ...(props.page === 'profile' ? [] : [{ label: words.my_profile, icon: 'i-lucide-user-round', to: pageAddress('profile') }]),
    { label: words.vault_session_left.replace('#minutes#', Math.ceil(props.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => props.extendSession() },
    { label: words.a11y_toggle_theme, icon: theme.state.dark ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: theme.toggle },
    { label: words.theme_title, icon: 'i-lucide-palette', onSelect: () => { themeOpen.value = true } },
    { label: words.vault_classic_page, icon: 'i-lucide-undo-2', to: pageAddress(props.page, { ...props.classic, ui: 'classic' }) }
  ],
  [{ label: words.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const left = computed(() => `${Math.floor(props.sessionLeft / 60)}:${String(props.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => props.sessionLeft > 0 && props.sessionLeft <= 120)
watch(sessionEnds, () => nextTick(measure))
</script>

<template>
  <div ref="bar" class="shrink-0">
    <header class="bg-(--tp-bar) text-white flex items-center gap-1 sm:gap-2 px-2 sm:px-4 h-15">
      <div v-show="!state.open" class="contents"><slot name="lead" /></div>
      <div class="flex items-center gap-1 min-w-0" :class="slots.search && !state.open && 'shrink-0 lg:min-w-64'">
        <a id="home" :href="pageAddress('items')" class="grid place-items-center size-11 shrink-0 rounded-lg hover:bg-white/15 focus-visible:outline-2" :class="page === 'items' && 'max-sm:hidden'" :aria-label="home" :title="home">
          <span class="grid place-items-center size-9 rounded-lg bg-white"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
        </a>
        <button v-if="panorama" id="all-pages" type="button" class="relative flex items-center gap-2 min-w-0 min-h-11 px-2 sm:px-3 rounded-lg cursor-pointer hover:bg-white/15 focus-visible:outline-2" :aria-expanded="state.open" :aria-label="`${words.frame_pages} (${pageName})` + (state.expired ? `, ${state.expired} ${words.frame_expired}` : '')" :title="words.frame_pages" @click="state.open ? close() : open()">
          <span class="text-lg font-bold truncate" :class="slots.search && !state.open && 'max-lg:hidden'">{{ state.open ? words.frame_pages : pageName }}</span>
          <UIcon :name="state.open ? 'i-lucide-x' : 'i-lucide-layout-grid'" class="size-5 shrink-0" />
          <span v-if="state.expired && !state.open" id="pages-count" class="min-w-5 px-1 rounded-full bg-white text-(--tp-bar) text-xs font-bold leading-5 text-center" :class="slots.search && 'max-lg:absolute max-lg:top-0 max-lg:end-0'" aria-hidden="true">{{ state.expired > 99 ? '99+' : state.expired }}</span>
        </button>
        <span v-else class="text-lg font-bold truncate px-2">{{ pageName }}</span>
      </div>
      <div v-if="slots.search" v-show="!state.open" class="flex-1 min-w-0 max-w-2xl flex items-center"><slot name="search" /></div>
      <span class="flex-1" :class="slots.search && !state.open && 'max-lg:hidden'" />
      <slot name="tools" />
      <UDropdownMenu :items="account" :content="{ align: 'end' }" size="xl">
        <button id="account" type="button" class="size-11 shrink-0 grid place-items-center rounded-full cursor-pointer focus-visible:outline-2" :aria-label="words.vault_account.replace('#name#', () => fullName)">
          <img v-if="face" id="account-picture" :src="face" alt="" class="size-9 rounded-full object-cover bg-white">
          <span v-else class="grid place-items-center size-9 rounded-full bg-white text-(--tp-bar) font-bold text-sm"><template v-if="initials">{{ initials }}</template><UIcon v-else name="i-lucide-user-round" class="size-5" /></span>
        </button>
      </UDropdownMenu>
    </header>

    <div v-if="sessionEnds" id="session-ends" role="alert" class="bg-default border-b border-default">
      <div class="flex flex-wrap items-center justify-center gap-3 px-4 py-2 bg-warning/15 text-highlighted">
        <span>{{ words.vault_session_ends.replace('#time#', left) }}</span>
        <UButton size="lg" @click="extendSession()">{{ words.vault_session_extend }}</UButton>
      </div>
    </div>

    <Panorama v-if="state.open" ref="view" :words="words" :settings="settings" :state="state" :panorama="panorama" :page="page" :local="local" :top="top" @close="close" @gone="closeAtOnce" />
    <ThemePanel v-model:open="themeOpen" :words="words" :theme="theme" />
  </div>
</template>
