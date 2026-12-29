<script setup>
// Going back: everything is said and checked here, and a command ends it on the server itself
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { randomString } from '../shared/random.js'
import Command from './Command.vue'
import OthersHere from './OthersHere.vue'
import { restoreRequest, sentName } from './backups.js'
import { fill } from './flow.js'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
// { list, name, title, lost, own }: `own` when it was made with a key of one's own. An empty `name` asks for a file of the computer
const source = defineModel({ type: Object, default: null })
const t = props.texts
const WARNINGS = { VERSION_NOT_VERIFIED: t.bck_restore_cli_warning_version_not_verified, DOCUMENTS_NOT_INCLUDED: t.bck_restore_cli_warning_documents_not_included, DOCUMENTS_PARTIALLY_INCLUDED: t.bck_restore_cli_warning_documents_partially_included }
const language = document.documentElement.lang || undefined
const isOpen = computed({ get: () => source.value !== null, set: value => { if (!value) source.value = null } })
const isSent = computed(() => source.value?.name === '')
const key = ref('')
const sure = ref(false)
const people = ref(null)
const file = ref(null)
const refused = ref(false)
const ready = ref(null)
let operation = 0
watch(source, () => { key.value = ''; sure.value = refused.value = false; people.value = file.value = ready.value = null; operation = 0 })
const pick = event => {
  file.value = event.target.files[0] ?? null
  refused.value = file.value !== null && sentName(file.value.name, '') === null
  operation = 0
}
const canGo = computed(() => sure.value && people.value?.length === 0 && (isSent.value ? file.value !== null && !refused.value : !source.value?.own || key.value !== ''))
const prepare = async () => {
  // Sent once: another key can be tried on it
  if (isSent.value && !operation) operation = await props.flow.sendBackup(file.value, sentName(file.value.name, randomString(24))) ?? 0
  if (isSent.value && !operation) return
  const answer = await props.flow.askFormer('prepare_restore_cli', restoreRequest({ ...source.value, operation }, key.value), {}, 'sources/backups.queries.php')
  if (!answer) return
  key.value = ''
  ready.value = { command: answer.command, until: new Date(answer.token_expires_at * 1000).toLocaleString(language, { dateStyle: 'long', timeStyle: 'short' }), warnings: (answer.warnings ?? []).map(code => WARNINGS[code] ?? code) }
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_go_back_help" :ui="{ content: 'max-w-lg' }">
    <template #title><DialogTitle icon="i-lucide-history" tone="warning">{{ t.pilot_restore_this }}</DialogTitle></template>
    <template #body>
      <form v-if="source" id="restore" class="space-y-5" autocomplete="off" @submit.prevent="prepare">
        <p v-if="source.title" class="text-lg text-highlighted"><b class="first-letter:uppercase inline-block">{{ source.title }}</b><br v-if="source.lost">{{ source.lost }}</p>
        <p>{{ t.pilot_go_back_how }}</p>
        <template v-if="!ready">
          <UFormField v-if="isSent" :label="t.pilot_restore_file" :help="t.pilot_restore_file_help" :error="refused ? t.pilot_restore_file_refused : undefined"><input id="restore-file" type="file" accept=".sql,.tpbackup" class="block w-full min-h-11 rounded-md border border-accented p-2 text-highlighted cursor-pointer" @change="pick"></UFormField>
          <UFormField :label="source.own ? t.pilot_restore_key : t.pilot_go_back_key" :help="source.own ? t.pilot_restore_key_help : isSent ? t.pilot_restore_key_sent : t.pilot_go_back_key_help"><UInput id="restore-key" v-model="key" type="password" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          <OthersHere v-model="people" :texts="t" :state="state" :flow="flow" />
          <UCheckbox id="sure" v-model="sure" size="xl" :label="t.pilot_go_back_sure" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" />
        </template>
        <template v-else>
          <Command id="copy-command" :texts="t" :text="ready.command" />
          <p>{{ fill(t.pilot_go_back_until, { at: ready.until }) }}</p>
          <ul v-if="ready.warnings.length" id="restore-warnings" class="rounded-xl bg-warning/15 p-4 space-y-1 text-highlighted"><li v-for="line in ready.warnings" :key="line">{{ line }}</li></ul>
        </template>
      </form>
    </template>
    <template #footer>
      <UButton v-if="!ready" id="prepare" type="submit" form="restore" size="xl" :disabled="!canGo || state.busy !== ''" :loading="['prepare_restore_cli', 'restore_db'].includes(state.busy)">{{ t.pilot_go_back_prepare }}</UButton>
      <UButton id="restore-close" size="xl" color="neutral" variant="ghost" @click="isOpen = false">{{ ready ? t.pilot_close : t.pilot_draft_cancel }}</UButton>
    </template>
  </USlideover>
</template>
