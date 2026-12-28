<script setup>
// A server that is open: what is wrong with it, its accounts, and what can be done.
import { computed, ref } from 'vue'
import { fill } from '../admin/flow.js'
import Account from './Account.vue'
import Discover from './Discover.vue'
import { spaced } from './servers.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  server: { type: Object, required: true },
  clock: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts

const REASONS = ['maintenance', 'incident', 'access_change', 'operator_request'].map(value => ({ value, label: t['linux_pause_' + value] }))
const reason = ref('maintenance')
// One question at a time: 'pause' or 'remove'
const asked = ref('')
const ask = what => { asked.value = asked.value === what ? '' : what }
const kind = computed(() => props.server.says.kind)
const key = computed(() => state.keys[props.server.id])
const isChecking = computed(() => state.checking.includes(props.server.id))
const isFinding = computed(() => state.finding?.server === props.server.id)
const isBusy = computed(() => state.busy !== '')
const pause = async () => { if (await flow.pause(props.server, reason.value)) asked.value = '' }
</script>

<template>
  <div class="border-s-3 border-default ps-4 sm:ps-5 space-y-3">
    <div v-if="kind === 'key' || key" class="rounded-xl bg-error/10 p-4 space-y-2">
      <p class="font-semibold text-highlighted">{{ t.linux_key_title }}</p>
      <p>{{ t.linux_key_help }}</p>
      <template v-if="key">
        <dl id="keys" class="space-y-1"><div v-for="(value, name) in { known: key.known, presented: key.presented }" :key="name"><dt class="text-sm">{{ t['linux_key_' + name] }}</dt><dd class="font-mono text-highlighted break-words">{{ spaced(value) }}</dd></div></dl>
        <p class="text-sm">{{ t.linux_key_ask }}</p>
        <UButton id="trust" size="lg" color="error" icon="i-lucide-check" :loading="state.busy === 'trust'" :disabled="isBusy" @click="flow.trust(server)">{{ t.linux_key_accept }}</UButton>
      </template>
      <UButton v-else id="see-key" size="lg" color="neutral" variant="outline" icon="i-lucide-key-round" :loading="isChecking" :disabled="isBusy" @click="flow.check(server)">{{ t.linux_key_see }}</UButton>
    </div>
    <p v-if="kind === 'lost'" class="rounded-xl bg-error/10 p-4"><b class="block text-highlighted">{{ t.linux_lost_title }}</b>{{ t.linux_lost_help }}</p>
    <div v-if="kind === 'paused'" class="rounded-xl bg-muted p-4 flex flex-wrap items-center gap-3"><p class="flex-1 min-w-56">{{ t.linux_paused_help }}</p><UButton id="resume" size="lg" icon="i-lucide-play" :loading="isChecking" :disabled="isBusy" @click="flow.resume(server)">{{ t.linux_resume }}</UButton></div>

    <ul v-if="server.accounts.length" id="accounts" class="divide-y divide-default"><Account v-for="account in server.accounts" :key="account.id" :config="config" :state="state" :flow="flow" :account="account" :server="server" :clock="clock" /></ul>
    <Discover v-if="isFinding" :config="config" :state="state" :flow="flow" :server="server" />

    <form v-if="asked === 'pause'" class="rounded-xl bg-muted p-4" @submit.prevent="pause">
      <div class="flex flex-wrap items-end gap-3">
        <UFormField :label="t.linux_pause_why" class="flex-1 min-w-56"><USelect id="pause-why" v-model="reason" value-key="value" :items="REASONS" size="xl" class="w-full" /></UFormField>
        <UButton id="pause-go" type="submit" size="xl" icon="i-lucide-pause" :loading="state.busy === 'pause'">{{ t.linux_pause }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton>
      </div>
      <p class="mt-2 text-sm">{{ t.linux_pause_help }}</p>
    </form>
    <div v-if="asked === 'remove'" class="rounded-xl bg-error/10 p-4">
      <p class="font-semibold text-highlighted">{{ fill(t.linux_remove_sure, { name: server.name }) }}</p><p class="mb-3">{{ t.linux_remove_help }}</p>
      <div class="flex flex-wrap gap-3"><UButton id="remove-go" size="xl" color="error" icon="i-lucide-trash-2" :loading="state.busy === 'remove'" @click="flow.remove(server)">{{ t.delete }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton></div>
    </div>
    <div class="flex flex-wrap gap-2 border-t border-default pt-3">
      <template v-if="['fine', 'paused', 'down'].includes(kind)">
        <UButton v-if="!isFinding" id="find-accounts" size="lg" color="neutral" variant="outline" icon="i-lucide-plus" :disabled="isBusy" @click="flow.discover(server)">{{ t.linux_add_account }}</UButton>
        <UButton id="check" size="lg" color="neutral" variant="ghost" icon="i-lucide-activity" :loading="isChecking" :disabled="isBusy" @click="flow.check(server)">{{ t.linux_check }}</UButton>
      </template>
      <UButton v-if="['fine', 'down', 'key'].includes(kind) && server.status !== 'disabled'" id="pause" size="lg" color="neutral" variant="ghost" icon="i-lucide-pause" :aria-expanded="asked === 'pause'" @click="ask('pause')">{{ t.linux_pause }}</UButton>
      <UButton id="remove" size="lg" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-expanded="asked === 'remove'" @click="ask('remove')">{{ t.delete }}</UButton>
    </div>
  </div>
</template>
