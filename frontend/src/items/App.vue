<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AppBar from '../frame/AppBar.vue'
import { commandText } from '../frame/pagesKeys.js'
import { pageAddress } from '../frame/panorama.js'
import BellPanel from './BellPanel.vue'
import CardsPanel from './CardsPanel.vue'
import FolderOverview from './FolderOverview.vue'
import FolderPath from './FolderPath.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import CopyButton from '../shared/CopyButton.vue'
import ImagePreview from './ImagePreview.vue'
import ItemDialog from './ItemDialog.vue'
import ItemForm from './ItemForm.vue'
import ItemIcon from './ItemIcon.vue'
import ItemView from './ItemView.vue'
import QuickPanel from './QuickPanel.vue'
import StrengthMeter from './StrengthMeter.vue'
import { chosenIcon, colorOf, filterFolders, folderRights, tint, tintStyle } from './folders.js'
import { laprColor } from './lapr.js'
import LoadingBones from '../frame/LoadingBones.vue'
import { USUAL_WIDTH, SMALLEST_WIDTH, fitWidth, keepWidth, largestWidth, readWidth } from './width.js'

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

const LAPR_CLASSES = { success: 'text-success', error: 'text-error', neutral: 'text-muted' }

const drawer = ref(false)
const search = ref('')
const expanded = ref([])
const filter = ref('')
// Folders unfolded while the filter is in use: the usual ones come back after it
const found = ref([])
const detail = ref(null)
const list = ref(null)

const folder = computed(() => state.foldersReady ? flow.folder(state.folderId) : undefined)
const children = computed(() => state.searching ? [] : folder.value?.children ?? [])
const title = computed(() => state.searching ? t.search_results : folder.value?.title ?? '')
const count = computed(() => t.vault_count.replace('#count#', state.rows.length + (state.hasMore ? '+' : '')))
const parents = computed(() => state.searching ? [] : flow.path(state.folderId).slice(0, -1))
// The closest one the user can open
const above = computed(() => parents.value.findLast(parent => !parent.blocked))
const filtered = computed(() => filter.value.trim() === '' ? null : filterFolders(state.folders, filter.value))
watch(filtered, value => { found.value = value?.open.map(String) ?? [] })
const unfolded = computed({
  get: () => filtered.value ? found.value : expanded.value,
  set: value => { (filtered.value ? found : expanded).value = value }
})
const wide = window.matchMedia('(min-width: 64rem)')
const isWide = ref(wide.matches)
const hasOverview = computed(() => {
  const { overview } = state
  return overview !== null && (overview.health !== null || overview.activity.length > 0)
})
// The folder whose items are shown is always unfolded: only its arrow folds it
const chooseFolder = id => {
  drawer.value = false
  unfolded.value = [...new Set([...unfolded.value, String(id)])]
  if (id !== state.folderId || state.searching || state.listError !== '' || state.form) {
    return flow.openFolder(id)
  }
  // Its items are already there, behind the opened one on a narrow screen
  if (state.openId > 0 && !wide.matches) {
    flow.closeItem()
  }
}
// The menu of a folder opens on a right click, a long press, the key of the keyboard or its own button
const menuFolder = ref(null)
const menuOpen = ref(false)
const actionsOf = value => folderRights(value, config.user, value.access)
const hasActions = value => Object.values(actionsOf(value)).includes(true)
const readMenu = event => {
  const target = flow.folder(folderUnder(event))
  if (target && hasActions(target)) {
    menuFolder.value = target
  } else {
    // The menu of the browser
    event.stopPropagation()
  }
}
const openMenu = event => {
  const { left, bottom } = event.currentTarget.getBoundingClientRect()
  event.currentTarget.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: left, clientY: bottom }))
}
const onArrow = event => event.detail.originalEvent.target.closest?.('[data-arrow]') != null
const tree = computed(() => {
  const node = value => ({
    value: String(value.id),
    label: value.title,
    folder: value,
    onSelect: event => {
      event.preventDefault()
      if (!onArrow(event)) {
        chooseFolder(value.id)
      }
    },
    onToggle: event => {
      if (event.detail.originalEvent.type === 'click' && !onArrow(event)) {
        event.preventDefault()
      }
    },
    children: value.children.length > 0 ? value.children.map(node) : undefined
  })
  return (filtered.value?.folders ?? state.folders).map(node)
})
const selected = computed(() => state.folderId > 0 ? { value: String(state.folderId) } : undefined)
const canCreate = computed(() => !state.searching && folder.value && !folder.value.blocked && !folder.value.readOnly && !config.user.readOnly)
const classicEntry = computed(() => [{ label: t.vault_classic_page, icon: 'i-lucide-external-link', to: pageAddress('items', { ...(state.folderId > 0 && { group: state.folderId }), ui: 'classic-once' }) }])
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
// Asked from the panorama
const local = {
  newItem: flow.createItem,
  sendSecret: sendNote,
  openItem: item => flow.openItem(item.id, item.folder),
  openFolder: id => flow.openFolder(id)
}
// Nothing to show yet in the list
const awaited = computed(() => !state.rows.length && !state.listError && !state.foldersError && (state.listLoading || !state.foldersReady))
const allSelected = computed(() => {
  const chosen = state.selection?.length ?? 0
  return chosen > 0 && (chosen === state.rows.filter(row => !row.denied).length || 'indeterminate')
})
const folderEntries = (allowed, id) => {
  const open = type => () => {
    drawer.value = false
    return flow.folders.open(type, id)
  }
  return [
    allowed.add && { label: t.vault_folder_new, icon: 'i-lucide-folder-plus', onSelect: open('folder-add') },
    allowed.edit && { label: t.vault_folder_edit, icon: 'i-lucide-pencil', onSelect: open('folder-edit') },
    allowed.copy && { label: t.vault_folder_copy, icon: 'i-lucide-copy', onSelect: open('folder-copy') },
    allowed.remove && { label: t.vault_folder_delete, icon: 'i-lucide-trash-2', color: 'error', onSelect: open('folder-delete') }
  ].filter(Boolean)
}
const menuActions = computed(() => menuFolder.value === null
  ? []
  : [[{ label: menuFolder.value.title, type: 'label' }], folderEntries(actionsOf(menuFolder.value), menuFolder.value.id)])
