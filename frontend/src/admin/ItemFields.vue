<script setup>
// The fields added to the items, by group. On the right, the form as it is filled in.
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Box from './Box.vue'
import Chips from './Chips.vue'
import Rules from './Rules.vue'
import TurnedOff from './TurnedOff.vue'
import { fill } from './flow.js'
import { count, plain } from './pages.js'
import { branchOf, groupChange, groupDraft, isPattern, isSameField, moved, newField } from './shape.js'
import SearchInput from '../frame/SearchInput.vue'
import Knob from './Knob.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'fields'
const KINDS = { text: 'i-lucide-text-cursor-input', textarea: 'i-lucide-text' }

const data = computed(() => state.pages[VIEW])
const isOn = computed(() => data.value.rules.find(({ id }) => id === 'extra').on)
const busy = computed(() => state.busy !== '')
const nameOf = (list, id) => list.find(one => one.id === id)?.name ?? '#' + id

// ---- the group looked at
const chosen = ref('')
const group = computed(() => data.value.groups.find(({ id }) => String(id) === chosen.value) ?? data.value.groups[0])
const chips = computed(() => data.value.groups.map(({ id, name, fields }) => ({ id: String(id), name, count: fields.length })))
const chip = computed({ get: () => String(group.value?.id ?? ''), set: id => { chosen.value = id } })
const places = computed(() => {
  const { folders } = group.value
  if (!folders.length) return t.pilot_field_nowhere
  const names = folders.slice(0, 3).map(id => nameOf(data.value.folders, id)).join(', ')
  return fill(t.pilot_field_asked_in, { folders: folders.length > 3 ? `${names} ${fill(t.pilot_and_others, { n: folders.length - 3 })}` : names })
})

// ---- a field, changed in a sentence then saved
const open = ref(null)
const draft = ref(null)
const field = computed(() => open.value === 0 ? newField() : group.value?.fields.find(({ id }) => id === open.value))
const edit = one => {
  open.value = one && one.id !== open.value ? one.id : null
  draft.value = open.value === null ? null : { ...one, roles: [...one.roles] }
}
watch(() => group.value?.id, () => edit(null))
const isChanged = computed(() => draft.value !== null && field.value !== undefined && !isSameField(field.value, draft.value))
const isBroken = computed(() => draft.value !== null && !isPattern(draft.value.pattern))
const save = async () => {
  if (!isChanged.value || isBroken.value || draft.value.name.trim() === '') return
  const { name } = draft.value
  const answer = await flow.shape({ do: 'field', group: group.value.id, ...draft.value })
  if (!answer) return
  props.done(fill(t.pilot_field_saved, { name }), null)
  edit(null)
}
const seen = one => one.nobody ? t.pilot_seen_by_none : one.roles.map(id => nameOf(data.value.roles, id)).join(', ') || t.pilot_all_roles
const turnRole = (id, on) => { draft.value.roles = on ? [...draft.value.roles, id] : draft.value.roles.filter(one => one !== id); draft.value.nobody = false }
const about = one => [one.must && t.pilot_field_must, one.hidden && t.pilot_field_hidden, (one.nobody || one.roles.length) && seen(one)].filter(Boolean).join(', ')

// ---- their order
const held = ref(null)
const order = ref(null)
const fields = computed(() => {
  const list = group.value?.fields ?? []
  return order.value ? order.value.map(id => list.find(one => one.id === id)).filter(Boolean) : list
})
const ids = () => fields.value.map(({ id }) => id)
const keep = async () => {
  if (order.value && order.value.join() !== group.value.fields.map(({ id }) => id).join()) await flow.shape({ do: 'order', id: group.value.id, ids: order.value })
  order.value = null
  held.value = null
}
const step = (id, by) => { order.value = moved(ids(), id, ids().indexOf(id) + by); return keep() }
const over = (event, id) => {
  if (held.value === null) return
  event.preventDefault()
  if (held.value !== id) order.value = moved(ids(), held.value, ids().indexOf(id))
}

