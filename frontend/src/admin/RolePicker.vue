<script setup>
// Roles of one or several people. Somebody can hold as many as needed: each one is ticked by itself.
import { computed, ref, watch } from 'vue'
import { count, heldBy, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  texts: { type: Object, required: true },
  roles: { type: Array, required: true },
  people: { type: Array, required: true },
  busy: Boolean
})
const emit = defineEmits(['apply'])
const t = props.texts

// Role => held by everybody, or by nobody. A role not listed stays as it is.
const wanted = ref({})
watch(() => props.people.map(({ id, given }) => id + ':' + given).join(), () => { wanted.value = {} })
const term = ref('')
const lines = computed(() => props.roles.filter(({ name }) => plain(name).includes(plain(term.value))).map(role => {
  const held = heldBy(props.people, role.id)
  const want = wanted.value[role.id]
  return { ...role, held, changed: want !== undefined, value: want ?? (held === 'some' ? 'indeterminate' : held === 'all') }
}))
const turn = ({ id, held }, on) => {
  const { [id]: _, ...others } = wanted.value
  wanted.value = (held === 'all' && on) || (held === 'none' && !on) ? others : { ...others, [id]: on }
}
const changes = computed(() => Object.keys(wanted.value).length)
const pick = on => Object.entries(wanted.value).filter(([, value]) => value === on).map(([id]) => Number(id))
const apply = () => emit('apply', { add: pick(true), remove: pick(false) })
</script>

<template>
  <div class="space-y-3">
    <SearchInput v-if="roles.length > 8" id="find-role" v-model="term" size="lg" class="w-full" :placeholder="t.pilot_find_role" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_role" />
    <ul class="max-h-72 overflow-y-auto -mx-2">
      <li v-for="role in lines" :key="role.id" class="rounded-lg px-2" :class="role.changed && 'bg-(--tint)'">
        <UCheckbox :id="'role-pick-' + role.id" :model-value="role.value" size="xl" class="py-2" :label="role.name" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => turn(role, on === true)" />
      </li>
    </ul>
    <p v-if="!roles.length" class="text-muted">{{ t.pilot_no_role_yet }}</p>
    <UButton v-if="changes" id="apply-roles" size="xl" icon="i-lucide-check" :loading="busy" @click="apply">{{ count(t, 'pilot_roles_apply', changes) }}</UButton>
  </div>
</template>
