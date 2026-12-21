<script setup lang="ts">
import { withBase } from 'vitepress'

const tasks = [
  {
    title: 'Set up Pricore',
    links: [
      { text: 'Quickstart', link: '/getting-started/quickstart' },
      { text: 'Run it in production with Docker', link: '/self-hosting/docker' },
      { text: 'Move from Satis, Private Packagist or Repman', link: '/migrate/' },
    ],
  },
  {
    title: 'Publish packages',
    links: [
      { text: 'Connect a Git repository', link: '/guide/repositories' },
      { text: 'Publish from a monorepo', link: '/guide/monorepos' },
      { text: 'Upload a zip from CI', link: '/guide/ci#publishing-a-package' },
    ],
  },
  {
    title: 'Install packages',
    links: [
      { text: 'Create a token and configure Composer', link: '/guide/tokens' },
      { text: 'Install in CI', link: '/guide/ci' },
      { text: 'Mirror Packagist', link: '/guide/registry-mirrors#mirroring-packagist' },
    ],
  },
  {
    title: 'Keep it running',
    links: [
      { text: 'Update to a new version', link: '/self-hosting/updating' },
      { text: 'Back up and restore', link: '/self-hosting/backups' },
      { text: 'Solve a problem', link: '/troubleshooting' },
    ],
  },
]
</script>

<template>
  <div class="docs-home">
    <header>
      <h1>Pricore documentation</h1>
      <p>
        Pricore is an open-source private Composer registry. Connect your Git repositories, and your
        projects install private packages with a normal <code>composer require</code>.
      </p>
      <div class="actions">
        <a class="primary" :href="withBase('/getting-started/quickstart')">Start with the quickstart</a>
        <a :href="withBase('/getting-started/introduction')">How Pricore works</a>
      </div>
    </header>

    <Screenshot
      name="packages"
      alt="The Packages page of an organization, listing private packages with their repository and latest version"
    />

    <div class="tasks">
      <section v-for="task in tasks" :key="task.title">
        <h2>{{ task.title }}</h2>
        <ul>
          <li v-for="link in task.links" :key="link.link">
            <a :href="withBase(link.link)">{{ link.text }}</a>
          </li>
        </ul>
      </section>
    </div>

    <p class="reference">
      Looking something up? Go to the
      <a :href="withBase('/getting-started/configuration')">configuration variables</a>, the
      <a :href="withBase('/api/')">REST API</a> or the
      <a :href="withBase('/reference/commands')">commands</a>.
    </p>
  </div>
</template>
