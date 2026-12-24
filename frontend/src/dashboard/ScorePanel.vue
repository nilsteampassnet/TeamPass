<script setup>
import { computed, ref } from 'vue'
import { INFORMATIVE, SCORED } from './flow.js'

const props = defineProps({
  texts: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  names: { type: Object, required: true },
  tones: { type: Object, required: true }
})
const t = props.texts
const BANDS = {
  excellent: { label: t.security_score_band_excellent, color: 'success', ring: 'text-success' },
  good: { label: t.security_score_band_good, color: 'success', ring: 'text-success' },
  fair: { label: t.security_score_band_fair, color: 'warning', ring: 'text-warning' },
  poor: { label: t.security_score_band_poor, color: 'error', ring: 'text-error' }
}
const score = computed(() => props.state.score)
const band = computed(() => BANDS[score.value?.band] ?? BANDS.poor)
const explained = ref(false)
</script>

<template>
  <section id="score" class="rounded-xl border border-default bg-default p-5 grid gap-6 sm:grid-cols-[auto_1fr] sm:items-center">
    <div class="flex sm:flex-col items-center gap-4 sm:gap-2 sm:w-48">
      <div class="relative size-32 shrink-0" role="img" :aria-label="`${t.security_score_badge_title} : ${score ? score.value + ' / 100, ' + band.label : t.loading}`">
        <svg viewBox="0 0 100 100" class="size-full -rotate-90" aria-hidden="true">
          <circle cx="50" cy="50" r="44" fill="none" stroke="currentColor" stroke-width="9" class="text-(--ui-border-accented)" />
          <circle v-if="score && score.value > 0" cx="50" cy="50" r="44" fill="none" stroke="currentColor" stroke-width="9" pathLength="100" :stroke-dasharray="`${score.value} 100`" :class="band.ring" />
        </svg>
        <span class="absolute inset-0 flex flex-col items-center justify-center" aria-hidden="true">
          <span id="score-value" class="text-4xl font-bold text-highlighted leading-none">{{ score ? score.value : '–' }}</span>
          <span class="text-sm text-muted">/ 100</span>
        </span>
      </div>
      <div v-if="score" class="sm:text-center">
        <UBadge id="score-band" size="lg" variant="soft" :color="band.color">{{ band.label }}</UBadge>
        <p v-if="score.delta" id="score-delta" class="mt-1 text-sm flex items-center gap-1.5" :class="score.delta > 0 ? 'text-success' : 'text-error'">
          <UIcon :name="score.delta > 0 ? 'i-lucide-trending-up' : 'i-lucide-trending-down'" class="size-4 shrink-0" />{{ score.delta > 0 ? '+' : '' }}{{ score.delta }} {{ t.security_score_delta_since }}
        </p>
      </div>
    </div>
    <div v-if="score" class="min-w-0">
      <p v-if="!score.scanned" id="score-hint" class="mb-4 flex gap-2 text-toned"><UIcon name="i-lucide-info" class="size-5 shrink-0 mt-0.5 text-primary" />{{ t.security_score_scan_hint }}</p>
      <h2 class="font-semibold text-highlighted">{{ score.top.length ? t.security_score_top3 : t.security_score_all_good }}</h2>
      <ul v-if="score.top.length" id="top" class="mt-2 flex flex-wrap gap-2">
        <li v-for="entry in score.top" :key="entry.flag">
          <UButton size="lg" class="min-h-11" variant="soft" :color="tones[entry.flag]" :data-top="entry.flag" @click="flow.showFlag(entry.flag)"><strong>{{ entry.count }}</strong> {{ names[entry.flag] }}</UButton>
        </li>
      </ul>
      <div class="mt-4 flex flex-wrap gap-2">
        <UButton v-if="score.worst" id="fix-worst" :to="score.worst" size="lg" class="min-h-11" icon="i-lucide-wrench">{{ t.security_nudges_fix_worst }}</UButton>
        <UButton id="explain" size="lg" class="min-h-11" color="neutral" variant="ghost" :icon="explained ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :aria-expanded="explained" @click="explained = !explained">{{ t.security_score_how_calculated }}</UButton>
      </div>
      <div v-if="explained" id="explanation" class="mt-3 text-sm text-toned space-y-2 max-w-prose">
        <p>{{ t.security_score_calc_intro }}</p>
        <ul class="list-disc ps-5"><li v-for="flag in SCORED" :key="flag">{{ names[flag] }} (×{{ Number(score.weights[flag]) || 0 }})</li></ul>
        <p>{{ t.security_score_calc_not_counted }}</p>
        <ul class="list-disc ps-5"><li v-for="flag in INFORMATIVE" :key="flag">{{ names[flag] }}</li></ul>
        <p>{{ t.security_score_calc_scan_note }}</p>
      </div>
    </div>
  </section>
</template>
