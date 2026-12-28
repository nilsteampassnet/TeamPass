<script setup>
// The servers, the ones that need somebody first. Their accounts are inside.
import { computed, ref } from 'vue'
import SearchInput from '../frame/SearchInput.vue'
import AddServer from './AddServer.vue'
import Server from './Server.vue'
import { createClock } from './clock.js'
import { COLOURS, drawServers, isIn, matches } from './servers.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { state } = props
const t = props.config.texts
const clock = createClock(props.config)

const USES = ['all', 'see', 'paused']
const use = ref('all')
const term = ref('')
const adding = ref(false)
const all = computed(() => drawServers(state.servers, state.accounts, t, clock))
const tiles = computed(() => USES.map(id => ({ id, n: all.value.filter(({ says }) => isIn(says, id)).length })))
// The one that is open stays there, whatever becomes of it
const shown = computed(() => all.value.filter(server => server.id === state.open || (isIn(server.says, use.value) && matches(server, term.value))))
const toggle = id => { state.open = state.open === id ? 0 : id }
const added = () => {
  adding.value = false
  use.value = 'all'
  term.value = ''
}
</script>

<template>
  <div class="space-y-5">
    <AddServer v-if="adding" :config="config" :state="state" :flow="flow" @close="adding = false" @added="added" />
    <UEmpty v-if="!state.servers.length && !adding" icon="i-lucide-server" :title="t.linux_none" :description="t.linux_none_help" :actions="[{ id: 'add-server', label: t.linux_add, icon: 'i-lucide-plus', size: 'xl', onClick: () => { adding = true } }]" class="rounded-2xl border border-default bg-default" />
    <template v-else-if="state.servers.length">
      <div class="flex flex-wrap items-stretch gap-3">
        <button v-for="tile in tiles" :id="'use-' + tile.id" :key="tile.id" type="button" class="flex-1 min-w-36 rounded-2xl border-2 px-4 py-3 text-start cursor-pointer hover:border-primary" :class="use === tile.id ? 'border-primary bg-(--tint)' : 'border-default bg-default'" :aria-pressed="use === tile.id" @click="use = tile.id"><span class="block font-semibold text-highlighted">{{ t['linux_use_' + tile.id] }}</span><span class="block text-4xl font-bold text-highlighted tabular-nums">{{ tile.n }}</span></button>
      </div>
      <section class="rounded-2xl border border-default bg-default p-5">
        <div class="flex flex-wrap gap-3 mb-3">
          <SearchInput id="find-server" v-model="term" size="xl" class="flex-1 min-w-56" :placeholder="t.linux_find" :aria-label="t.linux_find" :clear-label="t.vault_clear_search" />
          <UButton v-if="!adding" id="add-server" size="xl" icon="i-lucide-plus" @click="adding = true">{{ t.linux_add }}</UButton>
        </div>
        <ul id="servers" class="divide-y divide-default">
          <li v-for="server in shown" :id="'server-' + server.id" :key="server.id">
            <div class="py-3 flex flex-wrap items-center gap-x-4 gap-y-1">
              <span class="flex-1 min-w-56"><b class="block text-lg text-highlighted break-words">{{ server.name }}</b><span class="block text-sm text-muted break-all">{{ [server.where, server.os].filter(Boolean).join(', ') }}</span></span>
              <span class="flex-[1.5] min-w-56 max-w-full" :class="COLOURS[server.says.tone]">{{ state.checking.includes(server.id) ? t.linux_checking : server.says.say }}</span>
              <UButton :id="'open-' + server.id" size="lg" color="neutral" variant="ghost" :trailing-icon="state.open === server.id ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :aria-expanded="state.open === server.id" @click="toggle(server.id)">{{ state.open === server.id ? t.pilot_close : t.linux_open }}<span class="sr-only"> {{ server.name }}</span></UButton>
            </div>
            <Server v-if="state.open === server.id" :config="config" :state="state" :flow="flow" :server="server" :clock="clock" class="mb-5" />
          </li>
        </ul>
        <p v-if="!shown.length" id="no-server" class="py-6 text-center text-muted">{{ t.linux_no_match }}</p>
      </section>
    </template>
  </div>
</template>
