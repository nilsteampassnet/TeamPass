<script setup>
// Result of the checks of the server: what to correct, then what is good
import { computed } from 'vue'
import { goodName } from './checks.js'
import Command from './Command.vue'

const props = defineProps({
  // Answer of sortChecks(), null before the first one
  checks: { type: Object, default: null },
  busy: { type: Boolean, required: true },
  error: { type: Object, default: null },
  nextPhp: { type: Object, default: null },
  work: { type: String, required: true }
})
defineEmits(['check'])

const DOCS = 'https://documentation.teampass.net/#/install'
const points = computed(() => [...(props.checks?.blocking ?? []), ...(props.checks?.advice ?? [])])
const button = computed(() => props.checks?.blocking.length > 0 ? { color: 'primary', variant: 'solid' } : { color: 'neutral', variant: 'outline' })
const lists = computed(() => props.checks === null
  ? []
  : [
      { label: `${props.checks.good.length} checks passed`, value: 'good', slot: 'good' },
      ...(props.checks.options.length > 0 ? [{ label: `${props.checks.options.length} optional, nothing to do before the ${props.work}`, value: 'options', slot: 'options' }] : [])
    ])
</script>

<template>
  <div v-if="checks === null && busy" class="space-y-3" role="status" aria-label="Checking the server"><USkeleton class="h-28 w-full" /><USkeleton class="h-20 w-full" /></div>
  <UAlert v-if="error" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="error.text" :description="error.excerpt || undefined" />
  <UCard v-if="points.length > 0" as="section">
    <ul class="divide-y divide-default">
      <li v-for="point in points" :id="point.id" :key="point.id" class="flex gap-3 py-3 first:pt-0">
        <UIcon :name="point.status === 'error' ? 'i-lucide-circle-x' : 'i-lucide-triangle-alert'" class="size-5 mt-0.5 shrink-0" :class="point.status === 'error' ? 'text-error' : 'text-warning'" />
        <div class="min-w-0"><strong class="text-highlighted">{{ point.name }}</strong><p>{{ point.say }}</p><p v-if="point.detail" class="mt-1 text-sm break-words"><code>{{ point.detail }}</code></p></div>
      </li>
    </ul>
    <Command v-if="checks.commands" id="copy-fixes" class="mt-3" :text="checks.commands">
      <UButton id="check-again" size="xl" class="min-h-11" v-bind="button" :loading="busy" @click="$emit('check')">Check again</UButton>
    </Command>
    <UButton v-else id="check-again" size="xl" class="mt-3 min-h-11" v-bind="button" :loading="busy" @click="$emit('check')">Check again</UButton>
    <p v-if="checks.commands" class="mt-3 text-sm text-muted">Run these commands on the server, as an administrator. Replace <code>www-data</code> if PHP runs under another account. See the <ULink :href="`${DOCS}/file-permissions`" target="_blank" class="underline text-primary">guide of the permissions</ULink>.</p>
  </UCard>
  <UButton v-else-if="checks === null && !busy" id="check-again" size="xl" class="min-h-11" @click="$emit('check')">Check again</UButton>
  <UAlert v-if="nextPhp" color="info" variant="subtle" icon="i-lucide-info" :title="`PHP ${nextPhp.wanted} will be required from ${nextPhp.from}`" :description="`This server runs PHP ${nextPhp.current}.`" />
  <UCard v-if="lists.length > 0" as="section" :ui="{ body: 'py-1 sm:py-1' }">
    <UAccordion type="multiple" :items="lists" :ui="{ trigger: 'text-base min-h-11' }">
      <template #good><p class="pb-3">{{ checks.good.map(({ name }) => goodName(name)).join(', ') }}.</p></template>
      <template #options><ul class="pb-3 space-y-2"><li v-for="option in checks.options" :key="option.id"><strong class="text-highlighted">{{ goodName(option.name) }}</strong>: {{ option.say }}<template v-if="option.fix"> <code class="break-all">{{ option.fix }}</code></template></li></ul></template>
    </UAccordion>
  </UCard>
</template>
