<script setup>
// Who is connected and which items are held, for the team and the folders of the reader
import { computed, onBeforeUnmount, ref } from 'vue'
import Held from '../admin/Held.vue'
import Here from '../admin/Here.vue'
import { plain } from '../admin/pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const t = props.config.texts
/** Lines from which a search is offered. */
const MANY = 8
const page = computed(() => props.state.pages.now)
const term = ref('')
const words = computed(() => plain(term.value).trim())
const here = computed(() => page.value.here.filter(({ name }) => plain(name).includes(words.value)))
const held = computed(() => page.value.held.filter(({ name, place, who }) => plain(`${name} ${place} ${who}`).includes(words.value)))
// The page says what is true now: it looks again while somebody looks at it
const timer = window.setInterval(() => { if (!document.hidden) props.flow.refresh() }, 30000)
onBeforeUnmount(() => window.clearInterval(timer))
</script>

<template>
  <div class="space-y-5">
    <SearchInput v-if="page.here.length + page.held.length > MANY || term" id="page-search" v-model="term" size="xl" class="w-full" :placeholder="t.pilot_now_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_now_find" />
    <Here v-if="here.length || !words" :config="config" :state="state" :flow="flow" :done="done" :people="here" :read-only="page.readOnly" />
    <Held v-if="held.length || !words" :config="config" :state="state" :flow="flow" :done="done" :items="held" :read-only="page.readOnly" />
    <p v-if="words && !here.length && !held.length" id="now-none" class="p-8 text-center text-muted">{{ t.frame_nothing }}</p>
  </div>
</template>
