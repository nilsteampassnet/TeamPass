<script setup>
import { ref } from 'vue'

const props = defineProps({
  // Copies, and tells whether it worked
  copy: { type: Function, required: true },
  label: { type: String, required: true },
  icon: { type: String, default: 'i-lucide-copy' }
})
const done = ref(false)
const busy = ref(false)

const run = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  done.value = await props.copy() === true
  busy.value = false
  setTimeout(() => { done.value = false }, 1500)
}
</script>

<template>
  <UButton
    :icon="done ? 'i-lucide-check' : icon"
    :color="done ? 'success' : 'neutral'"
    variant="ghost"
    size="lg"
    class="min-w-11 min-h-11 justify-center"
    :aria-label="label"
    :title="label"
    @click.stop="run"
  />
</template>
