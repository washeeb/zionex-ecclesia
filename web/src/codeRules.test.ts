import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

function files(dir: string): string[] {
  return readdirSync(dir).flatMap((f) => {
    const p = join(dir, f)
    return statSync(p).isDirectory() ? files(p) : /\.(ts|tsx)$/.test(f) && !f.endsWith('.test.ts') ? [p] : []
  })
}

describe('code rules', () => {
  // ${…} works only inside backticks; in 'quotes' or "quotes" it is sent literally (CSS-in-JS then drops the property).
  it('never puts ${ inside single or double quotes', () => {
    const bad = files(join(__dirname)).flatMap((f) => readFileSync(f, 'utf8').split('\n').map((line, i) => ({ f, i, line }))
      .filter(({ line }) => /'[^'`]*\$\{[^']*'|"[^"`]*\$\{[^"]*"/.test(line.replace(/`[^`]*`/g, '``'))))
    expect(bad.map(({ f, i }) => `${f}:${i + 1}`)).toEqual([])
  })

  // "1 passkey", "3 passkeys": never "passkey(s)" in what people read (the Suite has the same rule, 2027-01-25).
  it('never writes word(s) in text', () => {
    const bad = files(join(__dirname)).flatMap((f) => readFileSync(f, 'utf8').split('\n').map((line, i) => ({ f, i, line })))
      .filter(({ line }) => !/^\s*(\/\/|\*|\/\*)/.test(line) && /(^|[\s>'"`{])[a-z]{3,}\((s|es|ies)\)( [a-z]|[.,:;!?'"`<])/.test(line))
    expect(bad.map(({ f, i }) => `${f}:${i + 1}`)).toEqual([])
  })

  it('keeps colours from the theme, not scattered hex values', () => {
    const allowed = ['theme.ts']
    const bad = files(join(__dirname)).filter((f) => !allowed.some((a) => f.endsWith(a)))
      .filter((f) => /#[0-9A-Fa-f]{6}\b/.test(readFileSync(f, 'utf8').replace(/'#fff'/g, '')))
    expect(bad).toEqual([])
  })
})
