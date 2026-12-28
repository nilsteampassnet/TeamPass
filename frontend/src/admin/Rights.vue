<script setup>
// Rights are painted, and their effect on people, all their roles together, is counted before they apply.
// The folders themselves are on the other tab.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DraftBar from './DraftBar.vue'
import FoldAll from './FoldAll.vue'
import Folders from './Folders.vue'
import FolderSheet from './FolderSheet.vue'
import PinnedList from './PinnedList.vue'
import RoleSheet from './RoleSheet.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { RIGHTS, applied, below, count, differing, effect, firstColumns, foldersFound, inside, isWithin, moveColumn, rightOf } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const LOOKS = Object.fromEntries(RIGHTS.map(right => [right.id, { ...right, name: t['pilot_right_' + right.key], short: right.id ? t[`pilot_right_${right.key}_short`] : '' }]))
/** Roles and folders shown at first: beyond, a table cannot be read. */
const MOST_ROLES = 8
const MOST_FOLDERS = 60
/** Columns chosen in this browser, and their order. */
const SAVED = 'tpAdminRightsColumns'
/** Pixels from which a press on a column moves it. */
const FAR = 6

const page = computed(() => state.pages.rights)
const right = (role, folder) => state.painted[role + ':' + folder] ?? page.value.rights[role + ':' + folder] ?? ''
const stored = (role, folder) => page.value.rights[role + ':' + folder] ?? ''
// The managers do not see the rule, only what it says
const mode = computed(() => page.value.mode ?? applied(page.value.rules.find(({ id }) => id === 'several')).knobs.winner)

// ---- the two tabs
const TABS = ['grid', 'folders']
const tab = ref(props.config.tab === 'folders' ? 'folders' : 'grid')
const turnTab = async way => {
  tab.value = TABS[(TABS.indexOf(tab.value) + way + TABS.length) % TABS.length]
  await nextTick()
  document.getElementById('rights-tab-' + tab.value)?.focus()
}

// ---- what is shown
const term = ref('')
const small = page.value.folders.length <= 40
const opened = ref(new Set(small ? page.value.folders.map(({ id }) => id) : []))
const most = ref(MOST_FOLDERS)
const ANY = -1
const depth = ref(ANY)
const deepest = computed(() => Math.max(0, ...page.value.folders.map(folder => folder.depth)))
const depthItems = computed(() => [{ value: ANY, label: t.pilot_folders_any_depth }, { value: 0, label: t.pilot_folders_root_only }, ...Array.from({ length: Math.max(0, deepest.value - 1) }, (_, at) => ({ value: at + 1, label: fill(t.pilot_folders_depth, { n: at + 2 }) }))])
const isTree = computed(() => term.value.trim() === '' && depth.value === ANY)
watch([term, depth], () => { most.value = MOST_FOLDERS })
const parents = computed(() => new Set(page.value.folders.map(({ parent }) => parent)))
const holders = computed(() => page.value.folders.filter(({ id }) => parents.value.has(id)).map(({ id }) => id))
const visible = computed(() => foldersFound(page.value.folders, opened.value, { term: term.value, level: null, depth: depth.value === ANY ? null : depth.value }))
// Folders whose subfolders are in sight: the others are folded, or stopped by the depth
const spread = computed(() => new Set(visible.value.map(({ parent }) => parent)))
const folders = computed(() => visible.value.slice(0, most.value))
const unfold = id => {
  const next = new Set(opened.value)
  if (!next.delete(id)) next.add(id)
  opened.value = next
}
const readColumns = () => {
  try {
    return window.localStorage.getItem(SAVED)
  } catch {
    return null
  }
}
const chosenRoles = ref(firstColumns(readColumns(), page.value.roles, MOST_ROLES))
const roleItems = computed(() => page.value.roles.map(({ id, name, people }) => ({ value: id, label: name, description: count(t, 'pilot_people', people) })))
const watched = computed(() => page.value.people.find(({ id }) => id === eyes.value))
const roles = computed(() => watched.value
  ? page.value.roles.filter(({ id }) => watched.value.roles.includes(id))
  : (compared.value ?? chosenRoles.value).map(id => page.value.roles.find(role => role.id === id)).filter(Boolean))
