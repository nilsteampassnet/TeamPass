<script setup>
// 24 hours of background work. A task moves with the finger, or with the arrows.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Box from './Box.vue'
import Fields from './Fields.vue'
import Rules from './Rules.vue'
import StartBackup from './StartBackup.vue'
import { fill } from './flow.js'
import { changedFields, fieldsOf } from './pages.js'
import { isClashing, minutesOf, nextTime, spread, timeAt } from './server.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'tasks'
const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']
const LISTS = { running: ['i-lucide-loader-circle', 'text-primary'], waiting: ['i-lucide-hourglass', 'text-muted'], failed: ['i-lucide-x', 'text-error'], done: ['i-lucide-check', 'text-success'] }
const language = document.documentElement.lang || undefined
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'short', timeStyle: 'short' })

const page = computed(() => state.pages[VIEW])
// Where the finger holds a task, until the server knows
const held = ref({})
const plans = computed(() => page.value.plans.map(plan => ({ ...plan, at: held.value[plan.id] ?? plan.at })))
const clashes = computed(() => plans.value.filter(plan => isClashing(plan, plans.value)))
const short = ({ every, day }) => every === 'monthly' ? fill(t.pilot_plan_day, { day }) : WEEK.includes(every) ? t['pilot_plan_' + every + '_short'] : ''

const send = async (changes, title) => {
  const answer = await flow.plan(changes)
  held.value = {}
  if (answer) props.done(title, answer.batch)
  return answer
}
const planOf = ({ every, at, day }) => ({ every, at, day })
const move = (plan, at) => {
  const now = page.value.plans.find(({ id }) => id === plan.id)
  if (at === now.at) { held.value = {}; return }
  held.value = { [plan.id]: at }
  send({ [plan.id]: { ...planOf(now), at } }, fill(t.pilot_task_moved, { name: plan.name, at }))
}
const spreadThem = () => {
  const moved = spread(page.value.plans)
  send(Object.fromEntries(page.value.plans.filter(({ id }) => moved[id]).map(plan => [plan.id, { ...planOf(plan), at: moved[plan.id] }])), t.pilot_spread_done)
}

// ---- the finger. The arrows wait a little: one change for a series of presses
let grab = null
const down = (event, plan) => {
  if (state.busy !== '') return
  grab = { plan, box: event.currentTarget.parentElement.getBoundingClientRect(), from: event.clientX, moved: false }
  event.currentTarget.setPointerCapture(event.pointerId)
}
const drag = event => {
  if (!grab || (!grab.moved && Math.abs(event.clientX - grab.from) < 6)) return
  grab.moved = true
  held.value = { [grab.plan.id]: timeAt((event.clientX - grab.box.left) / grab.box.width) }
}
const up = () => {
  if (!grab) return
  const { plan, moved } = grab
  grab = null
  if (moved) move(plan, held.value[plan.id])
  else open(plan)
}
const cancel = () => { grab = null; held.value = {} }
let timer
const onKey = (event, plan) => {
  if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); open(plan); return }
  const way = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[event.key]
  if (!way || state.busy !== '') return
  event.preventDefault()
  held.value = { [plan.id]: nextTime(plan.at, way) }
  window.clearTimeout(timer)
  timer = window.setTimeout(() => move(plan, held.value[plan.id]), 900)
}

// ---- one task
const chosen = ref(null)
const form = ref({ every: 'off', at: '03:00', day: 1 })
const isOpen = computed({ get: () => chosen.value !== null, set: value => { if (!value) chosen.value = null } })
const open = plan => { chosen.value = plan; form.value = planOf(plan) }
const everyItems = computed(() => ['off', ...(chosen.value?.id === 'backup' ? [] : ['hourly']), 'daily', ...WEEK, 'monthly'].map(value => ({ value, label: t['pilot_plan_' + value] })))
const hours = computed(() => [...new Set([...Array.from({ length: 48 }, (_, index) => timeAt(index / 48)), form.value.at])].sort())
const isChanged = computed(() => chosen.value && Object.keys(form.value).some(name => form.value[name] !== chosen.value[name]))
const save = async () => {
  const { id, name } = chosen.value
  if (await send({ [id]: { ...form.value } }, fill(t.pilot_saved, { name }))) chosen.value = null
}
const picking = ref(false)
const backup = ref(null)
const run = async plan => {
  if (plan.id !== 'backup' && !await flow.askFormer('perform_task', null, { task: plan.former }, 'sources/tasks.queries.php')) return
  picking.value = false
  chosen.value = null
  // A backup signs everybody else out: it asks first
  if (plan.id === 'backup') await backup.value.start('scheduled_run_now')
  else props.done(fill(t.pilot_task_run, { name: plan.name }), null)
}

const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const changed = computed(() => changedFields(fieldsOf(page.value), draft.value))
const write = async () => {
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}

const forget = async job => {
  if (await flow.askFormer('task_delete', null, { id: job.id }, 'sources/utilities.queries.php')) props.done(fill(t.pilot_task_forgotten, { name: job.name }), null)
}
const plug = () => flow.askFormer('handle_crontab_job', null, {}, 'sources/utilities.queries.php')
const list = ref(page.value.failed.length ? 'failed' : 'done')

