<script setup>
// Who is connected and which items are held, for the team and the folders of the reader
import { computed, onBeforeUnmount } from 'vue'
import Held from '../admin/Held.vue'
import Here from '../admin/Here.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const page = computed(() => props.state.pages.now)
// The page says what is true now: it looks again while somebody looks at it
const timer = window.setInterval(() => { if (!document.hidden) props.flow.refresh() }, 30000)
onBeforeUnmount(() => window.clearInterval(timer))
</script>

<template>
  <div class="space-y-5">
    <Here :config="config" :state="state" :flow="flow" :done="done" :people="page.here" :read-only="page.readOnly" />
    <Held :config="config" :state="state" :flow="flow" :done="done" :items="page.held" :read-only="page.readOnly" />
  </div>
</template>
