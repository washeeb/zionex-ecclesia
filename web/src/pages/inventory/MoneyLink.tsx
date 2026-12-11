import { Checkbox, Field, Select } from '@fluentui/react-components'
import { useUi } from '../../components/ui'

/** Accounts and categories the person may record to (from the server), when the church accounts are licensed. */
export type MoneyOptions = { accounts: { id: string; name: string; unit: string | null }[]; expense: { id: string; name: string }[]; income: { id: string; name: string }[] }
export type Link = { on: boolean; account: string; category: string }

export const noLink: Link = { on: false, account: '', category: '' }

/** What to send with the step: the account and category, or nothing. */
export function linkBody(l: Link): { money_account_id: string | null; category_id: string | null } {
  return l.on ? { money_account_id: l.account || null, category_id: l.category || null } : { money_account_id: null, category_id: null }
}

export function checkLink(l: Link): void {
  if (l.on && (!l.account || !l.category)) throw new Error('Choose the account and what it is for, or untick "Also record it in the church accounts".')
}

/** "Also record it in the church accounts": an expense (bought) or income (sold) in the same step. */
export function MoneyLink({ money, kind, value, onChange, hint }: {
  money: MoneyOptions | null | undefined; kind: 'expense' | 'income'; value: Link; onChange: (l: Link) => void; hint?: string
}) {
  const ui = useUi()
  if (!money || money.accounts.length === 0) return null
  const categories = money[kind]
  return (
    <>
      <Checkbox checked={value.on} onChange={(_, x) => onChange({ ...value, on: x.checked === true })}
        label={kind === 'expense' ? 'Also record it in the church accounts as an expense' : 'Also record the money in the church accounts as income'} />
      {value.on && hint && <span className={ui.muted} style={{ fontSize: 12 }}>{hint}</span>}
      {value.on && <div className={ui.row}>
        <Field label={kind === 'expense' ? 'Paid from' : 'Paid into'} required>
          <Select value={value.account} onChange={(_, x) => onChange({ ...value, account: x.value })}>
            <option value="">Choose…</option>
            {money.accounts.map((a) => <option key={a.id} value={a.id}>{a.name}{a.unit ? ` · ${a.unit}` : ''}</option>)}
          </Select>
        </Field>
        <Field label={kind === 'expense' ? 'Spent on' : 'Income from'} required>
          <Select value={value.category} onChange={(_, x) => onChange({ ...value, category: x.value })}>
            <option value="">Choose…</option>
            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
        </Field>
      </div>}
    </>
  )
}
