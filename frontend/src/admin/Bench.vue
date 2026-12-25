<script setup>
// Rules are tried on the last days of the instance before anyone feels them.
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import ProfilePicker from './ProfilePicker.vue'
import { CROWD, KINDS, dayOf, fill, groups, inPlace, kindsByPerson, openDoors, replay } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  send: { type: Function, required: true }
})
const { config, state, flow } = props
const t = config.texts

const bench = computed(() => state.page.bench)
const now = computed(() => state.page.now)
const levels = computed(() => inPlace(bench.value))
const days = computed(() => state.since > 0 ? Math.max(1, Math.ceil((now.value - state.since) / 86400)) : Math.max(1, state.page.covered))
const day = ref(days.value)
const events = computed(() => replay(bench.value, now.value, levels.value, state.draft, state.since))
const seen = computed(() => events.value.filter(({ at }) => dayOf(at, now.value, days.value) <= day.value))
const moved = computed(() => flow.moved())

const FADERS = {
  factor: { icon: 'i-lucide-smartphone', name: t.pilot_fader_factor },
  links: { icon: 'i-lucide-send', name: t.pilot_fader_links },
  shown: { icon: 'i-lucide-eye', name: t.pilot_fader_shown },
  away: { icon: 'i-lucide-moon', name: t.pilot_fader_away },
  api: { icon: 'i-lucide-puzzle', name: t.pilot_fader_api },
  print: { icon: 'i-lucide-printer', name: t.pilot_fader_print }
}
const free = computed(() => bench.value.faders.filter(({ locked }) => !locked))
const advised = computed(() => Object.fromEntries(free.value.map(fader => [fader.key, fader.advised || fader.now])))
const strict = computed(() => Object.fromEntries(free.value.map(({ key, steps }) => [key, steps.at(-1).id])))
const same = other => free.value.every(({ key }) => state.draft[key] === other[key])
const load = other => { state.draft = { ...other } }

// ---- people
const LOOKS = {
  lost: { one: t.pilot_kind_lost_one, many: t.pilot_kind_lost_many, dot: 'bg-error text-inverted', text: 'text-error', icon: 'i-lucide-circle-x' },
  step: { one: t.pilot_kind_step_one, many: t.pilot_kind_step_many, dot: 'bg-warning text-inverted', text: 'text-warning', icon: 'i-lucide-footprints' },
  eased: { one: t.pilot_kind_eased_one, many: t.pilot_kind_eased_many, dot: 'bg-success text-inverted', text: 'text-success', icon: 'i-lucide-smile' },
  off: { one: t.pilot_kind_off_one, many: t.pilot_kind_off_many, dot: 'bg-(--tint) text-primary ring-2 ring-inset ring-primary', text: 'text-primary', icon: 'i-lucide-door-closed' }
}
const kinds = computed(() => kindsByPerson(seen.value))
const totals = computed(() => KINDS.map(kind => ({ kind, value: [...kinds.value.values()].filter(one => one === kind).length })))
const many = computed(() => bench.value.people.length > CROWD)
const roleName = role => role === 'admin' ? t.pilot_admins : role === 'none' ? t.pilot_no_role : bench.value.roles[role]
const crowd = computed(() => groups(bench.value)
  .map(({ role, people }) => ({ name: roleName(role), total: people.length, people: many.value ? people.filter(index => kinds.value.has(index)).slice(0, 60) : people }))
  .filter(({ people }) => people.length > 0))
