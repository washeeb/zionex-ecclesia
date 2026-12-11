// What the member app's server answers (part 11a).

export type Info = { name: string; short_name: string | null; has_logo: boolean; sms: boolean }

export type Me = { id: string; first_name: string; last_name: string; number: string; has_password: boolean; passkeys: number }

export type Details = Record<string, string | null>

export type Person = { id: string; number: string; details: Details; pending: { id: string; changes: Details; at: string } | null }

export type Profile = {
  me: Person & { assembly: string | null }
  household: { name: string; role: string | null; people: { id: string; first_name: string; role: string | null }[] } | null
  children: Person[]
  last_decision: { status: 'approved' | 'declined'; reason: string | null; at: string } | null
}

export type SignInStep = { step: 'signed_in' } | { step: 'choose'; people: { id: string; name: string }[] }

export type MemberPasskey = { id: number; name: string; last_used_at: string | null; created_at: string }

export type Giving = {
  open: boolean; currency: string; provider: string | null; needs_email: boolean
  funds: { id: string; name: string }[]; projects: { id: string; name: string }[]
  gifts: { id: string; given_on: string; fund: string | null; amount_minor: number; currency: string; receipt_no: string | null; method: string }[]
  this_year_minor: number
}

export type MyRegistration = {
  id: string; status: 'confirmed' | 'waiting' | 'cancelled'; code: string | null; seats: number; ticket: string | null; amount_minor: number; currency: string
  paid: boolean; needs_payment: boolean; receipt_no: string | null; reference: string
}

export type MemberEvent = {
  id: string; title: string; description: string | null; venue: string | null; starts_at: string; ends_at: string | null; place: string | null
  registration: boolean; seats_left: number | null; waitlist: boolean
  tickets: { id: string; name: string; price_minor: number; currency: string; left: number | null }[]
  mine: MyRegistration | null
}

export type Payment = { status: 'pending' | 'paid' | 'failed' | 'mismatch' | 'expired'; purpose: 'gift' | 'event'; amount_minor: number; currency: string
  what: string | null; receipt_no: string | null; reference: string }

export type MyPrayer = { id: string; request: string; sharing: 'pastors' | 'church'; anonymous: boolean; status: 'open' | 'answered' | 'closed'
  testimony: string | null; sent_on: string; answered_on: string | null }

export type MyGroups = {
  groups: { id: string; name: string; kind: string; place: string | null; role: string; since: string | null; leaders: { name: string; role: string }[]; last_met: string | null }[]
  departments: { id: string; name: string; place: string | null; role: string; since: string | null }[]
}

export type LiveRow = { id: string; title: string; place: string | null; starts_at: string; player: string | null; live_cast: boolean }
export type Live = { open: boolean; live: LiveRow[]; next: LiveRow[]; listen_url: string | null }
export type SermonRow = { id: string; title: string; speaker: string; preached_on: string; scripture: string | null; series: string | null }
export type Sermons = { open: boolean; more: boolean; series: { id: string; name: string }[]; rows: SermonRow[] }
export type SermonFull = SermonRow & { place: string | null; summary: string | null; notes: string | null; player: string | null; video: string | null; recording_coming: boolean }
