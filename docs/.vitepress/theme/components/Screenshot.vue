<script setup lang="ts">
import { withBase } from 'vitepress'

defineProps<{ name: string; alt: string; width?: number; height?: number }>()
</script>

<template>
  <figure class="screenshot">
    <img
      v-for="theme in ['light', 'dark']"
      :key="theme"
      :class="`only-${theme}`"
      :src="withBase(`/images/${name}-${theme}.webp`)"
      :alt="alt"
      :width="width ?? 1800"
      :height="height ?? 1140"
      loading="lazy"
    />
  </figure>
</template>