const initials = index => {
  const { name } = bench.value.people[index]
  return name === undefined ? '' : name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase()
}
const nameOf = index => bench.value.people[index].name ?? fill(t.pilot_someone, { n: index + 1 })
const roleOf = index => {
  const { admin, roles } = bench.value.people[index]
  return admin ? t.pilot_admins : roles.map(role => bench.value.roles[role]).join(', ') || t.pilot_no_role
}
const chosen = ref(null)
const person = computed(() => bench.value.people[chosen.value])
const TOLD = {
  'factor-step': t.pilot_told_factor, 'factor-eased': t.pilot_told_factor_eased,
  'links-lost': t.pilot_told_links, 'links-eased': t.pilot_told_links_eased,
  'shown-step': t.pilot_told_shown, 'shown-eased': t.pilot_told_shown_eased,
  'away-off': t.pilot_told_away,
  'api-lost': t.pilot_told_api, 'api-off': t.pilot_told_api_off,
  'print-lost': t.pilot_told_print, 'print-off': t.pilot_told_print_off
}
const story = computed(() => {
  const lines = new Map()
  for (const event of seen.value.filter(one => one.person === chosen.value)) {
    const id = `${event.what}-${event.kind}`
    const line = lines.get(id) ?? { id, kind: event.kind, times: 0, value: 0 }
    line.times++
    line.value += event.value
    lines.set(id, line)
  }
  // Links are counted, the other rules hold a figure of their own
  return [...lines.values()].map(({ id, kind, times, value }) => ({ id, kind, text: fill(TOLD[id], { n: id.startsWith('links') || id === 'shown-step' ? times : value }) }))
})

// ---- doors left open
const DOORS = { factor: t.pilot_door_factor, links: t.pilot_door_links, away: t.pilot_door_away, api: t.pilot_door_api, print: t.pilot_door_print }
const doors = computed(() => {
  const before = Object.fromEntries(openDoors(bench.value, now.value, levels.value).map(({ id, value }) => [id, value]))
  return openDoors(bench.value, now.value, state.draft).map(door => ({ ...door, label: DOORS[door.id], before: before[door.id] }))
})
const closed = computed(() => doors.value.filter(({ value, before }) => value < before).length)

// ---- replay
let timer = null
const playing = ref(false)
const stop = () => {
  window.clearInterval(timer)
  playing.value = false
}
const play = () => {
  if (playing.value) return stop()
  if (day.value >= days.value) day.value = 0
  playing.value = true
  timer = window.setInterval(() => { if (++day.value >= days.value) stop() }, Math.min(400, 3900 / days.value))
}
onBeforeUnmount(stop)
watch(() => [state.draft, days.value], () => { if (!playing.value) day.value = days.value }, { deep: true })

const verdict = computed(() => {
  if (moved.value.length === 0) return fill(t.pilot_verdict_start, { n: days.value })
  const lost = totals.value[0].value
  return fill(lost === 0 ? t.pilot_verdict_none : lost === 1 ? t.pilot_verdict_one : t.pilot_verdict_many, { n: lost })
})

// ---- observation
const watching = computed(() => bench.value.watch)
const watchText = computed(() => {
  const left = Math.ceil((watching.value.until - now.value) / 86400)
  return fill(left <= 0 ? t.pilot_watch_over : left === 1 ? t.pilot_watch_left_one : t.pilot_watch_left_many, { n: left })
})
</script>

