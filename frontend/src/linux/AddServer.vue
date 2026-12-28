<script setup>
// A new server: how to reach it, a try, then it is added. Nothing is added without a try that worked.
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { fill } from '../admin/flow.js'
import Command from '../admin/Command.vue'
import { reachCommands, rightCommands } from './remedy.js'
import { whyOf } from './servers.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const emit = defineEmits(['close', 'added'])
const { state, flow } = props
const t = props.config.texts

const form = reactive({ name: '', host: '', port: 22, user: '', method: 'password', item: undefined, isBlind: false, isKnown: false })
const METHODS = [{ value: 'password', label: t.linux_with_password }, { value: 'key', label: t.linux_with_key }]
const isComplete = computed(() => form.host.trim() !== '' && form.user.trim() !== '' && form.item > 0 && form.port >= 1 && form.port <= 65535)
const test = computed(() => state.test)
// What was tried is what is added
watch(() => [form.host, form.port, form.user, form.method, form.item], () => flow.forgetTest())
const commands = computed(() => test.value?.phase !== 'failed'
  ? ''
  : test.value.isReached ? rightCommands(form.user, test.value.system, t) : reachCommands({ host: form.host, port: form.port, user: form.user }, test.value.code, t))

// ---- the item that holds the credential
const items = ref([])
const term = ref('')
const isLooking = ref(false)
let timer = 0
const look = async asked => {
  isLooking.value = true
  const found = await flow.findItems(asked)
  if (asked !== term.value) return
  // The chosen one keeps its name in the field
  const chosen = items.value.find(({ value }) => value === form.item)
  items.value = chosen && !found.some(({ value }) => value === chosen.value) ? [chosen, ...found] : found
  isLooking.value = false
}
const search = asked => {
  term.value = asked
  window.clearTimeout(timer)
  timer = window.setTimeout(() => look(asked), 250)
}
onMounted(() => look(''))
onBeforeUnmount(() => { window.clearTimeout(timer); flow.forgetTest() })

const submit = async () => {
  if (test.value?.phase !== 'passed') {
    if (isComplete.value && test.value?.phase !== 'running') flow.test(form)
  } else if (!test.value.isSelf || form.isKnown) {
    if (form.name.trim() === '') form.name = form.host.trim()
    if (await flow.add(form)) emit('added')
  }
}
</script>

<template>
  <section id="new-server" class="rounded-2xl border border-default bg-default p-5">
    <h2 class="text-xl font-semibold text-highlighted">{{ t.linux_add }}</h2>
    <form class="mt-4 space-y-4" @submit.prevent="submit">
      <div class="flex flex-wrap gap-4">
        <UFormField :label="t.linux_name" class="flex-1 min-w-52"><UInput id="server-name" v-model="form.name" size="xl" class="w-full" maxlength="100" autofocus /></UFormField>
        <UFormField :label="t.linux_host" class="flex-1 min-w-52"><UInput id="server-host" v-model="form.host" size="xl" class="w-full" maxlength="255" autocapitalize="off" spellcheck="false" /></UFormField>
        <UFormField :label="t.linux_port" class="w-28"><UInput id="server-port" v-model.number="form.port" type="number" min="1" max="65535" size="xl" class="w-full" /></UFormField>
        <UFormField :label="t.linux_user" class="flex-1 min-w-52"><UInput id="server-user" v-model="form.user" size="xl" class="w-full" maxlength="64" autocomplete="off" autocapitalize="off" spellcheck="false" /></UFormField>
      </div>
      <div class="flex flex-wrap gap-4">
        <UFormField :label="t.linux_with" class="flex-1 min-w-52"><USelect id="server-method" v-model="form.method" value-key="value" :items="METHODS" size="xl" class="w-full" /></UFormField>
        <UFormField :label="t.linux_credential" class="flex-[2] min-w-60"><USelectMenu id="server-item" v-model="form.item" value-key="value" ignore-filter :items="items" :search-term="term" :loading="isLooking" size="xl" class="w-full" :placeholder="t.linux_choose_item" :search-input="{ placeholder: t.find }" @update:search-term="search"><template #empty>{{ isLooking ? t.loading : t.frame_nothing }}</template></USelectMenu></UFormField>
      </div>
      <p class="text-sm text-muted">{{ t.linux_credential_help }}</p>
      <UCheckbox id="server-blind" v-model="form.isBlind" size="xl" :label="t.linux_blind" />
      <p v-if="form.isBlind" id="blind-help" class="text-error">{{ t.linux_blind_help }}</p>
      <div v-if="test?.phase === 'failed'" id="test-failed" class="rounded-xl bg-warning/15 p-4 space-y-3">
        <p class="text-xl font-bold text-highlighted">{{ test.isReached ? fill(t.linux_no_right, { user: form.user }) : whyOf(test.code, t) }}</p>
        <p>{{ test.isReached ? fill(t.linux_no_right_help, { os: test.system.os_name || 'Linux' }) : t.linux_reach_help }}</p>
        <Command id="copy-commands" :texts="t" :text="commands" />
      </div>
      <div v-if="test?.phase === 'passed'" id="test-passed" class="rounded-xl bg-success/10 p-4">
        <p class="text-xl font-bold text-highlighted">{{ fill(t.linux_tried, { user: form.user }) }}</p>
        <p>{{ [test.system.os_name, form.isBlind ? '' : t.linux_tried_help].filter(Boolean).join('. ') }}</p>
        <UCheckbox v-if="test.isSelf" id="server-self" v-model="form.isKnown" size="xl" color="warning" class="mt-3" :label="t.linux_self" />
      </div>
      <div class="flex flex-wrap gap-3">
        <UButton v-if="test?.phase === 'passed'" id="server-go" type="submit" size="xl" icon="i-lucide-plus" :loading="state.busy === 'add'" :disabled="test.isSelf && !form.isKnown">{{ t.linux_add_go }}</UButton>
        <UButton v-else id="server-test" type="submit" size="xl" icon="i-lucide-plug-zap" :loading="test?.phase === 'running'" :disabled="!isComplete">{{ test?.phase === 'running' ? t['linux_step_' + test.step] : test ? t.linux_test_again : t.linux_test }}</UButton>
        <UButton id="server-cancel" size="xl" color="neutral" variant="ghost" @click="$emit('close')">{{ t.pilot_draft_cancel }}</UButton>
      </div>
    </form>
  </section>
</template>
