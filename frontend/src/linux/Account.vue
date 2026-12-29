<script setup>
// An account of a server: its last and next password, then its policy, its item and what happened to it.
import { computed, ref } from 'vue'
import { fill } from '../admin/flow.js'
import { count } from '../admin/pages.js'
import { COLOURS, pastSays } from './servers.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  account: { type: Object, required: true },
  server: { type: Object, required: true },
  clock: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts
const isOpen = ref(false)
// 'change' or 'leave'
const asked = ref('')
const rules = computed(() => [...state.rules.map(({ id, name }) => ({ value: id, label: name })), { value: 0, label: t.linux_rule_none }])
const past = computed(() => state.past[props.account.id])
const isChanging = computed(() => state.changing.includes(props.account.id))
const isPaused = computed(() => props.server.status === 'disabled')
// Same conditions as the server, which refuses otherwise
const canChange = computed(() => !props.account.stopped && ['active', 'disabled'].includes(props.server.status))
const isBusy = computed(() => state.busy !== '')
const toggle = () => {
  isOpen.value = !isOpen.value
  asked.value = ''
  if (isOpen.value && !past.value) flow.readPast(props.account)
}
const change = async () => {
  asked.value = ''
  await flow.change(props.account, isPaused.value)
  if (isOpen.value) flow.readPast(props.account)
}
</script>

<template>
  <li :id="'account-' + account.id">
    <div class="py-2.5 flex flex-wrap items-center gap-x-4 gap-y-1">
      <b class="flex-1 min-w-36 text-highlighted break-all">{{ account.login }}</b>
      <span class="flex-[2.5] min-w-56 max-w-full" :class="isChanging ? 'text-muted' : COLOURS[account.tone]">{{ isChanging ? t.linux_changing : account.say }}</span>
      <UButton v-if="account.stopped && !isChanging" :id="'reset-' + account.id" size="lg" color="neutral" variant="outline" icon="i-lucide-play" :disabled="isBusy" @click="flow.reset(account)">{{ t.linux_resume }}</UButton>
      <UButton :id="'details-' + account.id" size="lg" color="neutral" variant="ghost" :aria-expanded="isOpen" @click="toggle">{{ isOpen ? t.pilot_close : t.linux_details }}<span class="sr-only"> {{ account.login }}</span></UButton>
    </div>
    <div v-if="isOpen" class="mb-3 rounded-xl bg-muted p-4 space-y-3">
      <div class="flex flex-wrap items-end gap-3">
        <UFormField :label="t.linux_rule" class="flex-1 min-w-52 max-w-sm"><USelect :id="'rule-' + account.id" :model-value="account.rule" value-key="value" :items="rules" size="xl" class="w-full" :disabled="isBusy" @update:model-value="rule => flow.setRule(account, rule)" /></UFormField>
        <UButton v-if="canChange" :id="'change-' + account.id" size="xl" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :disabled="isBusy || isChanging" @click="asked = 'change'">{{ t.linux_change }}</UButton>
        <UButton :id="'leave-' + account.id" size="xl" color="neutral" variant="ghost" :disabled="isBusy || isChanging" @click="asked = 'leave'">{{ t.linux_leave }}</UButton>
      </div>
      <div v-if="asked" class="rounded-xl border border-warning bg-default p-4">
        <p class="font-semibold text-highlighted">{{ fill(asked === 'change' ? t.linux_change_sure : t.linux_leave_sure, { login: account.login }) }}</p>
        <p class="mb-3"><template v-if="asked === 'change' && isPaused">{{ t.linux_change_paused }} </template>{{ asked === 'change' ? t.linux_change_help : t.linux_leave_help }}</p>
        <div class="flex flex-wrap gap-3"><UButton id="account-go" size="xl" :icon="asked === 'change' ? 'i-lucide-refresh-cw' : 'i-lucide-unlink'" @click="asked === 'change' ? change() : flow.leave(account)">{{ asked === 'change' ? t.linux_change_go : t.linux_leave }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton></div>
      </div>
      <p v-if="account.item.folder" class="text-sm">{{ t.linux_item }} <a class="font-medium text-primary underline underline-offset-4 break-words" :href="`index.php?page=items&group=${account.item.folder}&id=${account.item.id}`">{{ account.item.name }}</a></p>
      <template v-if="past">
        <h3 class="font-semibold text-highlighted">{{ t.linux_past }}</h3>
        <ul v-if="past.rows.length" class="divide-y divide-default"><li v-for="(row, at) in past.rows" :key="at" class="py-2 flex flex-wrap gap-x-4"><span class="basis-48 text-sm leading-6">{{ row.created_at }}</span><span class="flex-1 min-w-52" :class="COLOURS[pastSays(row, t).tone]">{{ pastSays(row, t).say }}</span></li></ul>
        <UButton v-if="past.rows.length < past.total" size="lg" variant="link" class="px-0" @click="flow.readPast(account)">{{ fill(t.pilot_see_all, { n: past.total - past.rows.length }) }}</UButton>
        <p class="text-sm">{{ config.settings.keptDays ? count(t, 'linux_past_kept', config.settings.keptDays) : t.linux_past_forever }}</p>
      </template>
    </div>
  </li>
</template>
