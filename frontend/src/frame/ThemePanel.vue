<script setup>
// Choice of the look, applied at once: the page behind stays visible.
import DialogTitle from './DialogTitle.vue'
import { COLORS, NEUTRALS, RADII } from '../shared/theme.js'

const props = defineProps({
  words: { type: Object, required: true },
  theme: { type: Object, required: true }
})
const open = defineModel('open', { type: Boolean, required: true })
const w = props.words
const look = props.theme.state

const modes = [
  { value: 'light', label: w.theme_light, icon: 'i-lucide-sun' },
  { value: 'dark', label: w.theme_dark, icon: 'i-lucide-moon' },
  { value: 'system', label: w.theme_system, icon: 'i-lucide-monitor' }
]
// The palette named "neutral" is moved by Nuxt UI, which uses this name for the chosen greys
const shade = name => name === 'black' ? 'var(--ui-text-highlighted)' : `var(--color-${name === 'neutral' ? 'old-neutral' : name}-500)`
const colors = COLORS.map(value => ({ value, label: w['theme_color_' + value], shade: shade(value) }))
const neutrals = NEUTRALS.map(value => ({ value, label: w['theme_neutral_' + value], shade: shade(value) }))
const CHOICE = 'min-h-11 flex items-center gap-2 px-3 rounded-md ring ring-inset text-sm text-start cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary'
const ring = chosen => chosen ? 'ring-2 ring-primary font-semibold text-highlighted' : 'ring-accented'
</script>

<template>
  <USlideover v-model:open="open" :description="w.theme_browser" :overlay="false" :close="{ size: 'xl', 'aria-label': w.close }" :ui="{ content: 'max-w-sm', body: 'space-y-6', description: 'pe-12' }">
    <template #title><DialogTitle icon="i-lucide-palette">{{ w.theme_title }}</DialogTitle></template>
    <template #body>
      <fieldset>
        <legend class="font-semibold text-highlighted mb-2">{{ w.theme_mode }}</legend>
        <div class="grid grid-cols-3 gap-2">
          <button v-for="mode in modes" :id="'mode-' + mode.value" :key="mode.value" type="button" :class="[CHOICE, ring(look.mode === mode.value)]" class="flex-col justify-center py-2.5 !gap-1" :aria-pressed="look.mode === mode.value" @click="theme.change({ mode: mode.value })">
            <UIcon :name="mode.icon" class="size-5" />{{ mode.label }}
          </button>
        </div>
      </fieldset>
      <fieldset>
        <legend class="font-semibold text-highlighted mb-2">{{ w.theme_color }}</legend>
        <div class="grid grid-cols-2 gap-2">
          <button v-for="color in colors" :id="'color-' + color.value" :key="color.value" type="button" :class="[CHOICE, ring(look.color === color.value)]" :aria-pressed="look.color === color.value" @click="theme.change({ color: color.value })">
            <span class="size-4 rounded-full shrink-0" :style="{ background: color.shade }" />{{ color.label }}
          </button>
        </div>
      </fieldset>
      <fieldset>
        <legend class="font-semibold text-highlighted mb-2">{{ w.theme_neutral }}</legend>
        <div class="grid grid-cols-3 gap-2">
          <button v-for="neutral in neutrals" :id="'neutral-' + neutral.value" :key="neutral.value" type="button" :class="[CHOICE, ring(look.neutral === neutral.value)]" :aria-pressed="look.neutral === neutral.value" @click="theme.change({ neutral: neutral.value })">
            <span class="size-4 rounded-full shrink-0" :style="{ background: neutral.shade }" />{{ neutral.label }}
          </button>
        </div>
      </fieldset>
      <fieldset>
        <legend class="font-semibold text-highlighted mb-2">{{ w.theme_radius }}</legend>
        <div class="grid grid-cols-5 gap-2">
          <button v-for="(radius, step) in RADII" :id="'radius-' + step" :key="radius" type="button" :class="[CHOICE, ring(look.radius === radius)]" class="justify-center" :aria-pressed="look.radius === radius" :aria-label="`${step + 1} / ${RADII.length}`" @click="theme.change({ radius })">
            <span class="size-5 border-t-2 border-s-2 border-current" :style="{ borderStartStartRadius: radius * 1.8 + 'rem' }" />
          </button>
        </div>
      </fieldset>
    </template>
    <template #footer>
      <UButton id="theme-reset" block size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-rotate-ccw" :disabled="theme.isDefault()" @click="theme.reset()">{{ w.theme_reset }}</UButton>
    </template>
  </USlideover>
</template>
