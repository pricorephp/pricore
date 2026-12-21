import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

/* eslint-disable @typescript-eslint/no-explicit-any */

const spec = JSON.parse(readFileSync(fileURLToPath(new URL('../public/openapi.json', import.meta.url)), 'utf8'))
const baseUrl: string = spec.servers[0].url

/** The reference pages, in sidebar order, with the OpenAPI tags each one covers. */
export const resources = [
  { slug: 'user', title: 'User', tags: ['User', 'UserToken'], description: 'Your profile, organizations and personal access tokens.' },
  { slug: 'organizations', title: 'Organizations', tags: ['Organization'], description: 'List, create, update and delete organizations.' },
  { slug: 'members', title: 'Members', tags: ['Member', 'Invitation'], description: 'Manage the members of an organization and their invitations.' },
  { slug: 'repositories', title: 'Repositories', tags: ['Repository'], description: 'Connect Git repositories, change their settings and start syncs.' },
  { slug: 'packages', title: 'Packages', tags: ['Package', 'PackageVersion'], description: 'List and delete packages and their versions.' },
  { slug: 'mirrors', title: 'Mirrors', tags: ['Mirror'], description: 'Add, sync and remove registry mirrors.' },
  { slug: 'tokens', title: 'Tokens', tags: ['Token'], description: 'Manage the access tokens of an organization.' },
]

const resolve = (value: any): any =>
  value?.$ref ? value.$ref.slice(2).split('/').reduce((node: any, key: string) => node[key], spec) : value

const nonNull = (schema: any): any => {
  const resolved = resolve(schema)
  const variants = resolved?.anyOf ?? resolved?.oneOf

  return variants ? nonNull(variants.find((variant: any) => variant.type !== 'null')) : resolved
}

function typeOf(schema: any): string {
  const inner = nonNull(schema)

  if (inner.enum) {
    return inner.enum.map((value: string) => `\`${value}\``).join(', ')
  }

  const type = [inner.type].flat().find((name: string) => name !== 'null') ?? 'any'
  const nullable = [inner.type].flat().includes('null') || resolve(schema).anyOf?.some((variant: any) => variant.type === 'null')
  const limits = [
    inner.format,
    inner.minLength && `min. ${inner.minLength} characters`,
    inner.maxLength && `max. ${inner.maxLength} characters`,
    inner.maxItems && `max. ${inner.maxItems} items`,
    nullable && 'or `null`',
  ].filter(Boolean)
  const name = type === 'array' && inner.items ? `array of ${nonNull(inner.items).enum ? 'values: ' : ''}${typeOf(inner.items)}` : type

  return [name, ...limits].join(', ')
}

const examples: Record<string, unknown> = {
  uuid: '0198f3a2-7c41-7e0b-9d53-1f6a2b8c4e10',
  name: 'acme/billing',
  slug: 'acme',
  email: 'robin@example.com',
  url: 'https://satis.example.com',
  repo_identifier: 'acme/billing',
  repoIdentifier: 'acme/billing',
  version: '1.4.0',
  latestVersion: '1.4.0',
  default_branch: 'main',
  defaultBranch: 'main',
  description: 'Invoices and subscriptions',
  type: 'library',
  provider: 'github',
  providerLabel: 'GitHub',
  syncStatusLabel: 'OK',
  packagePaths: 'packages/billing',
  tagFormat: '{package}@{version}',
  webhookUrl: 'https://pricore.example.com/webhooks/github/0198f3a2-7c41-7e0b-9d53-1f6a2b8c4e10',
  webhookSecret: 'whsec_example',
  plainToken: 'YOUR_NEW_TOKEN',
  repositoryName: 'billing',
  avatar: 'https://example.com/avatar.png',
  composerRepositoryUrl: 'https://pricore.example.com/acme',
  invitedByName: 'Alex Moreau',
  status: 'pending',
  scopes: 'composer',
  visibility: 'private',
  repositoryIdentifier: 'acme/billing',
  repositoryProvider: 'github',
  sourcePath: 'packages/billing',
  mirrorName: 'Internal Satis',
  normalizedVersion: '1.4.0.0',
  sourceUrl: 'https://github.com/acme/billing.git',
  sourceReference: '4f2a9c1e7b3d5a60c8e9f1b2d3a4c5e6f7a8b9c0',
  sourceTag: 'v1.4.0',
  commitUrl: 'https://github.com/acme/billing/commit/4f2a9c1e7b3d5a60c8e9f1b2d3a4c5e6f7a8b9c0',
  tagUrl: 'https://github.com/acme/billing/tree/v1.4.0',
}

