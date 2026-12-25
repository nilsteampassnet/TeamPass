<script setup>
// The instance as a living thing: what works, what sleeps in the server, what would fall with what.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import ProfilePicker from './ProfilePicker.vue'
import { fill, places, wire } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true }
})
const { config, state, flow } = props
const t = config.texts

const organs = computed(() => state.page.organs)
const offers = computed(() => Object.fromEntries(flow.waiting().filter(({ organ }) => organ).map(decision => [decision.organ, decision])))
const broken = computed(() => organs.value.filter(entry => entry.state === 'down'))
const chosen = ref((broken.value[0] ?? organs.value.find(({ id }) => offers.value[id]) ?? organs.value[0]).id)
const organ = computed(() => organs.value.find(({ id }) => id === chosen.value) ?? organs.value[0])
const offer = computed(() => offers.value[organ.value.id])
const failing = ref(false)
const hit = id => failing.value ? organ.value.hits[id] : undefined
const isCut = entry => failing.value ? entry.id === organ.value.id : entry.state === 'down'

const board = ref(null)
const small = ref(false)
const watcher = new ResizeObserver(([entry]) => { small.value = entry.contentRect.width < 640 })
onMounted(() => watcher.observe(board.value))
onBeforeUnmount(() => watcher.disconnect())
const spots = computed(() => places(organs.value, small.value))
const wireClass = entry => isCut(entry) ? 'cut' : hit(entry.id) ? 'hit' : entry.state === 'free' ? 'free' : ''
const flows = entry => entry.state === 'on' && !isCut(entry) && !hit(entry.id)
const roundClass = entry => isCut(entry)
  ? 'bg-error text-inverted border-transparent'
  : hit(entry.id)
    ? 'bg-warning text-inverted border-transparent'
    : entry.state === 'free' ? 'bg-default text-primary border-dashed border-primary' : 'bg-(--tint) text-primary border-default'
const choose = id => {
  if (chosen.value !== id) failing.value = false
  chosen.value = id
}
const headline = computed(() => {
  const count = Object.keys(offers.value).length
  if (failing.value) return fill(t.pilot_map_failing, { name: organ.value.name })
  if (broken.value.length > 0) return fill(broken.value.length === 1 ? t.pilot_map_broken_one : t.pilot_map_broken_many, { n: broken.value.length, name: broken.value[0].name })
  return fill(count === 0 ? t.pilot_map_best : count === 1 ? t.pilot_map_free_one : t.pilot_map_free_many, { n: count })
})
const fails = computed(() => Object.entries(organ.value.hits).map(([id, text]) => [organs.value.find(entry => entry.id === id).name, text]))
const secrets = computed(() => state.page.items.toLocaleString(document.documentElement.lang || undefined))
</script>

