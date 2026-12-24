<script setup>
// Frame of a page next to the passwords: its bar, its title and its content.
import AppBar from './AppBar.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  // Name of the page in its address
  page: { type: String, required: true },
  title: { type: String, required: true }
})
props.shell.toast = useToast()
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" :page="page" :title="title" />

      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 py-5">
          <h1 class="text-2xl font-bold text-highlighted">{{ title }}</h1>
          <slot />
        </div>
      </main>
    </div>
  </UApp>
</template>
