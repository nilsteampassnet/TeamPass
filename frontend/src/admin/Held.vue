<script setup>
// The items somebody is editing: nobody else can modify them meanwhile
import Box from './Box.vue'
import { fill } from './flow.js'
import { count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  items: { type: Array, required: true },
  readOnly: { type: Boolean, default: false }
})
const t = props.config.texts
const free = async item => {
  if (await props.flow.freeItem(item.id)) props.done(fill(t.pilot_held_done, { name: item.name }), null)
}
</script>

<template>
  <Box :title="t.pilot_held" :note="items.length ? count(t, 'pilot_held_n', items.length) : ''">
    <p v-if="!items.length" id="held-none">{{ t.pilot_held_none }}</p>
    <template v-else>
      <p class="text-muted">{{ t.pilot_held_help }}</p>
      <ul id="held" class="divide-y divide-default">
        <li v-for="item in items" :key="item.id + '-' + item.user" class="py-2 min-h-13 flex flex-wrap items-center gap-x-4 gap-y-1">
          <span class="flex-1 basis-60 min-w-0 break-words"><b class="block text-highlighted">{{ item.name }}</b><span v-if="item.place" class="text-sm text-muted">{{ item.place }}</span></span><span class="flex-1 basis-60">{{ fill(t.pilot_held_by, { who: item.who, time: item.seen }) }}</span>
          <UButton v-if="!readOnly" :id="'free-' + item.id + '-' + item.user" size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :aria-label="t.pilot_held_free + ', ' + item.name" :disabled="state.busy !== ''" @click="free(item)">{{ t.pilot_held_free }}</UButton>
        </li>
      </ul>
    </template>
  </Box>
</template>
