<script setup lang="ts">
const steps = [
  { who: 'You', title: 'Push a tag', detail: 'git push origin v1.4.0' },
  { who: 'Git provider', title: 'Calls the webhook', detail: 'POST /webhooks/…' },
  { who: 'Pricore', title: 'Syncs the repository', detail: 'Reads composer.json, stores a zip' },
  { who: 'Your project', title: 'Installs the release', detail: 'composer update acme/billing' },
]
</script>

<template>
  <ol class="sync-flow">
    <li v-for="step in steps" :key="step.title" :class="{ 'is-pricore': step.who === 'Pricore' }">
      <span class="who">{{ step.who }}</span>
      <strong>{{ step.title }}</strong>
      <span class="detail">{{ step.detail }}</span>
    </li>
  </ol>
</template>
