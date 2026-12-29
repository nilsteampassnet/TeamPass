<script setup>
import { onBeforeUnmount, onMounted } from 'vue'
import Accounts from '../admin/Accounts.vue'
import Logs from '../admin/Logs.vue'
import Reviews from '../admin/Reviews.vue'
import Rights from '../admin/Rights.vue'
import Trash from '../admin/Trash.vue'
import AppBar from '../frame/AppBar.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Now from './Now.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts
const toast = useToast()
props.shell.toast = toast
const { view } = state
const { show, page, title, about = '' } = {
  accounts: { show: Accounts, page: 'users', title: t.pilot_topic_accounts },
  rights: { show: Rights, page: 'roles', title: t.pilot_topic_rights, about: t.pilot_rights_yours },
  reviews: { show: Reviews, page: 'reviews', title: t.pilot_reviews_title },
  trash: { show: Trash, page: 'utilities.deletion', title: t.pilot_topic_trash, about: t.pilot_trash_yours },
  now: { show: Now, page: 'utilities.database', title: t.pilot_now, about: t.pilot_now_yours },
  logs: { show: Logs, page: 'utilities.logs', title: t.pilot_topic_logs, about: t.pilot_logs_yours }
}[view]

// Only an administrator undoes, from the journal
const done = (title, _batch, description = '') => toast.add({ title, description, icon: 'i-lucide-check' })
const onLeave = event => { if (state.writing || Object.keys(state.painted).length) event.preventDefault() }
onMounted(() => window.addEventListener('beforeunload', onLeave))
onBeforeUnmount(() => window.removeEventListener('beforeunload', onLeave))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" :page="page" :title="title" />
      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-5 @container">
          <div class="mb-5"><h1 class="text-3xl font-bold text-highlighted">{{ title }}</h1><p v-if="about">{{ about }}</p></div>
          <p v-if="['trash', 'now', 'rights'].includes(view) && state.pages[view]?.readOnly" id="reads-only" class="mb-5 rounded-2xl bg-warning/12 px-4 py-3 text-highlighted">{{ t.pilot_reads_only }}</p>
          <component :is="show" v-if="state.pages[view]" :config="config" :state="state" :flow="flow" :done="done" />
          <div v-else-if="state.problem" class="px-8 py-14 text-center"><p id="problem" class="text-error mb-3">{{ state.problem }}</p><UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton></div>
          <LoadingBones v-else shape="posture" :label="t.loading" />
        </div>
      </main>
    </div>
  </UApp>
</template>
