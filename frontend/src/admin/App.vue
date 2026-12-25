<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AppBar from '../frame/AppBar.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { isCommand } from '../frame/keys.js'
import { commandText } from '../frame/pagesKeys.js'
import { pageAddress } from '../frame/panorama.js'
import Bench from './Bench.vue'
import Brief from './Brief.vue'
import Living from './Living.vue'
import Palette from './Palette.vue'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { config, state, flow } = props
const t = config.texts
const toast = useToast()
props.shell.toast = toast

const VIEWS = [
  { id: 'brief', label: t.pilot_view_brief, icon: 'i-lucide-coffee', component: Brief },
  { id: 'map', label: t.pilot_view_map, icon: 'i-lucide-waypoints', component: Living },
  { id: 'bench', label: t.pilot_view_bench, icon: 'i-lucide-sliders-vertical', component: Bench }
]
const view = computed(() => VIEWS.find(({ id }) => id === state.view)?.component)
const main = ref(null)
watch(() => state.view, () => main.value?.scrollTo(0, 0))

// ---- what is done can be undone, from here or from the journal
const done = (title, batch) => toast.add({
  title,
  description: t.pilot_done,
  icon: 'i-lucide-check',
  actions: batch ? [{ label: t.pilot_undo, color: 'neutral', variant: 'outline', onClick: () => flow.undo(batch) }] : []
})
const settle = async decision => {
  const batch = await flow.settle(decision)
  if (batch !== '') done(decision.title, decision.final ? '' : batch)
}
const send = async how => {
  const count = flow.moved().length
  const answer = await flow.send(how)
  if (answer === null) return
  if (how === 'watch') {
    toast.add({ title: t.pilot_watch_started, description: t.pilot_watch_started_help, icon: 'i-lucide-eye' })
  } else {
    done(fill(count === 1 ? t.pilot_rules_done_one : t.pilot_rules_done_many, { n: count }), answer.batch)
  }
}

// ---- journal of the settings
const journal = ref(false)
const entries = computed(() => state.page?.journal ?? [])
const language = document.documentElement.lang || undefined
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })

// ---- pages of the administration, and the palette that finds everything
const pages = ref(false)
const palette = ref(false)
const PAGE_ICONS = {
  users: 'i-lucide-users', roles: 'i-lucide-id-card', folders: 'i-lucide-folder-tree', reviews: 'i-lucide-clipboard-check', reports: 'i-lucide-file-chart-column',
  options: 'i-lucide-settings', fields: 'i-lucide-text-cursor-input', emails: 'i-lucide-mail', emails_templates: 'i-lucide-mail-open', uploads: 'i-lucide-upload',
  '2fa': 'i-lucide-smartphone', ldap: 'i-lucide-book-user', oauth: 'i-lucide-key-round', api: 'i-lucide-puzzle',
  tasks: 'i-lucide-list-checks', backups: 'i-lucide-archive', 'utilities.database': 'i-lucide-database', import: 'i-lucide-file-input', 'utilities.deletion': 'i-lucide-trash-2', admin_lapr: 'i-lucide-server-cog',
  statistics: 'i-lucide-chart-no-axes-column', 'utilities.logs': 'i-lucide-scroll-text', 'utilities.health': 'i-lucide-heart-pulse', tools: 'i-lucide-wrench'
}
const open = view => {
  state.view = view
  palette.value = false
}
const groups = computed(() => [
  { id: 'views', label: t.pilot_views, items: VIEWS.map(({ id, label, icon }) => ({ label, icon, onSelect: () => open(id) })) },
  { id: 'decisions', label: t.pilot_decisions, items: flow.waiting().map(({ id, title, icon }) => ({ label: title, icon, onSelect: () => { state.open = id; open('brief') } })) },
  ...config.pages.map(group => ({ id: group.label, label: group.label, items: group.pages.map(({ page, label }) => ({ label, icon: PAGE_ICONS[page], onSelect: () => window.location.assign(pageAddress(page)) })) }))
])
const onKey = event => {
  if (event.defaultPrevented || !isCommand(event, 'k', navigator.platform)) return
  event.preventDefault()
  if (palette.value) palette.value = false
  else if (state.page && document.querySelector('[role=dialog]') === null) palette.value = true
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" page="admin" :title="t.pilot_title">
        <template #tools>
          <UButton id="open-admin-pages" icon="i-lucide-layout-grid" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_pages" :title="t.pilot_pages" @click="pages = true" />
          <UButton id="open-palette" icon="i-lucide-text-search" variant="ghost" color="neutral" class="max-sm:hidden size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_go_to" :title="`${t.pilot_go_to} (${commandText('K')})`" :disabled="!state.page" @click="palette = true" />
          <UButton id="open-journal" icon="i-lucide-history" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_journal" :title="t.pilot_journal" :disabled="!state.page" @click="journal = true" />
        </template>
      </AppBar>

      <nav :aria-label="t.pilot_views" class="shrink-0 bg-default border-b border-default">
        <div class="max-w-7xl mx-auto sm:px-6 flex">
          <button v-for="entry in VIEWS" :id="'view-' + entry.id" :key="entry.id" type="button" class="max-sm:flex-1 flex items-center justify-center gap-2 min-h-12 px-2 sm:px-5 border-b-3 whitespace-nowrap cursor-pointer" :class="state.view === entry.id ? 'border-primary text-primary font-semibold' : 'border-transparent hover:bg-elevated'" :disabled="!state.page" :aria-current="state.view === entry.id ? 'page' : undefined" @click="state.view = entry.id">
            <UIcon :name="entry.icon" class="size-5 shrink-0 max-sm:hidden" />{{ entry.label }}
          </button>
        </div>
      </nav>

      <main ref="main" class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-5 sm:py-7">
          <div v-if="state.problem" class="px-8 py-14 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton>
          </div>
          <LoadingBones v-else-if="!state.page" shape="posture" :label="t.loading" />
          <component :is="view" v-else :key="state.view" :config="config" :state="state" :flow="flow" :settle="settle" :send="send" />
        </div>
      </main>
    </div>

    <USlideover v-model:open="pages" :description="t.pilot_pages_help" :ui="{ content: 'max-w-md' }">
      <template #title><DialogTitle icon="i-lucide-layout-grid">{{ t.pilot_pages }}</DialogTitle></template>
      <template #body>
        <nav class="space-y-5" :aria-label="t.pilot_pages">
          <div v-for="group in config.pages" :key="group.label">
            <h3 class="text-sm font-medium text-muted px-3">{{ group.label }}</h3>
            <ul class="mt-1 grid grid-cols-2 gap-1">
              <li v-for="entry in group.pages" :key="entry.page"><a :href="pageAddress(entry.page)" class="flex items-center gap-3 min-h-11 px-3 py-1.5 rounded-lg text-highlighted hover:bg-elevated"><UIcon :name="PAGE_ICONS[entry.page]" class="size-5 shrink-0 text-primary" />{{ entry.label }}</a></li>
            </ul>
          </div>
        </nav>
      </template>
    </USlideover>

    <USlideover v-model:open="journal" :description="t.pilot_journal_help" :ui="{ content: 'max-w-lg' }">
      <template #title><DialogTitle icon="i-lucide-history">{{ t.pilot_journal }}</DialogTitle></template>
      <template #body>
        <UEmpty v-if="!entries.length" icon="i-lucide-history" :title="t.pilot_journal_empty" :description="t.pilot_journal_empty_help" />
        <ol v-else id="journal" class="space-y-3">
          <li v-for="entry in entries" :key="entry.batch" class="rounded-xl border border-default p-4" :class="entry.undone && 'opacity-60'">
            <div class="flex items-start gap-3">
              <div class="min-w-0 flex-1">
                <p class="text-sm text-muted">{{ when(entry.at) }}<template v-if="entry.who">, {{ entry.who }}</template></p>
                <dl class="mt-1 space-y-1.5">
                  <div v-for="(change, index) in entry.changes" :key="index">
                    <dt class="font-semibold text-highlighted break-words" :class="entry.undone && 'line-through'">{{ change.name }}</dt>
                    <dd class="flex flex-wrap items-center gap-x-2 break-all"><template v-if="change.from">{{ change.from }}<UIcon name="i-lucide-arrow-right" class="size-4 text-muted" /></template>{{ change.to }}</dd>
                  </div>
                </dl>
                <p v-if="entry.undone" class="mt-1.5 text-sm">{{ t.pilot_undone }}</p>
              </div>
              <UButton v-if="entry.canUndo && !entry.undone" icon="i-lucide-undo-2" color="neutral" variant="outline" size="lg" :disabled="state.busy !== ''" @click="flow.undo(entry.batch)">{{ t.pilot_undo }}</UButton>
            </div>
          </li>
        </ol>
      </template>
    </USlideover>

    <Palette v-model:open="palette" :texts="t" :groups="groups" />
  </UApp>
</template>
