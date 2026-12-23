<script setup>
defineProps({ config: { type: Object, required: true } })
const rings = [250, 370, 490, 610, 730]
// Served by TeamPass, not by the build: its address is relative to the page
const defaultLogo = './assets/images/teampass-logo2-login.png'
</script>

<template>
  <aside
    class="relative overflow-hidden bg-brand-500 dark:bg-brand-900 text-white h-32 lg:h-auto bg-cover bg-center"
    :style="config.backgroundUrl ? { backgroundImage: `url(${JSON.stringify(config.backgroundUrl)})` } : undefined"
  >
    <svg v-if="!config.backgroundUrl" class="absolute inset-0 size-full" viewBox="0 0 600 800" preserveAspectRatio="xMidYMin slice" aria-hidden="true">
      <g fill="#29b6f6" fill-opacity=".17">
        <circle v-for="r in rings" :key="'a' + r" cx="0" cy="800" :r="r" />
        <circle v-for="r in rings" :key="'b' + r" cx="600" cy="800" :r="r" />
      </g>
    </svg>
    <div class="relative h-full flex items-center lg:items-start gap-4 px-6 lg:p-12">
      <span v-if="config.logoUrl" class="rounded-xl bg-white p-3 max-w-full">
        <img :src="config.logoUrl" alt="" class="max-h-20 lg:max-h-36 max-w-full object-contain">
      </span>
      <template v-else>
        <span class="grid place-items-center rounded-xl bg-white size-16 lg:size-20 shrink-0">
          <img :src="defaultLogo" alt="" class="size-11 lg:size-14 object-contain">
        </span>
        <!-- A custom background may be light: the name keeps its own backdrop -->
        <p class="text-2xl lg:text-4xl font-bold lg:mt-4" :class="config.backgroundUrl && 'rounded-lg bg-brand-900/80 px-3 py-1'">{{ config.toolName }}</p>
      </template>
    </div>
  </aside>
</template>