const folderActions = computed(() => [
  canSelect.value ? [{ label: t.vault_many_select, icon: 'i-lucide-list-checks', onSelect: () => flow.setSelecting(true) }] : [],
  state.searching ? [] : folderEntries(rights.value, state.folderId),
  classicEntry.value
].filter(group => group.length > 0))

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

// The line of the folder in use is shown when it is somewhere else in the list
const showFolder = () => nextTick(() => {
  const line = document.querySelector('#folders-list [data-selected]')
  const place = line?.getBoundingClientRect()
  const all = document.getElementById('folders-list')?.getBoundingClientRect()
  if (place && (place.top < all.top || place.bottom > all.bottom)) {
    line.scrollIntoView({ block: 'center' })
  }
})
watch([() => state.folderId, () => state.foldersReady, () => filtered.value === null], showFolder, { flush: 'post' })

// The folder in use stays visible in the tree
watch([() => state.folderId, () => state.foldersReady], () => {
  const parents = flow.path(state.folderId).map(parent => String(parent.id))
  expanded.value = [...new Set([...expanded.value, ...parents])]
})
watch(() => [state.openId, state.form === null], () => { detail.value?.scrollTo(0, 0) })
watch(() => [state.folderId, state.searching, state.query], () => { list.value?.scrollTo(0, 0) })

// Width of the folders, on a wide screen
const room = ref(window.innerWidth)
const asked = ref(readWidth())
const width = computed(() => fitWidth(asked.value, room.value))
const resizing = ref(false)
const resize = (value, keep = true) => {
  asked.value = fitWidth(value, room.value)
  if (keep) {
    keepWidth(asked.value)
  }
}
const startResize = event => {
  if (event.button === 0) {
    event.preventDefault()
    event.target.setPointerCapture(event.pointerId)
    resizing.value = true
  }
}
const moveResize = event => {
  if (resizing.value) {
    resize(event.clientX, false)
  }
}
const endResize = () => {
  if (resizing.value) {
    resizing.value = false
    keepWidth(width.value)
  }
}
const resizeKey = event => {
  const value = {
    ArrowLeft: width.value - 16, ArrowRight: width.value + 16, Home: SMALLEST_WIDTH, End: largestWidth(room.value)
  }[event.key]
  if (value !== undefined) {
    event.preventDefault()
    resize(value)
  }
}
const measureRoom = () => {
  room.value = window.innerWidth
  isWide.value = wide.matches
}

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
    expanding = setTimeout(() => { unfolded.value = [...new Set([...unfolded.value, String(id)])] }, 700)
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
const canCopy = row => config.settings.copyButtons && !row.denied && !state.selection
const renewalText = row => (row.renewal.state === 'expired' ? t.vault_renew_overdue : t.vault_renew_on).replace('#date#', row.renewal.date)

