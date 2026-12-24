<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import ArticleForm from './ArticleForm.vue'
import ArticleView from './ArticleView.vue'
import { arrange, categoriesOf } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  notify: { type: Function, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts
props.shell.toast = useToast()

const PAGE = 50
const sorts = [
  { value: 'label', label: t.favorites_sort_label },
  { value: 'recent', label: t.kb_sort_recent }
]
const shown = ref(PAGE)
const found = computed(() => arrange(state.entries, state))
watch(() => [state.term, state.category, state.sort], () => { shown.value = PAGE })
const counted = count => (count === 1 ? t.kb_category_article_count_one : t.kb_category_article_count).replace('%d', count)
const categories = computed(() => [
  { id: null, label: t.kb_all_categories, count: state.entries.length },
  ...categoriesOf(state.entries).map(category => ({ ...category, label: category.label || t.kb_uncategorized }))
])
// The list has no empty value
const choices = computed(() => categories.value.map(({ id, label, count }) => ({ value: id ?? 'all', label: `${label} (${count})` })))
const now = Date.now() / 1000
const lockText = name => `${t.ws_being_edited_by} ${name}`
const viewersText = names => `${t.kb_viewed_by} ${names.join(', ')}`

// ---- the list is found again where it was left
const main = ref(null)
let position = 0
const place = computed(() => state.form !== null ? 'form' : state.article?.id ?? 0)
watch(place, (to, from) => {
  if (from === 0) position = main.value?.scrollTop ?? 0
  nextTick(() => {
    if (main.value !== null) main.value.scrollTop = to === 0 ? position : 0
  })
}, { flush: 'pre' })

// ---- search
const search = term => {
  state.term = term
  if (state.article !== null) flow.backToList()
}
const focusSearch = () => document.getElementById('search')?.focus()
const clear = () => {
  state.term = ''
  focusSearch()
}
const onKey = event => {
  const typing = /^(?:INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName ?? '') || event.target.isContentEditable
  if (state.form === null && (((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') || (event.key === '/' && !typing))) {
    event.preventDefault()
    focusSearch()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

// ---- questions
const leaving = ref(false)
let resolveLeaving = null
props.shell.confirmLeave = () => new Promise(resolve => {
  resolveLeaving = resolve
  leaving.value = true
})
const answer = value => {
  leaving.value = false
  resolveLeaving?.(value)
  resolveLeaving = null
}
const deletions = {
  article: t.kb_delete_confirm,
  comment: t.kb_comment_delete_confirm,
  file: t.kb_delete_attachment_confirm
}
// Kept while the window closes
const question = ref('')
watch(() => state.dialog, dialog => { if (dialog) question.value = deletions[dialog.type] })

// ---- account
const dark = ref(document.documentElement.classList.contains('dark'))
const initials = computed(() => config.user.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase())
const account = computed(() => [
  [{ label: config.user.name, type: 'label' }],
  [
    { label: t.my_profile, icon: 'i-lucide-user-round', to: 'index.php?page=profile' },
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: 'index.php?page=kb&ui=classic' + (state.article ? '&id=' + state.article.id : '') }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const sessionEnds = computed(() => state.sessionLeft > 0 && state.sessionLeft < 120)
const left = computed(() => `${Math.floor(state.sessionLeft / 60)}:${String(state.sessionLeft % 60).padStart(2, '0')}`)

// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 shrink-0">
        <a id="home" href="index.php?page=items" class="flex items-center gap-3 min-h-11 px-2 rounded-lg hover:bg-white/15 focus-visible:outline-2 lg:w-64 shrink-0" :aria-label="t.me_home" :title="t.me_home">
          <UIcon name="i-lucide-arrow-left" class="size-5" />
          <span class="grid place-items-center size-9 rounded-lg bg-white max-sm:hidden"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold max-lg:hidden">{{ config.toolName }}</span>
        </a>
        <UInput v-if="state.form === null" id="search" :model-value="state.term" class="flex-1 max-w-2xl" size="xl" icon="i-lucide-search" autocomplete="off" :placeholder="t.kb_search_placeholder" :aria-label="t.kb_search_placeholder" :ui="{ base: 'text-base', trailing: 'pe-1' }" @update:model-value="search" @keydown.esc="clear">
          <template #trailing>
            <UButton v-if="state.term" id="clear-search" icon="i-lucide-x" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="t.favorites_clear_search" @click="clear" />
            <span v-else class="hidden sm:flex pe-2 text-sm text-muted">Ctrl K</span>
          </template>
        </UInput>
        <span v-else class="flex-1 truncate font-semibold">{{ t.kb_page_title }}</span>
        <span class="hidden lg:block flex-1" />
        <span v-if="state.live.lost" id="live-lost" class="grid place-items-center size-11" role="img" :aria-label="t.ws_realtime_connection_lost" :title="t.ws_realtime_connection_lost"><UIcon name="i-lucide-cloud-off" class="size-5" /></span>
        <UDropdownMenu :items="account" :content="{ align: 'end' }" size="xl">
          <button id="account" type="button" class="size-11 grid place-items-center rounded-full cursor-pointer focus-visible:outline-2" :aria-label="t.vault_account.replace('#name#', config.user.name)">
            <span class="grid place-items-center size-9 rounded-full bg-white text-brand-700 font-bold text-sm"><template v-if="initials">{{ initials }}</template><UIcon v-else name="i-lucide-user-round" class="size-5" /></span>
          </button>
        </UDropdownMenu>
      </header>

      <div v-if="sessionEnds" id="session-ends" role="alert" class="flex flex-wrap items-center justify-center gap-3 px-4 py-2 bg-warning/15 text-highlighted border-b border-default">
        <span>{{ t.vault_session_ends.replace('#time#', left) }}</span>
        <UButton size="lg" @click="flow.extendSession()">{{ t.vault_session_extend }}</UButton>
      </div>

      <main v-if="state.form" class="flex-1 min-h-0 flex flex-col">
        <ArticleForm :config="config" :state="state" :flow="flow" :shell="shell" :notify="notify" />
      </main>
      <main v-else ref="main" class="flex-1 min-h-0 overflow-y-auto" :aria-busy="state.articleLoading">
        <ArticleView v-if="state.article" :config="config" :state="state" :flow="flow" />
        <div v-else class="max-w-7xl mx-auto px-4 sm:px-6 py-5">
          <div class="flex flex-wrap items-center gap-3 mb-4">
            <div class="flex-1 min-w-40">
              <h1 class="text-2xl font-bold text-highlighted">{{ t.kb_page_title }}</h1>
              <p id="count" class="text-sm text-muted" aria-live="polite">{{ state.loaded ? counted(found.length) : t.loading }}</p>
            </div>
            <UButton id="new-article" size="lg" class="min-h-11" icon="i-lucide-plus" @click="flow.create()">{{ t.kb_add_entry }}</UButton>
            <div v-if="state.entries.length" class="flex gap-2 max-sm:w-full">
              <USelect id="category" :model-value="state.category ?? 'all'" value-key="value" size="lg" class="min-h-11 flex-1 sm:w-52 lg:hidden" :items="choices" :aria-label="t.category" @update:model-value="value => { state.category = value === 'all' ? null : value }" />
              <USelect id="sort" v-model="state.sort" value-key="value" size="lg" class="min-h-11 flex-1 sm:w-52" :items="sorts" :aria-label="t.find_sort" :title="t.find_sort" />
            </div>
          </div>

          <div v-if="state.problem" class="px-8 py-14 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton>
          </div>
          <div v-else-if="state.loaded && !state.entries.length" id="empty" class="px-4 py-14 text-center">
            <UIcon name="i-lucide-book-open" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 text-lg font-semibold text-highlighted">{{ t.kb_no_entries }}</p>
            <p class="mt-1 text-muted text-balance">{{ t.kb_page_subtitle }}</p>
          </div>
          <div v-else-if="state.loaded" class="lg:grid lg:grid-cols-[16rem_1fr] lg:gap-6 lg:items-start">
            <nav id="categories" class="hidden lg:block sticky top-5" :aria-label="t.kb_categories_view">
              <ul class="space-y-1">
                <li v-for="category in categories" :key="category.id ?? 'all'">
                  <button type="button" :data-category="category.id ?? 'all'" class="w-full flex items-center gap-2 min-h-11 px-3 rounded-lg text-start cursor-pointer focus-visible:outline-2 focus-visible:outline-primary" :class="state.category === category.id ? 'bg-primary/10 text-primary font-semibold' : 'hover:bg-elevated'" :aria-pressed="state.category === category.id" @click="state.category = category.id">
                    <span class="flex-1 min-w-0 break-words">{{ category.label }}</span><span class="text-sm text-muted">{{ category.count }}</span>
                  </button>
                </li>
              </ul>
            </nav>
            <div class="min-w-0">
              <ul v-if="found.length" id="articles" class="rounded-xl border border-default bg-default divide-y divide-default overflow-hidden">
                <li v-for="entry in found.slice(0, shown)" :key="entry.id" :data-article="entry.id">
                  <a :href="'index.php?page=kb&id=' + entry.id" class="block px-4 py-3 hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click.exact.prevent="flow.open(entry.id)">
                    <span class="flex items-center gap-2">
                      <span class="min-w-0 break-words font-semibold text-highlighted">{{ entry.label }}</span>
                      <UBadge v-if="entry.newUntil > now" variant="soft" size="md">{{ t.new }}</UBadge>
                      <UIcon v-if="state.live.locks[entry.id]" data-lock name="i-lucide-lock" class="size-4 text-warning shrink-0" role="img" :aria-label="lockText(state.live.locks[entry.id])" :title="lockText(state.live.locks[entry.id])" />
                      <UIcon v-if="state.live.viewers[entry.id]" data-viewers name="i-lucide-eye" class="size-4 text-muted shrink-0" role="img" :aria-label="viewersText(state.live.viewers[entry.id])" :title="viewersText(state.live.viewers[entry.id])" />
                    </span>
                    <span v-if="entry.excerpt" class="mt-0.5 text-muted line-clamp-2 break-words">{{ entry.excerpt }}</span>
                    <span class="flex flex-wrap items-center gap-x-4 gap-y-1 mt-1.5 text-sm text-muted">
                      <span class="inline-flex items-center gap-1"><UIcon name="i-lucide-folder" class="size-4 shrink-0" />{{ entry.category || t.kb_uncategorized }}</span>
                      <span v-if="entry.author" class="inline-flex items-center gap-1"><UIcon name="i-lucide-user-round" class="size-4 shrink-0" />{{ entry.author }}</span>
                      <span v-if="entry.updatedDay">{{ t.kb_modified_on.replace('%s', () => entry.updatedDay) }}</span>
                      <span v-else-if="entry.createdDay">{{ t.kb_created_on.replace('%s', () => entry.createdDay) }}</span>
                      <span v-if="entry.commentsCount" class="inline-flex items-center gap-1" :title="t.kb_comments"><UIcon name="i-lucide-message-square" class="size-4" role="img" :aria-label="t.kb_comments" />{{ entry.commentsCount }}</span>
                      <span v-if="entry.itemsCount" class="inline-flex items-center gap-1" :title="t.kb_associated_items"><UIcon name="i-lucide-key-round" class="size-4" role="img" :aria-label="t.kb_associated_items" />{{ entry.itemsCount }}</span>
                      <span v-if="entry.files.length" class="inline-flex items-center gap-1" :title="t.attached_files"><UIcon name="i-lucide-paperclip" class="size-4" role="img" :aria-label="t.attached_files" />{{ entry.files.length }}</span>
                    </span>
                  </a>
                </li>
              </ul>
              <div v-else id="no-match" class="px-4 py-14 text-center">
                <UIcon name="i-lucide-search-x" class="size-12 text-dimmed mx-auto" />
                <p class="mt-3 mb-4 text-muted">{{ t.kb_no_match }}</p>
                <UButton size="lg" color="neutral" variant="outline" class="min-h-11" @click="clear">{{ t.favorites_clear_search }}</UButton>
              </div>
              <div v-if="found.length > shown" class="mt-4 text-center">
                <UButton id="more" size="lg" class="min-h-11" color="neutral" variant="outline" @click="shown += PAGE">{{ t.item_view_show_more }}</UButton>
              </div>
            </div>
          </div>
        </div>
      </main>
    </div>

    <UModal :open="leaving" :title="t.vault_leave_question" :description="t.vault_leave_help" :close="false" @update:open="open => { if (!open) answer(false) }">
      <template #footer>
        <UButton id="leave-stay" size="lg" class="min-h-11" autofocus @click="answer(false)">{{ t.vault_leave_stay }}</UButton>
        <UButton id="leave-yes" size="lg" color="error" variant="outline" class="min-h-11" @click="answer(true)">{{ t.vault_leave }}</UButton>
      </template>
    </UModal>
    <UModal :open="state.dialog !== null" :title="t.delete" :description="question" :close="false" @update:open="open => { if (!open) flow.closeDialog() }">
      <template #footer>
        <UButton id="d-cancel" size="lg" color="neutral" variant="ghost" class="min-h-11" autofocus :disabled="state.dialog?.busy" @click="flow.closeDialog()">{{ t.cancel }}</UButton>
        <UButton id="d-ok" size="lg" color="error" class="min-h-11" :loading="state.dialog?.busy" @click="flow.confirmDeletion()">{{ t.delete }}</UButton>
      </template>
    </UModal>
  </UApp>
</template>
