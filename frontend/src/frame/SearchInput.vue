<script setup>
// Field of a search, with a cross that empties it. What it is given goes to the field itself.
import { useTemplateRef } from 'vue'

defineProps({
  // Name of the cross
  clearLabel: { type: String, required: true }
})
const term = defineModel({ type: String, default: '' })
const field = useTemplateRef('field')
const clear = () => {
  term.value = ''
  field.value?.inputRef?.focus()
}
</script>

<template>
  <UInput ref="field" v-model="term" icon="i-lucide-search" autocomplete="off">
    <template v-if="term" #trailing>
      <UButton data-clear icon="i-lucide-x" color="neutral" variant="ghost" class="size-9 -me-2 justify-center" :aria-label="clearLabel" :title="clearLabel" @click="clear" />
    </template>
  </UInput>
</template>