const onKey = event => {
  if (event.key === 'Escape' && drawer.value) {
    drawer.value = false
  }
}
onMounted(() => {
  window.addEventListener('keydown', onKey)
  window.addEventListener('resize', measureRoom)
})
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey)
  window.removeEventListener('resize', measureRoom)
})
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-default text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" page="items" :classic="state.folderId > 0 ? { group: state.folderId } : {}" :local="local">
        <template #lead>
          <UButton id="menu" class="lg:hidden size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" icon="i-lucide-menu" variant="ghost" color="neutral" :aria-label="t.vault_open_folders" :aria-expanded="drawer" @click="drawer = true" />
        </template>
        <template #search>
          <UInput id="search" v-model="search" class="w-full" size="xl" icon="i-lucide-search" autocomplete="off" :placeholder="t.vault_search" :aria-label="t.vault_search" :ui="{ base: 'text-base', trailing: 'pe-1' }">
            <template #trailing>
              <UButton v-if="search" id="clear-search" icon="i-lucide-x" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="t.vault_clear_search" @click="search = ''" />
              <span v-else class="hidden sm:flex pe-2 text-sm text-muted">{{ commandText('F') }}</span>
            </template>
          </UInput>
        </template>
        <template #tools>
          <UButton v-if="state.live.lost" id="live-lost" icon="i-lucide-cloud-off" variant="ghost" color="neutral" class="size-11 justify-center text-white hover:bg-white/15 active:bg-white/20" :aria-label="liveLost" :title="liveLost" @click="reloadPage" />
          <BellPanel v-if="config.settings.notifications" :texts="t" :bell="state.bell" :panels="flow.panels" />
        </template>
      </AppBar>

      <div class="flex-1 min-h-0 lg:grid lg:grid-cols-[var(--folders)_minmax(19rem,24rem)_minmax(0,1fr)] lg:grid-rows-[minmax(0,1fr)]" :class="resizing && 'select-none'" :style="{ '--folders': width + 'px' }">
        <div v-show="drawer" class="lg:hidden fixed inset-0 z-30 bg-black/50" @click="drawer = false" />

        <nav
          id="folders" :aria-label="t.folders" :class="drawer ? 'translate-x-0' : 'max-lg:-translate-x-full max-lg:invisible'"
          @dragover="dragOver" @dragleave="dragLeave" @drop="drop"
          class="bg-muted border-e border-default flex flex-col [@media(max-height:30rem)]:overflow-y-auto lg:relative lg:visible lg:translate-x-0 lg:w-auto lg:z-20 fixed inset-y-0 start-0 z-40 w-[min(20rem,86vw)] transition-transform"
        >
          <div id="folders-top" class="shrink-0 p-3 pb-2">
            <UButton v-if="config.settings.quickAccess" id="quick-access" block size="lg" icon="i-lucide-zap" color="neutral" variant="ghost" class="justify-start min-h-11" @click="openQuick">{{ t.quick_access_title }}</UButton>
            <UButton v-if="config.settings.sendNotes" id="send-note" block size="lg" icon="i-lucide-send" color="neutral" variant="ghost" class="justify-start min-h-11" @click="sendNote">{{ t.secure_send_send_a_secret }}</UButton>
            <UButton v-if="config.cards" id="cards" block size="lg" icon="i-lucide-credit-card" color="neutral" variant="ghost" class="justify-start min-h-11" @click="openCards">{{ t.payment_cards_title }}</UButton>
            <div class="mt-3 mb-1 ps-2.5 flex items-center min-h-11">
              <h2 class="flex-1 font-semibold text-highlighted">{{ t.folders }}</h2>
              <UButton v-if="canCreateFolder" id="new-folder" icon="i-lucide-folder-plus" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_folder_new" :title="t.vault_folder_new" @click="createFolder" />
            </div>
            <UInput v-if="state.folders.length" id="folder-filter" v-model="filter" size="lg" class="w-full" icon="i-lucide-list-filter" autocomplete="off" :placeholder="t.vault_folder_filter" :aria-label="t.vault_folder_filter" :ui="{ base: 'min-h-11 text-base', trailing: 'pe-0' }" @keydown.esc.stop="filter = ''">
              <template v-if="filter" #trailing>
                <UButton id="folder-filter-clear" icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_clear_search" @click="filter = ''" />
              </template>
            </UInput>
          </div>
          <div id="folders-list" class="flex-1 min-h-0 overflow-y-auto px-3 pb-3 [@media(max-height:30rem)]:flex-none [@media(max-height:30rem)]:overflow-visible">
            <div v-if="state.foldersError" class="p-2.5">
              <p class="text-error mb-2">{{ state.foldersError }}</p>
              <UButton size="lg" color="neutral" variant="outline" @click="flow.retry()">{{ t.vault_try_again }}</UButton>
            </div>
            <LoadingBones v-else-if="!state.foldersReady" id="folders-bones" shape="lines" :count="9" :label="t.loading" />
            <p v-else-if="filtered && !filtered.folders.length" id="folders-none" class="p-2.5 text-muted" role="status">{{ t.vault_folder_not_found }}</p>
            <UContextMenu v-else v-model:open="menuOpen" :items="menuActions" size="xl">
            <div id="folders-tree" @contextmenu.capture="readMenu">
            <UTree v-model:expanded="unfolded" :model-value="selected" :items="tree" :get-key="node => node.value" size="lg" :ui="{ link: 'min-h-11 text-base data-selected:text-highlighted data-selected:before:bg-primary/15' }">
              <template #item-leading="{ item, expanded: open }">
                <span v-if="over === item.folder.id" data-over class="absolute inset-0 rounded-md bg-primary/15 ring-2 ring-inset ring-primary pointer-events-none" />
                <ItemIcon :data-folder="item.folder.id" :icon="chosenIcon(item.folder.icon)" :fallback="open && item.children ? 'i-lucide-folder-open' : 'i-lucide-folder'" :class="item.folder.blocked && 'opacity-50'" class="w-5 shrink-0" v-bind="tint(item.folder.color)" />
              </template>
              <template #item-trailing="{ item, expanded: open }">
                <UIcon v-if="item.folder.readOnly" name="i-lucide-eye" class="size-4 text-muted" role="img" :aria-label="t.read_only" />
                <span v-if="item.folder.count" class="text-sm text-muted">{{ item.folder.count }}</span>
                <span
                  v-if="hasActions(item.folder)" data-more class="size-11 -my-3 place-items-center rounded-md text-muted hover:text-highlighted hover:bg-accented/60" :class="[menuOpen && menuFolder?.id === item.folder.id ? 'grid' : 'hidden group-hover:grid', item.children ? '-me-2' : '-me-2.5']"
                  :title="t.vault_other_actions" aria-hidden="true" @click.stop.prevent="openMenu"
                >
                  <UIcon name="i-lucide-ellipsis" class="size-4" />
                </span>
                <span v-if="item.children" data-arrow class="size-11 -my-3 -me-2.5 grid place-items-center rounded-md text-muted hover:text-highlighted hover:bg-accented/60" aria-hidden="true">
                  <UIcon name="i-lucide-chevron-down" class="size-4 transition-transform" :class="open || '-rotate-90'" />
                </span>
              </template>
            </UTree>
            </div>
            </UContextMenu>
          </div>
          <div
            id="folders-width" role="separator" tabindex="0" aria-orientation="vertical" :aria-label="t.vault_folder_width" :title="t.vault_folder_width"
            :aria-valuenow="width" :aria-valuemin="SMALLEST_WIDTH" :aria-valuemax="largestWidth(room)"
            class="max-lg:hidden absolute inset-y-0 -end-1.5 w-3 cursor-col-resize touch-none after:absolute after:inset-y-0 after:start-1 after:w-1 after:rounded-full hover:after:bg-primary/40 focus-visible:outline-none focus-visible:after:bg-primary"
            :class="resizing && 'after:bg-primary!'" @pointerdown="startResize" @pointermove="moveResize" @pointerup="endResize" @pointercancel="endResize" @dblclick="resize(USUAL_WIDTH)" @keydown="resizeKey"
          />
        </nav>

        <section id="list" ref="list" :aria-label="title" class="h-full overflow-y-auto border-e border-default relative" :class="(state.openId > 0 || state.form) && 'max-lg:hidden'" @scroll.passive="nearEnd">
          <div v-if="state.selection" id="selection" class="sticky top-0 z-10 bg-default border-b border-default flex items-center gap-1 ps-4 pe-2 min-h-15">
            <UCheckbox id="select-all" size="xl" class="py-2.5" :model-value="allSelected" :aria-label="t.select_all" :title="t.select_all" @update:model-value="flow.selectAll(allSelected !== true)" />
            <p class="flex-1 min-w-0 ps-3 font-semibold text-highlighted" aria-live="polite">{{ t.vault_many_selected.replace('#count#', state.selection.length) }}</p>
            <UButton id="many-move" icon="i-lucide-folder-input" color="neutral" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.vault_move" :title="t.vault_move" @click="flow.openMany('many-move')" />
            <UButton id="many-delete" icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :disabled="!state.selection.length" :aria-label="t.delete" :title="t.delete" @click="flow.openMany('many-delete')" />
            <UButton id="many-stop" icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.cancel" :title="t.cancel" @click="flow.setSelecting(false)" />
          </div>
          <div v-else id="list-top" class="tp-tint-bar sticky top-0 z-10 border-b border-default flex items-center gap-1 ps-4 pe-2 py-2 min-h-18" :style="tintStyle(state.searching ? '' : folder?.color)">
            <UButton v-if="above" id="folder-up" icon="i-lucide-corner-left-up" color="neutral" variant="ghost" class="tp-tint-ink size-11 justify-center -ms-2.5 shrink-0" :aria-label="`${t.vault_folder_up} (${above.title})`" :title="`${t.vault_folder_up} (${above.title})`" @click="flow.openFolder(above.id)" />
            <div class="tp-tint-ink flex-1 min-w-0">
              <h1 class="tp-tint-ink text-xl font-bold leading-tight line-clamp-2 break-words" :title="title">{{ title }}</h1>
              <FolderPath v-if="parents.length && !awaited" id="list-path" :folders="parents" :label="t.folders" :open="flow.openFolder" style="color: inherit" />
              <p id="list-info" class="text-sm truncate" :class="parents.length && !awaited && 'sr-only'" aria-live="polite">{{ awaited ? t.loading : count }}</p>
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
            <UButton v-for="child in children" :key="child.id" :data-folder="child.id" :class="over === child.id ? 'ring-2 ring-primary bg-primary/15' : tint(child.color).style ? 'bg-(--tint)/15 hover:bg-(--tint)/25' : 'bg-primary/10 hover:bg-primary/20'" :style="tint(child.color).style" color="neutral" variant="ghost" size="lg" class="min-h-11 max-w-full" @click="flow.openFolder(child.id)"><ItemIcon :icon="chosenIcon(child.icon)" fallback="i-lucide-folder" class="w-5 shrink-0" v-bind="tint(child.color)" :class="!tint(child.color).style && 'text-primary'" /><span class="truncate">{{ child.title }}</span><span v-if="child.count" class="text-sm text-toned">{{ child.count }}</span></UButton>
          </div>
          <ul class="divide-y divide-default">
            <li
              v-for="(row, index) in state.rows" :key="row.id" class="tp-rise group relative flex items-center" :style="{ '--turn': Math.min(index, 12) }" :class="[state.openId === row.id ? 'bg-primary/10' : 'hover:bg-elevated/60', dragged?.id === row.id && 'opacity-50']"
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
                <span class="grid place-items-center size-10 rounded-lg shrink-0" :class="row.denied ? 'bg-elevated text-dimmed' : 'bg-(--tint)/15 text-(--tint) dark:text-(--tint-dark)'" :style="tint(colorOf(row.id)).style"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
                <span class="flex-1 min-w-0">
                  <span class="flex items-center gap-2">
                    <span class="truncate font-medium text-highlighted">{{ row.label }}</span>
                    <UIcon v-if="row.favorite" name="i-lucide-star" class="size-4 text-warning shrink-0" role="img" :aria-label="t.favorite" />
                    <UIcon v-if="state.live.locks[row.id]" data-lock name="i-lucide-lock" class="size-4 text-warning shrink-0" role="img" :aria-label="lockText(state.live.locks[row.id])" :title="lockText(state.live.locks[row.id])" />
                    <UIcon v-if="state.live.viewers[row.id]" data-viewers name="i-lucide-eye" class="size-4 text-muted shrink-0" role="img" :aria-label="viewersText(state.live.viewers[row.id])" :title="viewersText(state.live.viewers[row.id])" />
                    <UIcon v-if="row.passkey" name="i-lucide-fingerprint" class="size-4 text-muted shrink-0" role="img" :aria-label="t.webauthn_passkeys" />
                    <UIcon v-if="row.lapr.managed" data-managed name="i-lucide-refresh-cw" class="size-4 shrink-0" :class="LAPR_CLASSES[laprColor(row.lapr.status)]" role="img" :aria-label="t.vault_managed" :title="t.vault_managed" />
                    <UIcon v-if="row.lapr.credential" data-credential name="i-lucide-server" class="size-4 text-info shrink-0" role="img" :aria-label="t.lapr_badge_credential" :title="t.lapr_badge_credential" />
                  </span>
                  <span class="block truncate text-sm">
                    <span v-if="row.corrupted" class="text-error">{{ row.corrupted }}</span>
                    <span v-else-if="state.searching" class="text-muted">{{ row.path }}</span>
                    <span v-else class="text-muted">{{ row.login || (row.denied ? t.vault_reserved : t.vault_no_login) }}</span>
                  </span>
                  <span v-if="row.renewal" class="block truncate text-sm" :class="row.renewal.state === 'expired' ? 'text-error' : 'text-warning'">{{ renewalText(row) }}</span>
                  <span v-else-if="row.isNew" data-new class="block text-sm text-primary">{{ t.new }}</span>
                </span>
                <StrengthMeter v-if="row.strength" :strength="row.strength" :texts="t" class="w-11 shrink-0" :class="canCopy(row) && row.login && 'lg:group-hover:invisible lg:group-focus-within:invisible'" />
                <UIcon v-if="!canCopy(row)" name="i-lucide-chevron-right" class="size-5 text-dimmed lg:hidden" />
              </button>
              <span v-if="canCopy(row)" class="flex shrink-0 pe-2">
                <CopyButton v-if="row.login" class="hidden lg:group-hover:flex lg:group-focus-within:flex absolute end-15" :copy="() => flow.copy(row.login, t.vault_login)" :label="t.vault_copy.replace('#what#', t.vault_login)" icon="i-lucide-user-round" />
                <CopyButton data-copy class="[&_[data-slot=leadingIcon]]:text-primary" :copy="() => flow.copyPassword(row.id)" :label="t.vault_copy.replace('#what#', t.index_password)" icon="i-lucide-key-round" />
              </span>
            </li>
          </ul>
          <LoadingBones v-if="awaited" id="list-bones" icon :count="8" />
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
          <FolderOverview v-if="!isWide && hasOverview && !state.hasMore && !state.selection" class="border-t border-default bg-muted" :config="config" :state="state" :flow="flow" />
        </section>

        <section id="detail" ref="detail" class="h-full overflow-y-auto" :class="state.openId > 0 || state.form || 'max-lg:hidden'">
          <ItemForm v-if="state.form" :config="config" :state="state" :flow="flow" :load-measure="loadMeasure" :measure="measure" />
          <ItemView v-else-if="state.openId > 0" :config="config" :state="state" :flow="flow" />
          <FolderOverview v-else-if="isWide && hasOverview" class="min-h-full bg-muted" :config="config" :state="state" :flow="flow" />
          <div v-else-if="state.foldersReady && !awaited" class="h-full grid place-content-center text-center p-8 text-muted">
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
    <UModal :open="leaving" :description="t.vault_leave_help" :close="false" @update:open="open => { if (!open) answer(false) }">
      <template #title><DialogTitle icon="i-lucide-triangle-alert" tone="warning">{{ t.vault_leave_question }}</DialogTitle></template>
      <template #footer>
        <UButton id="leave-stay" size="lg" class="min-h-11" autofocus @click="answer(false)">{{ t.vault_leave_stay }}</UButton>
        <UButton id="leave-yes" size="lg" color="error" variant="outline" class="min-h-11" @click="answer(true)">{{ t.vault_leave }}</UButton>
      </template>
    </UModal>
  </UApp>
</template>
