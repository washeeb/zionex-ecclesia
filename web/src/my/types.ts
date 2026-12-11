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
