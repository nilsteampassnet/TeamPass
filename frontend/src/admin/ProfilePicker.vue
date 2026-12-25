<script setup>
// The page follows the kind of administrator: deduced from the pages they open, changed here.
import { computed, ref } from 'vue'

const props = defineProps({
  t: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { t } = props
const PROFILES = {
  solo: { icon: 'i-lucide-user-round', label: t.pilot_profile_solo, about: t.pilot_profile_solo_about },
  system: { icon: 'i-lucide-server', label: t.pilot_profile_system, about: t.pilot_profile_system_about },
  security: { icon: 'i-lucide-shield-check', label: t.pilot_profile_security, about: t.pilot_profile_security_about },
  support: { icon: 'i-lucide-life-buoy', label: t.pilot_profile_support, about: t.pilot_profile_support_about },
  audit: { icon: 'i-lucide-clipboard-check', label: t.pilot_profile_audit, about: t.pilot_profile_audit_about }
}
const current = computed(() => props.flow.profile())
const guessed = computed(() => PROFILES[props.state.page.guessed].label)
const open = ref(false)
const choose = id => {
  open.value = false
  props.flow.setProfile(id)
}
</script>

<template>
  <UPopover v-model:open="open" :content="{ align: 'start' }">
    <UButton id="profile" :icon="PROFILES[current].icon" trailing-icon="i-lucide-chevron-down" color="neutral" variant="outline" size="lg" class="rounded-full min-h-11">{{ PROFILES[current].label }}</UButton>
    <template #content>
      <div class="w-96 max-w-[calc(100vw-2rem)] max-h-[calc(100dvh-8rem)] overflow-y-auto p-2">
        <p class="px-3 pt-2 pb-3 text-sm text-muted">{{ t.pilot_profile_help }}</p>
        <button v-for="(entry, id) in PROFILES" :id="'profile-' + id" :key="id" type="button" class="w-full flex items-start gap-3 text-start rounded-lg px-3 py-2.5 cursor-pointer hover:bg-elevated" :class="current === id && 'bg-(--tint)'" :aria-pressed="current === id" @click="choose(id)">
          <UIcon :name="entry.icon" class="size-5 mt-0.5 shrink-0 text-primary" />
          <span><span class="block font-semibold text-highlighted">{{ entry.label }}</span><span class="block text-sm text-muted">{{ entry.about }}</span></span>
        </button>
        <button v-if="state.page.profile" id="profile-guess" type="button" class="w-full flex items-start gap-3 text-start rounded-lg px-3 py-2.5 mt-1 border-t border-default cursor-pointer hover:bg-elevated" @click="choose('')">
          <UIcon name="i-lucide-sparkles" class="size-5 mt-0.5 shrink-0 text-primary" />
          <span><span class="block font-semibold text-highlighted">{{ t.pilot_profile_guess }}</span><span class="block text-sm text-muted">{{ guessed }}</span></span>
        </button>
      </div>
    </template>
  </UPopover>
</template>
