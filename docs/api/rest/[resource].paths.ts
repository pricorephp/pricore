import { renderResource, resources } from '../../.vitepress/openapi'

export default {
  watch: ['../../public/openapi.json'],
  paths: () =>
    resources.map((resource) => ({
      params: { resource: resource.slug, title: `${resource.title} API`, description: resource.description },
      content: renderResource(resource),
    })),
}
