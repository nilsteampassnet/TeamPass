<script setup>
// Window that lists the first things to do, opened at the first sign-in or from the account menu.
import DialogTitle from './DialogTitle.vue'
import { guideSteps } from './guide.js'

const props = defineProps({
  words: { type: Object, required: true },
  settings: { type: Object, required: true },
  // Names of the steps the user can follow
  names: { type: Array, required: true },
  // What the page does by itself, without being loaded again: newItem, sendSecret
  local: { type: Object, required: true }
})
const open = defineModel('open', { type: Boolean, required: true })
const w = props.words
const steps = guideSteps(props.names, props.settings, w)

const follow = (event, step) => {
  // A click that opens a tab stays the browser's
  if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
  if (props.local[step.local]) {
    event.preventDefault()
    props.local[step.local]()
  }
  open.value = false
}
</script>

<template>
  <UModal v-model:open="open" :close="{ size: 'xl', 'aria-label': w.close }" :description="w.onboarding_welcome_body" :ui="{ content: 'max-w-2xl', description: 'mt-3 text-base' }">
    <template #title><DialogTitle icon="i-lucide-compass">{{ w.onboarding_welcome_title }}</DialogTitle></template>
    <template #body>
      <ol id="guide" class="divide-y divide-default -my-4">
        <li v-for="step in steps" :key="step.name" :data-step="step.name" class="flex gap-3 py-4">
          <UIcon :name="step.icon" class="size-5 mt-0.5 shrink-0 text-primary" />
          <div class="flex-1 min-w-0 sm:flex sm:items-center sm:gap-6">
            <div class="flex-1 min-w-0">
              <h3 class="font-semibold text-highlighted">{{ step.title }}</h3>
              <p class="mt-1 text-muted">{{ step.text }}</p>
            </div>
            <UButton v-if="step.button" size="lg" color="neutral" variant="outline" class="min-h-11 shrink-0 max-sm:mt-3" :to="step.to" @click="event => follow(event, step)">{{ step.button }}</UButton>
          </div>
        </li>
      </ol>
    </template>
  </UModal>
</template>
