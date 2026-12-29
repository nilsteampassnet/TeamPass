<script setup>
// The directory beside the accounts: only what differs, with what settles it.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Box from './Box.vue'
import Chips from './Chips.vue'
import PinnedList from './PinnedList.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { compareDirectory, groupsWithoutRole, matching, readDirectory } from './people.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  names: { type: Object, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['leave'])
const { state, flow } = props
const t = props.config.texts
const USERS = 'sources/users.queries.php'
const MOST = 50

const kinds = computed(() => [props.page.directory.ldap && { id: 'ldap', name: t.pilot_origin_ldap }, props.page.directory.oauth && { id: 'oauth2', name: t.pilot_origin_oauth2 }].filter(Boolean))
const kind = ref(kinds.value[0].id)
const filters = reactive({ hide_disabled: true, hide_guests: true, only_allowed_groups: false })
const filterNames = [['hide_disabled', t.pilot_directory_no_disabled], ['hide_guests', t.pilot_directory_no_guests], ['only_allowed_groups', t.pilot_directory_allowed]]
const answer = ref(null)
// Why the directory was not read, when its connection works all the same
const refusal = ref('')
const trouble = computed(() => {
  const health = state.page?.directories?.[kind.value === 'ldap' ? 'ldap' : 'oauth']
  return health?.state === 'down' ? t['pilot_directory_why_' + health.why] : refusal.value
})
const gone = ref([])
const reading = ref(false)
const at = ref(null)
let turn = 0
const read = async () => {
  const mine = ++turn
  reading.value = true
  answer.value = null
  refusal.value = ''
  gone.value = []
  picked.value = new Set()
  const asked = kind.value
  const fields = asked === 'oauth2' && props.page.directory.entra ? Object.fromEntries(Object.entries(filters).filter(([, on]) => on).map(([name]) => [name, '1'])) : {}
  const people = props.page.people.filter(({ state: is, auth }) => is === 'open' && auth === 'ldap').map(({ id }) => id)
  let failed = ''
  const [list, statuses] = await Promise.all([
    flow.read(asked === 'ldap' ? 'get_list_of_users_in_ldap' : 'get_list_of_users_in_oauth2', null, USERS, fields, error => { failed = error.message }),
    asked === 'ldap' && people.length ? flow.read('get_ldap_status_for_user_ids', { user_ids: people }, USERS, {}, () => {}) : null
  ])
  // The page of the directories, the menu and the map tell the same thing
  if (!list) await flow.askDirectories({ now: true })
  if (mine !== turn) return
  refusal.value = failed
  reading.value = false
  answer.value = list
  at.value = new Date()
  gone.value = Object.entries(statuses?.statuses ?? {}).filter(([, status]) => Number(status.ldapAccountMissing) === 1).map(([id]) => Number(id))
}
onMounted(read)
watch([kind, filters], read)
const directory = computed(() => answer.value ? readDirectory(kind.value, answer.value, props.page.directory.login) : [])
const gaps = computed(() => compareDirectory(kind.value, directory.value, props.page.people, props.page.roles, gone.value))
const orphans = computed(() => answer.value ? groupsWithoutRole(kind.value, answer.value, props.page.roles) : [])
const isAligned = computed(() => Object.values(gaps.value).every(list => list.length === 0))

// ---- no account here
const term = ref('')
const picked = ref(new Set())
const most = ref(MOST)
const found = computed(() => matching(gaps.value.fresh, term.value, ({ name, login, mail, groups }) => [name, login, mail, ...groups.map(group => group.name)].join(' ')))
const ready = computed(() => found.value.filter(({ mail }) => mail))
const chosen = computed(() => gaps.value.fresh.filter(({ login }) => picked.value.has(login)))
const all = computed(() => ready.value.length > 0 && ready.value.every(({ login }) => picked.value.has(login)))
const pick = (people, on) => {
  const next = new Set(picked.value)
  for (const { login } of people) next[on ? 'add' : 'delete'](login)
  picked.value = next
}
const add = async () => {
  const result = await flow.addFromDirectory(kind.value, chosen.value)
  if (!result) return
  picked.value = new Set()
  props.done(count(t, 'pilot_did_import', result.added), null, result.refused.join('\n') || t.pilot_did_import_help)
}

