<script setup>
import { computed } from 'vue'

const props = defineProps({
  texts: { type: Object, required: true },
  lapr: { type: Object, required: true },
  rotating: { type: Boolean, required: true }
})
defineEmits(['rotate'])
const t = props.texts

const lines = computed(() => {
  const account = props.lapr.account
  return [
    account.policy && `${t.lapr_policy} : ${account.policy}`,
    account.next && `${t.lapr_next_rotation} : ${account.next}`,
    !account.scheduled && t.lapr_item_scheduler_disabled,
    account.paused && t.lapr_item_endpoint_paused,
    account.unavailable && t.lapr_item_endpoint_unavailable
  ].filter(Boolean)
})
</script>

<template>
  <section v-if="lapr.account" id="item-lapr" class="mt-4 rounded-lg border border-default p-4 flex flex-wrap items-center gap-x-4 gap-y-3">
    <UIcon name="i-lucide-server-cog" class="size-6 text-muted shrink-0" />
    <div class="flex-1 min-w-48">
      <p class="font-medium text-highlighted break-words">{{ lapr.account.user }} @ {{ lapr.account.server }}</p>
      <p v-for="line in lines" :key="line" class="text-sm text-muted">{{ line }}</p>
      <p v-if="lapr.account.teampassHost" class="text-sm text-error mt-1">{{ t.lapr_self_management_rotation_warning }}</p>
    </div>
    <UButton v-if="lapr.account.canRotate" id="rotate" icon="i-lucide-refresh-cw" size="lg" class="min-h-11" color="neutral" variant="outline" :loading="rotating" @click="$emit('rotate')">{{ t.lapr_rotate_now }}</UButton>
  </section>
  <UAlert
    v-if="lapr.credential" id="item-credential" class="mt-4" color="warning" variant="subtle" icon="i-lucide-server"
    :title="t.lapr_item_credential_notice" :description="lapr.servers.join(', ') || undefined" :ui="{ title: 'text-highlighted', description: 'text-default opacity-100' }"
  />
</template>
