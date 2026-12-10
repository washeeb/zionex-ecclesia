import { useEffect, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import type { Labels } from '../types'

// Printing labels and member cards from the browser: the sheet is put beside the app, the app is hidden while the
// printer dialog is open, and the sheet is taken away afterwards. Labels are 62 × 30 mm, one to a page, which suits
// the common label printers (Brother QL, DYMO) and still prints, one per sheet, on any other printer.
const STYLE = `
.zoe-sheet { display: none; }
@media print {
  body.zoe-printing > *:not(.zoe-sheet) { display: none !important; }
  body.zoe-printing > .zoe-sheet { display: block; }
  .zoe-label { width: 62mm; height: 30mm; padding: 2mm 3mm; box-sizing: border-box; page-break-after: always; break-after: page; overflow: hidden;
    font-family: "Segoe UI", Arial, sans-serif; color: #000; display: flex; flex-direction: column; justify-content: space-between; }
  .zoe-label .big { font-size: 15pt; font-weight: 700; line-height: 1.1; }
  .zoe-label .code { font-size: 20pt; font-weight: 800; letter-spacing: 2pt; }
  .zoe-label .small { font-size: 7.5pt; }
  .zoe-label .warn { font-size: 8.5pt; font-weight: 700; border: 1pt solid #000; padding: 0 2pt; }
  .zoe-label .row { display: flex; justify-content: space-between; align-items: flex-end; gap: 2mm; }
  .zoe-card { width: 85.6mm; height: 54mm; padding: 4mm; box-sizing: border-box; border: 0.3mm solid #999; border-radius: 3mm; display: flex; gap: 3mm;
    font-family: "Segoe UI", Arial, sans-serif; color: #000; page-break-after: always; break-after: page; }
  .zoe-card img.qr { width: 30mm; height: 30mm; }
  .zoe-card img.face { width: 18mm; height: 22mm; object-fit: cover; }
}
@page { margin: 0; }
`

/** Puts the sheet beside the app, prints it, then calls onDone. */
export function PrintSheet({ children, onDone }: { children: ReactNode; onDone: () => void }) {
  useEffect(() => {
    const style = document.createElement('style')
    style.textContent = STYLE
    document.head.appendChild(style)
    document.body.classList.add('zoe-printing')
    const done = () => onDone()
    window.addEventListener('afterprint', done)
    // Give the photos and QR code a moment to load before the printer dialog opens.
    const t = window.setTimeout(() => window.print(), 300)
    return () => {
      window.clearTimeout(t)
      window.removeEventListener('afterprint', done)
      document.body.classList.remove('zoe-printing')
      style.remove()
    }
  }, [onDone])
  return createPortal(<div className="zoe-sheet">{children}</div>, document.body)
}

/** A label for each child (name, room, code, allergies) and one for the parent (the code and the children's names). */
export function ChildLabels({ labels }: { labels: Labels }) {
  return (
    <>
      {labels.children.map((c, i) => (
        <div key={i} className="zoe-label">
          <div className="row"><span className="big">{c.name}</span><span className="code">{c.code}</span></div>
          {c.allergies && <div className="warn">Allergies: {c.allergies}</div>}
          <div className="row small"><span>{c.room}</span><span>{labels.service} · {c.at}</span></div>
        </div>
      ))}
      {labels.parent.code && (
        <div className="zoe-label">
          <div className="row"><span className="big">Parent's tag</span><span className="code">{labels.parent.code}</span></div>
          <div className="small">For {labels.parent.children.join(', ')}. Show this tag to collect them.</div>
          <div className="small">{labels.assembly} · {labels.service}</div>
        </div>
      )}
    </>
  )
}

export type CardData = { name: string; reference: string; assembly: string; church: string; photo: string | null; qr: string }

/** The member card: scanned at check-in. */
export function MemberCard({ card }: { card: CardData }) {
  return (
    <div className="zoe-card">
      <img className="qr" src={card.qr} alt="" />
      <div style={{ display: 'flex', flexDirection: 'column', justifyContent: 'space-between' }}>
        <div style={{ fontSize: '8pt' }}>{card.church}</div>
        <div>
          <div style={{ fontSize: '13pt', fontWeight: 700 }}>{card.name}</div>
          <div style={{ fontSize: '10pt' }}>{card.reference}</div>
          <div style={{ fontSize: '8pt' }}>{card.assembly}</div>
        </div>
        {card.photo && <img className="face" src={card.photo} alt="" />}
      </div>
    </div>
  )
}
