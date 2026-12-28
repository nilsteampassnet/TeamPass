<script setup>
// Rights are painted, and their effect on people, all their roles together, is counted before they apply.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DraftBar from './DraftBar.vue'
import RightSheet from './RightSheet.vue'
import Rules from './Rules.vue'
import { pageAddress } from '../frame/panorama.js'
import { fill } from './flow.js'
import { RIGHTS, applied, below, count, effect, firstColumns, inside, moveColumn, rightOf, visibleFolders } from './pages.js'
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
const mode = computed(() => applied(page.value.rules.find(({ id }) => id === 'several')).knobs.winner)

// ---- what is shown
const term = ref('')
const small = page.value.folders.length <= 40
const opened = ref(new Set(small ? page.value.folders.map(({ id }) => id) : []))
const most = ref(MOST_FOLDERS)
watch(term, () => { most.value = MOST_FOLDERS })
const parents = computed(() => new Set(page.value.folders.map(({ parent }) => parent)))
const visible = computed(() => visibleFolders(page.value.folders, opened.value, term.value))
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
  : chosenRoles.value.map(id => page.value.roles.find(role => role.id === id)).filter(Boolean))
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

// ---- columns moved with the mouse, a finger on the handle, or the arrows of the keyboard
const table = ref(null)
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
  const box = table.value.getBoundingClientRect()
  if (event.clientX > box.right - 60) table.value.scrollLeft += 12
  else if (event.clientX < box.left + 280) table.value.scrollLeft -= 12
  const over = [...table.value.querySelectorAll('th[data-role]')].find(cell => {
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
  if (watched.value || event.button !== 0) return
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
  const next = { ...state.painted }
  const wanted = right(role, folder.id) === brush.value ? stored(role, folder.id) : brush.value
  for (const { id } of [folder, ...(deep.value ? inside(page.value.folders, folder.id) : [])]) {
    if (stored(role, id) === wanted) delete next[role + ':' + id]
    else next[role + ':' + id] = wanted
  }
  state.painted = next
}
// What the folded folders do not show of their subfolders
const marks = computed(() => {
  const list = new Map()
  if (term.value !== '') return list
  for (const [folder, others] of inner.value) {
    if (opened.value.has(folder)) continue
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
  return fill(t.pilot_cell, { role: role.name, folder: folder.name, right: LOOKS[right(role.id, folder.id)].name }) + (mark ? '. ' + (mark.kind === 'hides' ? t.pilot_hides : t.pilot_replaces) : '')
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

// ---- through somebody's eyes, every role together
const eyes = ref(undefined)
const peopleItems = computed(() => page.value.people.map(person => ({ value: person.id, label: person.name, description: page.value.roles.filter(({ id }) => person.roles.includes(id)).map(({ name }) => name).join(', ') || t.pilot_no_role })))
const seen = folder => rightOf(watched.value, folder, right, mode.value)
const opens = computed(() => page.value.folders.filter(({ id }) => seen(id) !== '').length)
const told = computed(() => {
  if (!watched.value) return ''
  const names = roles.value.map(({ name }) => name).join(', ')
  const held = roles.value.length === 0 ? t.pilot_eyes_no_role : roles.value.length === 1 ? fill(t.pilot_eyes_one_role, { roles: names }) : fill(t.pilot_eyes_roles, { n: roles.value.length, roles: names, winner: t['pilot_rule_winner_' + mode.value] })
  return `${count(t, 'pilot_eyes_opens', opens.value, { who: watched.value.name, all: page.value.folders.length })} ${held}`
})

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
  if (state.wish.eyes) eyes.value = state.wish.eyes
  if (state.wish.role) {
    eyes.value = undefined
    show([...new Set([...chosenRoles.value, state.wish.role])])
    sheet.value = { kind: 'role', entry: page.value.roles.find(({ id }) => id === state.wish.role) ?? null }
  }
  const wanted = page.value.folders.find(({ id }) => id === state.wish.folder)
  if (wanted) {
    term.value = ''
    const above = new Set(opened.value)
    for (let up = wanted; up; up = page.value.folders.find(({ id }) => id === up.parent)) above.add(up.id)
    opened.value = above
    sheet.value = { kind: 'folder', entry: wanted }
  }
  if (state.wish.create) sheet.value = { kind: state.wish.create, entry: null }
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-2xl border border-default bg-default overflow-clip lg:flex lg:flex-col lg:max-h-[max(36rem,calc(100dvh-11rem))]" :aria-label="t.pilot_topic_rights">
      <div class="shrink-0 p-4 space-y-3 border-b border-default">
        <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
          <div role="radiogroup" :aria-label="t.pilot_brush" class="flex flex-wrap gap-1.5 @max-lg:grid @max-lg:grid-cols-2 @max-lg:w-full">
            <button v-for="look in RIGHTS" :id="'brush-' + look.key" :key="look.key" type="button" role="radio" :aria-checked="brush === look.id" class="min-h-11 px-3 rounded-lg flex items-center gap-2 font-medium leading-tight text-start border-2 cursor-pointer" :class="[look.look, brush === look.id ? 'border-(--ui-text-highlighted)' : look.id === '' ? 'border-accented border-dashed' : 'border-transparent']" @click="brush = look.id"><UIcon :name="look.icon" class="size-5" />{{ LOOKS[look.id].name }}</button>
          </div>
          <USwitch id="deep" v-model="deep" :label="t.pilot_deep" />
        </div>
        <div class="flex flex-wrap items-center gap-3">
          <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-48" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
          <span class="flex items-center gap-2 max-sm:w-full"><UIcon name="i-lucide-glasses" class="size-5 text-primary" /><label for="eyes">{{ t.pilot_eyes }}</label><USelectMenu id="eyes" v-model="eyes" value-key="value" :items="peopleItems" clear :placeholder="t.pilot_eyes_nobody" size="lg" class="w-56 max-sm:flex-1" :search-input="{ placeholder: t.pilot_find_person }" /></span>
          <UButton id="add-folder" size="lg" color="neutral" variant="outline" icon="i-lucide-folder-plus" @click="sheet = { kind: 'folder', entry: null }">{{ t.pilot_add_folder }}</UButton>
          <UButton id="add-role" size="lg" color="neutral" variant="outline" icon="i-lucide-id-card" @click="sheet = { kind: 'role', entry: null }">{{ t.pilot_add_role }}</UButton>
        </div>
      </div>
      <p v-if="watched" id="eyes-story" class="shrink-0 px-4 py-3 bg-(--tint) text-highlighted" aria-live="polite">{{ told }}</p>
      <div v-if="page.folders.length && (page.roles.length || watched)" ref="table" class="slim isolate overflow-auto overscroll-x-contain max-lg:max-h-[75dvh] lg:min-h-0" @scroll="pointed = null">
        <table id="rights" class="w-full table-fixed border-separate border-spacing-1 px-2 pb-2" :style="{ minWidth: 15 + columns * 6.5 + 'rem', maxWidth: 15 + columns * 13 + 'rem' }">
          <thead>
            <tr>
              <th scope="col" class="gapless sticky left-0 top-0 z-30 bg-default text-start align-bottom font-normal text-sm text-muted ps-2 w-60 max-sm:w-40"><span class="flex items-end gap-2 pb-1"><span class="flex-1 pb-1">{{ t.pilot_paint_help }}</span><USelectMenu v-if="!watched && page.roles.length" id="shown-roles" :model-value="roles.map(({ id }) => id)" value-key="value" :items="roleItems" multiple size="lg" color="neutral" variant="soft" class="size-9 shrink-0 p-0 rounded-full grid place-items-center cursor-pointer" :ui="{ content: 'w-64', trailing: 'hidden' }" :content="{ align: 'start' }" :aria-label="t.pilot_role_show" :title="t.pilot_role_show" :search-input="{ placeholder: t.pilot_find_role }" @update:model-value="show"><UIcon name="i-lucide-plus" class="size-5 text-primary" /></USelectMenu></span></th>
              <th v-if="watched" scope="col" class="gapless sticky top-0 z-20 bg-default align-bottom leading-tight font-semibold text-primary p-1">{{ watched.name }}</th>
              <th v-for="role in roles" :key="role.id" scope="col" :data-role="role.id" class="group/column gapless sticky top-0 z-20 bg-default align-bottom" :class="!watched && 'select-none'" @pointerdown="grab($event, role.id)">
                <span v-if="!watched" class="absolute z-10 inset-x-1 bottom-0.5 flex justify-between transition-opacity pointer-fine:opacity-0 group-hover/column:opacity-100 group-has-focus-visible/column:opacity-100" :class="held !== null && held !== role.id && 'opacity-0!'">
                  <button :id="'move-role-' + role.id" type="button" class="size-6 grid place-items-center rounded-md text-muted touch-none cursor-grab active:cursor-grabbing hover:bg-accented hover:text-highlighted" :aria-label="fill(t.pilot_role_move, { role: role.name })" :title="fill(t.pilot_role_move, { role: role.name })" @keydown.left.prevent="step(role.id, -1)" @keydown.right.prevent="step(role.id, 1)"><UIcon name="i-lucide-grip-vertical" class="size-4" /></button>
                  <button :id="'hide-role-' + role.id" type="button" class="size-6 grid place-items-center rounded-md text-muted cursor-pointer hover:bg-accented hover:text-highlighted disabled:opacity-40 disabled:cursor-not-allowed" :disabled="touched.has(role.id)" :aria-label="fill(t.pilot_role_hide, { role: role.name })" :title="touched.has(role.id) ? t.pilot_role_hide_draft : fill(t.pilot_role_hide, { role: role.name })" @pointerdown.stop @click="show(chosenRoles.filter(id => id !== role.id))"><UIcon name="i-lucide-x" class="size-4" /></button>
                </span>
                <button :id="'role-' + role.id" type="button" class="w-full min-h-12 rounded-lg px-1 cursor-pointer leading-tight transition-colors" :class="held === role.id ? 'bg-primary/20 ring-2 ring-primary cursor-grabbing' : watched ? 'hover:bg-elevated' : 'group-hover/column:bg-elevated group-has-focus-visible/column:bg-elevated pointer-coarse:pb-6'" @click="openRole(role)"><span class="block text-[0.9375rem] font-semibold text-highlighted break-words">{{ role.name }}</span><span class="text-sm font-normal text-muted transition-opacity" :class="!watched && 'pointer-fine:group-hover/column:opacity-0 pointer-fine:group-has-focus-visible/column:opacity-0'">{{ count(t, 'pilot_people', role.people) }}</span></button>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="folder in folders" :key="folder.id">
              <th scope="row" class="gapless sticky left-0 z-10 bg-default text-start font-medium">
                <span class="flex items-center" :style="{ paddingInlineStart: Math.min(folder.depth, 6) * 16 + 'px' }">
                  <button v-if="parents.has(folder.id) && term === ''" :id="'fold-' + folder.id" type="button" class="size-9 shrink-0 grid place-items-center rounded-lg cursor-pointer hover:bg-elevated" :aria-expanded="opened.has(folder.id)" :aria-label="fill(t.pilot_fold, { folder: folder.name })" @click="unfold(folder.id)"><UIcon name="i-lucide-chevron-right" class="size-5 text-muted transition-transform" :class="opened.has(folder.id) && 'rotate-90'" /></button>
                  <span v-else class="w-9 shrink-0" />
                  <button :id="'folder-' + folder.id" type="button" class="flex-1 min-w-0 min-h-11 rounded-lg pe-2 text-start text-highlighted break-words cursor-pointer hover:bg-elevated" @click="sheet = { kind: 'folder', entry: folder }">{{ folder.name }}<UIcon v-if="folder.safe" name="i-lucide-shield-check" class="inline-block ms-1.5 size-4 align-middle text-primary" /></button>
                </span>
              </th>
              <td v-if="watched"><span :id="'seen-' + folder.id" class="w-full h-11 rounded-lg grid place-items-center text-sm font-semibold ring-2 ring-primary ring-inset" :class="[LOOKS[seen(folder.id)].look]">{{ LOOKS[seen(folder.id)].short || t.pilot_closed }}</span></td>
              <td v-for="role in roles" :key="role.id" class="transition-opacity" :class="held !== null && held !== role.id && 'opacity-35'">
                <button :id="`cell-${folder.id}-${role.id}`" type="button" class="group/cell relative block w-full h-11 rounded-lg text-sm font-medium cursor-pointer hover:ring-2 ring-primary" :class="[LOOKS[right(role.id, folder.id)].look, right(role.id, folder.id) === '' && 'bg-muted!', state.painted[role.id + ':' + folder.id] !== undefined && 'outline-3 outline-dashed outline-warning -outline-offset-2']" :aria-label="nameOfCell(role, folder)" @click="paint(folder, role.id)" @pointerenter="point($event, role, folder)" @pointerleave="pointed = null" @focus="point($event, role, folder)" @blur="pointed = null">{{ LOOKS[right(role.id, folder.id)].short }}<UIcon v-if="markOf(role, folder)" :name="markOf(role, folder).kind === 'hides' ? 'i-lucide-ellipsis' : 'i-lucide-replace'" class="absolute end-1 bottom-0 size-3.5 opacity-60 group-hover/cell:opacity-100" /></button>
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
              <p class="text-muted">{{ hint.kind === 'replaces' ? t.pilot_replaces_help : deep ? t.pilot_hides_deep : t.pilot_hides_alone }}</p>
            </div>
          </template>
        </UTooltip>
      </div>
      <p v-else class="shrink-0 p-8 text-center text-muted">{{ t.pilot_rights_empty }}</p>
      <p v-if="!folders.length && page.folders.length" class="shrink-0 p-8 text-center text-muted">{{ t.pilot_no_folder_found }}</p>
      <button v-if="visible.length > most" id="more-folders" type="button" class="shrink-0 w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += MOST_FOLDERS">{{ fill(t.pilot_see_all, { n: visible.length - most }) }}</button>
      <DraftBar v-if="cells.length" class="shrink-0" id="rights" :texts="t" :title="count(t, 'pilot_rights_draft', cells.length)" :busy="state.busy === 'pilot_rights'" @cancel="state.painted = {}" @apply="apply">
        <span id="rights-effect">{{ t.pilot_draft }} <template v-if="result.gain.length">{{ count(t, 'pilot_gain', result.gain.length) + ' ' }}</template><span v-if="result.lose.length" class="text-error">{{ count(t, 'pilot_lose', result.lose.length) }}</span><template v-if="!result.gain.length && !result.lose.length">{{ t.pilot_moves_nobody }}</template></span>
      </DraftBar>
    </section>
    <Rules view="rights" :config="config" :state="state" :flow="flow" :done="done" :told="effects" />
    <p class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-muted">{{ t.pilot_former_rights }} <a id="former-roles" class="font-medium text-primary underline underline-offset-4" :href="pageAddress('roles', { ui: 'classic-once' })">{{ t.pilot_former_roles }}</a> <a id="former-folders" class="font-medium text-primary underline underline-offset-4" :href="pageAddress('folders', { ui: 'classic-once' })">{{ t.pilot_former_folders }}</a></p>
    <RightSheet v-if="sheet" :key="sheet.kind + (sheet.entry?.id ?? 0)" :config="config" :state="state" :flow="flow" :done="done" :kind="sheet.kind" :entry="sheet.entry" @close="sheet = null" />
  </div>
</template>