// ---- roles behind the directory, one batch for each person
const align = async lines => {
  let given = 0
  for (const { person, roles } of lines) {
    if (!await flow.changePeople([person.id], { roles: { add: roles } })) break
    given++
  }
  if (given) props.done(count(t, 'pilot_did_align', given), null, '')
}
const move = async (person, value) => {
  const moved = await flow.askFormer('save_user_change', { user_id: person.id, field: 'auth_type', value, context: '' }, {}, USERS)
  if (moved) props.done(fill(t.pilot_did_origin, { who: person.name }), null, '')
}

// ---- groups without a role
const levels = reactive({})
const create = async name => {
  const made = await flow.askFormer('change_role_definition', { label: name, complexity: levels[name] ?? props.page.levels[0]?.id ?? 0, allowEdit: 0, action: 'add_role', folderId: -1 }, {}, 'sources/roles.queries.php')
  if (made) props.done(fill(t.pilot_did_role, { role: name }), null, '')
}
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap items-center gap-3">
      <Chips v-if="kinds.length > 1" v-model="kind" prefix="directory" :label="t.pilot_view_directory" :items="kinds" />
      <span class="flex-1" />
      <span v-if="answer && !reading" class="text-sm text-muted">{{ fill(t.pilot_directory_read, { when: at.toLocaleTimeString(undefined, { timeStyle: 'short' }) }) }}</span>
      <UButton id="read-directory" size="xl" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :loading="reading" @click="read">{{ t.pilot_directory_again }}</UButton>
    </div>
    <div v-if="kind === 'oauth2' && page.directory.entra" class="flex flex-wrap gap-x-6 gap-y-1 rounded-2xl border border-default bg-default px-5 py-2"><UCheckbox v-for="[name, label] in filterNames" :id="name" :key="name" v-model="filters[name]" size="xl" class="py-2" :label="label" /></div>
    <p v-if="answer?.group_status" class="rounded-xl bg-warning/12 p-4 text-highlighted">{{ answer.group_status }}</p>
    <LoadingBones v-if="reading" class="rounded-2xl border border-default bg-default overflow-hidden" :label="t.pilot_directory_reading" />
    <div v-else-if="!answer" id="unread" class="rounded-2xl bg-warning/12 px-5 py-4 flex flex-wrap items-center gap-3" role="status">
      <UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />
      <p class="flex-1 basis-72 min-w-0 text-highlighted"><b class="block font-semibold">{{ t.pilot_directory_unread }}</b><span class="break-words">{{ trouble }}</span></p>
      <UButton id="to-directories" size="lg" color="neutral" variant="outline" icon="i-lucide-book-user" @click="flow.go('directories', { kind: kind === 'ldap' ? 'ldap' : 'oauth' })">{{ t.pilot_directory_action }}</UButton>
    </div>
    <template v-else>
      <p v-if="isAligned" id="aligned" class="rounded-2xl border border-default bg-default p-6 text-lg text-highlighted flex items-center gap-3"><UIcon name="i-lucide-check" class="size-6 text-success" />{{ count(t, 'pilot_directory_aligned', directory.length) }}</p>

      <Box v-if="gaps.fresh.length" :title="t.pilot_fresh" :note="t.pilot_fresh_help">
        <PinnedList :asked="term" bar-class="bg-default -mx-5 px-5 py-2">
          <template #bar>
            <div class="flex flex-wrap items-center gap-3">
              <UCheckbox id="pick-fresh" :model-value="all" size="xl" class="py-2" :label="count(t, 'pilot_people', found.length)" @update:model-value="on => pick(ready, on === true)" />
              <SearchInput id="find-fresh" v-model="term" size="lg" class="flex-1 min-w-44" :placeholder="t.pilot_find_person" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_person" />
              <UButton id="import-fresh" size="xl" icon="i-lucide-user-plus" :disabled="!chosen.length" :loading="state.busy === 'add_user_from_ad'" @click="add">{{ chosen.length ? count(t, 'pilot_import', chosen.length) : t.pilot_add_person }}</UButton>
            </div>
          </template>
          <ul id="fresh" class="divide-y divide-default">
            <li v-for="entry in found.slice(0, most)" :key="entry.login" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2">
              <UCheckbox :id="'fresh-' + entry.login" :model-value="picked.has(entry.login)" :disabled="!entry.mail" size="xl" class="flex-1 basis-56" :label="entry.name" :description="entry.mail || t.pilot_fresh_no_mail" @update:model-value="on => pick([entry], on === true)" />
              <span class="flex flex-wrap gap-1.5 flex-1 basis-56"><UBadge v-for="group in entry.groups" :key="group.name" :color="group.role ? 'primary' : 'neutral'" :variant="group.role ? 'soft' : 'outline'" size="lg" :title="group.role ? '' : t.pilot_group_no_role">{{ group.name }}</UBadge><span v-if="!entry.groups.length" class="text-sm text-muted">{{ t.pilot_no_group }}</span></span>
            </li>
            <li v-if="found.length > most"><button type="button" class="w-full min-h-12 text-start font-medium text-primary cursor-pointer" @click="most += MOST * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button></li>
          </ul>
        </PinnedList>
      </Box>

      <Box v-if="gaps.late.length" :title="t.pilot_late" :note="t.pilot_late_help">
        <UButton v-if="gaps.late.length > 1" id="align-all" size="xl" color="neutral" variant="outline" icon="i-lucide-check" class="mb-2" :disabled="state.busy !== ''" @click="align(gaps.late)">{{ t.pilot_align_all }}</UButton>
        <ul id="late" class="divide-y divide-default">
          <li v-for="line in gaps.late" :key="line.person.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2"><b class="basis-44 text-highlighted">{{ line.person.name }}</b><span class="flex-1 basis-48">{{ line.roles.map(id => names[id]).join(', ') }}</span><UButton size="lg" color="neutral" variant="outline" :disabled="state.busy !== ''" @click="align([line])">{{ t.pilot_align }}</UButton></li>
        </ul>
      </Box>

      <Box v-if="gaps.closed.length" :title="t.pilot_closed_there" :note="t.pilot_closed_there_help">
        <ul id="closed-there" class="divide-y divide-default">
          <li v-for="{ person, why } in gaps.closed" :key="person.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2"><b class="basis-44 text-highlighted">{{ person.name }}</b><span class="flex-1 basis-48">{{ t['pilot_there_' + why] }}</span><UButton size="lg" color="neutral" variant="outline" :disabled="state.busy !== ''" @click="move(person, 'local')">{{ t.pilot_make_local }}</UButton><UButton size="lg" color="neutral" variant="outline" icon="i-lucide-log-out" @click="emit('leave', person.id)">{{ t.pilot_leave }}</UButton></li>
        </ul>
      </Box>

      <Box v-if="gaps.apart.length" :title="t.pilot_apart" :note="t.pilot_apart_help">
        <ul id="apart" class="divide-y divide-default">
          <li v-for="{ person } in gaps.apart" :key="person.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2"><b class="basis-44 text-highlighted">{{ person.name }}</b><span class="flex-1 basis-48">{{ t['pilot_origin_' + person.auth] ?? person.auth }}</span><UButton size="lg" color="neutral" variant="outline" icon="i-lucide-link" :disabled="state.busy !== ''" @click="move(person, kind)">{{ t.pilot_make_linked }}</UButton></li>
        </ul>
      </Box>

      <Box v-if="orphans.length" :title="t.pilot_groups_alone" :note="t.pilot_groups_alone_help">
        <ul id="orphans" class="divide-y divide-default max-h-96 overflow-y-auto">
          <li v-for="name in orphans" :key="name" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2"><b class="flex-1 basis-44 text-highlighted break-words">{{ name }}</b><USelect :model-value="levels[name] ?? page.levels[0]?.id" :items="page.levels.map(({ id, name: label }) => ({ value: id, label }))" size="lg" class="w-44" :aria-label="fill(t.pilot_level_of, { role: name })" @update:model-value="id => { levels[name] = id }" /><UButton size="lg" color="neutral" variant="outline" icon="i-lucide-plus" :disabled="state.busy !== ''" @click="create(name)">{{ t.pilot_add_role }}</UButton></li>
        </ul>
      </Box>
    </template>
  </div>
</template>
