<script setup>
// Can everybody read what is theirs? The analysis changes nothing. The repair first checks the reference keys, element by
// element, from this page, then a background task gives everybody the keys they lack.
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import Box from './Box.vue'
import { fill } from './flow.js'
import { SCOPES, foundOf, listsOf, partOf } from './keys.js'
import { count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'keys'
const HANDLER = 'sources/tools.queries.php'
const REPAIR = 'restore_missing_sharekeys-'
const language = document.documentElement.lang || undefined
const read = n => n.toLocaleString(language)
const page = computed(() => state.pages[VIEW])

// '', looking, checking (from this page) or sharing (in the background)
const phase = ref('')
const found = ref(null)
const lists = ref(null)
const report = ref(null)
const source = ref(0)
const password = ref('')
const opened = ref('')
const asked = ref('')
const progress = reactive({ part: 0, checked: 0 })
let gone = false

const ask = (type, data = null) => flow.read(REPAIR + type, data, HANDLER)
const look = async () => {
  if (phase.value !== '') return
  phase.value = 'looking'
  const answer = await ask('analyze', { sourceUserId: source.value })
  if (answer) {
    const told = foundOf(answer)
    const details = told.other + told.owner + told.lost > 0 ? await ask('details') : null
    lists.value = details && listsOf(details, page.value.sources, source.value)
    found.value = told
    opened.value = ''
    if (answer.tp_key_status !== 'ok') await flow.refresh()
  }
  phase.value = ''
}
// The figures follow what the chosen account opens
watch(source, () => {
  password.value = ''
  if (found.value) look()
})

// ---- repair
let timer
const follow = () => {
  phase.value = 'sharing'
  window.clearInterval(timer)
  timer = window.setInterval(async () => {
    const answer = await flow.read('pilot_keys_task', null, undefined, {}, () => {})
    if (gone || phase.value !== 'sharing' || !answer || answer.task === 'running') return
    window.clearInterval(timer)
    phase.value = ''
    if (report.value) report.value.failed = answer.task === 'failed'
    else report.value = { failed: answer.task === 'failed', stuck: 0, replaced: 0 }
    await look()
  }, 5000)
}
const walk = async () => {
  const totals = { failed: false, stuck: 0, replaced: 0 }
  for (const scope of SCOPES) {
    let lastId = 0
    let checked = 0
    for (;;) {
      const answer = await ask('seed', { scope, lastId })
      if (gone || !answer) return null
      lastId = answer.lastId
      checked += Number(answer.checked)
      progress.checked += Number(answer.checked)
      totals.stuck += Number(answer.failed)
      totals.replaced += Number(answer.replaced)
      progress.part = partOf(found.value.sizes, scope, answer.finished ? Infinity : checked)
      if (answer.finished) break
    }
  }
  return totals
}
const repair = async () => {
  if (phase.value !== '' || (source.value > 0 && password.value === '')) return
  phase.value = 'checking'
  report.value = null
  Object.assign(progress, { part: 0, checked: 0 })
  const secret = password.value
  password.value = ''
  const totals = await ask('prepare', { sourceUserId: source.value, sourcePassword: secret }) && await walk()
  if (gone) return
  if (totals && await ask('launch')) {
    report.value = totals
    follow()
  } else phase.value = ''
}
onMounted(() => { if (page.value.running) follow() })
onBeforeUnmount(() => {
  gone = true
  window.clearInterval(timer)
})

// ---- the key of the internal account, and the copies of a former repair
const rebuild = async () => {
  asked.value = ''
  if (!await flow.askFormer(REPAIR + 'rebuild_tp_keys', null, {}, HANDLER)) return
  props.done(t.pilot_keys_rebuilt, null)
  await look()
}
const settleCopy = async (type, code, told) => {
  asked.value = ''
  if (!await flow.askFormer(type, { operationCode: code }, {}, HANDLER)) return
  props.done(told, null)
  if (found.value) await look()
}

// ---- what is told
const isBusy = computed(() => phase.value !== '' || state.busy !== '')
const isRepairing = computed(() => ['checking', 'sharing'].includes(phase.value))
const isFine = computed(() => found.value?.missing === 0)
const tone = computed(() => page.value.inner ? 'bg-error/10' : isRepairing.value || !found.value ? 'bg-(--tint)' : isFine.value ? 'bg-success/12' : 'bg-warning/12')
const answer = computed(() => {
  if (page.value.inner) return t.pilot_keys_broken
  if (isRepairing.value) return t.pilot_keys_repairing
  if (!found.value) return phase.value === 'looking' ? t.pilot_keys_looking : t.pilot_keys_start
  const { missing, here } = found.value
  if (missing === 0) return t.pilot_keys_fine
  return count(t, 'pilot_keys_missing', missing, { n: read(missing) }) + ' ' + (here === missing ? t.pilot_keys_all_here : here === 0 ? t.pilot_keys_none_here : count(t, 'pilot_keys_part_here', here, { n: read(here) }))
})
const why = computed(() => {
  if (page.value.inner) return page.value.inner + ' ' + t.pilot_keys_broken_help
  if (isRepairing.value) return t.pilot_keys_repairing_help
  if (!found.value) return t.pilot_keys_start_help
  return (isFine.value ? '' : t.pilot_keys_missing_help + ' ') + fill(t.pilot_keys_counted, { n: read(found.value.all) })
})
const causes = computed(() => ['here', 'other', 'owner', 'lost'].filter(id => found.value[id] > 0).map(id => ({ id, n: read(found.value[id]), name: count(t, 'pilot_keys_' + id, found.value[id]), help: t[`pilot_keys_${id}_help`], rows: lists.value?.[id] ?? [] })))
const holdersOf = ({ holders, more }) => fill(t.pilot_keys_can_open, { who: holders.join(', ') }) + (more ? ' ' + fill(t.pilot_keys_more, { n: more }) : '')
const accounts = computed(() => page.value.sources.map(({ id, name, keys }) => ({ value: id, label: id === 0 ? t.pilot_keys_me : name, description: count(t, 'pilot_keys_held', keys, { n: read(keys) }) })))
const at = value => new Date(value).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })
</script>

