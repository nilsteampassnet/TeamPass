<script setup>
// What is asked of the people who hold a role. Also creates one, from another if wanted, and deletes it.
import { computed, reactive, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'
import { count, isWithin } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // null to create one
  entry: { type: Object, default: null }
})
const emit = defineEmits(['close'])
const { state, flow, entry } = props
const t = props.config.texts
const HANDLER = 'sources/roles.queries.php'

const isOpen = ref(true)
const page = computed(() => state.pages.rights)
const { readOnly, team } = page.value
const form = reactive({ name: '', level: page.value.levels[0].id, root: false, editAll: false, fix: true, ...entry, from: 0 })
const levels = page.value.levels.map(({ id, name }) => ({ value: id, label: name }))
const models = computed(() => [{ value: 0, label: t.pilot_role_from_none }, ...page.value.roles.map(({ id, name }) => ({ value: id, label: name }))])
const dropping = ref(false)

const save = async () => {
  const name = form.name.trim()
  // What the other role opens now, without what is painted and not applied
  const known = new Map(page.value.folders.map(folder => [folder.id, folder]))
  const model = Object.entries(page.value.rights).filter(([key]) => !entry && Number(key.split(':')[0]) === form.from)
  // Nobody gives more than their own right
  const given = model.filter(([key, type]) => {
    const folder = known.get(Number(key.split(':')[1]))
    return !folder.locked && isWithin(type, folder.own)
  })
  const answer = await flow.askFormer('change_role_definition', {
    folderId: entry?.id ?? 0, label: name, complexity: form.level, allowEdit: form.editAll ? 1 : 0, action: entry ? 'edit_folder' : 'add_role',
    // Kept to the administrators by the server too
    ...(team ? {} : { canCreateRootFolder: form.root ? 1 : 0, allowSecurityPostureFix: form.fix ? 1 : 0 })
  }, {}, HANDLER)
  if (!answer) return
  const copied = given.length && await flow.giveRights(given.map(([key, to]) => ({ role: Number(answer.new_role_id), folder: Number(key.split(':')[1]), from: '', to })))
  const story = () => {
    if (!model.length) return t.pilot_paint_next
    if (!copied) return t.pilot_role_copied_none
    return given.length < model.length ? t.pilot_role_copied_part : fill(t.pilot_role_copied, { role: page.value.roles.find(({ id }) => id === form.from)?.name })
  }
  props.done(fill(entry ? t.pilot_saved : t.pilot_role_created, { name }), copied ? copied.batch : null, entry ? '' : story())
  isOpen.value = false
}
const drop = async () => {
  if (!await flow.askFormer('delete_role', { roleId: entry.id }, {}, HANDLER)) return
  props.done(fill(t.pilot_role_dropped, { name: entry.name }), null)
  isOpen.value = false
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_role_help" :ui="{ content: 'max-w-lg' }" @after:leave="emit('close')">
    <template #title><DialogTitle icon="i-lucide-id-card">{{ entry?.name ?? t.pilot_add_role }}</DialogTitle></template>
    <template #body>
      <p v-if="entry" class="mb-5">{{ entry.people ? count(t, 'pilot_role_held', entry.people) : t.pilot_role_held_none }}</p>
      <form id="role-sheet" @submit.prevent="save">
        <fieldset class="space-y-5" :disabled="readOnly">
          <UFormField :label="t.pilot_name"><UInput id="sheet-name" v-model="form.name" size="xl" class="w-full" autocomplete="off" :autofocus="!entry" :disabled="readOnly" /></UFormField>
          <UFormField :label="t.pilot_role_level"><USelect id="sheet-level" v-model="form.level" :items="levels" size="xl" class="w-full" :disabled="readOnly" /></UFormField>
          <UFormField v-if="!entry && page.roles.length" :label="t.pilot_role_from" :help="form.from ? t.pilot_role_from_help : ''"><USelectMenu id="sheet-from" v-model="form.from" value-key="value" :items="models" size="xl" class="w-full" :search-input="{ placeholder: t.pilot_find_role }" /></UFormField>
          <USwitch id="sheet-all" v-model="form.editAll" size="lg" :label="t.pilot_role_all" :disabled="readOnly" />
          <template v-if="!team">
            <USwitch id="sheet-root" v-model="form.root" size="lg" :label="t.pilot_role_root" />
            <USwitch id="sheet-fix" v-model="form.fix" size="lg" :label="t.role_allow_security_posture_fix" />
          </template>
          <div v-if="!readOnly" class="flex flex-wrap items-center gap-3">
            <UButton id="sheet-save" type="submit" size="xl" icon="i-lucide-check" :disabled="!form.name.trim()" :loading="state.busy !== '' && !dropping">{{ entry ? t.pilot_save : t.pilot_create }}</UButton>
            <UButton v-if="entry && !dropping" id="sheet-drop" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" @click="dropping = true">{{ t.pilot_role_drop }}</UButton>
          </div>
        </fieldset>
      </form>
      <div v-if="dropping" id="role-drop" class="mt-6 rounded-xl bg-error/10 p-4" role="alert">
        <p class="font-semibold text-highlighted">{{ fill(t.pilot_role_drop_sure, { name: entry.name }) }}</p>
        <p class="mt-1 mb-4">{{ entry.people ? count(t, 'pilot_role_drop_effect', entry.people) : t.pilot_role_held_none }} <template v-if="entry.manages">{{ count(t, 'pilot_role_drop_managed', entry.manages) }} </template>{{ t.pilot_role_drop_final }}</p>
        <div class="flex flex-wrap gap-3">
          <UButton id="role-drop-sure" size="lg" color="error" icon="i-lucide-trash-2" :loading="state.busy !== ''" @click="drop">{{ t.pilot_role_drop }}</UButton>
          <UButton id="role-drop-keep" size="lg" color="neutral" variant="ghost" @click="dropping = false">{{ t.pilot_role_drop_keep }}</UButton>
        </div>
      </div>
    </template>
  </USlideover>
</template>
