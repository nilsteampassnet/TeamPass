<script setup>
// Steps one after the other, each one opening what is set there. A trial leaves a colour on them.
import { STATES } from './flow.js'

defineProps({
  // {id, icon, name, line, state: one of STATES or '', draft}
  steps: { type: Array, required: true },
  label: { type: String, required: true },
  draftLabel: { type: String, required: true }
})
const chosen = defineModel({ type: String, required: true })
</script>

<template>
  <ol class="grid @3xl:grid-flow-col @3xl:auto-cols-fr" :aria-label="label">
    <li v-for="(step, index) in steps" :key="step.id" class="relative flex @3xl:block">
      <span v-if="index < steps.length - 1" class="absolute max-@3xl:w-1 max-@3xl:start-[26px] max-@3xl:top-7 max-@3xl:-bottom-7 @3xl:h-1 @3xl:top-[26px] @3xl:start-1/2 @3xl:w-full" :class="step.state === 'good' && steps[index + 1].state ? 'bg-success' : 'bg-accented'" />
      <button :id="'step-' + step.id" type="button" class="relative w-full flex @3xl:flex-col items-center gap-3 @3xl:gap-2 rounded-xl p-1 pb-3 text-start @3xl:text-center cursor-pointer" :aria-pressed="chosen === step.id" @click="chosen = step.id">
        <span class="relative grid place-items-center size-12 shrink-0 rounded-full border-2 transition-colors" :class="[step.state ? 'bg-default' : chosen === step.id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented text-primary', chosen === step.id && 'ring-4 ring-primary/30']" :style="step.state ? { borderColor: STATES[step.state].stroke, color: STATES[step.state].stroke } : undefined">
          <UIcon :name="step.icon" class="size-6" />
          <span v-if="step.draft" class="absolute -top-1 -end-1 size-3.5 rounded-full bg-warning ring-2 ring-(--ui-bg)" role="img" :aria-label="draftLabel" :title="draftLabel" />
        </span>
        <span class="min-w-0 @3xl:px-2 @3xl:max-w-full"><span class="block font-semibold text-highlighted">{{ step.name }}</span><span class="block text-sm break-words" :class="step.state === 'act' ? 'text-error' : 'text-muted'">{{ step.line }}</span></span>
      </button>
    </li>
  </ol>
</template>
