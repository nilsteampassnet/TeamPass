<script setup>
import { ref } from 'vue'

const props = defineProps({
  texts: { type: Object, required: true },
  bell: { type: Object, required: true },
  panels: { type: Object, required: true }
})
const t = props.texts
const open = ref(false)
const toggle = value => {
  open.value = value
  if (value) {
    props.panels.loadBell()
  }
}
const choose = row => {
  if (row.link) {
    open.value = false
  }
  props.panels.openNotification(row)
}
const dates = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'short', timeStyle: 'short' })
</script>

<template>
  <UPopover :open="open" :content="{ align: 'end', collisionPadding: 8 }" @update:open="toggle">
    <button id="bell" type="button" class="relative size-11 grid place-items-center rounded-lg cursor-pointer hover:bg-white/15 focus-visible:outline-2" :aria-label="bell.unread ? t.vault_bell_unread.replace('#count#', bell.unread) : t.notification_center">
      <UIcon name="i-lucide-bell" class="size-6" />
      <span v-if="bell.unread" id="bell-count" class="absolute top-0.5 end-0.5 min-w-5 px-1 rounded-full bg-white text-(--tp-bar) text-xs font-bold leading-5 text-center" aria-hidden="true">{{ bell.unread > 99 ? '99+' : bell.unread }}</span>
    </button>
    <template #content>
      <div id="bell-panel" class="w-[min(24rem,calc(100vw-1rem))] flex flex-col max-h-[min(34rem,75dvh)]">
        <div class="flex items-center gap-2 ps-4 pe-2 min-h-13 border-b border-default">
          <h2 class="flex-1 font-semibold text-highlighted">{{ t.notification_center }}</h2>
          <UButton v-if="bell.unread" id="bell-read" color="neutral" variant="ghost" size="lg" class="min-h-11" @click="panels.readAll()">{{ t.notification_center_mark_all }}</UButton>
        </div>
        <p v-if="!bell.rows.length" class="px-4 py-8 text-center text-muted">{{ t.notification_center_empty }}</p>
        <ul v-else class="overflow-y-auto divide-y divide-default">
          <li v-for="row in bell.rows" :key="row.id">
            <button type="button" :data-notice="row.id" class="w-full flex gap-3 px-4 py-3 text-start cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="choose(row)">
              <span class="mt-2 size-2 rounded-full shrink-0" :class="row.read ? '' : 'bg-primary'" />
              <span class="flex-1 min-w-0">
                <span class="flex flex-wrap items-baseline justify-between gap-x-3">
                  <span :class="row.read ? 'text-default' : 'font-semibold text-highlighted'">{{ row.title }}</span>
                  <span v-if="row.date" class="text-sm text-muted">{{ dates.format(row.date * 1000) }}</span>
                </span>
                <span class="block text-sm text-muted break-words">{{ row.detail }}</span>
              </span>
            </button>
          </li>
        </ul>
      </div>
    </template>
  </UPopover>
</template>
