<script setup>
// Rights are painted, and their effect on people, all their roles together, is counted before they apply.
import { computed, onMounted, ref, watch } from 'vue'
import DraftBar from './DraftBar.vue'
import RightSheet from './RightSheet.vue'
import Rules from './Rules.vue'
import { pageAddress } from '../frame/panorama.js'
import { fill } from './flow.js'
import { RIGHTS, applied, count, effect, inside, rightOf, visibleFolders } from './pages.js'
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
/** Roles and folders shown at once: beyond, a table cannot be read. */
const MOST_ROLES = 8
const MOST_FOLDERS = 60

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
const chosenRoles = ref([...page.value.roles].sort((one, other) => other.people - one.people).slice(0, MOST_ROLES).map(({ id }) => id))
const roleItems = computed(() => page.value.roles.map(({ id, name, people }) => ({ value: id, label: name, description: count(t, 'pilot_people', people) })))
const watched = computed(() => page.value.people.find(({ id }) => id === eyes.value))
const roles = computed(() => page.value.roles.filter(({ id }) => watched.value ? watched.value.roles.includes(id) : page.value.roles.length <= MOST_ROLES || chosenRoles.value.includes(id)))
const columns = computed(() => roles.value.length + (watched.value ? 1 : 0))
// A role just created is shown
watch(() => page.value.roles.map(({ id }) => id), (now, before) => { chosenRoles.value = [...chosenRoles.value, ...now.filter(id => !before.includes(id))] })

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
// Folded folders whose rights are not the ones of the folder shown
const hides = (folder, role) => inner.value.has(folder.id) && !opened.value.has(folder.id) && term.value === '' && inner.value.get(folder.id).some(({ id }) => right(role, id) !== right(role, folder.id))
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
  if (state.wish.create) sheet.value = { kind: state.wish.create, entry: null }
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_rights">
      <div class="p-4 space-y-3 border-b border-default">
        <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
          <div role="radiogroup" :aria-label="t.pilot_brush" class="flex flex-wrap gap-1.5 @max-lg:grid @max-lg:grid-cols-2 @max-lg:w-full">
            <button v-for="look in RIGHTS" :id="'brush-' + look.key" :key="look.key" type="button" role="radio" :aria-checked="brush === look.id" class="min-h-11 px-3 rounded-lg flex items-center gap-2 font-medium leading-tight text-start border-2 cursor-pointer" :class="[look.look, brush === look.id ? 'border-(--ui-text-highlighted)' : look.id === '' ? 'border-accented border-dashed' : 'border-transparent']" @click="brush = look.id"><UIcon :name="look.icon" class="size-5" />{{ LOOKS[look.id].name }}</button>
          </div>
          <USwitch id="deep" v-model="deep" :label="t.pilot_deep" />
        </div>
        <div class="flex flex-wrap items-center gap-3">
          <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-48" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
          <USelectMenu v-if="page.roles.length > MOST_ROLES && !watched" id="shown-roles" v-model="chosenRoles" value-key="value" :items="roleItems" multiple size="lg" class="w-56" :aria-label="t.pilot_roles_shown" :search-input="{ placeholder: t.pilot_find_role }"><span>{{ count(t, 'pilot_roles_shown', roles.length) }}</span></USelectMenu>
          <span class="flex items-center gap-2 max-sm:w-full"><UIcon name="i-lucide-glasses" class="size-5 text-primary" /><label for="eyes">{{ t.pilot_eyes }}</label><USelectMenu id="eyes" v-model="eyes" value-key="value" :items="peopleItems" clear :placeholder="t.pilot_eyes_nobody" size="lg" class="w-56 max-sm:flex-1" :search-input="{ placeholder: t.pilot_find_person }" /></span>
          <UButton id="add-folder" size="lg" color="neutral" variant="outline" icon="i-lucide-folder-plus" @click="sheet = { kind: 'folder', entry: null }">{{ t.pilot_add_folder }}</UButton>
          <UButton id="add-role" size="lg" color="neutral" variant="outline" icon="i-lucide-id-card" @click="sheet = { kind: 'role', entry: null }">{{ t.pilot_add_role }}</UButton>
        </div>
      </div>
      <p v-if="watched" id="eyes-story" class="px-4 py-3 bg-(--tint) text-highlighted" aria-live="polite">{{ told }}</p>
      <div v-if="page.folders.length && (roles.length || watched)" class="overflow-x-auto">
        <table id="rights" class="w-full table-fixed border-separate border-spacing-1 p-2" :style="{ minWidth: 15 + columns * 8 + 'rem', maxWidth: 15 + columns * 13 + 'rem' }">
          <thead>
            <tr>
              <th scope="col" class="sticky left-0 z-10 bg-default text-start font-normal text-sm text-muted ps-2 w-60 max-sm:w-40">{{ t.pilot_paint_help }}</th>
              <th v-if="watched" scope="col" class="align-bottom leading-tight font-semibold text-primary p-1">{{ watched.name }}</th>
              <th v-for="role in roles" :key="role.id" scope="col" class="align-bottom"><button :id="'role-' + role.id" type="button" class="w-full min-h-12 rounded-lg px-1 cursor-pointer hover:bg-elevated leading-tight" @click="sheet = { kind: 'role', entry: role }"><span class="block font-semibold text-highlighted break-words">{{ role.name }}</span><span class="text-sm font-normal text-muted">{{ count(t, 'pilot_people', role.people) }}</span></button></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="folder in folders" :key="folder.id">
              <th scope="row" class="sticky left-0 z-10 bg-default text-start font-medium">
                <span class="flex items-center" :style="{ paddingInlineStart: Math.min(folder.depth, 6) * 16 + 'px' }">
                  <button v-if="parents.has(folder.id) && term === ''" :id="'fold-' + folder.id" type="button" class="size-9 shrink-0 grid place-items-center rounded-lg cursor-pointer hover:bg-elevated" :aria-expanded="opened.has(folder.id)" :aria-label="fill(t.pilot_fold, { folder: folder.name })" @click="unfold(folder.id)"><UIcon name="i-lucide-chevron-right" class="size-5 text-muted transition-transform" :class="opened.has(folder.id) && 'rotate-90'" /></button>
                  <span v-else class="w-9 shrink-0" />
                  <button :id="'folder-' + folder.id" type="button" class="flex-1 min-w-0 min-h-11 rounded-lg pe-2 text-start text-highlighted break-words cursor-pointer hover:bg-elevated" @click="sheet = { kind: 'folder', entry: folder }">{{ folder.name }}<UIcon v-if="folder.safe" name="i-lucide-shield-check" class="inline-block ms-1.5 size-4 align-middle text-primary" /></button>
                </span>
              </th>
              <td v-if="watched"><span :id="'seen-' + folder.id" class="w-full h-11 rounded-lg grid place-items-center text-sm font-semibold ring-2 ring-primary ring-inset" :class="[LOOKS[seen(folder.id)].look]">{{ LOOKS[seen(folder.id)].short || t.pilot_closed }}</span></td>
              <td v-for="role in roles" :key="role.id">
                <button :id="`cell-${folder.id}-${role.id}`" type="button" class="relative block w-full h-11 rounded-lg text-sm font-medium cursor-pointer hover:ring-2 ring-primary" :class="[LOOKS[right(role.id, folder.id)].look, right(role.id, folder.id) === '' && 'bg-muted!', state.painted[role.id + ':' + folder.id] !== undefined && 'outline-3 outline-dashed outline-warning -outline-offset-2']" :aria-label="fill(t.pilot_cell, { role: role.name, folder: folder.name, right: LOOKS[right(role.id, folder.id)].name })" @click="paint(folder, role.id)">{{ LOOKS[right(role.id, folder.id)].short }}<UIcon v-if="hides(folder, role.id)" name="i-lucide-ellipsis" class="absolute end-1 bottom-0 size-4" :title="t.pilot_hides" /></button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-8 text-center text-muted">{{ t.pilot_rights_empty }}</p>
      <p v-if="!folders.length && page.folders.length" class="p-8 text-center text-muted">{{ t.pilot_no_folder_found }}</p>
      <button v-if="visible.length > most" id="more-folders" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += MOST_FOLDERS">{{ fill(t.pilot_see_all, { n: visible.length - most }) }}</button>
      <DraftBar v-if="cells.length" id="rights" :texts="t" :title="count(t, 'pilot_rights_draft', cells.length)" :busy="state.busy === 'pilot_rights'" @cancel="state.painted = {}" @apply="apply">
        <span id="rights-effect">{{ t.pilot_draft }} <template v-if="result.gain.length">{{ count(t, 'pilot_gain', result.gain.length) + ' ' }}</template><span v-if="result.lose.length" class="text-error">{{ count(t, 'pilot_lose', result.lose.length) }}</span><template v-if="!result.gain.length && !result.lose.length">{{ t.pilot_moves_nobody }}</template></span>
      </DraftBar>
    </section>
    <Rules view="rights" :config="config" :state="state" :flow="flow" :done="done" :told="effects" />
    <p class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-muted">{{ t.pilot_former_rights }} <a id="former-roles" class="font-medium text-primary underline underline-offset-4" :href="pageAddress('roles', { ui: 'classic-once' })">{{ t.pilot_former_roles }}</a> <a id="former-folders" class="font-medium text-primary underline underline-offset-4" :href="pageAddress('folders', { ui: 'classic-once' })">{{ t.pilot_former_folders }}</a></p>
    <RightSheet v-if="sheet" :key="sheet.kind + (sheet.entry?.id ?? 0)" :config="config" :state="state" :flow="flow" :done="done" :kind="sheet.kind" :entry="sheet.entry" @close="sheet = null" />
  </div>
</template>
