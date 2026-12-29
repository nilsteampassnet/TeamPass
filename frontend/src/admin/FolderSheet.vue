<script setup>
// What is asked of the passwords of a folder, and where it stands. Also creates, copies and deletes one.
import { computed, reactive, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import ColorPicker from '../items/ColorPicker.vue'
import IconPicker from '../items/IconPicker.vue'
import { chosenIcon } from '../items/look.js'
import DropFolders from './DropFolders.vue'
import { fill } from './flow.js'
import { RIGHTS, inside } from './pages.js'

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
const HANDLER = 'sources/folders.queries.php'

const isOpen = ref(true)
const page = computed(() => state.pages.rights)
const { can, team, inherits } = page.value
const fixed = page.value.readOnly || entry?.locked === true
const levels = page.value.levels.map(({ id, name }) => ({ value: id, label: name }))
const rights = RIGHTS.filter(({ id }) => id !== '').map(({ id, key }) => ({ value: id, label: t['pilot_right_' + key] })).reverse()

/** Folders that can hold it. One that can only be read holds nothing more. */
const placesWithout = (without, root) => [
  ...(root ? [{ value: 0, label: t.pilot_at_the_root }] : []),
  ...page.value.folders.filter(({ id, locked }) => !locked && !without.has(id)).map(({ id, name, depth }) => ({ value: id, label: ' '.repeat(depth * 3) + name }))
]
const own = new Set(entry ? [entry.id, ...inside(page.value.folders, entry.id).map(({ id }) => id)] : [])
const places = computed(() => {
  const list = placesWithout(own, entry ? can.root || entry.place === 0 : can.newRoot)
  // The folder that holds it may be hidden from its reader, or only readable
  return entry && !list.some(({ value }) => value === entry.place) ? [{ value: entry.place, label: t.vault_folder_same_place }, ...list] : list
})
const form = reactive({ name: '', place: can.newRoot ? 0 : undefined, level: page.value.levels[0].id, renew: 0, safe: false, weakNew: false, weakEdit: false, color: '', ...entry, icon: chosenIcon(entry?.icon ?? ''), right: 'W' })
// A subfolder starts with what is asked in the folder that holds it
const follow = id => {
  const parent = page.value.folders.find(folder => folder.id === id)
  if (!parent) return
  if (entry) form.level = Math.max(form.level, parent.level)
  else Object.assign(form, { level: parent.level, renew: parent.renew, weakNew: parent.weakNew, weakEdit: parent.weakEdit })
}
const isReady = computed(() => form.name.trim() !== '' && form.place !== undefined)
const save = async () => {
  if (!isReady.value) return
  const name = form.name.trim()
  // Left out, the icons would go back to the default ones
  const kept = entry && form.icon === chosenIcon(entry.icon)
  const answer = await flow.askFormer(entry ? 'update_folder' : 'add_folder', {
    ...(entry ? { id: entry.id } : { accessRight: form.right }), title: name, parentId: form.place, complexity: form.level, renewalPeriod: Math.max(0, Number(form.renew) || 0),
    addRestriction: form.weakNew ? 1 : 0, editRestriction: form.weakEdit ? 1 : 0, color: form.color,
    // Only an administrator protects a folder: asked by somebody else, the whole change is refused
    ...(team ? {} : { deletionProtection: form.safe ? 1 : 0 }),
    icon: kept ? entry.icon : form.icon, iconSelected: kept ? entry.iconSelected : form.icon
  }, {}, HANDLER)
  if (!answer) return
  props.done(fill(entry ? t.pilot_saved : t.pilot_folder_created, { name }), null, entry || team ? '' : t.pilot_paint_next)
  isOpen.value = false
}

// ---- copy and deletion
const doing = ref('')
const copy = reactive({ name: entry ? t.vault_copy_name.replace('#name#', () => entry.name) : '', place: undefined, subfolders: true, items: true })
const copyPlaces = computed(() => placesWithout(new Set(), can.root))
if (entry) copy.place = copyPlaces.value.some(({ value }) => value === entry.place) ? entry.place : undefined
const makeCopy = async () => {
  const name = copy.name.trim()
  if (name === '' || copy.place === undefined) return
  const answer = await flow.askFormer('copy_folder', {
    source_folder_id: entry.id, target_folder_id: copy.place, folder_label: name, copy_subdirectories: copy.subfolders ? 1 : 0, copy_items: copy.items ? 1 : 0
  }, {}, HANDLER)
  if (!answer) return
  const missing = Object.values(answer.errorItems ?? {})
  props.done(fill(t.pilot_folder_copied, { name }), null, missing.length ? `${t.vault_folder_copy_missing} : ${missing.join(', ')}` : '')
  isOpen.value = false
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_folder_help" :ui="{ content: 'max-w-lg' }" @after:leave="emit('close')">
    <template #title><DialogTitle icon="i-lucide-folder">{{ entry?.name ?? t.pilot_add_folder }}</DialogTitle></template>
    <template #body>
      <p v-if="entry?.locked && !page.readOnly" class="mb-5 rounded-xl bg-warning/12 px-4 py-3 text-highlighted">{{ t.pilot_folder_locked }}</p>
      <form id="folder-sheet" @submit.prevent="save">
        <fieldset class="space-y-5" :disabled="fixed">
          <UFormField :label="t.pilot_name">
            <div class="flex gap-2">
              <UInput id="sheet-name" v-model="form.name" size="xl" class="flex-1" autocomplete="off" :autofocus="!entry" :disabled="fixed" />
              <template v-if="!fixed">
                <IconPicker id="sheet-icon" v-model="form.icon" :texts="t" :list="flow.icons" :color="form.color" fallback="i-lucide-folder" />
                <ColorPicker id="sheet-color" v-model="form.color" :texts="t" :names="config.frame.texts" />
              </template>
            </div>
          </UFormField>
          <UFormField :label="t.pilot_inside"><USelectMenu id="sheet-parent" v-model="form.place" value-key="value" :items="places" size="xl" class="w-full" :placeholder="t.pilot_folder_choose" :search-input="{ placeholder: t.pilot_find_folder }" :disabled="fixed" @update:model-value="follow" /></UFormField>
          <UFormField :label="t.pilot_folder_level"><USelect id="sheet-level" v-model="form.level" :items="levels" size="xl" class="w-full" :disabled="fixed" /></UFormField>
          <USwitch id="sheet-weak-new" v-model="form.weakNew" size="lg" :label="t.pilot_folder_weak_new" :disabled="fixed" />
          <USwitch id="sheet-weak-edit" v-model="form.weakEdit" size="lg" :label="t.pilot_folder_weak_edit" :disabled="fixed" />
          <UFormField :label="t.pilot_folder_renew" :help="t.pilot_folder_renew_help"><UInput id="sheet-renew" v-model="form.renew" type="number" min="0" max="36500" size="xl" class="w-40" :disabled="fixed" /></UFormField>
          <USwitch v-if="!team" id="sheet-safe" v-model="form.safe" size="lg" :label="t.pilot_folder_safe" />
          <p v-else-if="entry?.safe" id="sheet-protected" class="flex items-center gap-2"><UIcon name="i-lucide-shield-check" class="size-5 shrink-0 text-primary" />{{ t.pilot_folder_protected }}</p>
          <template v-if="!entry">
            <p v-if="inherits && form.place" id="sheet-inherits" class="text-sm">{{ t.pilot_folder_inherits }}</p>
            <UFormField v-else-if="team" :label="t.pilot_folder_right"><USelect id="sheet-right" v-model="form.right" :items="rights" size="xl" class="w-full" /></UFormField>
          </template>
          <div v-if="!fixed" class="flex flex-wrap items-center gap-3">
            <UButton id="sheet-save" type="submit" size="xl" icon="i-lucide-check" :disabled="!isReady" :loading="state.busy !== '' && doing === ''">{{ entry ? t.pilot_save : t.pilot_create }}</UButton>
            <template v-if="entry && doing === ''">
              <UButton id="sheet-copy" size="xl" color="neutral" variant="ghost" icon="i-lucide-copy" @click="doing = 'copy'">{{ t.vault_folder_copy }}</UButton>
              <UButton v-if="!entry.safe" id="sheet-drop" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" @click="doing = 'drop'">{{ t.vault_folder_delete }}</UButton>
            </template>
          </div>
        </fieldset>
      </form>
      <form v-if="doing === 'copy'" id="folder-copy" class="mt-6 space-y-4 rounded-xl border border-default p-4" @submit.prevent="makeCopy">
        <h3 class="font-semibold text-highlighted">{{ t.vault_folder_copy }}</h3>
        <UFormField :label="t.pilot_folder_copy_name"><UInput id="copy-name" v-model="copy.name" size="lg" class="w-full" autocomplete="off" /></UFormField>
        <UFormField :label="t.pilot_inside"><USelectMenu id="copy-parent" v-model="copy.place" value-key="value" :items="copyPlaces" size="lg" class="w-full" :placeholder="t.pilot_folder_choose" :search-input="{ placeholder: t.pilot_find_folder }" /></UFormField>
        <USwitch id="copy-subfolders" v-model="copy.subfolders" :label="t.vault_folder_with_subfolders" />
        <USwitch id="copy-items" v-model="copy.items" :label="t.vault_folder_with_items" :description="copy.items ? t.vault_folder_copy_help : ''" />
        <div class="flex flex-wrap gap-3">
          <UButton id="copy-sure" type="submit" size="lg" icon="i-lucide-copy" :disabled="!copy.name.trim() || copy.place === undefined" :loading="state.busy !== ''">{{ t.pilot_folder_copy_do }}</UButton>
          <UButton id="copy-cancel" size="lg" color="neutral" variant="ghost" @click="doing = ''">{{ t.pilot_draft_cancel }}</UButton>
        </div>
      </form>
      <DropFolders v-if="doing === 'drop'" class="mt-6" :config="config" :state="state" :flow="flow" :done="done" :picked="[entry.id]" @keep="doing = ''" @gone="isOpen = false" />
    </template>
  </USlideover>
</template>
