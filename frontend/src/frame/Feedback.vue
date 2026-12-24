<script setup>
// Tab on the edge of a wide screen, or window opened from the account menu, that asks for an opinion.
import { ref } from 'vue'
import DialogTitle from './DialogTitle.vue'
import FeedbackChoices from './FeedbackChoices.vue'
import { hideTab, isTabHidden } from './feedback.js'

const props = defineProps({
  words: { type: Object, required: true },
  form: { type: Object, required: true },
  page: { type: String, required: true },
  pageName: { type: String, required: true },
  // The panorama takes the whole page
  covered: { type: Boolean, required: true },
  notify: { type: Function, required: true }
})
// The window. The tab has its own panel.
const open = defineModel('open', { type: Boolean, required: true })
const w = props.words
const panel = ref(false)
const hidden = ref(isTabHidden(window.localStorage))

const done = () => {
  panel.value = false
  open.value = false
}
const toggle = () => {
  hidden.value = !hidden.value
  hideTab(window.localStorage, hidden.value)
  done()
  if (hidden.value) props.notify('success', w.frame_feedback_hidden)
}
</script>

<template>
  <UPopover v-if="!hidden && !covered" v-model:open="panel" :content="{ side: 'left', sideOffset: 8, collisionPadding: 8 }">
    <button id="feedback-tab" type="button" class="max-lg:hidden fixed end-0 top-1/2 -translate-y-1/2 z-10 py-3 px-1 rounded-s-lg bg-primary text-inverted text-sm font-semibold cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
      <!-- On the text only: it would turn the edges of the button too -->
      <span class="block [writing-mode:vertical-rl] rotate-180">{{ w.frame_feedback }}</span>
    </button>
    <template #content>
      <div id="feedback-panel" class="w-88 max-w-[calc(100vw-1rem)] p-4">
        <p class="mb-3 font-semibold text-highlighted">{{ w.frame_feedback_ask }}</p>
        <FeedbackChoices :words="w" :form="form" :page="page" :page-name="pageName" :hidden="hidden" @done="done" @toggle="toggle" />
      </div>
    </template>
  </UPopover>
  <UModal v-model:open="open" :close="{ size: 'xl', 'aria-label': w.close }" :ui="{ content: 'max-w-md', description: 'sr-only' }" :description="w.frame_feedback">
    <template #title><DialogTitle icon="i-lucide-message-circle">{{ w.frame_feedback_ask }}</DialogTitle></template>
    <template #body>
      <FeedbackChoices :words="w" :form="form" :page="page" :page-name="pageName" :hidden="hidden" @done="done" @toggle="toggle" />
    </template>
  </UModal>
</template>
