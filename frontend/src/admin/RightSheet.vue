<script setup>
// What is asked of the passwords of a folder, or of the people who hold a role. Also creates both.
import { computed, reactive, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // 'folder' or 'role'
  kind: { type: String, required: true },
  // null to create one
  entry: { type: Object, default: null }
})
const emit = defineEmits(['close'])
const { state, flow, entry } = props
const t = props.config.texts
const isFolder = props.kind === 'folder'

const isOpen = ref(true)
const page = computed(() => state.pages.rights)
const form = reactive({ name: '', parent: 0, level: page.value.levels[0].id, renew: 0, safe: false, root: false, editAll: false, ...entry })
const levels = page.value.levels.map(({ id, name }) => ({ value: id, label: name }))
const parents = computed(() => [{ value: 0, label: t.pilot_at_the_root }, ...page.value.folders.map(({ id, name, depth }) => ({ value: id, label: ' '.repeat(depth * 3) + name }))])
// A subfolder starts with what is asked in the folder that holds it
const follow = id => {
  const parent = page.value.folders.find(folder => folder.id === id)
  if (parent) Object.assign(form, { level: parent.level, renew: parent.renew })
}
const save = async () => {
  const name = form.name.trim()
  const answer = isFolder
    ? await flow.askFormer(entry ? 'update_folder' : 'add_folder', {
        ...(entry ? { id: entry.id } : {}), title: name, parentId: form.parent, complexity: form.level, renewalPeriod: Math.max(0, Number(form.renew) || 0),
        deletionProtection: form.safe ? 1 : 0, icon: entry?.icon ?? '', iconSelected: entry?.iconSelected ?? ''
      }, {}, 'sources/folders.queries.php')
    : await flow.askFormer('change_role_definition', {
        folderId: entry?.id ?? 0, label: name, complexity: form.level, allowEdit: form.editAll ? 1 : 0, canCreateRootFolder: form.root ? 1 : 0, action: entry ? 'edit_folder' : 'add_folder'
      }, {}, 'sources/roles.queries.php')
  if (!answer) return
  props.done(fill(entry ? t.pilot_saved : isFolder ? t.pilot_folder_created : t.pilot_role_created, { name }), null, entry ? '' : t.pilot_paint_next)
  isOpen.value = false
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="isFolder ? t.pilot_folder_help : t.pilot_role_help" :ui="{ content: 'max-w-lg' }" @after:leave="emit('close')">
    <template #title><DialogTitle :icon="isFolder ? 'i-lucide-folder' : 'i-lucide-id-card'">{{ entry?.name ?? (isFolder ? t.pilot_add_folder : t.pilot_add_role) }}</DialogTitle></template>
    <template #body>
      <form id="right-sheet" class="space-y-5" @submit.prevent="save">
        <UFormField :label="t.pilot_name"><UInput id="sheet-name" v-model="form.name" size="xl" class="w-full" autocomplete="off" :autofocus="!entry" /></UFormField>
        <UFormField v-if="isFolder && !entry" :label="t.pilot_inside"><USelectMenu id="sheet-parent" v-model="form.parent" value-key="value" :items="parents" size="xl" class="w-full" :search-input="{ placeholder: t.pilot_find_folder }" @update:model-value="follow" /></UFormField>
        <UFormField :label="isFolder ? t.pilot_folder_level : t.pilot_role_level"><USelect id="sheet-level" v-model="form.level" :items="levels" size="xl" class="w-full" /></UFormField>
        <template v-if="isFolder">
          <UFormField :label="t.pilot_folder_renew" :help="t.pilot_folder_renew_help"><UInput id="sheet-renew" v-model="form.renew" type="number" min="0" max="36500" size="xl" class="w-40" /></UFormField>
          <USwitch id="sheet-safe" v-model="form.safe" size="lg" :label="t.pilot_folder_safe" />
        </template>
        <template v-else>
          <USwitch id="sheet-root" v-model="form.root" size="lg" :label="t.pilot_role_root" />
          <USwitch id="sheet-all" v-model="form.editAll" size="lg" :label="t.pilot_role_all" />
        </template>
        <UButton id="sheet-save" type="submit" size="xl" icon="i-lucide-check" :disabled="!form.name.trim()" :loading="state.busy !== ''">{{ entry ? t.pilot_save : t.pilot_create }}</UButton>
      </form>
    </template>
  </USlideover>
</template>
