<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import ItemIcon from '../items/ItemIcon.vue'
import FilterPanel from './FilterPanel.vue'
import ManyDialog from './ManyDialog.vue'
import ResultPanel from './ResultPanel.vue'
import { activeFilters } from './filters.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts
props.shell.toast = useToast()

const names = {
  fields: { label: t.label, login: t.vault_login, url: t.vault_web_address, tags: t.tags, folder: t.folders, description: t.description },
  classification: {
    0: t.classification_level_unclassified,
    1: t.classification_level_public,
    2: t.classification_level_internal,
    3: t.classification_level_confidential,
    4: t.classification_level_restricted
  },
  health: {
    weak: t.security_dashboard_weak,
    breached: t.security_dashboard_breached,
    overdue: t.security_dashboard_overdue,
    no_expiry: t.security_dashboard_no_expiry,
    overshared: t.security_dashboard_overshared,
    reused: t.security_dashboard_reused,
    orphaned: t.security_dashboard_orphaned
  }
}
const CLASSIFICATION_COLORS = { 1: 'success', 2: 'info', 3: 'warning', 4: 'error' }

const day = value => new Date(value + 'T00:00').toLocaleDateString(document.documentElement.lang || undefined)
const quoted = value => `« ${String(value).trim()} »`
// What a filter in use is called on its button
const filterName = (key, value) => ({
  classification: () => names.classification[value],
  health: () => names.health[value],
  attachment: () => t.search_attachment_has,
  attachmentName: () => `${t.search_facet_attachments} ${quoted(value)}`,
  extensions: () => `${t.search_facet_attachments} ${quoted(value)}`,
  createdFrom: () => t.find_created_from.replace('#date#', day(value)),
  createdTo: () => t.find_created_until.replace('#date#', day(value)),
  updatedFrom: () => t.find_updated_from.replace('#date#', day(value)),
  updatedTo: () => t.find_updated_until.replace('#date#', day(value)),
  rotationPending: () => t.search_rotation_flagged,
  rotationAuto: () => t.search_rotation_auto,
  folder: () => value.label,
  tags: () => value,
  scope: () => value === 'shared' ? t.search_scope_shared : t.search_scope_personal,
  favourites: () => t.search_favourites,
  recent: () => t.search_recent,
  customField: () => state.options.customFields.find(field => field.value === value)?.label ?? '',
  customValue: () => quoted(value)
})[key]()
const chips = computed(() => activeFilters(state.filters, filterName))
const isPristine = computed(() => state.term === '' && chips.value.length === 0)

const drawer = ref(false)
const allFolders = ref(false)
const list = ref(null)
const detail = ref(null)
const dark = ref(document.documentElement.classList.contains('dark'))
const FOLDERS_SHOWN = 3
const folders = computed(() => allFolders.value ? state.folders : state.folders.slice(0, FOLDERS_SHOWN))

const sorts = [
  { value: 'label', label: t.label },
  { value: 'login', label: t.vault_login },
  { value: 'path', label: t.group },
  { value: 'tags', label: t.tags },
  { value: 'url', label: t.vault_web_address }
]
const chosen = computed(() => state.rows.filter(row => row.selectable).length)
const allSelected = computed(() => {
  const count = state.selection?.length ?? 0
  return count > 0 && (count === chosen.value || 'indeterminate')
})
const itemLink = row => 'index.php?' + new URLSearchParams({ page: 'items', group: row.folder, id: row.id })
const isNew = row => row.new_until * 1000 > Date.now()

