<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AppBar from '../frame/AppBar.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { isCommand } from '../frame/keys.js'
import { commandText } from '../frame/pagesKeys.js'
import { pageAddress } from '../frame/panorama.js'
import Accounts from './Accounts.vue'
import Api from './Api.vue'
import Backups from './Backups.vue'
import Bench from './Bench.vue'
import Blocks from './Blocks.vue'
import Detail from './Detail.vue'
import Directories from './Directories.vue'
import Emails from './Emails.vue'
import Health from './Health.vue'
import Identity from './Identity.vue'
import Import from './Import.vue'
import ItemFields from './ItemFields.vue'
import Keys from './Keys.vue'
import Linux from './Linux.vue'
import Logs from './Logs.vue'
import Palette from './Palette.vue'
import Reports from './Reports.vue'
import Reviews from './Reviews.vue'
import Rights from './Rights.vue'
import Secrets from './Secrets.vue'
import Settings from './Settings.vue'
import Sharing from './Sharing.vue'
import SideMenu from './SideMenu.vue'
import SignIn from './SignIn.vue'
import Sure from './Sure.vue'
import Tasks from './Tasks.vue'
import Today from './Today.vue'
import Topic from './Topic.vue'
import Trash from './Trash.vue'
import Usage from './Usage.vue'
import { findable } from './find.js'
import { SUBJECTS, fill, nameOf } from './flow.js'
import { goToLine } from './line.js'
import { PAGES, REPLACED, count } from './pages.js'
import { REPORTS } from './proof.js'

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
const mfa = ref(null)
state.confirmMfa = message => mfa.value.ask([message])

const VIEWS = { today: Today, rules: Bench, accounts: Accounts, rights: Rights, directories: Directories, signin: SignIn, blocks: Blocks, secrets: Secrets, api: Api, health: Health, keys: Keys, tasks: Tasks, backups: Backups, emails: Emails, linux: Linux, reviews: Reviews, reports: Reports, usage: Usage, logs: Logs, trash: Trash, sharing: Sharing, fields: ItemFields, identity: Identity, import: Import, settings: Settings }
const about = computed(() => PAGES[state.view] || SUBJECTS.some(({ id }) => id === state.view) ? t[`pilot_topic_${state.view}_about`] : '')
const main = ref(null)
watch(() => state.view, () => main.value?.scrollTo(0, 0))

// ---- each page that settles something keeps its own address, to be kept or sent
const address = view => pageAddress(PAGES[view]?.page ?? 'admin', PAGES[view]?.page === 'admin' ? { view } : {})
const given = config.view || 'today'
watch(() => state.view, (view, before) => {
  if (address(view) !== address(before)) window.history.pushState({ view }, '', address(view))
})
const onPop = event => {
  const view = event.state?.view ?? given
  if (view !== state.view) flow.go(view)
}
// What is painted or written in a sentence is lost with the page
const isDraft = () => state.writing || Object.keys(state.painted).length > 0 || [state.rules, state.fields].some(drafts => Object.values(drafts).some(draft => Object.keys(draft).length > 0))
const onLeave = event => { if (isDraft()) event.preventDefault() }

// ---- what is done can be undone, from here or from the journal
const done = (title, batch, description = batch ? t.pilot_done : '') => toast.add({
  title,
  description,
  icon: 'i-lucide-check',
  actions: batch ? [{ label: t.pilot_undo, color: 'neutral', variant: 'outline', onClick: () => flow.undo(batch) }] : []
})
const settle = async decision => {
  const batch = await flow.settle(decision)
  if (batch !== '') done(decision.title, decision.final ? '' : batch)
}
const send = async how => {
  const n = flow.moved().length
  const answer = await flow.send(how)
  if (answer === null) return
  if (how === 'watch') {
    toast.add({ title: t.pilot_watch_started, description: t.pilot_watch_started_help, icon: 'i-lucide-eye' })
  } else {
    done(count(t, 'pilot_rules_done', n), answer.batch)
  }
}