// Somebody's roles, or the two compared: the columns are not chosen
const fixed = computed(() => watched.value !== undefined || compared.value !== null)
const columns = computed(() => roles.value.length + (watched.value ? 1 : 0))
// A column that holds changes not applied yet stays in sight
const touched = computed(() => new Set(Object.keys(state.painted).map(key => Number(key.split(':')[0]))))
const show = ids => {
  chosenRoles.value = [...chosenRoles.value.filter(id => ids.includes(id) || touched.value.has(id)), ...ids.filter(id => !chosenRoles.value.includes(id))]
  try {
    window.localStorage.setItem(SAVED, JSON.stringify(chosenRoles.value))
  } catch {}
}
// A role just created is shown
watch(() => page.value.roles.map(({ id }) => id), (now, before) => { show([...chosenRoles.value, ...now.filter(id => !before.includes(id) && !chosenRoles.value.includes(id))]) })

// ---- two roles side by side
const comparing = ref(false)
const pair = ref([])
const compared = computed(() => {
  if (!comparing.value) return null
  const left = pair.value.filter(id => page.value.roles.some(role => role.id === id))
  return left.length === 2 && left[0] !== left[1] ? left : null
})
const otherRoles = at => page.value.roles.filter(({ id }) => id !== pair.value[1 - at]).map(({ id, name }) => ({ value: id, label: name }))
const compare = on => {
  comparing.value = on
  if (!on) return
  eyes.value = undefined
  const first = [...new Set([...chosenRoles.value, ...page.value.roles.map(({ id }) => id)])]
  pair.value = [...new Set([...pair.value, ...first])].filter(id => page.value.roles.some(role => role.id === id)).slice(0, 2)
}
const differ = computed(() => compared.value ? differing(page.value.folders, compared.value, right) : new Set())
// A folded folder tells that something differs inside
const isDifferent = ({ id }) => differ.value.has(id) || (term.value === '' && !spread.value.has(id) && inner.value.get(id)?.some(one => differ.value.has(one.id)))

// ---- columns moved with the mouse, a finger on the handle, or the arrows of the keyboard
// The names of the roles stay in sight above the table: both scroll sideways together
const heads = ref(null)
const table = ref(null)
const follow = (one, other) => {
  pointed.value = null
  if (other) other.scrollLeft = one.scrollLeft
}
const widths = computed(() => ({ minWidth: 15 + columns.value * 6.5 + 'rem', maxWidth: 15 + columns.value * 13 + 'rem' }))
const held = ref(null)
let press = null
let moved = false
const place = (id, to) => { chosenRoles.value = moveColumn(chosenRoles.value, id, to) }
const drag = event => {
  if (!press || event.pointerId !== press.pointer) return
  if (held.value === null) {
    if (Math.abs(event.clientX - press.x) < FAR) return
    held.value = press.id
    moved = true
  }
  const box = heads.value.getBoundingClientRect()
  if (event.clientX > box.right - 60) heads.value.scrollLeft += 12
  else if (event.clientX < box.left + 280) heads.value.scrollLeft -= 12
  const over = [...heads.value.querySelectorAll('th[data-role]')].find(cell => {
    const { left, right: end } = cell.getBoundingClientRect()
    return event.clientX >= left && event.clientX < end
  })
  const id = Number(over?.dataset.role)
  if (id && id !== held.value) place(held.value, chosenRoles.value.indexOf(id))
}
const drop = () => {
  if (held.value !== null) {
    show(chosenRoles.value)
    // The click that ends the move comes right after
    setTimeout(() => { moved = false })
  }
  press = held.value = null
  window.removeEventListener('pointermove', drag)
  window.removeEventListener('pointerup', drop)
  window.removeEventListener('pointercancel', drop)
}
const grab = (event, id) => {
  if (fixed.value || event.button !== 0) return
  drop()
  moved = false
  press = { id, x: event.clientX, pointer: event.pointerId }
  window.addEventListener('pointermove', drag)
  window.addEventListener('pointerup', drop)
  window.addEventListener('pointercancel', drop)
}
const step = async (id, way) => {
  place(id, chosenRoles.value.indexOf(id) + way)
  show(chosenRoles.value)
  await nextTick()
  document.getElementById('move-role-' + id)?.focus()
}
// The end of a move is not a click on the name
const openRole = role => {
  if (!moved) sheet.value = { kind: 'role', entry: role }
}
onBeforeUnmount(drop)