const initials = computed(() => config.user.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase())
const account = computed(() => [
  [{ label: config.user.name, type: 'label' }],
  [
    { label: t.my_profile, icon: 'i-lucide-user-round', to: 'index.php?page=profile' },
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: 'index.php?page=search&ui=classic' }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const left = computed(() => `${Math.floor(state.sessionLeft / 60)}:${String(state.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => state.sessionLeft > 0 && state.sessionLeft <= 120)

// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}

watch(() => [state.term, state.filters], flow.searchSoon, { deep: true })
watch(() => [state.term, state.filters, state.sort], () => {
  allFolders.value = false
  list.value?.scrollTo(0, 0)
}, { deep: true })
watch(() => state.openId, () => { detail.value?.scrollTo(0, 0) })

const nearEnd = event => {
  const { scrollTop, clientHeight, scrollHeight } = event.target
  if (scrollHeight - scrollTop - clientHeight < 300 && state.problem === '') {
    flow.loadMore()
  }
}
const focusSearch = () => document.getElementById('search')?.focus()
const reset = () => {
  flow.reset()
  focusSearch()
}
const onKey = event => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    nextTick(focusSearch)
  } else if (event.key === 'Escape' && drawer.value) {
    drawer.value = false
  }
}
onMounted(() => {
  window.addEventListener('keydown', onKey)
  if (window.matchMedia('(pointer: fine)').matches) {
    focusSearch()
  }
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-default text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 shrink-0">
        <a id="home" href="index.php?page=items" class="flex items-center gap-3 min-h-11 px-2 rounded-lg hover:bg-white/15 focus-visible:outline-2 lg:w-64 shrink-0" :aria-label="t.me_home" :title="t.me_home">
          <UIcon name="i-lucide-arrow-left" class="size-5" />
          <span class="grid place-items-center size-9 rounded-lg bg-white max-sm:hidden"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold max-lg:hidden">{{ config.toolName }}</span>
        </a>
        <UInput id="search" v-model="state.term" class="flex-1 max-w-2xl" size="xl" icon="i-lucide-search" autocomplete="off" :placeholder="t.search_term_placeholder" :aria-label="t.find" :ui="{ base: 'text-base', trailing: 'pe-1' }" @keydown.enter="flow.search()">
          <template #trailing>
            <UButton v-if="state.term" id="clear-search" icon="i-lucide-x" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="t.vault_clear_search" @click="state.term = ''" />
            <span v-else class="hidden sm:flex pe-2 text-sm text-muted">Ctrl K</span>
          </template>
        </UInput>
        <span class="hidden lg:block flex-1" />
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

      <div class="flex-1 min-h-0 lg:grid" :class="state.openId > 0 ? 'lg:grid-cols-[18rem_minmax(19rem,1fr)_minmax(0,1fr)]' : 'lg:grid-cols-[18rem_minmax(0,1fr)]'">
        <div v-show="drawer" class="lg:hidden fixed inset-0 z-30 bg-black/50" @click="drawer = false" />
        <aside
          id="filters" :aria-label="t.search_filters" :class="drawer ? 'translate-x-0' : 'max-lg:-translate-x-full max-lg:invisible'"
          class="bg-muted border-e border-default overflow-y-auto p-3 lg:static lg:visible lg:translate-x-0 lg:w-auto lg:z-auto fixed inset-y-0 start-0 z-40 w-[min(21rem,90vw)] transition-transform"
        >
          <div class="flex items-center min-h-11 ps-2.5 mb-1">
            <h2 class="flex-1 text-lg font-bold text-highlighted">{{ t.search_filters }}</h2>
            <UButton id="close-filters" class="lg:hidden size-11 justify-center" icon="i-lucide-x" color="neutral" variant="ghost" :aria-label="t.close" @click="drawer = false" />
          </div>
          <FilterPanel :config="config" :state="state" :flow="flow" :names="names" />
        </aside>

        <main id="results" ref="list" class="h-full overflow-y-auto relative" :class="state.openId > 0 && 'max-lg:hidden lg:border-e border-default'" @scroll.passive="nearEnd">
          <div v-if="state.selection" id="selection" class="sticky top-0 z-10 bg-default border-b border-default flex items-center gap-1 ps-4 pe-2 min-h-15">
            <UCheckbox id="select-all" size="xl" class="py-2.5" :model-value="allSelected" :disabled="chosen === 0" :aria-label="t.select_all" :title="t.select_all" @update:model-value="flow.selectAll(allSelected !== true)" />
            <p class="flex-1 min-w-0 ps-3 font-semibold text-highlighted" aria-live="polite">{{ t.vault_many_selected.replace('#count#', state.selection.length) }}</p>
            <UButton id="many-move" icon="i-lucide-folder-input" color="neutral" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.vault_move" :title="t.vault_move" @click="flow.openMany('move')" />
            <UButton id="many-delete" icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.delete" :title="t.delete" @click="flow.openMany('delete')" />
            <UButton id="many-stop" icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.cancel" :title="t.cancel" @click="flow.setSelecting(false)" />
          </div>
          <div v-else class="sticky top-0 z-10 bg-default border-b border-default flex items-center gap-1 ps-4 pe-2 min-h-15">
            <div class="flex-1 min-w-0">
              <h1 class="text-lg font-bold text-highlighted leading-tight truncate">{{ state.searching ? t.search_results : t.find }}</h1>
              <p id="count" class="text-sm text-muted truncate" aria-live="polite">{{ state.loading && !state.rows.length ? t.loading : state.searching ? t.vault_count.replace('#count#', state.total) : '' }}</p>
            </div>
            <template v-if="state.rows.length">
              <UButton v-if="config.settings.several && chosen > 0" id="select-many" icon="i-lucide-list-checks" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_many_select" :title="t.vault_many_select" @click="flow.setSelecting(true)" />
              <USelect id="sort" :model-value="state.sort.by" value-key="value" size="lg" class="w-36 min-h-11 max-sm:hidden" :items="sorts" :aria-label="t.find_sort" :title="t.find_sort" @update:model-value="by => flow.setSort({ by })" />
              <UButton id="reverse" :icon="state.sort.reverse ? 'i-lucide-arrow-up-z-a' : 'i-lucide-arrow-down-a-z'" color="neutral" variant="ghost" class="size-11 justify-center" :aria-pressed="state.sort.reverse" :aria-label="t.find_reverse" :title="t.find_reverse" @click="flow.setSort({ reverse: !state.sort.reverse })" />
            </template>
            <UButton id="open-filters" class="lg:hidden min-h-11" size="lg" icon="i-lucide-sliders-horizontal" color="neutral" variant="outline" :aria-expanded="drawer" @click="drawer = true">{{ t.search_filters }}<template v-if="chips.length"> ({{ chips.length }})</template></UButton>
          </div>

          <div v-if="chips.length" id="chips" class="flex flex-wrap items-center gap-2 px-4 py-2 border-b border-default">
            <UButton v-for="chip in chips" :key="chip.key + (chip.value.value ?? chip.value)" :data-chip="chip.key" size="md" variant="soft" class="min-h-9 max-w-full" trailing-icon="i-lucide-x" :aria-label="`${t.delete} ${chip.label}`" @click="flow.removeFilter(chip)"><span class="truncate">{{ chip.label }}</span></UButton>
            <UButton id="reset" size="md" color="neutral" variant="ghost" class="min-h-9" @click="reset">{{ t.search_clear_all }}</UButton>
          </div>

          <section v-if="state.folders.length" id="folders" :aria-label="t.folders" class="border-b border-default">
            <h2 class="px-4 pt-3 pb-1 text-sm font-semibold text-muted">{{ t.folders }}</h2>
            <ul class="divide-y divide-default">
              <li v-for="folder in folders" :key="folder.id">
                <a :href="'index.php?page=items&group=' + folder.id" class="flex items-center gap-3 px-4 py-2.5 hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary">
                  <UIcon name="i-lucide-folder" class="size-5 mx-2.5 text-toned shrink-0" />
                  <span class="flex-1 min-w-0">
                    <span class="block truncate font-medium text-highlighted">{{ folder.title }}</span>
                    <span v-if="folder.path" class="block truncate text-sm text-muted">{{ folder.path }}</span>
                  </span>
                  <UIcon name="i-lucide-chevron-right" class="size-5 text-dimmed" />
                </a>
              </li>
            </ul>
            <UButton v-if="!allFolders && state.folders.length > FOLDERS_SHOWN" id="all-folders" color="neutral" variant="ghost" size="lg" class="mx-2 my-1 min-h-11" icon="i-lucide-chevron-down" @click="allFolders = true">{{ t.folders }} ({{ state.folders.length }}{{ state.moreFolders ? '+' : '' }})</UButton>
            <p v-else-if="state.moreFolders" class="px-4 py-2 text-sm text-muted">{{ t.search_folder_results_more }}</p>
          </section>

          <h2 v-if="state.folders.length && state.rows.length" class="px-4 pt-3 pb-1 text-sm font-semibold text-muted">{{ t.items }}</h2>
          <ul v-if="state.rows.length" id="rows" class="divide-y divide-default">
            <li v-for="row in state.rows" :key="row.id" class="group relative flex items-center" :class="state.openId === row.id ? 'bg-primary/10' : 'hover:bg-elevated/60'">
              <label v-if="state.selection" :data-select="row.id" class="flex-1 min-w-0 flex items-center gap-3 px-4 py-3" :class="row.selectable ? 'cursor-pointer' : 'opacity-50'">
                <UCheckbox size="xl" :model-value="state.selection.includes(row.id)" :disabled="!row.selectable" :aria-label="row.label" @update:model-value="flow.toggleRow(row.id)" />
                <span class="flex-1 min-w-0">
                  <span class="block truncate font-medium text-highlighted">{{ row.label }}</span>
                  <span class="block truncate text-sm text-muted">{{ row.path }}</span>
                </span>
              </label>
              <template v-else>
                <button type="button" :data-item="row.id" :aria-current="state.openId === row.id ? 'true' : undefined" class="flex-1 min-w-0 flex items-center gap-3 ps-4 pe-2 py-3 text-start cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="flow.openItem(row)">
                  <span class="grid place-items-center size-10 rounded-lg bg-elevated text-toned shrink-0"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
                  <span class="flex-1 min-w-0">
                    <span class="flex items-center gap-2">
                      <span class="truncate font-medium text-highlighted">{{ row.label }}</span>
                      <UBadge v-if="row.classification > 0" data-classification :color="CLASSIFICATION_COLORS[row.classification]" variant="subtle" size="md">{{ names.classification[row.classification] }}</UBadge>
                      <UBadge v-if="isNew(row)" variant="soft" size="md">{{ t.new }}</UBadge>
                      <UIcon v-if="row.overdue" name="i-lucide-calendar-clock" class="size-4 text-error shrink-0" role="img" :aria-label="t.security_dashboard_overdue" :title="t.security_dashboard_overdue" />
                    </span>
                    <span class="block truncate text-sm text-muted">{{ row.path }}</span>
                    <span v-if="row.login || row.url" class="block truncate text-sm">{{ [row.login, row.url].filter(Boolean).join(' · ') }}</span>
                    <span v-if="row.description && state.openId === 0" class="hidden lg:block truncate text-sm text-muted">{{ row.description }}</span>
                  </span>
                  <span v-if="row.tags.length && state.openId === 0" class="hidden xl:flex gap-1 shrink-0 max-w-64 overflow-hidden">
                    <UBadge v-for="tag in row.tags.slice(0, 3)" :key="tag" color="neutral" variant="soft" size="md">{{ tag }}</UBadge>
                  </span>
                </button>
                <span class="hidden lg:group-hover:flex lg:group-focus-within:flex absolute end-14 bg-default rounded-lg shadow-md ring ring-default">
                  <CopyButton v-if="row.login" :copy="() => flow.copy(row.login, t.vault_login)" :label="t.vault_copy.replace('#what#', t.vault_login)" icon="i-lucide-user-round" />
                  <CopyButton :copy="() => flow.copyPassword(row.id)" :label="t.vault_copy.replace('#what#', t.index_password)" icon="i-lucide-key-round" />
                  <UButton :to="itemLink(row)" class="size-11 justify-center" icon="i-lucide-external-link" color="neutral" variant="ghost" :aria-label="t.favorites_open_item" :title="t.favorites_open_item" />
                </span>
                <UButton
                  v-if="row.favourite !== null" :data-star="row.id" class="size-11 justify-center me-1 shrink-0" icon="i-lucide-star" variant="ghost" :color="row.favourite ? 'warning' : 'neutral'"
                  :class="!row.favourite && 'text-dimmed'" :aria-pressed="row.favourite" :disabled="state.starring.includes(row.id)" :aria-label="row.favourite ? t.unfavorite : t.favorite" :title="row.favourite ? t.unfavorite : t.favorite" @click="flow.toggleFavourite(row)"
                />
              </template>
            </li>
          </ul>

          <div v-if="state.problem" class="px-8 py-10 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.retry()">{{ t.vault_try_again }}</UButton>
          </div>
          <div v-else-if="flow.hasMore()" class="p-4 text-center">
            <UButton id="more" size="lg" color="neutral" variant="outline" :loading="state.loading" @click="flow.loadMore()">{{ t.vault_load_more }}</UButton>
          </div>
          <div v-else-if="!state.searching" id="hint" class="px-8 py-14 text-center">
            <UIcon name="i-lucide-search" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 text-muted text-balance">{{ t.search_no_criteria }}</p>
          </div>
          <div v-else-if="!state.loading && !state.rows.length" id="empty" class="px-8 py-14 text-center">
            <UIcon name="i-lucide-search-x" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 text-lg font-semibold text-highlighted">{{ t.vault_no_result }}</p>
            <p class="mt-1 mb-4 text-muted">{{ t.find_no_result_help }}</p>
            <UButton v-if="!isPristine" size="lg" color="neutral" variant="outline" class="min-h-11" @click="reset">{{ t.search_clear_all }}</UButton>
          </div>
        </main>

        <section v-if="state.openId > 0" id="detail" ref="detail" class="h-full overflow-y-auto">
          <ResultPanel :texts="t" :state="state" :flow="flow" :link="itemLink" />
        </section>
      </div>
    </div>
    <ManyDialog :texts="t" :state="state" :flow="flow" />
  </UApp>
</template>
