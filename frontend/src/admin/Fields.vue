<script setup>
// What has to be typed. A secret never comes back from the server: only that there is one.
defineProps({
  texts: { type: Object, required: true },
  fields: { type: Array, required: true },
  // Something typed here waits
  changed: Boolean,
  // Tells this form from another one of the page
  name: { type: String, default: '' },
  busy: Boolean
})
const draft = defineModel({ type: Object, required: true })
defineEmits(['save', 'cancel'])
const set = (id, value) => { draft.value = { ...draft.value, [id]: value } }
</script>

<template>
  <form class="space-y-4" autocomplete="off" @submit.prevent="changed && $emit('save')">
    <div v-if="fields.length" class="grid grid-cols-1 @2xl:grid-cols-2 gap-x-6 gap-y-4" :class="fields.some(({ help }) => help) ? 'items-start' : 'items-end'">
      <template v-for="field in fields" :key="field.id">
        <USwitch v-if="field.kind === 'switch'" :id="'field-' + field.id" :model-value="(draft[field.id] ?? field.value) === '1'" size="lg" :label="field.label" :description="field.help || undefined" :class="field.help ? 'self-start' : 'min-h-11 items-center'" :ui="{ label: 'cursor-pointer' }" @update:model-value="on => set(field.id, on ? '1' : '0')" />
        <UFormField v-else :label="field.label" :name="field.id" :help="field.help || undefined">
          <USelect v-if="field.kind === 'choice'" :id="'field-' + field.id" :model-value="draft[field.id] ?? field.value" value-key="id" label-key="name" :items="field.choices" size="xl" class="w-full" @update:model-value="value => set(field.id, value)" />
          <UInput v-else :id="'field-' + field.id" :model-value="draft[field.id] ?? field.value" :type="field.kind === 'secret' ? 'password' : 'text'" :inputmode="field.kind === 'number' ? 'numeric' : undefined" :placeholder="field.kept ? texts.pilot_field_kept : ''" :autocomplete="field.kind === 'secret' ? 'new-password' : 'off'" spellcheck="false" autocapitalize="off" size="xl" class="w-full" @update:model-value="value => set(field.id, String(value))" />
        </UFormField>
      </template>
    </div>
    <div v-if="changed" class="flex flex-wrap items-center gap-3">
      <UButton :id="'save-fields' + (name && '-' + name)" type="submit" size="xl" icon="i-lucide-check" :loading="busy">{{ texts.pilot_fields_save }}</UButton>
      <UButton :id="'cancel-fields' + (name && '-' + name)" size="xl" color="neutral" variant="ghost" :disabled="busy" @click="$emit('cancel')">{{ texts.pilot_draft_cancel }}</UButton>
    </div>
  </form>
</template>