// ---- brush
const brush = ref('R')
const deep = ref(true)
const inner = computed(() => new Map(folders.value.filter(({ id }) => parents.value.has(id)).map(({ id }) => [id, inside(page.value.folders, id)])))
const paint = (folder, role) => {
  if (page.value.readOnly || folder.locked) return
  const next = { ...state.painted }
  const wanted = right(role, folder.id) === brush.value ? stored(role, folder.id) : brush.value
  for (const { id, locked, own } of [folder, ...(deep.value ? inside(page.value.folders, folder.id) : [])]) {
    if (locked) continue
    if (stored(role, id) === wanted) delete next[role + ':' + id]
    // Nobody gives more than their own right
    else if (isWithin(wanted, own)) next[role + ':' + id] = wanted
  }
  state.painted = next
}
const isBeyond = (role, folder) => !page.value.readOnly && !folder.locked && right(role.id, folder.id) !== brush.value && !isWithin(brush.value, folder.own)
// What the folded folders do not show of their subfolders
const marks = computed(() => {
  const list = new Map()
  if (term.value !== '') return list
  for (const [folder, others] of inner.value) {
    if (spread.value.has(folder)) continue
    for (const { id: role } of roles.value) {
      const mark = below(folder, others, id => right(role, id), id => stored(role, id))
      if (mark) list.set(role + ':' + folder, mark)
    }
  }
  return list
})
const markOf = (role, folder) => marks.value.get(role.id + ':' + folder.id)
const nameOfCell = (role, folder) => {
  const mark = markOf(role, folder)
  return fill(t.pilot_cell, { role: role.name, folder: folder.name, right: LOOKS[right(role.id, folder.id)].name }) + (mark ? '. ' + (mark.kind === 'hides' ? t.pilot_hides : t.pilot_replaces) : '') + (isBeyond(role, folder) ? '. ' + t.pilot_right_beyond : '')
}
// One bubble for the whole table: it follows the cell pointed at
const MOST_TOLD = 6
const pointed = ref(null)
const hint = computed(() => pointed.value && marks.value.get(pointed.value.key))
const point = (event, role, folder) => { pointed.value = { key: role.id + ':' + folder.id, at: event.currentTarget } }

const cells = computed(() => Object.entries(state.painted).map(([key, to]) => {
  const [role, folder] = key.split(':').map(Number)
  return { role, folder, from: stored(role, folder), to }
}))
const result = computed(() => effect(page.value.people, new Set(cells.value.map(({ folder }) => folder)), { right: stored, mode: mode.value }, { right, mode: mode.value }))
const line = ({ role, folder, to }) => fill(t.pilot_change_rights_first, { role: page.value.roles.find(({ id }) => id === role)?.name, folder: page.value.folders.find(({ id }) => id === folder)?.name, right: LOOKS[to].name })
const apply = async () => {
  const list = cells.value
  const answer = await flow.paint(list)
  if (answer) props.done(count(t, 'pilot_change_rights', list.length), answer.batch, list.length === 1 ? line(list[0]) : fill(t.pilot_rights_done, { first: line(list[0]), n: list.length - 1 }))
}