// ---- a group
const sheet = ref(null)
const isSheet = computed({ get: () => sheet.value !== null, set: on => { if (!on) sheet.value = null } })
const term = ref('')
const choices = computed(() => {
  const names = new Map()
  for (const { name } of data.value.folders) names.set(name, (names.get(name) ?? 0) + 1)
  return data.value.folders.map(({ id, name, depth }) => ({
    id, depth, label: names.get(name) > 1 ? `${name} (#${id})` : name
  }))
})
const folders = computed(() => choices.value.filter(({ label }) => plain(label).includes(plain(term.value.trim()))))
const openSheet = one => { term.value = ''; sheet.value = groupDraft(one) }
// A folder brings the ones below it, each of which can then be taken out
const turnFolder = (id, on) => {
  const { folders } = sheet.value
  for (const child of branchOf(data.value.folders, id)) {
    if (on) folders.add(child)
    else folders.delete(child)
  }
}
const turnRule = (id, on) => {
  const { inheritFolders } = sheet.value
  if (on) inheritFolders.add(id)
  else inheritFolders.delete(id)
}
const saveGroup = async () => {
  const { id, name } = sheet.value
  if (name.trim() === '') return
  const answer = await flow.shape(groupChange(sheet.value))
  if (!answer) return
  props.done(fill(t.pilot_field_saved, { name }), null)
  if (id === 0) chosen.value = String(answer.view.groups.at(-1).id)
  sheet.value = null
}

// ---- what is removed takes along what the items hold
const gone = ref(null)
const isGone = computed({ get: () => gone.value !== null, set: on => { if (!on) gone.value = null } })
const loses = computed(() => gone.value === null ? 0 : gone.value.fields ? Math.max(0, ...gone.value.fields.map(({ items }) => items)) : gone.value.items)
const drop = async () => {
  const { id, name } = gone.value
  if (!await flow.shape({ do: 'drop', id })) return
  gone.value = null
  sheet.value = null
  edit(null)
  props.done(fill(t.pilot_field_dropped, { name }), null)
}

