import { defineConfig, type HeadConfig } from 'vitepress'
import { tablesPlugin } from './markdown.ts'
import { resources } from './openapi.ts'
import { writeLlmsFiles } from './llms.ts'

const hostname = 'https://docs.pricore.dev'

const sidebar = [
  {
    text: 'Start',
    items: [
      { text: 'How Pricore works', link: '/getting-started/introduction' },
      { text: 'Quickstart', link: '/getting-started/quickstart' },
      { text: 'Installation', link: '/getting-started/' },
      {
        text: 'Migrate to Pricore',
        link: '/migrate/',
        collapsed: true,
        items: [
          { text: 'From Satis', link: '/migrate/satis' },
          { text: 'From Private Packagist', link: '/migrate/private-packagist' },
          { text: 'From Repman', link: '/migrate/repman' },
        ],
      },
    ],
  },
  {
    text: 'Publish',
    items: [
      { text: 'Packages', link: '/guide/packages' },
      { text: 'Repositories', link: '/guide/repositories' },
      { text: 'Monorepos', link: '/guide/monorepos' },
      { text: 'SSH keys', link: '/guide/ssh-keys' },
      { text: 'Registry mirrors', link: '/guide/registry-mirrors' },
    ],
  },
  {
    text: 'Install',
    items: [
      { text: 'Access tokens', link: '/guide/tokens' },
      { text: 'CI and update bots', link: '/guide/ci' },
      { text: 'Dist archives', link: '/guide/dist-mirroring' },
      { text: 'Projects', link: '/guide/projects' },
      { text: 'Security auditing', link: '/guide/security-auditing' },
    ],
  },
  {
    text: 'Manage',
    items: [
      { text: 'Organizations', link: '/guide/organizations' },
      { text: 'Account security', link: '/guide/account-security' },
      { text: 'MCP server', link: '/guide/mcp' },
    ],
  },
  {
    text: 'Self-host',
    items: [
      { text: 'Overview', link: '/self-hosting/' },
      { text: 'Docker', link: '/self-hosting/docker' },
      { text: 'Without Docker', link: '/self-hosting/requirements' },
      { text: 'Configuration', link: '/getting-started/configuration' },
      { text: 'Updating', link: '/self-hosting/updating' },
      { text: 'Backups', link: '/self-hosting/backups' },
      { text: 'Troubleshooting', link: '/troubleshooting' },
      { text: 'Telemetry', link: '/self-hosting/telemetry' },
    ],
  },
  {
    text: 'Reference',
    items: [
      {
        text: 'REST API',
        link: '/api/',
        collapsed: true,
        items: resources.map(({ slug, title }) => ({ text: title, link: `/api/rest/${slug}` })),
      },
      { text: 'Composer API', link: '/api/composer' },
      { text: 'Webhooks', link: '/api/webhooks' },
      { text: 'Commands', link: '/reference/commands' },
    ],
  },
]

export default defineConfig({
  title: 'Pricore',
  titleTemplate: ':title | Pricore docs',
  description: 'Open-source private Composer registry for teams',
  lang: 'en',
  cleanUrls: true,
  lastUpdated: true,
  sitemap: { hostname },

  head: [
    ['link', { rel: 'icon', href: '/favicon.svg', type: 'image/svg+xml' }],
    ['meta', { name: 'theme-color', content: '#ff602e' }],
  ],

  markdown: {
    languageAlias: { caddyfile: 'nginx' },
    config: (md) => md.use(tablesPlugin),
  },

  transformPageData(pageData) {
    pageData.title = pageData.params?.title ?? pageData.title
    pageData.description = pageData.params?.description ?? pageData.description
  },

  transformHead({ pageData, title, description }): HeadConfig[] {
    if (pageData.isNotFound) {
      return []
    }

    const path = pageData.relativePath.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '')
    const url = `${hostname}/${path}`

    return [
      ['link', { rel: 'canonical', href: url }],
      ['meta', { property: 'og:type', content: 'website' }],
      ['meta', { property: 'og:site_name', content: 'Pricore docs' }],
      ['meta', { property: 'og:title', content: title }],
      ['meta', { property: 'og:description', content: description }],
      ['meta', { property: 'og:url', content: url }],
      ['meta', { property: 'og:image', content: `${hostname}/og-image.png` }],
      ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
    ]
  },

  buildEnd: (site) => writeLlmsFiles(site, sidebar, hostname),

  themeConfig: {
    logo: { light: '/wordmark.svg', dark: '/wordmark-dark.svg', alt: 'Pricore' },
    siteTitle: false,

    nav: [
      { text: 'Guide', link: '/getting-started/introduction', activeMatch: '^/(getting-started/(?!configuration)|guide|migrate)' },
      { text: 'Self-host', link: '/self-hosting/', activeMatch: '^/(self-hosting|getting-started/configuration|troubleshooting)' },
      { text: 'Reference', link: '/api/', activeMatch: '^/(api|reference)' },
      { text: 'Releases', link: 'https://pricore.dev/releases/' },
      { text: 'pricore.dev', link: 'https://pricore.dev' },
    ],

    sidebar,

    outline: { level: [2, 3] },

    socialLinks: [{ icon: 'github', link: 'https://github.com/pricorephp/pricore' }],

    search: {
      provider: 'local',
    },

    editLink: {
      pattern: ({ filePath }) =>
        filePath.startsWith('api/rest/')
          ? 'https://github.com/pricorephp/pricore/tree/main/app/Http/Controllers/Api/V1'
          : `https://github.com/pricorephp/pricore/edit/main/docs/${filePath}`,
      text: 'Edit this page on GitHub',
    },

    footer: {
      message: 'Released under the Apache 2.0 License.',
      copyright: 'Copyright 2024-present Pricore Contributors',
    },
  },
})
