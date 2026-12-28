<script setup>
// Something to run on the server itself
import { ref, watch } from 'vue'

const props = defineProps({ id: { type: String, required: true }, text: { type: String, required: true } })
const result = ref('')
const copy = async () => {
  try {
    await navigator.clipboard.writeText(props.text)
    result.value = 'copied'
  } catch {
    // Without HTTPS the browser refuses: the text stays there to be selected
    result.value = 'refused'
  }
}
watch(() => props.text, () => { result.value = '' })
</script>

<template>
  <div>
    <pre tabindex="0" class="rounded-lg bg-zinc-900 dark:bg-zinc-950 text-zinc-100 p-4 text-sm leading-relaxed overflow-auto max-h-80">{{ text }}</pre>
    <div class="mt-3 flex flex-wrap items-center gap-3">
      <slot />
      <UButton :id="id" size="xl" color="neutral" variant="outline" class="min-h-11" :icon="result === 'copied' ? 'i-lucide-check' : 'i-lucide-copy'" @click="copy">{{ result === 'copied' ? 'Copied' : 'Copy' }}</UButton>
    </div>
    <p v-if="result === 'refused'" role="status" class="mt-2 text-sm text-muted">The browser refused to copy. Select the text above.</p>
  </div>
</template>
