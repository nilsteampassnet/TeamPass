<script setup>
// Buttons of a custom field of the opened item: show a masked value, copy it
import CopyButton from '../shared/CopyButton.vue'

const props = defineProps({
  texts: { type: Object, required: true },
  field: { type: Object, required: true },
  copy: { type: Function, required: true }
})
const shown = defineModel('shown', { type: Boolean })
const label = text => text.replace('#what#', () => props.field.title)
</script>

<template>
  <template v-if="!field.unreadable">
    <UButton
      v-if="field.masked" :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-11 justify-center"
      :aria-label="label(shown ? texts.vault_hide : texts.vault_show)" @click="shown = !shown"
    />
    <CopyButton :copy="() => copy(field.value, field.title, field.masked)" :label="label(texts.vault_copy)" />
  </template>
</template>