// While something runs or waits, the page looks again
const isMoving = computed(() => page.value.running.length + page.value.waiting.length > 0)
let look
watch(isMoving, on => {
  window.clearInterval(look)
  if (on) look = window.setInterval(() => { if (!grab && Object.keys(held.value).length === 0) flow.refresh() }, 10000)
}, { immediate: true })
onBeforeUnmount(() => { window.clearInterval(look); window.clearTimeout(timer) })
const wish = () => {
  if (!state.wish) return
  if (state.wish.run) picking.value = true
  const plan = page.value.plans.find(({ id }) => id === state.wish.task)
  if (plan) open(plan)
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div v-if="page.late" id="late" class="rounded-2xl bg-error/10 p-4 flex flex-wrap items-center gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 text-error" /><p class="flex-1 basis-60 text-highlighted">{{ t.pilot_tasks_late }}</p><UButton id="plug" size="lg" icon="i-lucide-wrench" :disabled="state.busy !== ''" @click="plug">{{ t.pilot_fix_crontab }}</UButton></div>
    <Box :title="t.pilot_day_title" :note="t.pilot_day_help">
      <template #tools>
        <UButton v-if="clashes.length" id="spread" size="lg" icon="i-lucide-between-horizontal-start" :disabled="state.busy !== ''" @click="spreadThem">{{ t.pilot_spread }}</UButton>
        <UButton id="run-one" size="lg" color="neutral" variant="outline" icon="i-lucide-play" @click="picking = true">{{ t.pilot_run_one }}</UButton>
      </template>
      <div class="ms-12 @3xl:ms-64 grid grid-cols-8 text-sm text-muted tabular-nums" aria-hidden="true"><span v-for="n in 8" :key="n">{{ String((n - 1) * 3).padStart(2, '0') }}</span></div>
      <div v-for="plan in plans" :key="plan.id" class="flex items-center gap-2 border-t border-default h-13">
        <button :id="'task-' + plan.id" type="button" class="w-10 @3xl:w-62 shrink-0 h-11 rounded-lg px-2 flex items-center gap-2 text-start hover:bg-elevated cursor-pointer" :title="plan.name" :aria-label="plan.name" @click="open(plan)"><UIcon :name="plan.icon" class="size-5 shrink-0" :class="plan.every === 'off' ? 'text-dimmed' : 'text-primary'" /><span class="@max-3xl:hidden truncate font-medium" :class="plan.every === 'off' ? 'text-muted' : 'text-highlighted'">{{ plan.name }}</span></button>
        <div class="relative flex-1 min-w-0 h-full bg-[repeating-linear-gradient(to_right,var(--ui-border)_0_1px,transparent_1px_12.5%)]">
          <button v-if="plan.every === 'off' || plan.every === 'hourly'" :id="'move-' + plan.id" type="button" class="absolute inset-x-0 top-1.5 h-10 px-3 rounded-lg font-medium text-start truncate cursor-pointer" :class="plan.every === 'off' ? 'border border-dashed border-accented text-muted bg-default hover:border-primary' : 'bg-primary/20 text-highlighted'" @click="open(plan)">{{ plan.every === 'off' ? t.pilot_plan_never : fill(t.pilot_plan_hourly_at, { at: plan.at.slice(3) }) }}</button>
          <button v-else :id="'move-' + plan.id" type="button" role="slider" class="absolute top-1.5 h-10 px-3 rounded-lg font-medium whitespace-nowrap tabular-nums touch-none cursor-grab! active:cursor-grabbing! text-inverted" :class="isClashing(plan, plans) ? 'bg-warning' : 'bg-primary'" :style="{ left: `min(${minutesOf(plan.at) / 14.4}%, 100% - 6.5rem)` }" aria-valuemin="0" aria-valuemax="1410" :aria-valuenow="minutesOf(plan.at)" :aria-valuetext="`${t['pilot_plan_' + plan.every]}, ${plan.at}`" :aria-label="fill(t.pilot_hour_of, { name: plan.name })" @pointerdown="down($event, plan)" @pointermove="drag" @pointerup="up" @pointercancel="cancel" @keydown="onKey($event, plan)">{{ plan.at }}<span v-if="short(plan)" class="ms-1.5 font-normal">{{ short(plan) }}</span></button>
        </div>
      </div>
      <p v-if="clashes.length" id="clashes" class="mt-3 text-highlighted flex items-center gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 text-warning shrink-0" />{{ fill(t.pilot_clash, { names: clashes.map(({ name }) => name).join(', ') }) }}</p>
      <ul class="mt-4 pt-4 border-t border-default grid @2xl:grid-cols-3 gap-3"><li v-for="[id, icon] in [['keys', 'i-lucide-key-round'], ['mail', 'i-lucide-mail'], ['count', 'i-lucide-calculator']]" :key="id" class="flex items-center gap-3"><UIcon :name="icon" class="size-5 text-primary shrink-0" /><span><span class="block text-highlighted font-medium">{{ t['pilot_always_' + id] }}</span><span class="block text-sm text-muted">{{ t['pilot_always_' + id + '_when'] }}</span></span></li></ul>
    </Box>
    <div class="grid grid-cols-1 @4xl:grid-cols-2 gap-5 items-start">
      <div class="space-y-5 min-w-0">
        <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
        <Box :title="t.pilot_engine"><Fields v-model="draft" :texts="t" :fields="page.fields.engine" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="write" @cancel="draft = {}" /></Box>
      </div>
      <Box :title="t.pilot_jobs">
        <div class="flex flex-wrap gap-2 mb-2" role="group" :aria-label="t.pilot_jobs">
          <button v-for="(look, id) in LISTS" :id="'jobs-' + id" :key="id" type="button" class="min-h-11 rounded-full border px-4 font-medium cursor-pointer" :class="list === id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="list === id" @click="list = id">{{ t['pilot_jobs_' + id] }}<span v-if="id !== 'done'" class="ms-1.5" :class="list !== id && 'text-muted'">{{ page[id].length }}</span></button>
        </div>
        <p v-if="!page[list].length" class="py-3 text-muted">{{ t.pilot_jobs_none }}</p>
        <ul id="jobs" class="divide-y divide-default">
          <li v-for="job in page[list]" :key="job.id + job.name" class="py-2 flex items-start gap-3">
            <UIcon :name="LISTS[list][0]" class="size-5 mt-0.5 shrink-0" :class="[LISTS[list][1], list === 'running' && 'animate-spin']" />
            <span class="flex-1 min-w-0"><span class="block text-highlighted break-words">{{ job.name }}<b v-if="job.who" class="font-semibold"> · {{ job.who }}</b></span><span class="block text-sm text-muted break-words">{{ when(job.at) }}<template v-if="job.time">, {{ job.time }}</template></span><span v-if="job.why" class="block text-sm break-words">{{ job.why }}</span></span>
            <UButton v-if="list === 'failed' || list === 'waiting'" size="lg" color="neutral" variant="ghost" icon="i-lucide-trash-2" :disabled="state.busy !== ''" :aria-label="fill(t.pilot_task_forget, { name: job.name })" :title="fill(t.pilot_task_forget, { name: job.name })" @click="forget(job)" />
          </li>
        </ul>
      </Box>
    </div>

    <USlideover v-model:open="isOpen" :description="chosen?.what" :ui="{ content: 'max-w-md' }">
      <template #title><DialogTitle :icon="chosen?.icon ?? 'i-lucide-list-checks'">{{ chosen?.name }}</DialogTitle></template>
      <template #body>
        <form v-if="chosen" class="space-y-5" @submit.prevent="save">
          <UFormField :label="t.pilot_plan_when"><USelect id="task-every" v-model="form.every" value-key="value" :items="everyItems" size="xl" class="w-full" /></UFormField>
          <UFormField v-if="form.every === 'monthly'" :label="t.pilot_plan_which_day" :help="form.day > 28 ? t.pilot_plan_short_month : ''"><USelect id="task-day" v-model="form.day" :items="Array.from({ length: 31 }, (_, index) => index + 1)" size="xl" class="w-full" /></UFormField>
          <UFormField v-if="form.every !== 'off'" :label="form.every === 'hourly' ? t.pilot_plan_minute : t.pilot_plan_hour"><USelect id="task-hour" v-model="form.at" :items="hours" size="xl" class="w-full" /></UFormField>
          <p class="text-sm text-muted">{{ chosen.last ? fill(t.pilot_task_last, { at: when(chosen.last) }) : t.pilot_task_no_last }}</p>
          <div class="flex flex-wrap gap-3">
            <UButton id="task-save" type="submit" size="xl" icon="i-lucide-check" :disabled="!isChanged" :loading="state.busy === 'pilot_plan'">{{ t.pilot_save }}</UButton>
            <UButton id="task-now" size="xl" color="neutral" variant="outline" icon="i-lucide-play" :disabled="state.busy !== ''" @click="run(chosen)">{{ t.pilot_run_now }}</UButton>
          </div>
        </form>
      </template>
    </USlideover>

    <StartBackup ref="backup" :texts="t" :state="state" :flow="flow" @started="done(t.pilot_backup_queued, null)" />

    <UModal v-model:open="picking" :description="t.pilot_run_one_help">
      <template #title><DialogTitle icon="i-lucide-play">{{ t.pilot_run_one }}</DialogTitle></template>
      <template #body><ul class="space-y-1"><li v-for="plan in page.plans" :key="plan.id"><button :id="'run-' + plan.id" type="button" class="w-full min-h-14 px-3 rounded-lg flex items-center gap-3 text-start hover:bg-elevated cursor-pointer disabled:opacity-60" :disabled="state.busy !== ''" @click="run(plan)"><UIcon :name="plan.icon" class="size-6 text-primary shrink-0" /><span><b class="block text-highlighted">{{ plan.name }}</b><span class="text-sm text-muted">{{ plan.what }}</span></span></button></li></ul></template>
    </UModal>
  </div>
</template>
