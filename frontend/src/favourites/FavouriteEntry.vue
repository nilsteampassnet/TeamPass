<script setup>
import { computed } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import ItemIcon from '../items/ItemIcon.vue'
import { openableUrl } from '../items/flow.js'

const props = defineProps({
  item: { type: Object, required: true },
  // A card, or a row of the list
  card: { type: Boolean, required: true },
  // Under the name of its folder already
  grouped: { type: Boolean, required: true },
  texts: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.texts
const { flow } = props
const link = computed(() => 'index.php?' + new URLSearchParams({ page: 'items', group: props.item.folderId, id: props.item.id }))
const website = computed(() => openableUrl(props.item.url))
const secret = computed(() => props.state.secret.id === props.item.id ? props.state.secret.value : '')
const lastUse = computed(() => props.item.used > 0
  ? new Date(props.item.used * 1000).toLocaleDateString(document.documentElement.lang || undefined)
  : t.never)
</script>

<template>
  <li :data-item="item.id" :class="card ? 'rounded-xl border border-default bg-default flex flex-col' : 'sm:flex sm:items-center gap-2 px-4 py-2 hover:bg-elevated/60'">
    <div class="flex items-start gap-3 flex-1 min-w-0" :class="card && 'p-4 pb-2'">
      <span class="grid place-items-center size-10 rounded-lg bg-elevated text-toned shrink-0"><ItemIcon :icon="item.icon" fallback="i-lucide-key-round" /></span>
      <div class="flex-1 min-w-0">
        <div class="flex items-center gap-2">
          <a :href="link" class="truncate font-semibold text-highlighted hover:underline focus-visible:outline-2 focus-visible:outline-primary rounded-sm" :title="item.label">{{ item.label }}</a>
          <UIcon v-if="item.personal" name="i-lucide-lock-keyhole" class="size-4 text-muted shrink-0" role="img" :aria-label="t.vault_personal_folder" :title="t.vault_personal_folder" />
          <UBadge v-if="item.expired" data-expired color="error" variant="subtle" size="md">{{ t.favorites_expired }}</UBadge>
        </div>
        <p v-if="!grouped" class="truncate text-sm text-muted" :title="item.folder">{{ item.folder }}</p>
        <p v-if="item.login" class="truncate text-sm" :title="item.login">{{ item.login }}</p>
        <p v-if="secret" data-secret class="mt-1 font-mono text-highlighted break-all whitespace-pre-wrap">{{ secret }}</p>
        <template v-if="card">
          <p v-if="item.description" class="mt-1 text-sm text-muted line-clamp-2">{{ item.description }}</p>
          <p v-if="item.tags.length" class="mt-2 flex flex-wrap gap-1" :aria-label="t.tags">
            <UBadge v-for="tag in item.tags" :key="tag" color="neutral" variant="soft" size="md" class="max-w-full"><span class="truncate">{{ tag }}</span></UBadge>
          </p>
          <p class="mt-2 text-sm text-muted">{{ t.favorites_last_used }} · {{ lastUse }}</p>
        </template>
      </div>
      <UButton
        v-if="card" data-remove class="size-11 justify-center -me-2 -mt-1 shrink-0" icon="i-lucide-star" color="warning" variant="ghost" :disabled="state.busy.includes(item.id)"
        :aria-label="t.item_menu_del_from_fav" :title="t.item_menu_del_from_fav" @click="flow.remove(item.id)"
      />
    </div>
    <div class="flex items-center shrink-0" :class="card ? 'px-2 py-1 border-t border-default mt-auto' : 'max-sm:ps-10'">
      <CopyButton data-copy="password" :copy="() => flow.copyPassword(item.id)" :label="t.favorites_copy_password" icon="i-lucide-key-round" />
      <UButton
        data-show class="size-11 justify-center" color="neutral" variant="ghost" :icon="secret ? 'i-lucide-eye-off' : 'i-lucide-eye'"
        :aria-label="(secret ? t.vault_hide : t.vault_show).replace('#what#', t.index_password)" :title="(secret ? t.vault_hide : t.vault_show).replace('#what#', t.index_password)" @click="flow.toggleSecret(item.id)"
      />
      <CopyButton v-if="item.login" data-copy="login" :copy="() => flow.copy(item.login, t.vault_login)" :label="t.favorites_copy_login" icon="i-lucide-user-round" />
      <UButton v-if="website" data-site :href="website" target="_blank" rel="noopener noreferrer" class="size-11 justify-center" icon="i-lucide-globe" color="neutral" variant="ghost" :aria-label="t.favorites_open_url" :title="website" />
      <CopyButton v-else-if="item.url" data-copy="url" :copy="() => flow.copy(item.url, t.vault_web_address)" :label="t.vault_copy.replace('#what#', t.vault_web_address)" icon="i-lucide-link" />
      <UButton
        v-if="!card" data-remove class="size-11 justify-center" icon="i-lucide-star" color="warning" variant="ghost" :disabled="state.busy.includes(item.id)"
        :aria-label="t.item_menu_del_from_fav" :title="t.item_menu_del_from_fav" @click="flow.remove(item.id)"
      />
    </div>
  </li>
</template>
