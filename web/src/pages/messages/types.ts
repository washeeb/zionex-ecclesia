/** Messages to members (part 6a). */
export type Channel = 'sms' | 'email'
export type MessageStatus = 'scheduled' | 'sending' | 'sent' | 'failed' | 'cancelled'
export type MessageRow = {
  id: string; channel: Channel; subject: string | null; preview: string; audience: string; status: MessageStatus; send_at: string; by: string | null
  unit_id: string; to_send?: number; delivered?: number; failed?: number
}
export type MessageFull = MessageRow & {
  body: string; error: string | null; cancel_reason: string | null; finished_at: string | null
  figures: { queued: number; sent: number; delivered: number; failed: number; skipped: number; parts: number }
  skipped: Record<string, number>; skip_labels: Record<string, string>; can: { cancel: boolean; retry: boolean }
}
export type RecipientRow = {
  id: string; member_id: string | null; name: string; number: string | null; to: string | null; status: 'queued' | 'sent' | 'delivered' | 'failed' | 'skipped'
  skip_reason: string | null; error: string | null; parts: number; sent_at: string | null; done_at: string | null
}
export type Template = { id: string; name: string; channel: Channel; subject: string | null; body: string; is_active?: boolean }
export type Named = { id: string; name: string }
export type ComposeOptions = {
  places: (Named & { level: string })[]; groups: (Named & { unit: string | null })[]; departments: Named[]; stages: Named[]; templates: Template[]
  placeholders: Record<string, string>; sms: { ready: boolean; provider: string | null; sender: string | null; max: number }
  email: { ready: boolean; max: number }; skipped: Record<string, string>; can_set_up: boolean
}
export type Preview = { total: number; will_get: number; skipped: Record<string, number>; parts: number; sample: string[]; measure: { parts: number; plain: boolean; length: number } }
