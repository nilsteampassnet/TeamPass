<script setup>
// The Linux servers and the policies of their passwords, for those who may manage them.
import { computed, nextTick } from 'vue'
import AppBar from '../frame/AppBar.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Policies from './Policies.vue'
import Servers from './Servers.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts
props.shell.toast = useToast()

const TABS = ['servers', 'policies']
const tab = computed({ get: () => state.tab, set: id => { state.tab = id } })
const step = async (event, by) => {
  tab.value = TABS[(TABS.indexOf(tab.value) + by + TABS.length) % TABS.length]
  await nextTick()
  document.getElementById('linux-tab-' + tab.value)?.focus()
}
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" page="lapr_endpoints" :title="t.linux_title" />
      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 py-5 space-y-5 @container">
          <h1 class="text-3xl font-bold text-highlighted">{{ t.linux_title }}</h1>
          <template v-if="state.loaded">
            <div role="tablist" :aria-label="t.linux_title" class="flex gap-1 overflow-x-auto border-b border-default" @keydown.right.prevent="step($event, 1)" @keydown.left.prevent="step($event, -1)">
              <button v-for="id in TABS" :id="'linux-tab-' + id" :key="id" type="button" role="tab" :aria-selected="tab === id" :tabindex="tab === id ? 0 : -1" aria-controls="linux-panel" class="min-h-12 px-3 border-b-3 font-semibold whitespace-nowrap cursor-pointer" :class="tab === id ? 'border-primary text-primary' : 'border-transparent text-muted hover:text-highlighted'" @click="tab = id">{{ t['linux_tab_' + id] }}</button>
            </div>
            <div id="linux-panel" role="tabpanel" :aria-labelledby="'linux-tab-' + tab">
              <Servers v-if="tab === 'servers'" :config="config" :state="state" :flow="flow" />
              <Policies v-else :config="config" :state="state" :flow="flow" />
            </div>
          </template>
          <div v-else-if="state.problem" class="px-8 py-14 text-center"><p id="problem" class="text-error mb-3">{{ state.problem }}</p><UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton></div>
          <LoadingBones v-else :label="t.loading" class="rounded-2xl border border-default bg-default" />
        </div>
      </main>
    </div>
  </UApp>
</template>
