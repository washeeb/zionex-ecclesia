/**
 * Print a simple sheet (an order of service, a rota) from a hidden frame on the page: no pop-up window, which
 * browsers may block. Built from elements, so no text can turn into markup. Every sheet says which church it is from
 * (its name and code) and when it was printed.
 */
let church = { name: '', code: '' }

/** The church whose sheets these are (set by the back office frame when it loads). */
export function setSheetChurch(name: string, code: string) {
  church = { name, code }
}

export function printSheet(title: string, lines: string[], head: string[], rows: string[][]) {
  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.title = title
  Object.assign(frame.style, { position: 'fixed', width: '0', height: '0', border: '0', right: '0', bottom: '0' })
  document.body.append(frame)
  const w = frame.contentWindow
  const doc = frame.contentDocument
  if (!w || !doc) { frame.remove(); return }
  doc.title = title
  const style = doc.createElement('style')
  style.textContent = 'body{font:13px system-ui,sans-serif;margin:24px;color:#111}h1{font-size:20px;margin:0 0 6px}p{margin:2px 0}'
    + 'table{border-collapse:collapse;width:100%;margin-top:14px}th,td{border-bottom:1px solid #ccc;padding:6px 8px;text-align:left;vertical-align:top}th{font-weight:600}'
  doc.head.append(style)
  const el = (tag: string, text: string, parent: HTMLElement) => { const e = doc.createElement(tag); e.textContent = text; parent.append(e); return e }
  if (church.name) el('p', church.code ? `${church.name} · ${church.code}` : church.name, doc.body)
  el('h1', title, doc.body)
  for (const l of lines) if (l) el('p', l, doc.body)
  el('p', `Printed ${new Date().toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}`, doc.body)
  const table = doc.createElement('table')
  const tr = doc.createElement('tr')
  for (const h of head) el('th', h, tr)
  table.append(tr)
  for (const r of rows) {
    const row = doc.createElement('tr')
    for (const c of r) el('td', c, row)
    table.append(row)
  }
  doc.body.append(table)
  w.addEventListener('afterprint', () => frame.remove())
  setTimeout(() => frame.remove(), 120000)
  w.focus()
  w.print()
}
