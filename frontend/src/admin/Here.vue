<script setup>
// Who is connected. What somebody is typing goes with their session: closing it is asked twice.
import { computed, ref } from 'vue'
import Box from './Box.vue'
import { fill } from './flow.js'
import { count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  people: { type: Array, required: true },
  readOnly: { type: Boolean, default: false }
})
const t = props.config.texts
const language = document.documentElement.lang || undefined
const asked = ref(0)
const rows = computed(() => props.people.map(person => ({ ...person, isAsked: person.id === asked.value })))

const since = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'short', timeStyle: 'short' })
const leave = async person => {
  if (!await props.flow.disconnect(person.id)) return
  asked.value = 0
  props.done(fill(t.pilot_left, { who: person.name }), null)
}
</script>

<template>
  <Box :title="t.pilot_here" :note="count(t, 'pilot_here_n', people.length)">
    <ul id="here" class="divide-y divide-default">
      <li v-for="person in rows" :key="person.id" class="py-2">
        <div class="min-h-9 flex flex-wrap items-center gap-x-4 gap-y-1">
          <b class="w-44 text-highlighted">{{ person.name }}</b><span class="flex-1 basis-60">{{ fill(t.pilot_here_since, { at: since(person.since) }) }}<template v-if="person.api">, {{ t.pilot_others_api }}</template><template v-if="person.writing">{{ t.pilot_here_writing }}</template></span>
          <span v-if="person.me" class="text-muted">{{ t.pilot_here_you }}</span>
          <UButton v-else-if="!readOnly" :id="'leave-' + person.id" size="lg" color="neutral" variant="outline" :aria-label="t.pilot_disconnect + ', ' + person.name" :aria-expanded="person.isAsked" :disabled="state.busy !== ''" @click="asked = person.isAsked ? 0 : person.id">{{ t.pilot_disconnect }}</UButton>
        </div>
        <div v-if="person.isAsked" id="leave-sure" class="mt-2 rounded-xl bg-error/10 p-4">
          <b class="text-highlighted">{{ fill(t.pilot_disconnect_sure, { who: person.name }) }}</b>
          <p>{{ person.writing ? t.pilot_disconnect_writing : t.pilot_disconnect_effect }}</p>
          <div class="mt-3 flex flex-wrap gap-2">
            <UButton id="leave-go" size="lg" color="error" :disabled="state.busy !== ''" @click="leave(person)">{{ person.writing ? t.pilot_free_and_leave : t.pilot_disconnect }}</UButton>
            <UButton size="lg" color="neutral" variant="ghost" @click="asked = 0">{{ t.pilot_draft_cancel }}</UButton>
          </div>
        </div>
      </li>
    </ul>
  </Box>
</template>
