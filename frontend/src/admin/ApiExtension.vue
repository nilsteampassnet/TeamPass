<script setup>
// The browser extension: its licence, what identifies this server, and how it gets on the computers.
import { computed, ref } from 'vue'
import Box from './Box.vue'
import Command from './Command.vue'
import Fields from './Fields.vue'
import Licence from './Licence.vue'
import { fill } from './flow.js'
import { ACCESS_TESTS, changedFields, count } from './pages.js'
import { saveFile } from '../shared/download.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['go'])
const { state, flow } = props
const t = props.config.texts
const VIEW = 'api'

const page = computed(() => state.pages[VIEW])
const server = computed(() => page.value.server)

// ---- name of the server: fixed once the licence server knows it
const isNaming = ref(false)
const fields = computed(() => page.value.fields.extension.address)
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const typed = computed(() => changedFields(fields.value, draft.value))
const name = () => {
  if (!server.value.name) draft.value = { ...draft.value, browser_extension_fqdn: server.value.proposed }
  isNaming.value = true
}
const dropName = () => {
  delete state.fields[VIEW].browser_extension_fqdn
  isNaming.value = false
}
const saveName = async () => {
  const answer = await flow.writeFields(VIEW, typed.value)
  if (!answer) return
  isNaming.value = false
  props.done(t.pilot_fields_saved, answer.batch)
}

// ---- its key, only shown when the browser refuses to copy it
const secret = ref('')
const isCopied = ref(false)
const copyKey = async () => {
  secret.value = ''
  const key = await flow.serverKey(false)
  if (!key) return
  try {
    await navigator.clipboard.writeText(key)
    isCopied.value = true
    setTimeout(() => { isCopied.value = false }, 2000)
  } catch {
    secret.value = key
  }
}
const makeKey = async () => {
  if (await flow.serverKey(true)) props.done(t.pilot_server_key_made, null)
}

// ---- installation on the computers: what is ready stands on one line, what is missing has its button
const isAuto = computed(() => page.value.rules.find(({ id }) => id === 'auto').on)
const closed = computed(() => page.value.people.filter(ACCESS_TESTS.closed).length)
const turnOn = async id => {
  const answer = await flow.turnOn(VIEW, id)
  if (answer) props.done(count(t, 'pilot_rules_changed', 1), answer.batch)
}
const checks = computed(() => [
  { id: 'api', ok: page.value.on, act: () => turnOn('open'), button: t.pilot_turn_on },
  { id: 'https', ok: page.value.deploy.https, act: () => flow.go('settings', { line: 'cpassman_url' }), button: t.pilot_deploy_see },
  { id: 'server', ok: server.value.good && server.value.key !== '' },
  { id: 'auto', ok: isAuto.value, act: page.value.on ? () => turnOn('auto') : null, button: t.pilot_turn_on },
  { id: 'people', ok: closed.value === 0, text: count(t, 'pilot_deploy_people_missing', closed.value), act: () => emit('go', 'access', 'closed'), button: t.pilot_deploy_people_see }
])
const met = computed(() => checks.value.filter(({ ok }) => ok))
const missing = computed(() => checks.value.filter(({ ok }) => !ok))
const isSilent = ref(false)
const files = computed(() => page.value.deploy[isSilent.value ? 'silent' : 'asks'])
const FILES = [
  { browser: t.extension_deployment_browser_chromium, files: [['teampass-extension-policy.reg', t.extension_deployment_file_policy], ['teampass-extension-install.reg', t.extension_deployment_file_install]] },
  { browser: 'Firefox', files: [['policies.json', 'policies.json']] }
]
const download = file => saveFile(files.value[file], file, file.endsWith('.json') ? 'application/json' : 'text/plain')
</script>