// ---- an indicator opened
const gauge = computed(() => state.page?.gauges.find(({ id }) => id === state.gauge))
const isOpened = computed({
  get: () => gauge.value !== undefined,
  set: value => { if (!value) state.gauge = '' }
})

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
const open = (view, more = {}, wish = null) => {
  palette.value = false
  pages.value = false
  flow.go(view, wish)
  Object.assign(state, more)
}
// Page of the control centre that takes the place of a former one
const viewOf = page => REPLACED[page]
const leaveTo = (event, page) => {
  if (!viewOf(page) || event.ctrlKey || event.metaKey || event.shiftKey) return
  event.preventDefault()
  open(viewOf(page), {}, { oauth: { kind: 'oauth' }, emails_templates: { texts: true } }[page] ?? null)
}
const acts = [
  { label: t.pilot_add_person, icon: 'i-lucide-user-plus', onSelect: () => open('accounts', {}, { add: true }) },
  { label: t.pilot_add_folder, icon: 'i-lucide-folder-plus', onSelect: () => open('rights', {}, { create: 'folder' }) },
  { label: t.pilot_add_role, icon: 'i-lucide-id-card', onSelect: () => open('rights', {}, { create: 'role' }) },
  { label: t.pilot_add_address, icon: 'i-lucide-ban', onSelect: () => open('blocks', {}, { add: true }) },
  { label: t.pilot_try, icon: 'i-lucide-play', onSelect: () => open('directories', {}, { test: true }) },
  { label: t.pilot_run_one, icon: 'i-lucide-list-checks', onSelect: () => open('tasks', {}, { run: true }) },
  { label: t.pilot_backup_now, icon: 'i-lucide-archive', onSelect: () => open('backups', {}, { run: true }) },
  { label: t.pilot_mail_test, icon: 'i-lucide-send', onSelect: () => open('emails', {}, { test: true }) },
  { label: t.pilot_text_write, icon: 'i-lucide-mail-open', onSelect: () => open('emails', {}, { texts: true }) },
  { label: t.pilot_review_start, icon: 'i-lucide-clipboard-check', onSelect: () => open('reviews', {}, { start: true }) },
  { label: t.pilot_field_add, icon: 'i-lucide-text-cursor-input', onSelect: () => open('fields', {}, { add: true }) }
]
// What the server knows, read again each time the palette opens: what it had is searched meanwhile
const known = ref(null)
const isReading = ref(false)
watch(palette, async on => {
  if (!on || isReading.value) return
  isReading.value = true
  known.value = await flow.readFindable() ?? known.value
  isReading.value = false
})
// A page is found by the name of the former ones it replaces too
const formerOf = view => config.pages.flatMap(group => group.pages).filter(({ page }) => viewOf(page) === view).map(({ label }) => label)
const views = [{ id: 'today', icon: 'i-lucide-sun' }, ...SUBJECTS, ...Object.entries(PAGES).map(([id, { icon }]) => ({ id, icon })), { id: 'rules', icon: 'i-lucide-sliders-vertical' }]
const fixed = [
  { id: 'topics', label: t.pilot_menu, first: true, rows: findable(views.map(({ id, icon }) => ({ label: nameOf(t, id), description: t[`pilot_topic_${id}_about`], aka: formerOf(id), icon, onSelect: () => open(id) }))) },
  { id: 'acts', label: t.pilot_acts, first: true, rows: findable(acts) }
]
const moving = computed(() => [
  { id: 'decisions', label: t.pilot_decisions, first: true, rows: findable(flow.waiting().map(({ id, title, icon }) => ({ label: title, icon, onSelect: () => open('today', { open: id }) }))) },
  { id: 'gauges', label: t.pilot_dial, rows: findable((state.page?.gauges ?? []).map(({ id, name, icon, topic }) => ({ label: name, icon, onSelect: () => open(topic, { gauge: id }) }))) }
])
const LISTS = { blacklist: ['i-lucide-ban', t.pilot_list_black], whitelist: ['i-lucide-shield-check', t.pilot_list_white] }
const named = computed(() => {
  const { people = [], roles = [], folders = [], settings = [], fields = [], texts: mails = [], tasks = [], addresses = [], hosts = [], searches = [] } = known.value ?? {}
  return [
    { id: 'people', label: t.pilot_topic_accounts, rows: people.map(({ id, name, login, mail, state: is }) => ({ label: name, suffix: login, description: [mail, is !== 'open' && t['pilot_sign_' + is]].filter(Boolean).join(' · '), icon: is === 'open' ? 'i-lucide-user' : 'i-lucide-user-x', onSelect: () => open('accounts', {}, is === 'trash' ? { test: 'trash' } : { person: id }) })) },
    { id: 'roles', label: t.pilot_roles, rows: roles.map(({ id, name, people: n }) => ({ label: name, description: count(t, 'pilot_people', n), icon: 'i-lucide-id-card', onSelect: () => open('rights', {}, { role: id }) })) },
    { id: 'folders', label: t.pilot_trash_folders, rows: folders.map(({ id, name, in: path }) => ({ label: name, description: path, icon: 'i-lucide-folder', onSelect: () => open('rights', {}, { folder: id }) })) },
    { id: 'settings', label: t.pilot_find_settings, rows: settings.map(({ page, id, text, value, names, settings: keys }) => ({ label: text, suffix: value.length > 40 ? value.slice(0, 40) + '…' : value, description: [nameOf(t, page), ...keys].join(' · '), words: names.join(' '), icon: PAGES[page].icon, onSelect: () => { palette.value = false; goToLine(state, flow, { page, id }) } })) },
    { id: 'fields', label: t.pilot_topic_fields, rows: fields.map(({ id, name, group, in: set }) => ({ label: name, description: set, icon: 'i-lucide-text-cursor-input', onSelect: () => open('fields', {}, { field: id, group }) })) },
    { id: 'texts', label: t.pilot_find_texts, rows: mails.map(({ id, name, about: what }) => ({ label: name, description: what, icon: 'i-lucide-mail-open', onSelect: () => open('emails', {}, { text: id }) })) },
    { id: 'reports', label: t.pilot_topic_reports, rows: [...searches.map(({ id, name }) => ({ label: name, description: t.pilot_searches, icon: 'i-lucide-search', onSelect: () => open('reports', {}, { report: id }) })), ...REPORTS.map(({ id, icon }) => ({ label: t['pilot_report_' + id], icon, onSelect: () => open('reports', {}, { report: id }) }))] },
    { id: 'tasks', label: t.pilot_topic_tasks, rows: tasks.map(({ id, name, about: what }) => ({ label: name, description: what, icon: 'i-lucide-list-checks', onSelect: () => open('tasks', {}, { task: id }) })) },
    { id: 'addresses', label: t.pilot_topic_blocks, rows: addresses.map(({ list, ip, note }) => ({ label: ip, suffix: LISTS[list][1], description: note, icon: LISTS[list][0], onSelect: () => open('blocks') })) },
    { id: 'hosts', label: t.pilot_hosts, rows: hosts.map(({ name, address: host }) => ({ label: name, description: host, icon: 'i-lucide-server', onSelect: () => open('linux') })) }
  ].map(group => ({ ...group, rows: findable(group.rows) }))
})
const groups = computed(() => [...fixed, ...moving.value, ...named.value])
const onKey = event => {
  // Ctrl+F reaches the search of the page, when it has one
  const search = document.getElementById('page-search')
  if (!event.defaultPrevented && search && isCommand(event, 'f', navigator.platform) && document.querySelector('[role=dialog]') === null) {
    event.preventDefault()
    search.focus()
    search.select()
    return
  }
  if (event.defaultPrevented || !isCommand(event, 'k', navigator.platform)) return
  event.preventDefault()
  if (palette.value) palette.value = false
  else if (state.page && document.querySelector('[role=dialog]') === null) palette.value = true
}
const listeners = { keydown: onKey, popstate: onPop, beforeunload: onLeave }
onMounted(() => Object.entries(listeners).forEach(([name, listener]) => window.addEventListener(name, listener)))
onBeforeUnmount(() => Object.entries(listeners).forEach(([name, listener]) => window.removeEventListener(name, listener)))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" :page="PAGES[state.view]?.page ?? 'admin'" :title="t.pilot_title">
        <template #tools>
          <UButton id="open-admin-pages" icon="i-lucide-layout-grid" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_pages" :title="t.pilot_pages" @click="pages = true" />
          <UButton id="open-palette" icon="i-lucide-text-search" variant="ghost" color="neutral" class="max-sm:hidden size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_go_to" :title="`${t.pilot_go_to} (${commandText('K')})`" :disabled="!state.page" @click="palette = true" />
          <UButton id="open-journal" icon="i-lucide-history" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="t.pilot_journal" :title="t.pilot_journal" :disabled="!state.page" @click="journal = true" />
        </template>
      </AppBar>

      <main ref="main" class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-[100rem] mx-auto px-4 sm:px-6 py-5 sm:py-7">
          <div v-if="state.problem" class="px-8 py-14 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton>
          </div>
          <LoadingBones v-else-if="!state.page" shape="posture" :label="t.loading" />
          <div v-else class="lg:grid lg:grid-cols-[16.5rem_minmax(0,1fr)] gap-7 items-start">
            <SideMenu :config="config" :state="state" :flow="flow" />
            <div class="min-w-0 @container">
              <div class="flex flex-wrap items-center gap-x-4 gap-y-1 mb-5">
                <h1 id="view-title" class="text-3xl font-bold text-highlighted">{{ nameOf(t, state.view) }}</h1>
                <span v-if="about" class="text-muted">{{ about }}</span>
                <span class="flex-1" />
                <UButton id="pin" color="neutral" variant="ghost" size="lg" :icon="state.page.start === state.view ? 'i-lucide-pin' : 'i-lucide-pin-off'" :aria-pressed="state.page.start === state.view" :loading="state.busy === 'pilot_start'" @click="flow.pin()">{{ state.page.start === state.view ? t.pilot_start_is : t.pilot_start_here }}</UButton>
              </div>
              <LoadingBones v-if="PAGES[state.view] && !state.pages[state.view]" shape="posture" :label="t.loading" />
              <component :is="VIEWS[state.view]" v-else-if="PAGES[state.view]" :key="state.view" :config="config" :state="state" :flow="flow" :done="done" />
              <component :is="VIEWS[state.view] ?? Topic" v-else :key="state.view" :config="config" :state="state" :flow="flow" :settle="settle" :send="send" />
            </div>
          </div>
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
              <li v-for="entry in group.pages" :key="entry.page"><a :href="pageAddress(entry.page)" class="flex items-center gap-3 min-h-11 px-3 py-1.5 rounded-lg text-highlighted hover:bg-elevated" @click="leaveTo($event, entry.page)"><UIcon :name="PAGE_ICONS[entry.page]" class="size-5 shrink-0 text-primary" />{{ entry.label }}</a></li>
            </ul>
          </div>
        </nav>
      </template>
    </USlideover>

    <USlideover v-model:open="isOpened" :description="gauge ? nameOf(t, gauge.topic) : ''" :ui="{ content: 'max-w-lg' }">
      <template #title><DialogTitle v-if="gauge" :icon="gauge.icon">{{ gauge.name }}</DialogTitle></template>
      <template #body><Detail v-if="gauge" :config="config" :state="state" :flow="flow" :settle="settle" :gauge="gauge" /></template>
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

    <Sure ref="mfa" :texts="t" />
    <Palette v-model:open="palette" :texts="t" :groups="groups" :loading="isReading" />
  </UApp>
</template>