<template>
  <div class="space-y-5">
    <section id="keys-answer" class="rounded-2xl p-5" :class="tone" aria-live="polite">
      <h2 class="text-2xl font-bold text-highlighted text-pretty">{{ answer }}</h2>
      <p class="mt-1 max-w-3xl">{{ why }}</p>
      <div v-if="!isRepairing" class="mt-4 flex flex-wrap gap-2">
        <UButton v-if="page.inner" id="keys-rebuild" size="xl" icon="i-lucide-key-round" :disabled="isBusy" @click="asked = 'rebuild'">{{ t.pilot_keys_rebuild }}</UButton>
        <UButton v-else id="keys-look" size="xl" icon="i-lucide-search" :color="found ? 'neutral' : 'primary'" :variant="found ? 'outline' : 'solid'" :loading="phase === 'looking'" :disabled="isBusy" @click="look">{{ found ? t.pilot_keys_look_again : t.pilot_keys_look }}</UButton>
      </div>
      <div v-if="page.inner && asked === 'rebuild'" id="keys-rebuild-sure" class="mt-4 rounded-xl border border-error bg-default p-4">
        <b class="text-highlighted">{{ t.pilot_keys_rebuild_sure }}</b>
        <p class="mt-1">{{ t.pilot_keys_rebuild_help }} {{ page.backup ? fill(t.pilot_keys_backup, { at: at(page.backup * 1000) }) : t.pilot_keys_no_backup }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <UButton id="keys-rebuild-go" size="lg" color="error" :disabled="isBusy" @click="rebuild">{{ t.pilot_keys_rebuild_go }}</UButton>
          <UButton id="keys-rebuild-no" size="lg" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton>
        </div>
      </div>
    </section>

    <section v-if="report && !isRepairing && (report.failed || report.stuck || report.replaced)" id="keys-report" class="rounded-2xl border border-default bg-default p-5 space-y-2">
      <p v-if="report.failed" class="flex gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-error" /><span>{{ t.pilot_keys_failed }} <button type="button" class="font-medium text-primary underline underline-offset-4 cursor-pointer" @click="flow.go('tasks')">{{ t.pilot_topic_tasks }}</button></span></p>
      <p v-if="report.stuck" class="flex gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-warning" />{{ count(t, 'pilot_keys_stuck', report.stuck, { n: read(report.stuck) }) }}</p>
      <p v-if="report.replaced" class="flex gap-2"><UIcon name="i-lucide-check" class="size-5 mt-0.5 shrink-0 text-success" />{{ count(t, 'pilot_keys_replaced', report.replaced, { n: read(report.replaced) }) }}</p>
    </section>

    <section v-if="isRepairing" id="keys-steps" class="rounded-2xl border border-default bg-default p-5 space-y-5">
      <div>
        <p class="flex flex-wrap gap-x-4"><b class="flex-1 basis-60 text-highlighted">{{ t.pilot_keys_step_check }}</b><span class="tabular-nums">{{ phase === 'sharing' ? t.pilot_keys_step_done : count(t, 'pilot_keys_checked', progress.checked, { n: read(progress.checked) }) }}</span></p>
        <div class="my-2 h-2.5 rounded-full bg-elevated overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="phase === 'sharing' ? 100 : progress.part" :aria-label="t.pilot_keys_step_check"><div class="h-full rounded-full bg-primary" :style="{ width: (phase === 'sharing' ? 100 : progress.part) + '%' }" /></div>
        <p v-if="phase === 'checking'" class="text-sm">{{ t.pilot_keys_step_check_help }}</p>
      </div>
      <div>
        <p class="flex flex-wrap items-center gap-x-4"><b class="flex-1 basis-60 text-highlighted">{{ t.pilot_keys_step_share }}</b><span v-if="phase === 'checking'">{{ t.pilot_keys_step_next }}</span><UIcon v-else name="i-lucide-loader-circle" class="size-5 text-primary animate-spin motion-reduce:animate-none" /></p>
        <p class="text-sm">{{ t.pilot_keys_step_share_help }} <button v-if="phase === 'sharing'" id="keys-tasks" type="button" class="font-medium text-primary underline underline-offset-4 cursor-pointer" @click="flow.go('tasks')">{{ t.pilot_topic_tasks }}</button></p>
      </div>
    </section>

    <template v-if="found && !page.inner && !isRepairing">
      <Box :title="isFine ? t.pilot_keys_check_all : t.pilot_keys_repair_now">
        <p class="max-w-3xl">{{ isFine ? t.pilot_keys_check_all_help : t.pilot_keys_repair_help }}</p>
        <form class="mt-4 space-y-4" @submit.prevent="repair">
          <div class="grid grid-cols-1 @2xl:grid-cols-2 gap-4 items-start">
            <UFormField :label="t.pilot_keys_with"><USelectMenu id="keys-source" v-model="source" value-key="value" :items="accounts" :filter-fields="['label', 'description']" size="xl" class="w-full" :disabled="isBusy" :search-input="{ placeholder: t.pilot_find_person }" /></UFormField>
            <UFormField v-if="source > 0" :label="t.pilot_keys_password" :help="t.pilot_keys_password_help"><UInput id="keys-password" v-model="password" type="password" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          </div>
          <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
            <UButton id="keys-repair" type="submit" size="xl" icon="i-lucide-wrench" :disabled="isBusy || (source > 0 && password === '')">{{ isFine ? t.pilot_keys_check_go : t.pilot_keys_repair_go }}</UButton>
            <span id="keys-backup">{{ page.backup ? fill(t.pilot_keys_backup, { at: at(page.backup * 1000) }) : t.pilot_keys_no_backup }} <button type="button" class="font-medium text-primary underline underline-offset-4 cursor-pointer" @click="flow.go('backups', { run: true })">{{ t.pilot_backup_now }}</button></span>
          </div>
        </form>
      </Box>
      <Box v-if="causes.length" :title="t.pilot_keys_causes">
        <ul id="keys-causes" class="divide-y divide-default" :class="phase === 'looking' && 'opacity-70'">
          <li v-for="cause in causes" :key="cause.id" class="py-3">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
              <b class="min-w-18 text-end text-2xl text-highlighted tabular-nums">{{ cause.n }}</b>
              <span class="flex-1 basis-48 min-w-0"><b class="block text-highlighted">{{ cause.name }}</b>{{ cause.help }}</span>
              <UButton v-if="cause.rows.length" :id="'keys-see-' + cause.id" size="lg" color="neutral" variant="outline" :aria-expanded="opened === cause.id" @click="opened = opened === cause.id ? '' : cause.id">{{ opened === cause.id ? t.pilot_keys_hide : t.pilot_keys_see }}</UButton>
            </div>
            <div v-if="opened === cause.id" class="mt-3 rounded-xl bg-elevated/60 px-4 py-1 max-h-96 overflow-y-auto">
              <ul class="divide-y divide-default">
                <li v-for="line in cause.rows" :key="line.key" class="py-2 min-h-13 flex flex-wrap items-center gap-x-4 gap-y-1">
                  <template v-if="line.owner !== undefined"><b class="flex-1 basis-48 text-highlighted break-words">{{ line.name || t.pilot_keys_no_owner }}</b><span class="flex-1 basis-48">{{ count(t, 'pilot_keys_own', line.n) }}</span></template>
                  <template v-else>
                    <span class="flex-1 basis-48 min-w-0"><b class="block text-highlighted break-words">{{ line.name }}</b><span class="text-sm">{{ t['pilot_keys_scope_' + (line.scope === 'webauthn' ? 'passkeys' : line.scope)] }}{{ line.extra ? ', ' + line.extra : '' }}</span></span>
                    <span class="flex-1 basis-48">{{ line.holders.length ? holdersOf(line) : t.pilot_keys_nobody }}</span>
                    <UButton v-if="line.use !== null" size="lg" color="neutral" variant="outline" :disabled="isBusy" @click="source = line.use">{{ t.pilot_keys_use }}</UButton>
                  </template>
                </li>
              </ul>
              <p v-if="lists.cut" class="py-2 text-sm">{{ t.pilot_keys_cut }}</p>
            </div>
          </li>
        </ul>
      </Box>
    </template>

    <Box v-if="page.copies.length" :title="t.pilot_keys_copies">
      <p>{{ t.pilot_keys_copies_help }}</p>
      <ul id="keys-copies" class="mt-2 divide-y divide-default">
        <li v-for="copy in page.copies" :key="copy.code" class="py-2 flex flex-wrap items-center gap-x-4 gap-y-2">
          <span class="flex-1 basis-60"><b class="text-highlighted">{{ at(copy.at.replace(' ', 'T')) }}</b>{{ copy.who ? ', ' + copy.who : '' }}</span>
          <template v-if="asked === copy.code + '-back'">
            <span class="basis-full">{{ t.pilot_keys_copy_sure }}</span>
            <UButton size="lg" color="error" :disabled="isBusy" @click="settleCopy('restore_items_master_keys_from_backup', copy.code, t.pilot_keys_copy_done)">{{ t.pilot_keys_copy_back }}</UButton>
            <UButton size="lg" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton>
          </template>
          <template v-else-if="asked === copy.code + '-drop'">
            <span class="basis-full">{{ t.pilot_keys_copy_drop_sure }}</span>
            <UButton size="lg" color="error" :disabled="isBusy" @click="settleCopy('perform_delete_restore_backup', copy.code, t.pilot_keys_copy_dropped)">{{ t.pilot_keys_copy_drop }}</UButton>
            <UButton size="lg" color="neutral" variant="ghost" @click="asked = ''">{{ t.pilot_draft_cancel }}</UButton>
          </template>
          <template v-else>
            <UButton size="lg" color="neutral" variant="outline" :disabled="isBusy" @click="asked = copy.code + '-back'">{{ t.pilot_keys_copy_back }}</UButton>
            <UButton size="lg" color="neutral" variant="outline" :disabled="isBusy" @click="asked = copy.code + '-drop'">{{ t.pilot_keys_copy_drop }}</UButton>
          </template>
        </li>
      </ul>
    </Box>
  </div>
</template>
