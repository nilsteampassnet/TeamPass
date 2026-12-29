<script setup>
// What the assistants have in common: the steps on the side, and one screen at a time
import { nextTick, reactive, ref, watch } from 'vue'
import { createTheme, themeBrowser } from '../shared/theme.js'
import StepPanel from './StepPanel.vue'

const props = defineProps({
  name: { type: String, required: true },
  version: { type: String, required: true },
  steps: { type: Array, required: true },
  screen: { type: String, required: true },
  busy: { type: Boolean, required: true }
})
// Look chosen on the other pages
createTheme(reactive({}), useAppConfig().ui.colors, themeBrowser())

// Each screen starts at its title, for the screen readers too
const main = ref(null)
watch(() => props.screen, async () => {
  await nextTick()
  window.scrollTo(0, 0)
  const title = main.value?.querySelector('h1')
  title?.setAttribute('tabindex', '-1')
  title?.focus()
})
</script>

<template>
  <UApp>
    <div class="min-h-dvh grid grid-cols-[minmax(0,1fr)] grid-rows-[auto_1fr] lg:grid-rows-1 lg:grid-cols-[20rem_minmax(0,1fr)] bg-muted text-default">
      <StepPanel :name="name" :version="version" :steps="steps" :current="steps.findIndex(({ id }) => id === screen)" />
      <main ref="main" class="px-5 py-8 lg:px-16 lg:py-14 [&_h1]:outline-none" :aria-busy="busy">
        <div class="max-w-3xl space-y-6"><slot /></div>
      </main>
    </div>
  </UApp>
</template>
