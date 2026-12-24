<script setup>
// The three opinions, each one a link to the form.
import { feedbackAddress } from './feedback.js'

const props = defineProps({
  words: { type: Object, required: true },
  form: { type: Object, required: true },
  page: { type: String, required: true },
  pageName: { type: String, required: true },
  hidden: { type: Boolean, required: true }
})
const emit = defineEmits(['done', 'toggle'])
const w = props.words
const opinions = [
  { value: 'good', label: w.frame_feedback_good, icon: 'i-lucide-smile' },
  { value: 'fair', label: w.frame_feedback_fair, icon: 'i-lucide-meh' },
  { value: 'bad', label: w.frame_feedback_bad, icon: 'i-lucide-frown' }
]
</script>

<template>
  <div>
    <div class="grid grid-cols-3 gap-2">
      <!-- Without the address of this instance -->
      <a
        v-for="opinion in opinions" :id="'opinion-' + opinion.value" :key="opinion.value" :href="feedbackAddress(form, page, opinion.value)" target="_blank" rel="noopener noreferrer"
        class="flex flex-col items-center gap-1.5 px-1 py-3 rounded-lg ring ring-inset ring-accented text-sm text-center text-highlighted hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary" @click="emit('done')"
      >
        <UIcon :name="opinion.icon" class="size-8 text-primary" />{{ opinion.label }}
      </a>
    </div>
    <p class="mt-3 text-sm text-muted">{{ w.frame_feedback_help.replace('#page#', () => pageName).replace('#version#', () => form.version) }}</p>
    <!-- The tab only exists on a wide screen -->
    <UButton id="feedback-toggle" variant="link" color="neutral" class="mt-1 px-0 underline max-lg:hidden" @click="emit('toggle')">{{ hidden ? w.frame_feedback_show : w.frame_feedback_hide }}</UButton>
  </div>
</template>
