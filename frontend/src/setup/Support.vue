<script setup>
// Plain links: nothing is loaded from these sites, and nothing is counted
const LINKS = [
  { id: 'star', name: 'Star it on GitHub', icon: 'i-lucide-star', to: 'https://github.com/nilsteampassnet/TeamPass' },
  { id: 'review', name: 'Review it on AlternativeTo', icon: 'i-lucide-thumbs-up', to: 'https://alternativeto.net/software/teampass/about/' }
]
</script>

<template>
  <section aria-labelledby="support-title" class="flex gap-4 rounded-xl border border-primary/30 bg-primary/10 p-5 sm:p-6">
    <UIcon name="i-lucide-heart" class="hidden sm:block size-8 shrink-0 text-primary" />
    <div>
      <h2 id="support-title" class="text-lg font-semibold text-highlighted">TeamPass is useful to you?</h2>
      <p class="mt-1">It is free and open source. A star or a review takes a minute, and helps other administrators find it.</p>
      <div class="mt-4 flex flex-wrap gap-3">
        <UButton v-for="link in LINKS" :id="link.id" :key="link.id" size="xl" color="neutral" variant="outline" class="min-h-11" :icon="link.icon" :to="link.to" target="_blank">{{ link.name }}</UButton>
      </div>
      <p class="mt-4 text-sm">The news are on <ULink href="https://teampass.net" target="_blank" class="underline text-primary">teampass.net</ULink>.</p>
    </div>
  </section>
</template>