function example(schema: any, key = '', depth = 0): unknown {
  const inner = nonNull(schema)
  const type = [inner?.type].flat().find((name: string) => name !== 'null')

  if (inner?.enum) return inner.enum[0]
  if (type === 'object' || inner?.properties) {
    return depth > 3
      ? {}
      : Object.fromEntries(Object.entries(inner.properties ?? {}).map(([name, value]) => [name, example(value, name, depth + 1)]))
  }
  if (type === 'array') return inner.items && key !== 'links' ? [example(inner.items, key, depth + 1)] : []
  if (type === 'boolean') return true
  if (type === 'integer' || type === 'number') return 1
  if (key in examples) return examples[key]
  if (/At$|_at$/.test(key)) return '2026-12-01T09:30:00+00:00'
  if (/uuid/i.test(key)) return examples.uuid

  return '…'
}

/** A name fitting the resource, since "name" means something else for each of them. */
const resourceNames: Record<string, string> = {
  user: 'Robin Vale',
  organizations: 'Acme',
  members: 'Robin Vale',
  repositories: 'billing',
  packages: 'acme/billing',
  mirrors: 'Internal Satis',
  tokens: 'GitHub Actions',
}

const json = (value: unknown): string => JSON.stringify(value, null, 2)
const cell = (value: string): string => value.replace(/\|/g, '\\|').replace(/\s*\n\s*/g, ' ')

function fieldTable(schema: any): string {
  const { properties = {}, required = [] } = resolve(schema)

  return [
    '| Field | Type | Required |',
    '|-------|------|----------|',
    ...Object.entries<any>(properties).map(
      ([name, value]) =>
        `| \`${name}\` | ${cell([typeOf(value), resolve(value).description ?? value.description].filter(Boolean).join('. '))} | ${required.includes(name) ? 'Yes' : 'No'} |`,
    ),
  ].join('\n')
}

function renderOperation(path: string, method: string, operation: any): string {
  const parts = [
    `## ${operation.summary}`,
    `<div class="endpoint" v-pre><span class="method ${method}">${method.toUpperCase()}</span><span class="path">${path}</span></div>`,
  ]

  if (operation.description) parts.push(operation.description)

  const query = (operation.parameters ?? []).map(resolve).filter((parameter: any) => parameter.in === 'query')

  if (query.length) {
    parts.push(
      '**Query parameters**',
      ['| Parameter | Type |', '|-----------|------|', ...query.map((p: any) => `| \`${p.name}\` | ${cell(typeOf(p.schema))} |`)].join('\n'),
    )
  }

  const body = operation.requestBody && resolve(operation.requestBody).content['application/json']?.schema

  if (body) {
    parts.push('**Request body**', fieldTable(body))
  }

  const [status, response] = Object.entries<any>(operation.responses).find(([code]) => code.startsWith('2'))!
  const schema = resolve(response).content?.['application/json']?.schema

  if (!schema) {
    parts.push(`Responds with \`${status}\` and no content.`)
  } else if (resolve(schema).properties?.meta) {
    parts.push(
      `**Response** \`${status}\`, [paginated](/api/#pagination). Each item in \`data\`:`,
      `\`\`\`json\n${json(example(resolve(schema).properties.data.items))}\n\`\`\``,
    )
  } else {
    parts.push(`**Response** \`${status}\``, `\`\`\`json\n${json(example(schema))}\n\`\`\``)
  }

  return parts.join('\n\n')
}

export function renderResource({ slug, title, tags, description }: (typeof resources)[number]): string {
  examples.name = resourceNames[slug]
  examples.url = slug === 'mirrors' ? 'https://satis.example.com' : 'https://github.com/acme/billing'

  const order = ['get', 'post', 'patch', 'delete']
  const operations = Object.entries<any>(spec.paths)
    .flatMap(([path, methods]) => Object.entries<any>(methods).map(([method, operation]) => ({ path, method, operation })))
    .filter(({ operation }) => tags.includes(operation.tags[0]))
    .sort(
      (a, b) =>
        tags.indexOf(a.operation.tags[0]) - tags.indexOf(b.operation.tags[0]) ||
        a.path.split('/').length - b.path.split('/').length ||
        order.indexOf(a.method) - order.indexOf(b.method),
    )

  return [
    `# ${title}`,
    `${description} Paths are relative to \`${baseUrl}\`. See the [REST API overview](/api/) for authentication, pagination and errors.`,
    ...operations.map(({ path, method, operation }) => renderOperation(path, method, operation)),
  ].join('\n\n')
}
