<script setup>
import { computed } from 'vue'
import RichContent from './RichContent.vue'
import { LIMITS } from './flow.js'
import { sizeText } from '../shared/text.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const t = config.texts
const article = computed(() => props.state.article)
const lock = computed(() => props.state.live.locks[article.value.id])
const viewers = computed(() => props.state.live.viewers[article.value.id])
const fileUrl = id => 'sources/kb.queries.php?' + new URLSearchParams({ type: 'download_attachment', attachment_id: id, key: config.sessionKey })
</script>

<template>
  <article id="article" class="max-w-4xl mx-auto px-4 sm:px-6 py-5">
    <div class="flex items-center gap-1 mb-3">
      <UButton id="back" color="neutral" variant="ghost" size="lg" class="min-h-11 -ms-3" icon="i-lucide-arrow-left" @click="flow.backToList()">{{ t.vault_back }}</UButton>
      <span class="flex-1" />
      <UButton v-if="article.canEdit" id="edit" size="lg" class="min-h-11" icon="i-lucide-pencil" :disabled="Boolean(lock)" @click="flow.edit(article.id)">{{ t.edit }}</UButton>
      <UButton v-if="article.canDelete" id="delete" icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :disabled="Boolean(lock)" :aria-label="t.delete" :title="t.delete" @click="flow.askDeletion('article', article.id)" />
    </div>

    <div class="rounded-xl border border-default bg-default px-4 sm:px-8 py-6">
      <h1 id="article-label" class="text-2xl sm:text-3xl font-bold text-highlighted break-words">{{ article.label }}</h1>
      <p id="article-meta" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-muted">
        <UBadge color="neutral" variant="subtle" size="lg" icon="i-lucide-folder">{{ article.category || t.kb_uncategorized }}</UBadge>
        <span v-if="article.author">{{ t.kb_created_by }} {{ article.author }}</span>
        <span v-if="article.created">{{ t.kb_created_on.replace('%s', () => article.created) }}</span>
        <span v-if="article.updated">{{ t.kb_modified_on.replace('%s', () => article.updated) }}</span>
      </p>
      <p v-if="lock || viewers" class="mt-3 flex flex-wrap gap-2" aria-live="polite">
        <UBadge v-if="lock" id="article-lock" color="warning" variant="subtle" size="lg" icon="i-lucide-lock">{{ t.ws_being_edited_by }} {{ lock }}</UBadge>
        <UBadge v-if="viewers" id="article-viewers" color="neutral" variant="subtle" size="lg" icon="i-lucide-users-round">{{ t.kb_viewed_by }} {{ viewers.join(', ') }}</UBadge>
      </p>
      <hr class="my-5 border-default">
      <RichContent v-if="article.html" id="article-content" :html="article.html" class="text-base text-default" />
      <p v-else class="text-muted">{{ t.kb_empty_description }}</p>
    </div>

    <section v-if="article.files.length" id="article-files" class="mt-6">
      <h2 class="mb-2 font-semibold text-highlighted">{{ t.attached_files }}</h2>
      <ul class="grid gap-2 sm:grid-cols-2">
        <li v-for="file in article.files" :key="file.id">
          <a :href="fileUrl(file.id)" class="flex items-center gap-3 min-h-12 rounded-lg border border-default bg-default px-3 py-2 hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary">
            <UIcon name="i-lucide-paperclip" class="size-5 shrink-0 text-muted" />
            <span class="flex-1 min-w-0 truncate text-highlighted" :title="file.name">{{ file.name }}</span>
            <span class="text-sm text-muted shrink-0">{{ sizeText(file.size) }}</span>
          </a>
        </li>
      </ul>
    </section>

    <section v-if="article.items.length" id="article-items" class="mt-6">
      <h2 class="mb-2 font-semibold text-highlighted">{{ t.kb_associated_items }}</h2>
      <ul class="flex flex-wrap gap-2">
        <li v-for="item in article.items" :key="item.id" class="min-w-0">
          <UButton :to="`index.php?page=items&group=${item.folder}&id=${item.id}`" size="lg" class="min-h-11 max-w-full" color="neutral" variant="outline" icon="i-lucide-key-round"><span class="truncate">{{ item.label }}</span></UButton>
        </li>
      </ul>
    </section>

    <section v-if="article.comments || article.thread.length" id="article-comments" class="mt-6 pb-6">
      <h2 class="mb-2 font-semibold text-highlighted">{{ t.kb_comments }} ({{ article.thread.length }})</h2>
      <p v-if="!article.thread.length" class="mb-3 text-muted">{{ t.kb_no_comments }}</p>
      <ul v-else class="mb-4 space-y-3">
        <li v-for="comment in article.thread" :key="comment.id" :data-comment="comment.id" class="rounded-xl border border-default bg-default ps-4 pe-2 pt-1 pb-3">
          <div class="flex items-center gap-2 min-h-11">
            <p class="flex-1 min-w-0"><span class="font-medium text-highlighted">{{ comment.author }}</span> <span class="text-sm text-muted">{{ comment.date }}</span></p>
            <UButton v-if="comment.canDelete" icon="i-lucide-trash-2" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.delete" :title="t.delete" @click="flow.askDeletion('comment', comment.id)" />
          </div>
          <RichContent :html="comment.html" class="pe-2" />
        </li>
      </ul>
      <form v-if="article.canComment" @submit.prevent="flow.addComment()">
        <UTextarea id="comment" v-model="state.comment" size="xl" class="w-full" :rows="3" autoresize :maxrows="12" :maxlength="LIMITS.comment" :placeholder="t.kb_comment_placeholder" :aria-label="t.kb_add_comment" />
        <UButton id="send-comment" type="submit" size="lg" class="mt-2 min-h-11" icon="i-lucide-send" :loading="state.commenting" :disabled="!state.comment.trim()">{{ t.kb_add_comment }}</UButton>
      </form>
      <p v-else class="text-muted">{{ t.kb_comments_closed }}</p>
    </section>
  </article>
</template>