<template>
  <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
    <ProfilePicker :t="t" :state="state" :flow="flow" />
    <h1 class="text-2xl font-bold text-highlighted">{{ t.pilot_bench_title }}</h1>
    <span class="flex-1" />
    <div class="flex flex-wrap gap-2">
      <UButton id="load-now" size="lg" color="neutral" :variant="same(levels) ? 'solid' : 'outline'" @click="load(levels)">{{ t.pilot_load_now }}</UButton>
      <UButton id="load-advised" size="lg" color="neutral" :variant="same(advised) && !same(levels) ? 'solid' : 'outline'" icon="i-lucide-sparkles" @click="load(advised)">{{ t.pilot_load_advised }}</UButton>
      <UButton id="load-strict" size="lg" color="neutral" :variant="same(strict) && !same(levels) ? 'solid' : 'outline'" @click="load(strict)">{{ t.pilot_load_strict }}</UButton>
    </div>
  </div>

  <div v-if="watching" id="watching" class="mt-5 flex flex-wrap items-center gap-3 rounded-2xl bg-(--tint) px-5 py-3">
    <UIcon name="i-lucide-eye" class="size-5 shrink-0 text-primary" />
    <p class="flex-1 min-w-56">{{ watchText }}</p>
    <UButton id="watch-see" size="lg" variant="outline" @click="flow.prepare(watching.chosen, watching.at)">{{ t.pilot_watch_see }}</UButton>
    <UButton id="watch-stop" size="lg" color="neutral" variant="ghost" :loading="state.busy === 'pilot_watch_stop'" @click="flow.stopWatch()">{{ t.pilot_watch_stop }}</UButton>
  </div>

  <section :aria-label="t.pilot_rules" class="mt-5 rounded-2xl border border-default bg-default grid grid-cols-1 min-[420px]:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 overflow-hidden">
    <fieldset v-for="fader in bench.faders" :key="fader.key" class="min-w-0 p-4 -me-px -mb-px border-e border-b border-default" :class="moved.includes(fader.key) && 'bg-(--tint)'">
      <legend class="sr-only">{{ FADERS[fader.key].name }}</legend>
      <p class="flex items-start gap-2 font-semibold text-highlighted leading-tight min-h-11" aria-hidden="true"><UIcon :name="FADERS[fader.key].icon" class="size-5 shrink-0 text-primary" />{{ FADERS[fader.key].name }}</p>
      <div v-if="fader.locked" class="mt-2 space-y-3">
        <p class="text-[15px] text-muted">{{ fader.locked }}</p>
        <UButton :id="'locked-' + fader.key" size="lg" color="neutral" variant="outline" icon="i-lucide-arrow-up-right" :to="pageAddress(fader.page)">{{ t.pilot_open_page }}</UButton>
      </div>
      <div v-else class="relative mt-2 flex flex-col-reverse">
        <span class="absolute left-[11px] inset-y-7 w-1.5 rounded-full bg-accented" />
        <span class="absolute left-0 w-7 h-5 rounded-md bg-primary shadow-md transition-[bottom] duration-200 pointer-events-none z-10" :style="{ bottom: fader.steps.findIndex(({ id }) => id === state.draft[fader.key]) * 3.75 + 1.25 + 'rem' }" />
        <label v-for="step in fader.steps" :key="step.id" class="relative flex items-center gap-3 h-15 rounded-lg cursor-pointer hover:text-highlighted has-focus-visible:outline-2 outline-primary" :class="state.draft[fader.key] === step.id ? 'font-semibold text-highlighted' : ''">
          <input :id="`${fader.key}-${step.id}`" v-model="state.draft[fader.key]" type="radio" :name="fader.key" :value="step.id" class="sr-only">
          <span class="w-7 grid place-items-center shrink-0"><span class="size-3 rounded-full bg-inverted/40" /></span>
          <span class="min-w-0 leading-tight text-[15px]"><span class="line-clamp-2" :title="step.label">{{ step.label }}</span>
            <span v-if="step.id === fader.now" class="block text-[13px] font-normal text-muted">{{ t.pilot_step_now }}</span>
            <span v-else-if="step.id === fader.advised" class="flex items-center gap-1 text-[13px] font-normal text-primary"><UIcon name="i-lucide-sparkles" class="size-3.5" />{{ t.pilot_step_advised }}</span>
          </span>
        </label>
      </div>
    </fieldset>
  </section>

  <div class="mt-5 grid lg:grid-cols-[minmax(0,1fr)_25rem] gap-5 items-start">
    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex items-center gap-3">
        <UButton id="replay" :icon="playing ? 'i-lucide-pause' : 'i-lucide-play'" size="xl" class="rounded-full" :aria-label="playing ? t.pilot_replay_pause : t.pilot_replay" :title="playing ? t.pilot_replay_pause : t.pilot_replay" @click="play" />
        <USlider id="day" v-model="day" :min="0" :max="days" class="flex-1" :aria-label="t.pilot_replay_day" @update:model-value="stop" />
        <span class="min-w-20 text-end font-semibold text-highlighted">{{ fill(t.pilot_day, { n: day, all: days }) }}</span>
      </div>
      <p v-if="many" class="mt-4 text-muted">{{ fill(t.pilot_crowd_many, { n: bench.people.length }) }}</p>
      <div id="crowd" class="mt-5 grid sm:grid-cols-2 gap-x-6 gap-y-4">
        <div v-for="role in crowd" :key="role.name">
          <h2 class="text-sm font-medium text-muted">{{ role.name }}</h2>
          <div class="mt-1.5 flex flex-wrap gap-1.5">
            <button v-for="index in role.people" :id="'person-' + index" :key="index" type="button" class="size-10 rounded-full grid place-items-center text-[13px] font-semibold cursor-pointer transition-colors duration-200" :class="[LOOKS[kinds.get(index)]?.dot ?? 'bg-elevated text-muted', chosen === index && 'outline-3 outline-offset-2 outline-primary']" :aria-label="nameOf(index)" :title="nameOf(index)" :aria-pressed="chosen === index" @click="chosen = chosen === index ? null : index"><template v-if="state.named">{{ initials(index) }}</template><UIcon v-else name="i-lucide-user-round" class="size-5" /></button>
          </div>
        </div>
      </div>
      <div id="story" class="mt-5 min-h-24 rounded-xl bg-muted p-4" aria-live="polite">
        <template v-if="person">
          <p class="font-semibold text-highlighted">{{ nameOf(chosen) }}, {{ roleOf(chosen) }}</p>
          <ul v-if="story.length" class="mt-1 space-y-1"><li v-for="line in story" :key="line.id" class="flex gap-2"><UIcon :name="LOOKS[line.kind].icon" class="size-5 mt-0.5 shrink-0" :class="LOOKS[line.kind].text" />{{ line.text }}</li></ul>
          <p v-else class="mt-1">{{ t.pilot_story_none }}</p>
        </template>
        <p v-else class="text-muted">{{ t.pilot_story_help }}</p>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1">
        <UButton id="names" size="lg" color="neutral" variant="ghost" :icon="state.named ? 'i-lucide-eye-off' : 'i-lucide-user-round-search'" :loading="state.busy === 'pilot_get'" @click="flow.showNames()">{{ state.named ? t.pilot_names_hide : t.pilot_names_show }}</UButton>
        <span class="text-sm text-muted">{{ t.pilot_names_help }}</span>
      </div>
    </section>

    <aside class="rounded-2xl border border-default bg-default p-5 space-y-5 lg:sticky lg:top-0">
      <h2 id="verdict" class="text-xl font-bold text-highlighted leading-snug" aria-live="polite">{{ verdict }}</h2>
      <ul v-if="moved.length" class="space-y-2">
        <li v-for="entry in totals.filter(({ value }) => value)" :key="entry.kind" class="flex items-center gap-3"><span class="grid place-items-center min-w-10 h-10 shrink-0 rounded-full font-bold" :class="LOOKS[entry.kind].dot">{{ entry.value }}</span>{{ entry.value > 1 ? LOOKS[entry.kind].many : LOOKS[entry.kind].one }}</li>
      </ul>
      <div>
        <h3 class="font-semibold text-highlighted">{{ fill(closed === 0 ? t.pilot_doors_open : closed === 1 ? t.pilot_doors_closed_one : t.pilot_doors_closed_many, { n: closed }) }}</h3>
        <dl id="doors" class="mt-2 divide-y divide-default">
          <div v-for="door in doors" :key="door.id" class="flex items-center justify-between gap-3 py-2">
            <dt>{{ door.label }}</dt>
            <dd class="flex items-center gap-2 font-bold text-highlighted whitespace-nowrap"><template v-if="door.value !== door.before"><span class="font-normal text-muted">{{ door.before }}</span><UIcon name="i-lucide-arrow-right" class="size-4 text-muted" /><span :class="door.value < door.before ? 'text-success' : 'text-error'">{{ door.value }}</span></template><template v-else>{{ door.value }}</template></dd>
          </div>
        </dl>
      </div>
      <div class="grid gap-2">
        <UButton id="watch-first" size="xl" block icon="i-lucide-eye" :disabled="!moved.length || state.busy !== ''" @click="send('watch')">{{ t.pilot_watch_start }}</UButton>
        <UButton id="apply-draft" size="xl" block color="neutral" variant="outline" icon="i-lucide-check" :disabled="!moved.length || state.busy !== ''" @click="send('apply')">{{ t.pilot_apply }}</UButton>
      </div>
    </aside>
  </div>
</template>
