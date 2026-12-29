<script setup>
// Asks once more, before a change that nothing brings back. What it says comes from the server.
import { ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'

const props = defineProps({ texts: { type: Object, required: true } })
const t = props.texts
const lines = ref([])
const isOpen = ref(false)
let settle = null
const answer = value => {
  isOpen.value = false
  settle?.(value)
  settle = null
}
/** @param {Array<string>} questions Nothing is asked without one @returns {Promise<boolean>} */
const ask = questions => {
  if (questions.length === 0) return Promise.resolve(true)
  lines.value = questions
  isOpen.value = true
  return new Promise(resolve => { settle = resolve })
}
defineExpose({ ask })
</script>

<template>
  <UModal :open="isOpen" @update:open="open => { if (!open) answer(false) }">
    <template #title><DialogTitle icon="i-lucide-triangle-alert" tone="warning">{{ t.pilot_sure }}</DialogTitle></template>
    <template #body>
      <p v-for="line in lines" :key="line" class="mb-4 text-highlighted">{{ line }}</p>
      <div class="flex flex-wrap gap-3"><UButton id="sure-go" size="xl" color="warning" icon="i-lucide-check" @click="answer(true)">{{ t.pilot_sure_go }}</UButton><UButton id="sure-no" size="xl" color="neutral" variant="ghost" @click="answer(false)">{{ t.pilot_draft_cancel }}</UButton></div>
    </template>
  </UModal>
</template>