<template>
  <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
    <ProfilePicker :t="t" :state="state" :flow="flow" />
    <h1 id="map-told" class="text-2xl font-bold text-highlighted" aria-live="polite">{{ headline }}</h1>
  </div>

  <div class="mt-5 grid lg:grid-cols-[minmax(0,1fr)_22rem] gap-5 items-stretch">
    <section ref="board" :aria-label="t.pilot_view_map" class="relative h-[660px] rounded-2xl border border-default bg-default overflow-hidden">
      <svg class="absolute inset-0 size-full" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
        <g v-for="entry in organs" :key="entry.id">
          <path class="wire" :class="wireClass(entry)" :d="wire(spots[entry.id])" vector-effect="non-scaling-stroke" />
          <path v-if="flows(entry)" class="flow" :class="['people', 'api', 'directory'].includes(entry.id) && 'back'" :d="wire(spots[entry.id])" vector-effect="non-scaling-stroke" />
        </g>
      </svg>

      <div class="absolute left-1/2 top-[48%] -translate-1/2 size-28 sm:size-36 rounded-full bg-(--tp-bar) text-white grid place-content-center text-center" :class="!(failing && organ.id === 'base') && 'pulse'">
        <UIcon name="i-lucide-vault" class="size-8 mx-auto" />
        <span id="secrets" class="mt-1 text-2xl font-bold leading-tight">{{ secrets }}</span><span class="text-sm">{{ t.pilot_secrets }}</span>
      </div>

      <button v-for="entry in organs" :id="'organ-' + entry.id" :key="entry.id" type="button" class="absolute -translate-x-1/2 -translate-y-7 w-24 sm:w-36 flex flex-col items-center text-center rounded-xl p-1 cursor-pointer" :style="{ left: spots[entry.id][0] + '%', top: spots[entry.id][1] + '%' }" :aria-pressed="organ.id === entry.id" :aria-label="`${entry.name}, ${hit(entry.id) || entry.value}`" @click="choose(entry.id)">
        <span class="relative grid place-items-center size-12 sm:size-14 rounded-full border-2" :class="[roundClass(entry), organ.id === entry.id && 'ring-4 ring-primary/35']">
          <UIcon :name="entry.icon" class="size-6" />
          <span v-if="offers[entry.id] && !failing && entry.state !== 'down'" class="absolute -top-1 -end-1 grid place-items-center size-6 rounded-full bg-primary text-inverted"><UIcon name="i-lucide-plus" class="size-4" /></span>
        </span>
        <span class="mt-1 px-1.5 rounded-md bg-default font-semibold text-highlighted text-sm sm:text-base leading-tight">{{ entry.name }}</span>
        <span v-if="!small" class="px-1.5 rounded-md bg-default text-sm leading-tight" :class="hit(entry.id) ? 'text-warning font-medium' : isCut(entry) && !failing ? 'text-error font-medium' : 'text-muted'">{{ hit(entry.id) || entry.value }}</span>
      </button>
    </section>

    <aside class="rounded-2xl border border-default bg-default p-5 flex flex-col gap-4">
      <div class="flex items-center gap-3">
        <span class="grid place-items-center size-12 rounded-full bg-(--tint) text-primary shrink-0"><UIcon :name="organ.icon" class="size-6" /></span>
        <div class="min-w-0"><h2 id="organ-name" class="text-xl font-bold text-highlighted leading-tight">{{ organ.name }}</h2><p class="text-muted">{{ organ.value }}</p></div>
      </div>
      <dl class="divide-y divide-default">
        <div v-for="row in organ.rows" :key="row[0]" class="flex justify-between gap-4 py-2"><dt class="text-muted">{{ row[0] }}</dt><dd class="font-semibold text-highlighted text-end">{{ row[1] }}</dd></div>
      </dl>
      <UButton v-if="organ.pageTitle" id="organ-page" size="lg" color="neutral" variant="outline" icon="i-lucide-arrow-up-right" class="self-start" :to="pageAddress(organ.page)">{{ organ.pageTitle }}</UButton>

      <div v-if="offer && !failing" id="offer" class="rounded-xl bg-(--tint) p-4 space-y-3">
        <p class="font-semibold text-highlighted">{{ offer.title }}</p>
        <p>{{ offer.why }}</p>
        <p class="text-sm">{{ offer.effect }}</p>
        <UButton v-if="offer.page" id="offer-page" size="xl" block icon="i-lucide-arrow-up-right" :to="pageAddress(offer.page)">{{ offer.action }}</UButton>
        <UButton v-else id="plug" size="xl" block icon="i-lucide-plug-zap" :loading="state.busy === 'pilot_settle'" @click="settle(offer)">{{ offer.action }}</UButton>
      </div>

      <div v-if="organ.state !== 'free'" class="mt-auto rounded-xl border border-default p-4">
        <USwitch id="fail" v-model="failing" color="error" size="lg" :label="t.pilot_fail" :description="t.pilot_fail_help" />
        <div v-if="failing" id="failure" class="mt-3 space-y-3" aria-live="polite">
          <p class="text-highlighted">{{ organ.falls }}</p>
          <ul v-if="fails.length" class="space-y-1.5"><li v-for="[name, what] in fails" :key="name" class="flex gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-warning" /><span><b class="font-semibold text-highlighted">{{ name }}</b><br>{{ what }}</span></li></ul>
          <p class="flex gap-2"><UIcon name="i-lucide-check" class="size-5 mt-0.5 shrink-0 text-success" />{{ organ.holds }}</p>
        </div>
      </div>
    </aside>
  </div>
</template>
