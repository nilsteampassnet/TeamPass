<script setup>
// Shortcuts of the pages, for the settings of the user. Applied at once, there is nothing to save.
import { ref } from 'vue'
import { USUAL_KEYS, keysOf, saveKeys } from './keys.js'
import { commandText, pagesKeys } from './pagesKeys.js'

const props = defineProps({ config: { type: Object, required: true } })
const w = props.config.frame.texts
const waiting = ref(false)
const refused = ref(false)

const use = keys => {
  pagesKeys.value = keys
  saveKeys(keys)
  waiting.value = refused.value = false
}
const start = () => {
  waiting.value = !waiting.value
  refused.value = false
}
const press = event => {
  if (!waiting.value || ['Alt', 'Shift', 'Control', 'Meta', 'AltGraph', 'Tab'].includes(event.key)) return
  event.preventDefault()
  event.stopPropagation()
  const keys = keysOf(event)
  if (event.key === 'Escape') {
    waiting.value = refused.value = false
  } else if (keys === '') {
    refused.value = true
  } else {
    use(keys)
  }
}
const fixed = [
  ...(props.config.frame.settings.palette ? [{ label: w.frame_keys_palette, keys: commandText('K') }] : []),
  { label: w.frame_keys_find, keys: commandText('F') }
]
const KEYS = 'px-2.5 py-1 rounded-md bg-elevated text-highlighted font-medium whitespace-nowrap'
</script>

<template>
  <UCard id="shortcuts">
    <template #header><h2 class="font-semibold text-highlighted">{{ w.frame_keys }}</h2></template>
    <dl class="divide-y divide-default -my-2">
      <div v-for="entry in fixed" :key="entry.keys" class="flex items-center justify-between gap-3 min-h-14 py-1.5">
        <dt>{{ entry.label }}</dt><dd :class="KEYS">{{ entry.keys }}</dd>
      </div>
      <div class="py-2.5">
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
          <dt>{{ w.frame_keys_pages }}</dt>
          <dd class="flex items-center gap-2">
            <UButton v-if="pagesKeys !== USUAL_KEYS" id="keys-usual" size="lg" class="min-h-11" color="neutral" variant="ghost" @click="use(USUAL_KEYS)">{{ w.frame_keys_usual }}</UButton>
            <UButton id="keys-pages" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-keyboard" :aria-label="`${w.frame_keys_pages} : ${pagesKeys.replaceAll('+', ' + ')}`" @click="start" @keydown="press" @blur="waiting = refused = false">{{ waiting ? w.frame_keys_press : pagesKeys.replaceAll('+', ' + ') }}</UButton>
          </dd>
        </div>
        <p id="keys-help" class="mt-1 text-sm" :class="refused ? 'text-error' : 'text-muted'" :role="refused ? 'alert' : undefined">{{ w.frame_keys_help }}</p>
      </div>
    </dl>
  </UCard>
</template>
