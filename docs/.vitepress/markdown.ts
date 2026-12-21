import type { MarkdownRenderer } from 'vitepress'

const MAX_STACKED_COLUMNS = 4

/**
 * Prepares tables for small screens: narrow ones get their column names on each
 * cell so they can be stacked, wide ones scroll. Long variable names may wrap
 * after an underscore.
 */
export function tablesPlugin(md: MarkdownRenderer): void {
  md.core.ruler.push('responsive-tables', ({ tokens }) => {
    let table: (typeof tokens)[number] | null = null
    let columns: string[] = []
    let column = 0

    tokens.forEach((token, index) => {
      if (token.type === 'table_open') {
        table = token
        columns = []
      } else if (token.type === 'th_open') {
        columns.push(tokens[index + 1].content.replace(/`/g, ''))
      } else if (token.type === 'thead_close') {
        table?.attrJoin('class', columns.length > MAX_STACKED_COLUMNS ? 'is-wide' : 'is-stacked')
      } else if (token.type === 'tr_open') {
        column = 0
      } else if (token.type === 'td_open') {
        if (columns[column]) {
          token.attrSet('data-label', columns[column])
        }
        column++
      }
    })
  })

  const renderCode = md.renderer.rules.code_inline!

  md.renderer.rules.code_inline = (tokens, index, options, env, self) => {
    const html = renderCode(tokens, index, options, env, self)

    return /^[A-Z][A-Z0-9_]{16,}$/.test(tokens[index].content) ? html.replace(/_/g, '_<wbr>') : html
  }
}
