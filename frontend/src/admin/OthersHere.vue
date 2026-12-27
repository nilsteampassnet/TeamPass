<script setup>
// Who a backup or a restore would cut in their work
import { onMounted, ref } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { fill } from './flow.js'
import { count } from './pages.js'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
// Null until the server has answered
const people = defineModel({ type: Array, default: null })
const t = props.texts
const language = document.documentElement.lang || undefined
const looking = ref(false)
const look = async () => {
  looking.value = true
  people.value = await props.flow.others()
  looking.value = false
}
const leave = async id => { if (await props.flow.disconnect(id)) await look() }
const leaveAll = async () => { if (await props.flow.disconnectOthers()) await look() }
const told = ({ since, api }) => [since && fill(t.pilot_here_since, { at: new Date(since * 1000).toLocaleString(language, { dateStyle: 'short', timeStyle: 'short' }) }), api && t.pilot_others_api].filter(Boolean).join(', ')
onMounted(() => { if (people.value === null) look() })
</script>

<template>
  <section id="others" aria-live="polite">
    <p v-if="people && !people.length" class="flex items-center gap-2 text-highlighted"><UIcon name="i-lucide-check" class="size-5 text-success shrink-0" />{{ t.pilot_others_none }}</p>
    <div v-else-if="people" class="rounded-xl bg-warning/15 p-4">
      <h3 class="font-semibold text-highlighted">{{ count(t, 'pilot_others', people.length) }}</h3>
      <p>{{ t.pilot_others_help }}</p>
      <ul class="mt-2 max-h-72 overflow-y-auto divide-y divide-default">
        <li v-for="person in people" :key="person.id" class="py-2 flex items-center gap-3"><span class="flex-1 min-w-0"><b class="block text-highlighted break-words">{{ person.name }}</b><span class="text-sm">{{ told(person) }}</span></span><UButton :id="'out-' + person.id" size="lg" color="neutral" variant="ghost" :disabled="state.busy !== ''" @click="leave(person.id)">{{ t.pilot_disconnect }}</UButton></li>
      </ul>
      <div class="mt-3 flex flex-wrap gap-2">
        <UButton id="out-all" size="lg" color="neutral" variant="outline" icon="i-lucide-users" :disabled="state.busy !== ''" @click="leaveAll">{{ t.pilot_others_leave }}</UButton>
        <UButton id="out-look" size="lg" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" :loading="looking" @click="look">{{ t.pilot_look_again }}</UButton>
      </div>
    </div>
    <LoadingBones v-else-if="looking" :count="2" :label="t.loading" />
    <UButton v-else id="out-look" size="lg" color="neutral" variant="outline" icon="i-lucide-refresh-cw" @click="look">{{ t.pilot_look_again }}</UButton>
  </section>
</template>