const add = () => group.value ? edit(newField()) : openSheet(null)
const openField = async ({ group: set, field: id }) => {
  chosen.value = String(set)
  // Another group closes the field that was open
  await nextTick()
  const one = group.value?.fields.find(field => field.id === id)
  if (one && open.value !== id) edit(one)
  await nextTick()
  document.getElementById('item-field-' + id)?.scrollIntoView({ block: 'center' })
}
const wish = () => {
  const asked = state.wish
  state.wish = null
  if (asked?.add) add()
  if (asked?.field) openField(asked)
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <TurnedOff v-if="!isOn" :texts="t" :text="t.pilot_fields_off" icon="i-lucide-text-cursor-input" :busy="state.busy === 'pilot_sentences'" @on="flow.turnOn(VIEW, 'extra')" />
    <div class="flex flex-wrap items-center gap-3">
      <Chips v-if="chips.length" v-model="chip" :items="chips" :label="t.pilot_field_sets" prefix="group" class="flex-1" />
      <p v-else class="flex-1 text-lg text-highlighted">{{ t.pilot_field_no_group }}</p>
      <UButton id="new-group" size="xl" color="neutral" variant="outline" icon="i-lucide-plus" @click="openSheet(null)">{{ t.pilot_field_group_add }}</UButton>
    </div>
    <div v-if="group" class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] gap-5 items-start">
      <Box :title="group.name" :note="places">
        <template #tools><UButton id="edit-group" size="lg" color="neutral" variant="outline" icon="i-lucide-folder" @click="openSheet(group)">{{ t.pilot_field_group_edit }}</UButton></template>
        <ul id="fields" class="space-y-2">
          <li v-for="(one, index) in open === 0 ? [...fields, field] : fields" :key="one.id" class="rounded-xl border-2" :class="[open === one.id ? 'border-primary' : 'border-default', held === one.id && 'opacity-50']" :draggable="open === null" @dragstart="held = one.id" @dragend="keep" @dragover="event => over(event, one.id)">
            <div v-if="one.id" class="flex items-center gap-1 pe-1">
              <UIcon name="i-lucide-grip-vertical" class="size-5 ms-2 text-muted shrink-0" :class="open === null && 'cursor-grab'" />
              <button :id="'item-field-' + one.id" type="button" class="flex-1 min-w-0 min-h-13 px-2 flex items-center gap-3 text-start cursor-pointer" :aria-expanded="open === one.id" @click="edit(one)">
                <UIcon :name="KINDS[one.kind]" class="size-5 text-primary shrink-0" />
                <span class="min-w-0"><b class="block text-highlighted break-words">{{ one.name }}</b><span v-if="about(one)" class="block text-sm text-muted break-words">{{ about(one) }}</span></span>
              </button>
              <UButton :id="'up-' + one.id" :aria-label="fill(t.pilot_field_up, { name: one.name })" icon="i-lucide-chevron-up" size="lg" color="neutral" variant="ghost" :disabled="index === 0 || busy || open !== null" @click="step(one.id, -1)" />
              <UButton :id="'down-' + one.id" :aria-label="fill(t.pilot_field_down, { name: one.name })" icon="i-lucide-chevron-down" size="lg" color="neutral" variant="ghost" :disabled="index === fields.length - 1 || busy || open !== null" @click="step(one.id, 1)" />
            </div>
            <form v-if="open === one.id && draft" class="p-4 space-y-4" :class="one.id && 'pt-1'" autocomplete="off" @submit.prevent="save">
              <UFormField :label="t.pilot_field_name"><UInput id="field-name" v-model="draft.name" size="xl" class="w-full" maxlength="200" :autofocus="open === 0" /></UFormField>
              <p id="field-sentence" class="text-lg leading-10 text-highlighted">{{ t.pilot_field_it_is }}
                <Knob id="field-kind" v-model="draft.kind" :texts="t" :label="t.pilot_field_kind" :choices="Object.keys(KINDS).map(id => ({ id, name: t['pilot_field_kind_' + id] }))" />,
                <Knob id="field-must" v-model="draft.must" :texts="t" :label="t.pilot_field_must" :choices="[{ id: false, name: t.pilot_field_free }, { id: true, name: t.pilot_field_must }]" />,
                <Knob id="field-hidden" v-model="draft.hidden" :texts="t" :label="t.pilot_field_hidden" :choices="[{ id: false, name: t.pilot_field_shown }, { id: true, name: t.pilot_field_hidden }]" />{{ t.pilot_field_open_to }}
                <UPopover>
                  <button id="field-roles" type="button" class="knob text-start leading-6">{{ seen(draft) }}</button>
                  <template #content>
                    <ul id="field-roles-list" class="p-3 w-80 max-h-80 overflow-y-auto">
                      <li><UCheckbox id="field-role-all" :model-value="draft.roles.length === 0 && !draft.nobody" size="xl" class="py-2" :label="t.pilot_every_role" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="() => { draft.roles = []; draft.nobody = false }" /></li>
                      <li v-for="role in data.roles" :key="role.id"><UCheckbox :id="'field-role-' + role.id" :model-value="draft.roles.includes(role.id)" size="xl" class="py-2" :label="role.name" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => turnRole(role.id, on === true)" /></li>
                    </ul>
                  </template>
                </UPopover>.
              </p>
              <UFormField :label="t.pilot_field_pattern" :help="t.pilot_field_pattern_help" :error="isBroken ? t.pilot_field_pattern_wrong : undefined"><UInput id="field-pattern" v-model="draft.pattern" size="lg" class="w-full font-mono" maxlength="200" placeholder="^[A-Z]{2}-\d+$" spellcheck="false" autocapitalize="off" /></UFormField>
              <USwitch v-if="open === 0" id="field-sealed" v-model="draft.sealed" size="lg" :label="t.pilot_field_sealed" :description="t.pilot_field_sealed_help" :ui="{ label: 'cursor-pointer' }" />
              <p v-else class="flex items-center gap-2 text-sm text-muted"><UIcon :name="one.sealed ? 'i-lucide-lock' : 'i-lucide-search'" class="size-4" />{{ one.sealed ? t.pilot_field_is_sealed : t.pilot_field_is_clear }}</p>
              <div class="flex flex-wrap gap-3">
                <UButton id="save-field" type="submit" size="xl" icon="i-lucide-check" :disabled="!isChanged || isBroken || draft.name.trim() === ''" :loading="state.busy === 'pilot_shape'">{{ one.id ? t.pilot_save : t.pilot_create }}</UButton>
                <UButton id="cancel-field" size="xl" color="neutral" variant="ghost" @click="edit(null)">{{ t.pilot_draft_cancel }}</UButton>
                <span class="flex-1" />
                <UButton v-if="one.id" id="drop-field" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" @click="gone = one">{{ t.pilot_field_drop }}</UButton>
              </div>
            </form>
          </li>
        </ul>
        <UButton v-if="open !== 0" id="new-field" size="xl" color="neutral" variant="outline" icon="i-lucide-plus" class="mt-3" @click="edit(newField())">{{ t.pilot_field_add }}</UButton>
      </Box>
      <section class="rounded-2xl bg-elevated p-4 @xl:p-6 @4xl:sticky @4xl:top-0" :aria-label="t.pilot_field_preview">
        <p class="mb-3 flex items-center gap-2 text-muted"><UIcon name="i-lucide-eye" class="size-5" />{{ t.pilot_field_preview }}</p>
        <div id="fields-preview" class="rounded-xl bg-default p-5 shadow-md space-y-4" inert>
          <h3 class="text-lg font-bold text-highlighted break-words">{{ group.name }}</h3>
          <UFormField v-for="one in (open === 0 ? [...fields, field] : fields).map(entry => open === entry.id && draft ? draft : entry)" :key="one.id" :label="one.name || '…'" :required="one.must" :hint="one.roles.length || one.nobody ? seen(one) : ''" :ui="{ hint: 'truncate max-w-40' }">
            <UTextarea v-if="one.kind === 'textarea'" :rows="3" size="lg" class="w-full" /><UInput v-else :type="one.hidden ? 'password' : 'text'" :model-value="one.hidden ? '12345678' : ''" autocomplete="off" size="lg" class="w-full" />
          </UFormField>
          <p v-if="!fields.length && open !== 0" class="text-muted">{{ t.pilot_field_none }}</p>
        </div>
      </section>
    </div>
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />

    <USlideover v-model:open="isSheet" :description="t.pilot_field_group_help" :ui="{ content: 'max-w-lg' }">
      <template #title><DialogTitle icon="i-lucide-text-cursor-input">{{ sheet?.id ? t.pilot_field_group_edit : t.pilot_field_group_add }}</DialogTitle></template>
      <template #body>
        <form v-if="sheet" class="space-y-5" autocomplete="off" @submit.prevent="saveGroup">
          <UFormField :label="t.pilot_name"><UInput id="group-name" v-model="sheet.name" size="xl" class="w-full" maxlength="200" autofocus /></UFormField>
          <fieldset>
            <legend class="font-medium text-highlighted">{{ t.pilot_field_folders }}</legend>
            <SearchInput v-if="data.folders.length > 8" id="group-find" v-model="term" size="lg" class="mt-2 w-full" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
            <p id="group-rule-help" class="mt-2 text-sm text-muted">{{ t.pilot_field_rule_help }}</p>
            <div class="mt-3 flex justify-end text-sm font-medium text-highlighted">{{ t.fields_inherit_subfolders }}</div>
            <ul id="group-folders" class="mt-1 max-h-[45dvh] overflow-y-auto border-t border-b border-default" aria-describedby="group-rule-help group-rule-note">
              <li v-for="folder in folders" :key="folder.id" class="flex items-center gap-3 py-2 px-1" :style="{ paddingInlineStart: term ? 0 : Math.min(folder.depth, 4) * 1.25 + 'rem' }">
                <UCheckbox :id="'group-folder-' + folder.id" :model-value="sheet.folders.has(folder.id)" size="xl" class="flex-1 min-w-0"
                  :label="folder.label" :ui="{ wrapper: 'min-w-0', label: 'cursor-pointer wrap-anywhere', base: 'cursor-pointer' }"
                  @update:model-value="on => turnFolder(folder.id, on === true)" />
                <USwitch :id="'group-inherit-' + folder.id" size="lg" :disabled="!sheet.folders.has(folder.id)"
                  :model-value="sheet.folders.has(folder.id) && sheet.inheritFolders.has(folder.id)"
                  :aria-label="fill(t.pilot_field_rule_for, { name: folder.label })" @update:model-value="on => turnRule(folder.id, on)" />
              </li>
            </ul>
            <p id="group-rule-note" class="mt-2 text-sm text-muted">{{ t.fields_stop_inheritance }}</p>
          </fieldset>
          <div class="flex flex-wrap gap-3">
            <UButton id="save-group" type="submit" size="xl" icon="i-lucide-check" :disabled="sheet.name.trim() === ''" :loading="state.busy === 'pilot_shape'">{{ sheet.id ? t.pilot_save : t.pilot_create }}</UButton>
            <UButton v-if="sheet.id" id="drop-group" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" @click="gone = group">{{ t.pilot_field_drop }}</UButton>
          </div>
        </form>
      </template>
    </USlideover>

    <UModal v-model:open="isGone" :description="t.pilot_final">
      <template #title><DialogTitle icon="i-lucide-trash-2">{{ gone ? fill(t.pilot_field_drop_of, { name: gone.name }) : '' }}</DialogTitle></template>
      <template #body>
        <p class="text-lg text-highlighted">{{ loses ? count(t, 'pilot_field_loses', loses) : t.pilot_field_loses_none }}</p>
        <div class="mt-5 flex gap-3"><UButton id="drop-go" size="xl" color="error" icon="i-lucide-trash-2" :loading="state.busy === 'pilot_shape'" @click="drop">{{ t.pilot_field_drop }}</UButton><UButton id="drop-no" size="xl" color="neutral" variant="ghost" @click="gone = null">{{ t.pilot_field_keep }}</UButton></div>
      </template>
    </UModal>
  </div>
</template>