// Out of their team, the effect is not theirs to read: they are told how many accounts it can reach
const reached = computed(() => page.value.team ? page.value.roles.filter(({ id, people }) => people > 0 && touched.value.has(id)).map(({ name, people }) => `${name} (${count(t, 'pilot_people', people)})`).join(', ') : '')

// ---- through somebody's eyes, every role together
const eyes = ref(undefined)
const peopleItems = computed(() => page.value.people.map(person => ({ value: person.id, label: person.name, description: page.value.roles.filter(({ id }) => person.roles.includes(id)).map(({ name }) => name).join(', ') || t.pilot_no_role })))
const seen = folder => rightOf(watched.value, folder, right, mode.value)
const opens = computed(() => page.value.folders.filter(({ id }) => seen(id) !== '').length)
const told = computed(() => {
  if (!watched.value) return ''
  const names = roles.value.map(({ name }) => name).join(', ')
  const held = roles.value.length === 0 ? t.pilot_eyes_no_role : roles.value.length === 1 ? fill(t.pilot_eyes_one_role, { roles: names }) : fill(t.pilot_eyes_roles, { n: roles.value.length, roles: names, winner: t['pilot_rule_winner_' + mode.value] })
  const others = watched.value.roles.length - roles.value.length
  return `${count(t, 'pilot_eyes_opens', opens.value, { who: watched.value.name, all: page.value.folders.length })} ${others > 0 && roles.value.length === 0 ? '' : held} ${others > 0 ? count(t, 'pilot_eyes_others', others) : ''}`
})

watch(eyes, id => { if (id !== undefined) comparing.value = false })

// ---- the rule of the several roles changes rights without touching a cell
const effects = computed(() => {
  const wanted = state.rules.rights.several?.knobs.winner
  if (!wanted || wanted === mode.value) return {}
  const { gain, lose } = effect(page.value.people.filter(({ roles: held }) => held.length > 1), page.value.folders.map(({ id }) => id), { right: stored, mode: mode.value }, { right: stored, mode: wanted })
  const n = new Set([...gain, ...lose]).size
  return { several: n === 0 ? t.pilot_rule_several_nobody : count(t, 'pilot_rule_several_moves', n) }
})

