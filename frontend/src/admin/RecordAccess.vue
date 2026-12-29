<script setup>
// Record of somebody: what the account is, its roles, and the folders all of this opens. A change is seen before it is applied.
import { computed, ref, watch } from 'vue'
import AccountSentence from './AccountSentence.vue'
import FolderExceptions from './FolderExceptions.vue'
import { count, plain } from './pages.js'
import { matching } from './people.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  page: { type: Object, required: true },
  person: { type: Object, required: true },
  names: { type: Object, required: true },
  // Folders and rights, null until they are read
  access: { type: Object, default: null },
  // From openedBy()
  opened: { type: Array, required: true },
  isMe: Boolean
})
const emit = defineEmits(['eyes'])
const draft = defineModel({ type: Object, required: true })
const t = props.config.texts
const MOST = 40

// ---- roles
const term = ref('')
const outside = computed(() => props.person.roles.filter(id => !props.person.given.includes(id)))
const roles = computed(() => matching(props.page.roles.filter(({ id }) => props.page.givable.includes(id) || props.person.roles.includes(id)), term.value).map(role => {
  const byDirectory = outside.value.includes(role.id)
  const on = byDirectory || draft.value.roles.includes(role.id)
  return { ...role, on, byDirectory, locked: byDirectory || !props.page.givable.includes(role.id), moved: !byDirectory && on !== props.person.given.includes(role.id) }
}))
const turn = (id, on) => { draft.value = { ...draft.value, roles: on ? [...draft.value.roles, id] : draft.value.roles.filter(other => other !== id) } }

// ---- what it opens
const right = ref('all')
const folder = ref('')
const rights = computed(() => [{ value: 'all', label: t.pilot_any_right }, ...['W', 'ND', 'NE', 'NDNE', 'R'].map(id => ({ value: id, label: word(id) }))])
const word = id => t['pilot_right_' + (id.toLowerCase() || 'none')]
const now = computed(() => props.opened.filter(({ right: is }) => is))
const found = computed(() => matching(props.opened, folder.value).filter(line => right.value === 'all' || line.right === right.value)
  // What changes comes first, or it would be missed in a long list
  .sort((one, other) => (other.was !== other.right) - (one.was !== one.right)))
const whole = ref(false)
watch([right, folder], () => { whole.value = false })
const shown = computed(() => whole.value ? found.value : found.value.slice(0, MOST))
const why = ({ by }) => by === 'direct' ? t.pilot_by_exception : by.map(id => props.names[id]).join(', ')
const isTree = computed(() => plain(folder.value).trim() === '' && right.value === 'all' && props.opened.every(({ was, right: is }) => was === is))
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-2xl border border-default bg-default px-5 py-4"><AccountSentence id="card" v-model="draft" :texts="t" :page="page" :is-me="isMe" /></section>
    <p v-if="draft.kind === 'admin'" class="rounded-2xl border border-default bg-default px-5 py-4">{{ t.pilot_admin_opens }}</p>
    <div v-else class="grid @4xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-5 items-start">
      <section class="rounded-2xl border border-default bg-default p-5 space-y-6">
        <div>
          <h3 class="text-lg font-semibold text-highlighted">{{ t.pilot_roles }}</h3>
          <SearchInput v-if="page.roles.length > 8" id="find-role" v-model="term" size="lg" class="w-full my-2" :placeholder="t.pilot_find_role" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_role" />
          <ul id="record-roles" class="max-h-96 overflow-y-auto -mx-2">
            <li v-for="role in roles" :key="role.id" class="flex items-center gap-2 rounded-lg px-2" :class="role.moved && 'bg-(--tint)'">
              <UCheckbox :id="'role-' + role.id" :model-value="role.on" :disabled="role.locked" size="xl" class="py-2 flex-1" :label="role.name" :ui="{ label: role.locked ? '' : 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => turn(role.id, on === true)" />
              <span v-if="role.byDirectory" class="flex items-center gap-1 text-sm text-muted"><UIcon name="i-lucide-book-user" class="size-4" />{{ t.pilot_from_directory }}</span>
              <UBadge v-else-if="role.moved" :color="role.on ? 'success' : 'error'" variant="soft">{{ role.on ? t.pilot_added_role : t.pilot_removed_role }}</UBadge>
            </li>
          </ul>
          <p v-if="!page.roles.length" class="text-muted">{{ t.pilot_no_role_yet }}</p>
        </div>
        <div v-if="access">
          <h3 class="text-lg font-semibold text-highlighted">{{ t.pilot_exceptions }}</h3>
          <p class="text-sm text-muted">{{ t.pilot_exceptions_help }}</p>
          <FolderExceptions id="card" v-model="draft" :texts="t" :folders="access.folders" />
        </div>
      </section>
      <section class="rounded-2xl border border-default bg-default overflow-clip">
        <div class="p-5 pb-3 space-y-3">
          <div class="flex flex-wrap items-center gap-2">
            <h3 class="flex-1 text-lg font-semibold text-highlighted">{{ access ? count(t, 'pilot_opens', now.length) : t.loading }}</h3>
            <UButton v-if="page.can.root" id="see-rights" size="lg" color="neutral" variant="ghost" icon="i-lucide-glasses" @click="emit('eyes')">{{ t.pilot_see_with_eyes }}</UButton>
          </div>
          <p v-if="access && !page.can.root" class="text-sm text-muted">{{ t.pilot_opens_yours }}</p>
          <div v-if="opened.length" class="flex flex-wrap gap-2">
            <SearchInput id="find-opened" v-model="folder" size="lg" class="flex-1 min-w-40" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
            <USelect id="opened-right" v-model="right" :items="rights" size="lg" class="w-44" :aria-label="t.pilot_right" />
          </div>
        </div>
        <ul id="person-folders" class="divide-y divide-default border-t border-default">
          <li v-for="line in shown" :key="line.id" class="flex flex-wrap items-center gap-x-3 px-5 py-2 min-h-12" :class="line.was !== line.right && 'bg-(--tint)'">
            <span v-if="isTree && line.depth" aria-hidden="true" :style="{ width: Math.min(line.depth, 5) + 'rem' }" class="-me-3 max-sm:hidden" />
            <UIcon name="i-lucide-folder" class="size-5 text-primary shrink-0" />
            <span class="flex-1 min-w-32"><span class="block font-medium text-highlighted break-words" :class="!line.right && 'line-through'">{{ line.name }}</span><span class="block text-sm text-muted">{{ why(line) }}</span></span>
            <span class="flex items-center gap-1.5"><template v-if="line.was !== line.right"><span class="text-muted">{{ word(line.was) }}</span><UIcon name="i-lucide-arrow-right" class="size-4" /></template><span class="font-medium" :class="line.right ? 'text-highlighted' : 'text-error'">{{ word(line.right) }}</span></span>
          </li>
          <li v-if="access && !found.length" class="p-5 text-muted">{{ t.pilot_opens_nothing }}</li>
          <li v-if="found.length > shown.length"><button id="all-folders" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="whole = true">{{ count(t, 'pilot_more_folders', found.length - shown.length) }}</button></li>
        </ul>
      </section>
    </div>
  </div>
</template>
