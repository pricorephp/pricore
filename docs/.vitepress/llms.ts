import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import type { SiteConfig } from 'vitepress'
import { renderResource, resources } from './openapi.ts'

interface SidebarItem {
  text: string
  link?: string
  items?: SidebarItem[]
}

const flatten = (items: SidebarItem[]): SidebarItem[] =>
  items.flatMap((item) => [...(item.link ? [item] : []), ...flatten(item.items ?? [])])

function readPage(srcDir: string, link: string): { description: string; content: string } {
  const resource = resources.find(({ slug }) => link === `/api/rest/${slug}`)

  if (resource) {
    return { description: resource.description, content: renderResource(resource) }
  }

  const base = join(srcDir, link)
  const file = link.endsWith('/') ? join(base, 'index.md') : `${base}.md`

  if (!existsSync(file)) {
    throw new Error(`The sidebar links to ${link}, but ${file} does not exist.`)
  }

  const [, frontmatter = '', content] = readFileSync(file, 'utf8').match(/^(?:---\n([\s\S]*?)\n---\n)?([\s\S]*)$/)!

  return { description: frontmatter.match(/^description: (.*)$/m)?.[1] ?? '', content: content.trim() }
}

/** Writes llms.txt, an index of the docs for AI tools, and llms-full.txt with every page. */
export function writeLlmsFiles(site: SiteConfig, sidebar: SidebarItem[], hostname: string): void {
  const intro = '# Pricore\n\n> Open-source private Composer registry for teams.'
  const full = [intro]

  const index = sidebar.map((section) => {
    const links = flatten(section.items ?? []).map(({ text, link }) => {
      const { description, content } = readPage(site.srcDir, link!)
      full.push(`<!-- ${hostname}${link} -->\n\n${content}`)

      return `- [${text}](${hostname}${link})${description && `: ${description}`}`
    })

    return `## ${section.text}\n\n${links.join('\n')}`
  })

  writeFileSync(join(site.outDir, 'llms.txt'), `${[intro, ...index].join('\n\n')}\n`)
  writeFileSync(join(site.outDir, 'llms-full.txt'), `${full.join('\n\n---\n\n')}\n`)
}
