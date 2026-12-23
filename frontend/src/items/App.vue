<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import BellPanel from './BellPanel.vue'
import CardsPanel from './CardsPanel.vue'
import CopyButton from '../shared/CopyButton.vue'
import ImagePreview from './ImagePreview.vue'
import ItemDialog from './ItemDialog.vue'
import ItemForm from './ItemForm.vue'
import ItemIcon from './ItemIcon.vue'
import ItemView from './ItemView.vue'
import QuickPanel from './QuickPanel.vue'
import { chosenIcon, folderRights } from './folders.js'
import { laprColor } from './lapr.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  loadMeasure: { type: Function, required: true },
  measure: { type: Function, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts
props.shell.toast = useToast()

// Asked before anything that would drop what the user typed
const leaving = ref(false)
let answerLeaving = null
props.shell.confirmLeave = () => new Promise(resolve => {
  answerLeaving?.(false)
  answerLeaving = resolve
  leaving.value = true
})
const answer = value => {
  answerLeaving?.(value)
  answerLeaving = null
  leaving.value = false
}

const MENU_ICONS = {
  search: 'i-lucide-search',
  favourites: 'i-lucide-star',
  'utilities.renewal': 'i-lucide-calendar-clock',
  kb: 'i-lucide-book-open',
  suggestion: 'i-lucide-lightbulb',
  dashboard: 'i-lucide-shield-check',
  import: 'i-lucide-upload',
  export: 'i-lucide-download',
  lapr_endpoints: 'i-lucide-server',
  lapr_accounts: 'i-lucide-server-cog',
  lapr_policies: 'i-lucide-refresh-cw',
  users: 'i-lucide-users',
  roles: 'i-lucide-id-card',
  folders: 'i-lucide-folder-cog',
  reviews: 'i-lucide-clipboard-check',
  'utilities.database': 'i-lucide-database',
  'utilities.deletion': 'i-lucide-trash-2',
  'utilities.logs': 'i-lucide-scroll-text'
}

const LAPR_CLASSES = { success: 'text-success', error: 'text-error', neutral: 'text-muted' }

const drawer = ref(false)
const search = ref('')
const expanded = ref([])
const detail = ref(null)
const list = ref(null)
const dark = ref(document.documentElement.classList.contains('dark'))

const folder = computed(() => state.foldersReady ? flow.folder(state.folderId) : undefined)
const children = computed(() => state.searching ? [] : folder.value?.children ?? [])
const title = computed(() => state.searching ? t.search_results : folder.value?.title ?? '')
const count = computed(() => t.vault_count.replace('#count#', state.rows.length + (state.hasMore ? '+' : '')))
const subtitle = computed(() => {
  const parents = flow.path(state.folderId).slice(0, -1).map(parent => parent.title).join(' › ')
  return state.searching || parents === '' ? count.value : parents
})
const tree = computed(() => {
  const node = value => ({
    value: String(value.id),
    label: value.title,
    folder: value,
    onSelect: () => { drawer.value = false; flow.openFolder(value.id) },
    children: value.children.length > 0 ? value.children.map(node) : undefined
  })
  return state.folders.map(node)
})
const selected = computed(() => state.folderId > 0 ? { value: String(state.folderId) } : undefined)
const initials = computed(() => config.user.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase())

const page = name => 'index.php?page=' + name
const pages = computed(() => config.menu.map(group => group.map(entry => ({
  label: entry.label, icon: MENU_ICONS[entry.page], to: page(entry.page)
}))))
const account = computed(() => [
  [{ label: config.user.name, type: 'label' }],
  [
    { label: t.my_profile, icon: 'i-lucide-user-round', to: page('profile') },
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: classicUrl('classic') }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const canCreate = computed(() => !state.searching && folder.value && !folder.value.blocked && !folder.value.readOnly && !config.user.readOnly)
const classicEntry = computed(() => [{ label: t.vault_classic_page, icon: 'i-lucide-external-link', to: classicUrl('classic-once') }])
const rights = computed(() => folderRights(folder.value, config.user, state.access))
const canSelect = computed(() => !config.user.readOnly && (state.searching || folder.value?.readOnly === false) && state.rows.some(row => !row.denied))
const canCreateFolder = computed(() => state.foldersReady && !config.user.readOnly && (config.user.managesFolders || state.folders.some(root => root.personal)))
const createFolder = async () => {
  drawer.value = false
  await flow.folders.open('folder-add')
}
const lockText = lock => `${t.ws_being_edited_by} ${lock.name}`
const viewersText = viewers => `${t.item_viewed_by} ${viewers.names.join(', ')}`
const liveLost = `${t.ws_realtime_disconnected}. ${t.ws_click_to_reload}`
const reloadPage = () => window.location.reload()
const openQuick = () => {
  drawer.value = false
  flow.panels.openQuick()
}
const openCards = () => {
  drawer.value = false
  flow.cards.open()
}
const sendNote = () => {
  drawer.value = false
  flow.actions.openNote()
}
const allSelected = computed(() => {
  const chosen = state.selection?.length ?? 0
  return chosen > 0 && (chosen === state.rows.filter(row => !row.denied).length || 'indeterminate')
})
const folderActions = computed(() => [
  canSelect.value ? [{ label: t.vault_many_select, icon: 'i-lucide-list-checks', onSelect: () => flow.setSelecting(true) }] : [],
  state.searching
    ? []
    : [
        rights.value.add && { label: t.vault_folder_new, icon: 'i-lucide-folder-plus', onSelect: () => flow.folders.open('folder-add') },
        rights.value.edit && { label: t.vault_folder_edit, icon: 'i-lucide-pencil', onSelect: () => flow.folders.open('folder-edit') },
        rights.value.copy && { label: t.vault_folder_copy, icon: 'i-lucide-copy', onSelect: () => flow.folders.open('folder-copy') },
        rights.value.remove && { label: t.vault_folder_delete, icon: 'i-lucide-trash-2', color: 'error', onSelect: () => flow.folders.open('folder-delete') }
      ].filter(Boolean),
  classicEntry.value
].filter(group => group.length > 0))
const classicUrl = ui => page('items') + (state.folderId > 0 ? `&group=${state.folderId}` : '') + '&ui=' + ui

// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}

let typing = null
const cancelTyping = () => clearTimeout(typing)
watch(search, value => {
  cancelTyping()
  if (value !== state.query) {
    typing = setTimeout(async () => {
      if (await flow.search(value) === false) {
        search.value = state.query
      }
    }, 300)
  }
})
// Opening a folder and the Back button change the search too
watch(() => state.query, value => { search.value = value })
watch(() => state.folderId, () => { cancelTyping(); search.value = state.query })

// The folder in use stays visible in the tree
watch([() => state.folderId, () => state.folders], () => {
  const parents = flow.path(state.folderId).map(parent => String(parent.id))
  expanded.value = [...new Set([...expanded.value, ...parents])]
})
watch(() => [state.openId, state.form === null], () => { detail.value?.scrollTo(0, 0) })
watch(() => [state.folderId, state.searching, state.query], () => { list.value?.scrollTo(0, 0) })

// Items are dragged with a mouse: a long press on a touch screen keeps its usual meaning
const mouse = window.matchMedia('(pointer: fine)').matches
const dragged = ref(null)
const over = ref(0)
let waiting = 0
let expanding = null
const canDrag = row => mouse && flow.actions.canDrag(row)
const stopHover = () => {
  clearTimeout(expanding)
  waiting = 0
  over.value = 0
}
const startDrag = (event, row) => {
  dragged.value = row
  event.dataTransfer.effectAllowed = 'move'
  // Firefox does not start without data
  event.dataTransfer.setData('text/plain', row.label)
}
const endDrag = () => {
  stopHover()
  dragged.value = null
}
const folderUnder = event => {
  const line = event.target.closest('[data-folder], [role=treeitem]')
  return Number((line?.matches('[data-folder]') ? line : line?.querySelector('[data-folder]'))?.dataset.folder) || 0
}
const dragOver = event => {
  if (dragged.value === null) {
    return
  }
  const id = folderUnder(event)
  const accepted = flow.actions.canDrop(dragged.value, id)
  if (accepted) {
    event.preventDefault()
    event.dataTransfer.dropEffect = 'move'
  }
  // A folder kept under the pointer opens, whether it accepts the item or not
  if (id !== waiting) {
    clearTimeout(expanding)
    waiting = id
    expanding = setTimeout(() => { expanded.value = [...new Set([...expanded.value, String(id)])] }, 700)
  }
  over.value = accepted ? id : 0
}
const dragLeave = event => {
  if (!event.currentTarget.contains(event.relatedTarget)) {
    stopHover()
  }
}
const drop = event => {
  const row = dragged.value
  if (row !== null) {
    event.preventDefault()
    flow.actions.drop(row, folderUnder(event))
    // The line may leave the list before the browser ends the drag
    endDrag()
  }
}

const nearEnd = event => {
  const { scrollTop, clientHeight, scrollHeight } = event.target
  if (scrollHeight - scrollTop - clientHeight < 300 && state.listError === '') {
    flow.loadMore()
  }
}
const renewalText = row => (row.renewal.state === 'expired' ? t.vault_renew_overdue : t.vault_renew_on).replace('#date#', row.renewal.date)
const left = computed(() => `${Math.floor(state.sessionLeft / 60)}:${String(state.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => state.sessionLeft > 0 && state.sessionLeft <= 120)

const onKey = event => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    nextTick(() => document.getElementById('search')?.focus())
  } else if (event.key === 'Escape' && drawer.value) {
    drawer.value = false
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-default text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 shrink-0">
        <UButton id="menu" class="lg:hidden size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" icon="i-lucide-menu" variant="ghost" color="neutral" :aria-label="t.vault_open_folders" :aria-expanded="drawer" @click="drawer = true" />
        <a href="index.php?page=items" class="hidden lg:flex items-center gap-3 w-64 shrink-0">
          <span class="grid place-items-center size-9 rounded-lg bg-white"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold">{{ config.toolName }}</span>
        </a>
        <UInput id="search" v-model="search" class="flex-1 max-w-2xl" size="xl" icon="i-lucide-search" autocomplete="off" :placeholder="t.vault_search" :aria-label="t.vault_search" :ui="{ base: 'text-base', trailing: 'pe-1' }">
          <template #trailing>
            <UButton v-if="search" id="clear-search" icon="i-lucide-x" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="t.vault_clear_search" @click="search = ''" />
            <span v-else class="hidden sm:flex pe-2 text-sm text-muted">Ctrl K</span>
          </template>
        </UInput>
        <span class="hidden lg:block flex-1" />
        <UButton v-if="state.live.lost" id="live-lost" icon="i-lucide-cloud-off" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="liveLost" :title="liveLost" @click="reloadPage" />
        <BellPanel v-if="config.settings.notifications" :texts="t" :bell="state.bell" :panels="flow.panels" />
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

      <div class="flex-1 min-h-0 lg:grid lg:grid-cols-[17rem_minmax(19rem,24rem)_minmax(0,1fr)]">
        <div v-show="drawer" class="lg:hidden fixed inset-0 z-30 bg-black/50" @click="drawer = false" />

        <nav
          id="folders" :aria-label="t.folders" :class="drawer ? 'translate-x-0' : 'max-lg:-translate-x-full max-lg:invisible'"
          @dragover="dragOver" @dragleave="dragLeave" @drop="drop"
          class="bg-muted border-e border-default overflow-y-auto p-3 lg:static lg:visible lg:translate-x-0 lg:w-auto lg:z-auto fixed inset-y-0 start-0 z-40 w-[min(20rem,86vw)] transition-transform"
        >
          <UDropdownMenu v-if="pages.length" :items="pages" size="xl" :content="{ align: 'start' }">
            <UButton id="pages" block size="lg" icon="i-lucide-layout-grid" color="neutral" variant="ghost" class="justify-start min-h-11" trailing-icon="i-lucide-chevron-down" :ui="{ trailingIcon: 'ms-auto' }">{{ t.vault_other_pages }}</UButton>
          </UDropdownMenu>
          <UButton v-if="config.settings.quickAccess" id="quick-access" block size="lg" icon="i-lucide-zap" color="neutral" variant="ghost" class="justify-start min-h-11" @click="openQuick">{{ t.quick_access_title }}</UButton>
          <UButton v-if="config.settings.sendNotes" id="send-note" block size="lg" icon="i-lucide-send" color="neutral" variant="ghost" class="justify-start min-h-11" @click="sendNote">{{ t.secure_send_send_a_secret }}</UButton>
          <UButton v-if="config.cards" id="cards" block size="lg" icon="i-lucide-credit-card" color="neutral" variant="ghost" class="justify-start min-h-11" @click="openCards">{{ t.payment_cards_title }}</UButton>
          <div class="mt-3 mb-1 ps-2.5 flex items-center min-h-11">
            <h2 class="flex-1 font-semibold text-highlighted">{{ t.folders }}</h2>
            <UButton v-if="canCreateFolder" id="new-folder" icon="i-lucide-folder-plus" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_folder_new" :title="t.vault_folder_new" @click="createFolder" />
          </div>
          <div v-if="state.foldersError" class="p-2.5">
            <p class="text-error mb-2">{{ state.foldersError }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.retry()">{{ t.vault_try_again }}</UButton>
          </div>
          <p v-else-if="!state.foldersReady" class="p-2.5 text-muted" role="status">{{ t.loading }}</p>
          <UTree v-else v-model:expanded="expanded" :model-value="selected" :items="tree" :get-key="node => node.value" size="lg" :ui="{ link: 'min-h-11 text-base' }">
            <template #item-leading="{ item, expanded: open }">
              <span v-if="over === item.folder.id" data-over class="absolute inset-0 rounded-md bg-primary/15 ring-2 ring-inset ring-primary pointer-events-none" />
              <ItemIcon :data-folder="item.folder.id" :icon="chosenIcon(item.folder.icon)" :fallback="open && item.children ? 'i-lucide-folder-open' : 'i-lucide-folder'" :class="item.folder.blocked && 'opacity-50'" class="w-5 shrink-0" />
            </template>
            <template #item-trailing="{ item, expanded: open }">
              <UIcon v-if="item.folder.readOnly" name="i-lucide-eye" class="size-4 text-muted" role="img" :aria-label="t.read_only" />
              <span v-if="item.folder.count" class="text-sm text-muted">{{ item.folder.count }}</span>
              <UIcon v-if="item.children" name="i-lucide-chevron-down" class="size-4 text-muted transition-transform" :class="open || '-rotate-90'" />
            </template>
          </UTree>
        </nav>

        <section id="list" ref="list" :aria-label="title" class="h-full overflow-y-auto border-e border-default relative" :class="(state.openId > 0 || state.form) && 'max-lg:hidden'" @scroll.passive="nearEnd">
          <div v-if="state.selection" id="selection" class="sticky top-0 z-10 bg-default border-b border-default flex items-center gap-1 ps-4 pe-2 min-h-15">
            <UCheckbox id="select-all" size="xl" class="py-2.5" :model-value="allSelected" :aria-label="t.select_all" :title="t.select_all" @update:model-value="flow.selectAll(allSelected !== true)" />
            <p class="flex-1 min-w-0 ps-3 font-semibold text-highlighted" aria-live="polite">{{ t.vault_many_selected.replace('#count#', state.selection.length) }}</p>
            <UButton id="many-move" icon="i-lucide-folder-input" color="neutral" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.vault_move" :title="t.vault_move" @click="flow.openMany('many-move')" />
            <UButton id="many-delete" icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.delete" :title="t.delete" @click="flow.openMany('many-delete')" />
            <UButton id="many-stop" icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.cancel" :title="t.cancel" @click="flow.setSelecting(false)" />
          </div>
          <div v-else class="sticky top-0 z-10 bg-default border-b border-default flex items-center gap-1 ps-4 pe-2 min-h-15">
            <div class="flex-1 min-w-0">
              <h1 class="text-lg font-bold text-highlighted leading-tight truncate">{{ title }}</h1>
              <p id="list-info" class="text-sm text-muted truncate" aria-live="polite">{{ state.listLoading && !state.rows.length ? t.loading : subtitle }}</p>
            </div>
            <UBadge v-if="!state.searching && folder?.readOnly" color="neutral" variant="subtle" size="lg" icon="i-lucide-eye">{{ t.read_only }}</UBadge>
            <UButton v-if="canCreate" id="new-item" icon="i-lucide-plus" size="lg" class="min-h-11" :aria-label="t.vault_new_item" @click="flow.createItem()">{{ t.new }}</UButton>
            <UDropdownMenu v-if="folder && (!state.searching || canSelect)" :items="folderActions" :content="{ align: 'end' }" size="xl">
              <UButton id="folder-actions" icon="i-lucide-ellipsis" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_other_actions" />
            </UDropdownMenu>
          </div>
          <div v-if="state.searching && folder" class="px-4 py-3 border-b border-default">
            <USwitch id="only-here" :model-value="state.limited" size="lg" :label="t.vault_only_here.replace('#folder#', folder.title)" @update:model-value="flow.setLimited" />
          </div>
          <div v-if="children.length" id="subfolders" class="flex flex-wrap gap-2 p-3 border-b border-default" @dragover="dragOver" @dragleave="dragLeave" @drop="drop">
            <UButton v-for="child in children" :key="child.id" :data-folder="child.id" :class="over === child.id && 'ring-2 ring-primary bg-primary/15'" icon="i-lucide-folder" color="neutral" variant="outline" size="lg" class="min-h-11 max-w-full" @click="flow.openFolder(child.id)"><span class="truncate">{{ child.title }}</span></UButton>
          </div>
          <ul class="divide-y divide-default">
            <li
              v-for="row in state.rows" :key="row.id" class="group relative flex items-center" :class="[state.openId === row.id ? 'bg-primary/10' : 'hover:bg-elevated/60', dragged?.id === row.id && 'opacity-50']"
              :draggable="canDrag(row)" @dragstart="startDrag($event, row)" @dragend="endDrag"
            >
              <UIcon v-if="canDrag(row)" data-grip name="i-lucide-grip-vertical" class="absolute start-0 size-4 text-dimmed cursor-grab opacity-0 group-hover:opacity-100" :title="t.vault_drag" />
              <label v-if="state.selection" :data-select="row.id" class="flex-1 min-w-0 flex items-center gap-3 px-4 py-3" :class="row.denied ? 'opacity-50' : 'cursor-pointer'">
                <UCheckbox size="xl" :model-value="state.selection.includes(row.id)" :disabled="row.denied" :aria-label="row.label" @update:model-value="flow.toggleRow(row.id)" />
                <span class="flex-1 min-w-0">
                  <span class="block truncate font-medium text-highlighted">{{ row.label }}</span>
                  <span class="block truncate text-sm text-muted">{{ state.searching ? row.path : row.login || t.vault_no_login }}</span>
                </span>
              </label>
              <button v-else type="button" :data-item="row.id" :aria-current="state.openId === row.id ? 'true' : undefined" class="flex-1 min-w-0 flex items-center gap-3 px-4 py-3 text-start cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="flow.openItem(row.id, row.folder)">
                <span class="grid place-items-center size-10 rounded-lg bg-elevated text-toned shrink-0"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
                <span class="flex-1 min-w-0">
                  <span class="flex items-center gap-2">
                    <span class="truncate font-medium text-highlighted">{{ row.label }}</span>
                    <UIcon v-if="row.favorite" name="i-lucide-star" class="size-4 text-warning shrink-0" role="img" :aria-label="t.favorite" />
                    <UIcon v-if="state.live.locks[row.id]" data-lock name="i-lucide-lock" class="size-4 text-warning shrink-0" role="img" :aria-label="lockText(state.live.locks[row.id])" :title="lockText(state.live.locks[row.id])" />
                    <UIcon v-if="state.live.viewers[row.id]" data-viewers name="i-lucide-eye" class="size-4 text-muted shrink-0" role="img" :aria-label="viewersText(state.live.viewers[row.id])" :title="viewersText(state.live.viewers[row.id])" />
                    <UIcon v-if="row.passkey" name="i-lucide-fingerprint" class="size-4 text-muted shrink-0" role="img" :aria-label="t.webauthn_passkeys" />
                    <UIcon v-if="row.lapr.managed" data-managed name="i-lucide-refresh-cw" class="size-4 shrink-0" :class="LAPR_CLASSES[laprColor(row.lapr.status)]" role="img" :aria-label="t.vault_managed" :title="t.vault_managed" />
                    <UIcon v-if="row.lapr.credential" data-credential name="i-lucide-server" class="size-4 text-info shrink-0" role="img" :aria-label="t.lapr_badge_credential" :title="t.lapr_badge_credential" />
                    <UBadge v-if="row.isNew" variant="soft" size="md">{{ t.new }}</UBadge>
                  </span>
                  <span class="block truncate text-sm">
                    <span v-if="row.corrupted" class="text-error">{{ row.corrupted }}</span>
                    <span v-else-if="state.searching" class="text-muted">{{ row.path }}</span>
                    <span v-else-if="row.renewal" :class="row.renewal.state === 'expired' ? 'text-error' : 'text-warning'">{{ renewalText(row) }}</span>
                    <span v-else class="text-muted">{{ row.login || (row.denied ? t.vault_reserved : t.vault_no_login) }}</span>
                  </span>
                </span>
                <UIcon name="i-lucide-chevron-right" class="size-5 text-dimmed lg:hidden" />
              </button>
              <span v-if="config.settings.copyButtons && !row.denied && !state.selection" class="hidden lg:group-hover:flex lg:group-focus-within:flex absolute end-2 bg-default rounded-lg shadow-md ring ring-default">
                <CopyButton v-if="row.login" :copy="() => flow.copy(row.login, t.vault_login)" :label="t.vault_copy.replace('#what#', t.vault_login)" icon="i-lucide-user-round" />
                <CopyButton :copy="() => flow.copyPassword(row.id)" :label="t.vault_copy.replace('#what#', t.index_password)" icon="i-lucide-key-round" />
              </span>
            </li>
          </ul>
          <div v-if="state.listError" class="px-8 py-10 text-center">
            <p id="list-error" class="text-error mb-3">{{ state.listError }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.reload()">{{ t.vault_try_again }}</UButton>
          </div>
          <div v-else-if="state.hasMore" class="p-4 text-center">
            <UButton id="more" size="lg" color="neutral" variant="outline" :loading="state.listLoading" @click="flow.loadMore()">{{ t.vault_load_more }}</UButton>
          </div>
          <div v-else-if="state.foldersReady && !state.foldersError && !state.rows.length && !state.listLoading" id="empty" class="px-8 py-14 text-center">
            <UIcon :name="state.searching ? 'i-lucide-search-x' : 'i-lucide-folder-open'" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 text-lg font-semibold text-highlighted">{{ state.searching ? t.vault_no_result : !folder ? t.vault_no_folder : children.length ? t.vault_choose_subfolder : t.vault_folder_empty }}</p>
            <p v-if="state.searching" class="mt-1 text-muted">{{ t.vault_no_result_help }}</p>
          </div>
        </section>

        <section id="detail" ref="detail" class="h-full overflow-y-auto" :class="state.openId > 0 || state.form || 'max-lg:hidden'">
          <ItemForm v-if="state.form" :config="config" :state="state" :flow="flow" :load-measure="loadMeasure" :measure="measure" />
          <ItemView v-else-if="state.openId > 0" :config="config" :state="state" :flow="flow" />
          <div v-else class="h-full grid place-content-center text-center p-8 text-muted">
            <UIcon name="i-lucide-mouse-pointer-click" class="size-10 text-dimmed mx-auto" />
            <p class="mt-3">{{ t.vault_choose_item }}</p>
          </div>
        </section>
      </div>
    </div>
    <QuickPanel :config="config" :quick="state.quick" :flow="flow" />
    <CardsPanel v-if="config.cards" :texts="t" :cards="state.cards" :actions="flow.cards" />
    <ImagePreview :texts="t" :preview="state.preview" :close="flow.actions.closeImage" />
    <ItemDialog :config="config" :state="state" :flow="flow" />
    <UModal :open="leaving" :title="t.vault_leave_question" :description="t.vault_leave_help" :close="false" @update:open="open => { if (!open) answer(false) }">
      <template #footer>
        <UButton id="leave-stay" size="lg" class="min-h-11" autofocus @click="answer(false)">{{ t.vault_leave_stay }}</UButton>
        <UButton id="leave-yes" size="lg" color="error" variant="outline" class="min-h-11" @click="answer(true)">{{ t.vault_leave }}</UButton>
      </template>
    </UModal>
  </UApp>
</template>
