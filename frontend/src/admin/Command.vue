<script setup>
// Something to run on the server itself
import { ref, watch } from 'vue'

const props = defineProps({ texts: { type: Object, required: true }, id: { type: String, required: true }, text: { type: String, required: true } })
const copied = ref(false)
const failed = ref(false)
const copy = async () => {
  try {
    await navigator.clipboard.writeText(props.text)
    copied.value = true
  } catch {
    // Without HTTPS the browser refuses: the text stays there to be selected
    failed.value = true
  }
}
watch(() => props.text, () => { copied.value = false })
</script>

<template>
  <div class="rounded-xl bg-muted p-3">
    <pre class="text-sm whitespace-pre-wrap break-all text-highlighted max-h-72 overflow-y-auto">{{ text }}</pre>
    <UButton :id="id" class="mt-3" size="lg" :icon="copied ? 'i-lucide-check' : 'i-lucide-copy'" @click="copy">{{ copied ? texts.pilot_copied : texts.pilot_copy }}</UButton>
    <p v-if="failed && !copied" class="mt-2 text-sm">{{ texts.pilot_copy_refused }}</p>
  </div>
</template>