// ---- rules of a folder, of a role
const sheet = ref(null)
const wish = () => {
  if (!state.wish) return
  if (state.wish.tab) tab.value = state.wish.tab
  if (state.wish.eyes) eyes.value = state.wish.eyes
  if (state.wish.eyes || state.wish.role) tab.value = 'grid'
  if (state.wish.role) {
    eyes.value = undefined
    show([...new Set([...chosenRoles.value, state.wish.role])])
    sheet.value = { kind: 'role', entry: page.value.roles.find(({ id }) => id === state.wish.role) ?? null }
  }
  const wanted = page.value.folders.find(({ id }) => id === state.wish.folder)
  if (wanted) {
    term.value = ''
    depth.value = ANY
    const above = new Set(opened.value)
    for (let up = wanted; up; up = page.value.folders.find(({ id }) => id === up.parent)) above.add(up.id)
    opened.value = above
    sheet.value = { kind: 'folder', entry: wanted }
  }
  if (wanted || state.wish.create === 'folder') tab.value = 'folders'
  if (state.wish.create) sheet.value = { kind: state.wish.create, entry: null }
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-x-5 gap-y-3 border-b border-default">
      <div role="tablist" :aria-label="t.pilot_topic_rights" class="flex gap-1 overflow-x-auto" @keydown.right.prevent="turnTab(1)" @keydown.left.prevent="turnTab(-1)">
        <button v-for="id in TABS" :id="'rights-tab-' + id" :key="id" type="button" role="tab" :aria-selected="tab === id" :tabindex="tab === id ? 0 : -1" aria-controls="rights-panel" class="min-h-12 px-3 border-b-3 font-semibold whitespace-nowrap cursor-pointer" :class="tab === id ? 'border-primary text-primary' : 'border-transparent text-muted hover:text-highlighted'" @click="tab = id">{{ id === 'grid' ? t.pilot_rights_grid : t.pilot_trash_folders }}</button>
      </div>
      <div v-if="!page.readOnly" class="pb-2">
        <UButton v-if="tab === 'folders'" id="add-folder" size="lg" icon="i-lucide-folder-plus" @click="sheet = { kind: 'folder', entry: null }">{{ t.pilot_add_folder }}</UButton>
        <UButton v-else id="add-role" size="lg" icon="i-lucide-id-card" @click="sheet = { kind: 'role', entry: null }">{{ t.pilot_add_role }}</UButton>
      </div>
    </div>
    <Folders v-if="tab === 'folders'" id="rights-panel" role="tabpanel" aria-labelledby="rights-tab-folders" :config="config" :state="state" :flow="flow" :done="done" @open="sheet = { kind: 'folder', entry: $event }" />
    <section v-else id="rights-panel" role="tabpanel" class="rounded-2xl border border-default bg-default overflow-clip" aria-labelledby="rights-tab-grid">
      <PinnedList :asked="[term, depth]" bar-class="bg-default">
        <template #bar>
          <div class="p-4 space-y-3 border-b border-default">
            <div v-if="!page.readOnly" class="flex flex-wrap items-center gap-x-5 gap-y-3">
              <div role="radiogroup" :aria-label="t.pilot_brush" class="flex flex-wrap gap-1.5 @max-lg:grid @max-lg:grid-cols-2 @max-lg:w-full">
                <button v-for="look in RIGHTS" :id="'brush-' + look.key" :key="look.key" type="button" role="radio" :aria-checked="brush === look.id" class="min-h-11 px-3 rounded-lg flex items-center gap-2 font-medium leading-tight text-start border-2 cursor-pointer" :class="[look.look, brush === look.id ? 'border-(--ui-text-highlighted)' : look.id === '' ? 'border-accented border-dashed' : 'border-transparent']" @click="brush = look.id"><UIcon :name="look.icon" class="size-5" />{{ LOOKS[look.id].name }}</button>
              </div>
              <USwitch id="deep" v-model="deep" :label="t.pilot_deep" />
            </div>
            <div class="flex flex-wrap items-center gap-3">
              <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-48" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
              <USelect v-if="deepest > 0" id="grid-depth" v-model="depth" :items="depthItems" size="lg" class="w-44 max-sm:flex-1" :aria-label="t.pilot_folders_depth_label" />
              <FoldAll v-if="holders.length && isTree" v-model:opened="opened" :texts="t" :parents="holders" />
              <span class="flex items-center gap-2 max-sm:w-full"><UIcon name="i-lucide-glasses" class="size-5 text-primary" /><label for="eyes">{{ t.pilot_eyes }}</label><USelectMenu id="eyes" v-model="eyes" value-key="value" :items="peopleItems" clear :placeholder="t.pilot_eyes_nobody" size="lg" class="w-56 max-sm:flex-1" :search-input="{ placeholder: t.pilot_find_person }" /></span>
              <USwitch v-if="page.roles.length > 1" id="compare" :model-value="comparing" :label="t.pilot_compare" @update:model-value="compare" />
            </div>
            <div v-if="comparing" class="flex flex-wrap items-center gap-3">
              <USelectMenu v-for="at in [0, 1]" :id="'compare-' + at" :key="at" :model-value="pair[at]" value-key="value" :items="otherRoles(at)" size="lg" class="flex-1 min-w-40 max-w-72 max-sm:basis-full max-sm:max-w-none" :aria-label="at ? t.pilot_compare_second : t.pilot_compare_first" :search-input="{ placeholder: t.pilot_find_role }" @update:model-value="pair = at ? [pair[0], $event] : [$event, pair[1]]" />
              <p id="compare-story" class="font-medium text-highlighted" aria-live="polite">{{ differ.size ? count(t, 'pilot_compare_differ', differ.size) : t.pilot_compare_same }}</p>
            </div>
          </div>
          <p v-if="watched" id="eyes-story" class="px-4 py-3 bg-(--tint) text-highlighted" aria-live="polite">{{ told }}</p>
        </template>
        <template v-if="page.folders.length && (page.roles.length || watched)">
          <div ref="heads" class="slim isolate sticky top-(--pinned) z-10 bg-default overflow-x-auto overscroll-x-contain" @scroll="follow(heads, table)">
            <table id="rights-roles" class="w-full table-fixed border-separate border-spacing-1 px-2" :style="widths">
              <colgroup><col class="w-60 max-sm:w-40"><col v-if="watched"><col v-for="role in roles" :key="role.id"></colgroup>
              <thead>
                <tr>
                  <th scope="col" class="gapless sticky left-0 z-30 bg-default text-start align-bottom font-normal text-sm text-muted ps-2 w-60 max-sm:w-40"><span class="flex items-end gap-2 pb-1"><span class="flex-1 pb-1">{{ page.readOnly ? '' : t.pilot_paint_help }}</span><USelectMenu v-if="!fixed && page.roles.length" id="shown-roles" :model-value="roles.map(({ id }) => id)" value-key="value" :items="roleItems" multiple size="lg" color="neutral" variant="soft" class="size-9 shrink-0 p-0 rounded-full grid place-items-center cursor-pointer" :ui="{ content: 'w-64', trailing: 'hidden' }" :content="{ align: 'start' }" :aria-label="t.pilot_role_show" :title="t.pilot_role_show" :search-input="{ placeholder: t.pilot_find_role }" @update:model-value="show"><UIcon name="i-lucide-plus" class="size-5 text-primary" /></USelectMenu></span></th>
                  <th v-if="watched" scope="col" class="gapless relative z-20 bg-default align-bottom leading-tight font-semibold text-primary p-1">{{ watched.name }}</th>
                  <th v-for="role in roles" :key="role.id" scope="col" :data-role="role.id" class="group/column gapless relative z-20 bg-default align-bottom" :class="!fixed && 'select-none'" @pointerdown="grab($event, role.id)">
                    <span v-if="!fixed" class="absolute z-10 inset-x-1 bottom-0.5 flex justify-between transition-opacity pointer-fine:opacity-0 group-hover/column:opacity-100 group-has-focus-visible/column:opacity-100" :class="held !== null && held !== role.id && 'opacity-0!'">
                      <button :id="'move-role-' + role.id" type="button" class="size-6 grid place-items-center rounded-md text-muted touch-none cursor-grab active:cursor-grabbing hover:bg-accented hover:text-highlighted" :aria-label="fill(t.pilot_role_move, { role: role.name })" :title="fill(t.pilot_role_move, { role: role.name })" @keydown.left.prevent="step(role.id, -1)" @keydown.right.prevent="step(role.id, 1)"><UIcon name="i-lucide-grip-vertical" class="size-4" /></button>
                      <button :id="'hide-role-' + role.id" type="button" class="size-6 grid place-items-center rounded-md text-muted cursor-pointer hover:bg-accented hover:text-highlighted disabled:opacity-40 disabled:cursor-not-allowed" :disabled="touched.has(role.id)" :aria-label="fill(t.pilot_role_hide, { role: role.name })" :title="touched.has(role.id) ? t.pilot_role_hide_draft : fill(t.pilot_role_hide, { role: role.name })" @pointerdown.stop @click="show(chosenRoles.filter(id => id !== role.id))"><UIcon name="i-lucide-x" class="size-4" /></button>
                    </span>
                    <button :id="'role-' + role.id" type="button" class="w-full min-h-12 rounded-lg px-1 cursor-pointer leading-tight transition-colors" :class="held === role.id ? 'bg-primary/20 ring-2 ring-primary cursor-grabbing' : fixed ? 'hover:bg-elevated' : 'group-hover/column:bg-elevated group-has-focus-visible/column:bg-elevated pointer-coarse:pb-6'" @click="openRole(role)"><span class="block text-[0.9375rem] font-semibold text-highlighted break-words">{{ role.name }}</span><span class="text-sm font-normal text-muted transition-opacity" :class="!fixed && 'pointer-fine:group-hover/column:opacity-0 pointer-fine:group-has-focus-visible/column:opacity-0'">{{ count(t, 'pilot_people', role.people) }}</span></button>
                  </th>
                </tr>
              </thead>
            </table>
          </div>
          <div ref="table" class="isolate overflow-x-auto overscroll-x-contain [scrollbar-width:none]" @scroll="follow(table, heads)">
            <table id="rights" class="w-full table-fixed border-separate border-spacing-1 px-2 pb-2" :style="widths">
              <colgroup><col class="w-60 max-sm:w-40"><col v-if="watched"><col v-for="role in roles" :key="role.id"></colgroup>
              <thead class="sr-only"><tr><th scope="col">{{ t.pilot_folder }}</th><th v-if="watched" scope="col">{{ watched.name }}</th><th v-for="role in roles" :key="role.id" scope="col">{{ role.name }}</th></tr></thead>
              <tbody>
                <tr v-for="folder in folders" :key="folder.id" :data-differs="isDifferent(folder) || undefined">
                  <th scope="row" class="gapless sticky left-0 z-10 text-start font-medium" :class="isDifferent(folder) ? 'rounded-lg bg-[color-mix(in_oklab,var(--ui-warning)_16%,var(--ui-bg))]' : 'bg-default'">
                    <span class="flex items-center" :style="{ paddingInlineStart: Math.min(folder.depth, 6) * 16 + 'px' }">
                      <button v-if="parents.has(folder.id) && isTree" :id="'fold-' + folder.id" type="button" class="size-9 shrink-0 grid place-items-center rounded-lg cursor-pointer hover:bg-elevated" :aria-expanded="opened.has(folder.id)" :aria-label="fill(t.pilot_fold, { folder: folder.name })" @click="unfold(folder.id)"><UIcon name="i-lucide-chevron-right" class="size-5 text-muted transition-transform" :class="opened.has(folder.id) && 'rotate-90'" /></button>
                      <span v-else class="w-9 shrink-0" />
                      <button :id="'folder-' + folder.id" type="button" class="flex-1 min-w-0 min-h-11 rounded-lg pe-2 text-start text-highlighted break-words cursor-pointer hover:bg-elevated" @click="sheet = { kind: 'folder', entry: folder }">{{ folder.name }}<UIcon v-if="folder.safe" name="i-lucide-shield-check" class="inline-block ms-1.5 size-4 align-middle text-primary" /><UIcon v-if="folder.locked" name="i-lucide-eye" class="inline-block ms-1.5 size-4 align-middle text-muted" :title="t.pilot_folder_locked" /></button>
                    </span>
                  </th>
                  <td v-if="watched"><span :id="'seen-' + folder.id" class="w-full h-11 rounded-lg grid place-items-center text-sm font-semibold ring-2 ring-primary ring-inset" :class="[LOOKS[seen(folder.id)].look]">{{ LOOKS[seen(folder.id)].short || t.pilot_closed }}</span></td>
                  <td v-for="role in roles" :key="role.id" class="transition-opacity" :class="held !== null && held !== role.id && 'opacity-35'">
                    <button :id="`cell-${folder.id}-${role.id}`" type="button" class="group/cell relative block w-full h-11 rounded-lg text-sm font-medium" :class="[page.readOnly || folder.locked ? 'cursor-default' : isBeyond(role, folder) ? 'cursor-not-allowed' : 'cursor-pointer hover:ring-2 ring-primary', LOOKS[right(role.id, folder.id)].look, right(role.id, folder.id) === '' && 'bg-muted!', state.painted[role.id + ':' + folder.id] !== undefined && 'outline-3 outline-dashed outline-warning -outline-offset-2']" :aria-label="nameOfCell(role, folder)" :title="isBeyond(role, folder) ? t.pilot_right_beyond : undefined" @click="paint(folder, role.id)" @pointerenter="point($event, role, folder)" @pointerleave="pointed = null" @focus="point($event, role, folder)" @blur="pointed = null">{{ LOOKS[right(role.id, folder.id)].short }}<UIcon v-if="markOf(role, folder)" :name="markOf(role, folder).kind === 'hides' ? 'i-lucide-ellipsis' : 'i-lucide-replace'" class="absolute end-1 bottom-0 size-3.5 opacity-60 group-hover/cell:opacity-100" /></button>
                  </td>
                </tr>
              </tbody>
            </table>
            <UTooltip v-if="hint" :key="pointed.key" open :reference="pointed.at" :content="{ side: 'top' }" :ui="{ content: 'h-auto max-w-80 px-3 py-2 text-sm' }">
              <template #content>
                <div id="cell-hint">
                  <p class="font-semibold text-highlighted">{{ hint.kind === 'hides' ? t.pilot_hides : t.pilot_replaces }}</p>
                  <ul class="my-1">
                    <li v-for="one in hint.list.slice(0, MOST_TOLD)" :key="one.id" class="break-words">{{ fill(t.pilot_hides_one, { folder: one.name, right: LOOKS[one.right].name }) }}</li>
                    <li v-if="hint.list.length > MOST_TOLD">{{ count(t, 'pilot_hides_more', hint.list.length - MOST_TOLD) }}</li>
                  </ul>
                  <p class="text-muted">{{ page.readOnly ? '' : hint.kind === 'replaces' ? t.pilot_replaces_help : deep ? t.pilot_hides_deep : t.pilot_hides_alone }}</p>
                </div>
              </template>
            </UTooltip>
          </div>
        </template>
        <p v-else class="p-8 text-center text-muted">{{ t.pilot_rights_empty }}</p>
        <p v-if="!folders.length && page.folders.length" class="p-8 text-center text-muted">{{ t.pilot_no_folder_found }}</p>
        <button v-if="visible.length > most" id="more-folders" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += MOST_FOLDERS">{{ fill(t.pilot_see_all, { n: visible.length - most }) }}</button>
      </PinnedList>
      <DraftBar v-if="cells.length" id="rights" :texts="t" :title="count(t, 'pilot_rights_draft', cells.length)" :busy="state.busy === 'pilot_rights'" @cancel="state.painted = {}" @apply="apply">
        <span id="rights-effect">{{ t.pilot_draft }} <template v-if="result.gain.length">{{ count(t, 'pilot_gain', result.gain.length) + ' ' }}</template><span v-if="result.lose.length" class="text-error">{{ count(t, 'pilot_lose', result.lose.length) }}</span><template v-if="!result.gain.length && !result.lose.length">{{ t.pilot_moves_nobody }}</template><template v-if="page.team">{{ ' ' + t.pilot_effect_team }}</template><template v-if="reached">{{ ' ' + fill(t.pilot_effect_reached, { list: reached }) }}</template></span>
      </DraftBar>
    </section>
    <Rules v-if="page.rules.length && tab === 'grid'" view="rights" :config="config" :state="state" :flow="flow" :done="done" :told="effects" />
    <FolderSheet v-if="sheet?.kind === 'folder'" :key="'folder' + (sheet.entry?.id ?? 0)" :config="config" :state="state" :flow="flow" :done="done" :entry="sheet.entry" @close="sheet = null" />
    <RoleSheet v-if="sheet?.kind === 'role'" :key="'role' + (sheet.entry?.id ?? 0)" :config="config" :state="state" :flow="flow" :done="done" :entry="sheet.entry" @close="sheet = null" />
  </div>
</template>
