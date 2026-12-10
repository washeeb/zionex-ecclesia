import type { Named } from '../messages/types'

export type Fund = { id: string; name: string; kind: string; is_active: boolean }
export type Place = Named & { level: string }
export type GivingOptions = {
  funds: Fund[]; kinds: Record<string, string>; methods: Record<string, string>; method_labels?: Record<string, string>; currency: string; cash: number[]
  record_at: Place[]; see_at: Place[]; can_keep_funds: boolean
}
export type Gift = {
  id: string; given_on: string; giver: string; member: { id: string; name: string; number: string } | null; fund: Named; unit: Named
  amount_minor: number; currency: string; method: string; reference: string | null; receipt_no: string | null; note: string | null
  reverses_id: string | null; count_id: string | null; pledge_id: string | null; by: string | null; can_reverse?: boolean; church?: string
  project?: { id: string; name: string; number: string } | null
}
export type Count = {
  id: string; number: string | null; unit: Named; counted_on: string; service: string | null; currency: string; notes_coins: Record<string, number> | null
  lines: { fund_id: string; amount_minor: number }[]; total_minor: number; status: 'open' | 'confirmed' | 'cancelled'; counted_by: string | null
  confirmed_by: string | null; confirmed_at: string | null; note: string | null; cancel_reason: string | null; can_edit: boolean; can_confirm: boolean
}

/** "1,250.50" → 125050; empty or not a number → 0. */
export function toMinor(text: string): number {
  const n = Number(text.replace(/[,\s]/g, ''))
  return Number.isFinite(n) && n > 0 ? Math.round(n * 100) : 0
}

/** A note or coin's label: 200 cedis "200", 50 pesewas "0.50". */
export const coin = (minor: number) => (minor >= 100 ? String(minor / 100) : (minor / 100).toFixed(2))
