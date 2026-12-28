<script setup>
import { onBeforeUnmount, onMounted } from 'vue'
import Accounts from '../admin/Accounts.vue'
import Reviews from '../admin/Reviews.vue'
import AppBar from '../frame/AppBar.vue'
import LoadingBones from '../frame/LoadingBones.vue'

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
const isReviews = props.config.view === 'reviews'
const title = isReviews ? t.pilot_reviews_title : t.pilot_topic_accounts

// Only an administrator undoes, from the journal
const done = (title, _batch, description = '') => toast.add({ title, description, icon: 'i-lucide-check' })
const onLeave = event => { if (state.writing) event.preventDefault() }
onMounted(() => window.addEventListener('beforeunload', onLeave))
onBeforeUnmount(() => window.removeEventListener('beforeunload', onLeave))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" :page="isReviews ? 'reviews' : 'users'" :title="title" />
      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-5 @container">
          <h1 class="text-3xl font-bold text-highlighted mb-5">{{ title }}</h1>
          <Reviews v-if="isReviews && state.pages.reviews" :config="config" :state="state" :flow="flow" :done="done" />
          <Accounts v-else-if="!isReviews && state.pages.accounts" :config="config" :state="state" :flow="flow" :done="done" />
          <div v-else-if="state.problem" class="px-8 py-14 text-center"><p id="problem" class="text-error mb-3">{{ state.problem }}</p><UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton></div>
          <LoadingBones v-else shape="posture" :label="t.loading" />
        </div>
      </main>
    </div>
  </UApp>
</template>