<template>
  <Licence :config="config" :flow="flow" :server="server" />
  <Box id="server" :title="t.pilot_server">
    <p>{{ t.pilot_server_help }}</p>
    <div class="mt-3 border-t border-default divide-y divide-default">
      <div class="py-2 flex flex-wrap items-center gap-x-4 gap-y-1 min-h-14">
        <span class="basis-28">{{ t.pilot_server_name }}</span>
        <b id="server-name" class="flex-1 basis-52 min-w-0 break-all text-highlighted">{{ server.name || t.pilot_server_no_name }}</b>
        <span v-if="server.fixed" id="server-fixed" class="text-sm text-muted">{{ t.pilot_server_fixed }}</span>
        <UButton v-else-if="!isNaming" id="change-name" size="lg" color="neutral" variant="ghost" icon="i-lucide-pencil" @click="name">{{ t.pilot_server_change }}</UButton>
      </div>
      <p v-if="server.name && !server.good" id="server-local" class="py-3 flex gap-2 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-warning" />{{ t.pilot_server_local }}</p>
      <div v-if="isNaming && !server.fixed" class="py-4">
        <Fields v-model="draft" :texts="t" :fields="fields" :changed="Object.keys(typed).length > 0" :busy="state.busy === 'pilot_fields'" @save="saveName" @cancel="dropName" />
        <UButton v-if="!Object.keys(typed).length" id="drop-name" class="mt-3" size="lg" color="neutral" variant="ghost" @click="dropName">{{ t.pilot_draft_cancel }}</UButton>
      </div>
      <div class="py-2 flex flex-wrap items-center gap-x-4 gap-y-1 min-h-14">
        <span class="basis-28">{{ t.pilot_server_key }}</span>
        <b id="server-key" class="flex-1 basis-52 min-w-0 text-highlighted" :class="server.key && 'font-mono'">{{ server.key ? server.key + '••••••••••' : t.pilot_server_no_key }}</b>
        <UButton v-if="server.key" id="copy-key" size="lg" color="neutral" variant="ghost" :icon="isCopied ? 'i-lucide-check' : 'i-lucide-copy'" @click="copyKey">{{ isCopied ? t.pilot_copied : t.pilot_copy }}</UButton>
        <UButton v-else id="make-key" size="lg" icon="i-lucide-key-round" :loading="state.busy === 'pilot_server_key'" @click="makeKey">{{ t.pilot_server_key_make }}</UButton>
      </div>
    </div>
    <Command v-if="secret" id="copy-key-again" :texts="t" :text="secret" />
    <p class="pt-3 border-t border-default text-sm text-muted">{{ t.pilot_server_key_help }}</p>
  </Box>
  <Box id="deploy" :title="t.pilot_deploy">
    <p>{{ t.pilot_deploy_help }}</p>
    <ul class="mt-3 border-t border-default divide-y divide-default">
      <li v-if="met.length" id="deploy-met" class="py-3 flex gap-3 text-highlighted"><UIcon name="i-lucide-check" class="size-5 mt-0.5 shrink-0 text-success" />{{ met.map(({ id }) => t['pilot_deploy_' + id]).join(' · ') }}</li>
      <li v-for="check in missing" :id="'deploy-' + check.id" :key="check.id" class="py-2 min-h-14 flex flex-wrap items-center gap-x-3 gap-y-1"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0 text-warning" /><span class="flex-1 basis-60 min-w-0 text-highlighted">{{ check.text ?? t[`pilot_deploy_${check.id}_missing`] }}</span><UButton v-if="check.act" :id="'fix-' + check.id" size="lg" color="neutral" variant="outline" :disabled="state.busy !== ''" @click="check.act">{{ check.button }}</UButton></li>
    </ul>
    <template v-if="files['policies.json']">
      <USwitch id="deploy-silent" v-model="isSilent" class="py-4 border-t border-default" size="lg" :disabled="!page.deploy.https" :label="t.pilot_deploy_silent" :description="t.pilot_deploy_silent_help" :ui="{ label: 'cursor-pointer' }" />
      <div class="grid grid-cols-1 @2xl:grid-cols-2 gap-3">
        <div v-for="group in FILES" :key="group.browser" class="rounded-xl bg-muted p-4"><b class="block mb-2 text-highlighted">{{ group.browser }}</b><div class="flex flex-wrap gap-2"><UButton v-for="[file, label] in group.files" :id="'get-' + file.replaceAll('.', '-')" :key="file" size="lg" color="neutral" variant="outline" icon="i-lucide-download" @click="download(file)">{{ label }}</UButton></div></div>
      </div>
      <p class="mt-3 text-sm text-muted">{{ page.deploy.language ? fill(t.extension_deployment_language, { language: page.deploy.language }) : t.extension_deployment_language_missing }}</p>
    </template>
    <p v-else id="deploy-no-address" class="pt-3 border-t border-default">{{ t.pilot_deploy_no_address }}</p>
  </Box>
</template>
