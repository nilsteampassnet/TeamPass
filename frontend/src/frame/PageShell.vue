<script setup>
// Frame of a page next to the passwords: way back, account, end of the session.
import { computed, ref } from 'vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  // Name of the page in its address
  page: { type: String, required: true },
  title: { type: String, required: true }
})
const { config } = props
const t = config.texts
props.shell.toast = useToast()

const dark = ref(document.documentElement.classList.contains('dark'))
// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}

const initials = config.user.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase()
const account = computed(() => [
  [{ label: config.user.name, type: 'label' }],
  [
    { label: t.my_profile, icon: 'i-lucide-user-round', to: 'index.php?page=profile' },
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(props.state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => props.flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: `index.php?page=${props.page}&ui=classic` }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const left = computed(() => `${Math.floor(props.state.sessionLeft / 60)}:${String(props.state.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => props.state.sessionLeft > 0 && props.state.sessionLeft <= 120)
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 shrink-0">
        <a id="home" href="index.php?page=items" class="flex items-center gap-3 min-h-11 px-2 rounded-lg hover:bg-white/15 focus-visible:outline-2 min-w-0" :aria-label="t.me_home" :title="t.me_home">
          <UIcon name="i-lucide-arrow-left" class="size-5 shrink-0" />
          <span class="grid place-items-center size-9 shrink-0 rounded-lg bg-white max-sm:hidden"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold truncate">{{ config.toolName }}</span>
        </a>
        <span class="flex-1" />
        <UDropdownMenu :items="account" :content="{ align: 'end' }" size="xl">
          <button id="account" type="button" class="size-11 grid place-items-center rounded-full cursor-pointer focus-visible:outline-2" :aria-label="t.vault_account.replace('#name#', config.user.name)">
            <span class="grid place-items-center size-9 rounded-full bg-white text-brand-700 font-bold text-sm"><template v-if="initials">{{ initials }}</template><UIcon v-else name="i-lucide-user-round" class="size-5" /></span>
          </button>
        </UDropdownMenu>
      </header>

      <div v-if="sessionEnds" id="session-ends" role="alert" class="flex flex-wrap items-center justify-center gap-3 px-4 py-2 bg-warning/15 text-highlighted border-b border-default">
        <span>{{ t.vault_session_ends.replace('#time#', left) }}</span>
        <UButton size="lg" @click="flow.extendSession()">{{ t.vault_session_extend }}</UButton>
      </div>

      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 py-5">
          <h1 class="text-2xl font-bold text-highlighted">{{ title }}</h1>
          <slot />
        </div>
      </main>
    </div>
  </UApp>
</template>
