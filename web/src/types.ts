export type Me = {
  id: string; name: string; email: string; must_set_up_two_step: boolean; must_change_password: boolean
  two_step: string[]; passkeys: number
  roles: { role: string; name: string; at: string; department: string | null; group: string | null }[]
}
export type Access = { permissions: string[]; church_wide: string[]; rank: number }
export type LicenceState = {
  state: string; read_only: boolean; message: string | null; days_left: number | null
  license_id?: string; customer?: string; expires_at?: string; limits?: Record<string, number | null>
  extras?: { key: string; name: string; on: boolean }[]; installation_code?: string; vendor?: string; vendor_contact?: string
  version?: string; build_id?: string | null; update?: { version: string; released_on: string | null; notes: string | null } | null
  last_checkin_at?: string | null; checks_in?: boolean
}
export type PublicInfo = { installed: boolean; name: string | null; short_name: string | null; has_logo: boolean; product: string }
export type Unit = {
  id: string; parent_id: string | null; level: 'head_office' | 'area' | 'district' | 'assembly'; name: string; code: string
  is_active: boolean; can_view: boolean; can_add_under: boolean; can_change: boolean
}
export type Church = {
  id: string; name: string; short_name: string | null; code: string; address: string | null; phone: string | null; email: string | null
  website: string | null; currency: string; timezone: string; uses_areas: boolean; uses_districts: boolean
  setup_completed_at: string | null; has_logo: boolean; levels: Record<string, string>
}
export type Department = { id: string; name: string; code: string; is_active: boolean }
export type Group = {
  id: string; name: string; kind: string; is_active: boolean; unit: { id: string; name: string }
  department: { id: string; name: string } | null; can_manage: boolean; members?: number; can_open?: boolean
}
export type RoleRow = {
  id: string; key: string; name: string; scope: 'place' | 'department' | 'group'; rank: number; two_step_required: boolean
  is_system: boolean; is_active: boolean; permissions: string[]; later_permissions: number
}
export type Permission = { key: string; label: string; area: string; sensitive: boolean }
export type StaffRow = {
  id: string; name: string; email: string; phone: string | null; is_active: boolean; is_support: boolean; is_me: boolean
  signin_method: 'password' | 'code'; must_change_password: boolean; last_signed_in_at: string | null; two_step: string[]; passkeys: number
  roles: { id: string; role: string; name: string; unit: { id: string; name: string; level: string }; department: { id: string; name: string } | null
    group: { id: string; name: string } | null; can_take_away: boolean }[]
}

// Members and visitors (part 2a)
export type Stage = { id: string; key: string | null; name: string; is_active?: boolean }
export type MemberRow = {
  id: string; reference: string; name: string; first_name: string; last_name: string; other_names: string | null; gender: string | null
  date_of_birth: string | null; phone: string | null; email: string | null; unit: { id: string; name: string }; stage: Stage
  household: { id: string; name: string; role: string | null } | null; status: string; status_on: string | null; first_visit_on: string | null
}
export type FollowUpBrief = {
  id: string; kind: string; due_on: string; status: string; assignee: { id: string; name: string } | null; outcome: string | null
  done_at: string | null; done_by: string | null; can_close: boolean
}
export type MemberFull = MemberRow & {
  address: string | null; occupation: string | null; marital_status: string | null; invited_by: string | null; erased_at: string | null
  created_at: string | null; household_detail: { id: string; name: string; address: string | null; phone: string | null } | null
  housemates: MemberRow[]; milestones: { stage: string; on: string; by: string | null }[]
  consents: { purpose: string; label: string; granted: boolean | null; how: string | null; on: string | null }[]
  consent_history: { purpose: string; granted: boolean; how: string; note: string | null; on: string; by: string | null }[]
  follow_ups: FollowUpBrief[]
  allergies: string | null; care_notes: string | null; photo: string | null; has_card: boolean; is_child: boolean; collectors: Collector[]
  attendance: { service_id: string; name: string; held_on: string; how: string }[]; care: CareRow[] | null
  groups: { id: string; name: string; role: string; since: string }[]; ministries: { id: string; name: string; role: string; since: string }[]
  can: { change: boolean; erase: boolean; card: boolean; collectors: boolean; care: boolean; giving?: boolean; record_giving?: boolean }
}
export type Collector = { id: string; name: string; relationship: string; phone: string | null; member_id: string | null; photo: string | null }

// Part 2b: services, check-in and children's check-in.
export type ServiceRow = {
  id: string; name: string; held_on: string; starts_at: string | null; status: 'open' | 'closed'; unit: { id: string; name: string }; has_children: boolean
  checked_in: number; children: number; first_timers: number; headcount_adults: number | null; headcount_children: number | null; headcount: number | null
}
export type ChildIn = {
  id: string; status: 'in' | 'collected'; at: string; collected_at: string | null
  child: { id: string; name: string; first_name: string; age: number | null; allergies: string | null; care_notes: string | null; photo: string | null }
  room: string; brought_by: string | null; brought_by_photo: string | null; collected_by_name: string | null; code_matched: boolean | null; wrong_codes: number
  service: { id: string; label: string } | null; collectors?: Collector[]
}
export type ServiceFull = ServiceRow & {
  closed_at: string | null; closed_by: string | null
  attendees: { id: string; member: { id: string; name: string; reference: string; stage: string; first_visit: boolean }; how: string; at: string; by: string | null; removed: boolean }[]
  children_in: ChildIn[]; can: { record: boolean; children: boolean }
}
export type Today = {
  open: ServiceRow[]; to_start: { id: string; name: string; starts_at: string; has_children: boolean; unit: { id: string; name: string } }[]
  assemblies: { id: string; name: string }[]
}
export type Person = { id: string; name: string; reference: string; phone: string | null; unit: string; stage: string; household: string | null; age: number | null; checked_in: boolean }
export type FamilyChild = {
  id: string; name: string; first_name: string; reference: string; age: number | null; unit: string; allergies: string | null; care_notes: string | null
  has_photo: boolean; checked_in: boolean; household: string | null; suggested_room: string | null; adults: { id: string; name: string; email: boolean }[]
}
export type Room = { id: string; name: string; min_age: number | null; max_age: number | null; capacity: number | null; is_active: boolean; unit: { id: string; name: string }; can_change: boolean }
export type ServiceTimeRow = {
  id: string; name: string; weekday: number; day: string; starts_at: string; has_children: boolean; is_active: boolean; unit: { id: string; name: string }; can_change: boolean
}
export type Labels = {
  service: string; assembly: string; children: { name: string; room: string; code: string; allergies: string | null; at: string }[]
  parent: { code: string | null; brought_by: string | null; children: string[] }
}
export type MemberChoices = {
  assemblies: { id: string; name: string; is_active: boolean; can_add: boolean }[]; places: { id: string; name: string; level: string }[]
  stages: Stage[]; statuses: Record<string, string>; genders: Record<string, string>; marital: Record<string, string>
  household_roles: Record<string, string>; consents: { key: string; label: string; what: string }[]; consent_how: Record<string, string>
  follow_up_kinds: Record<string, string>; can_manage_stages: boolean
}
export type FollowUpRow = {
  id: string; kind: string; due_on: string; status: string; overdue: boolean
  member: { id: string; name: string; reference: string; phone: string | null; unit: string }
  assignee: { id: string; name: string } | null; outcome: string | null; can_close: boolean; can_manage: boolean
}
export type StageRow = { id: string; key: string | null; name: string; position: number; is_active: boolean; is_starting: boolean; members: number }

// Part 3: pastoral care and prayer requests.
export type CareRow = {
  id: string; reference: string; person: string; member_id: string | null; unit: string; unit_id: string; kind: string; kind_label: string
  urgent: boolean; confidential: boolean; status: 'open' | 'closed'; next_contact_on: string | null; overdue: boolean; carers: string[]; opened_on: string
}
export type CareNoteRow = { id: string; kind: string; kind_label: string; happened_on: string; body: string; by: string | null; at: string | null }
export type CareFull = CareRow & {
  summary: string; person_phone: string | null; member: { id: string; reference: string; phone: string | null; linked: boolean } | null
  raised_by: string | null; raised_on: string; outcome: string | null; closed_at: string | null; notes: CareNoteRow[] | null
  carer_rows: { id: string; user_id: string; name: string; since: string; me: boolean }[]
  can: { work: boolean; manage: boolean; carer: boolean }
}
export type CareOptions = {
  kinds: Record<string, string>; note_kinds: Record<string, string>; assemblies: { id: string; name: string; manage: boolean }[]
}
export type PrayerRow = {
  id: string; on: string; unit: string; person: string; anonymous: boolean; member_id: string | null; request: string; sharing: 'pastors' | 'chain' | 'church'
  sharing_label: string; chain: string | null; status: 'open' | 'answered' | 'closed'; testimony: string | null; answered_on: string | null
  received_by: string | null; prayed: number; i_prayed: string | null; care_case_id: string | null; can: { look: boolean; case: boolean }
}
export type PrayerOptions = {
  sharing: Record<string, string>; places: { id: string; name: string; level: string; manage: boolean; chains: { id: string; name: string }[] }[]
  my_chains: { id: string; name: string }[]; manage: boolean
}
export type PrayerChainRow = { id: string; name: string; unit: string; unit_id: string; is_active: boolean; members: { id: string; name: string }[] }

// Part 4: groups and ministries.
export type GroupListRow = {
  id: string; name: string; kind: string; is_active: boolean; unit: { id: string; name: string }; department: { id: string; name: string } | null
  can_manage: boolean; members: number; can_open: boolean
}
export type GroupPerson = {
  id: string; member: { id: string; name: string; reference: string; phone: string | null; unit: string }; role: string; role_label: string
  joined_on: string; left_on: string | null; present: number; last_seen: string | null
}
export type GroupFull = {
  id: string; name: string; kind: string; kind_label: string; is_active: boolean; unit: { id: string; name: string }; department: { id: string; name: string } | null
  members: GroupPerson[]; former: GroupPerson[]; meetings: { id: string; held_on: string; topic: string | null; present: number; visitors: number }[]
  rate_of: number; roles: Record<string, string>; can: { manage: boolean; record: boolean }
}
export type Register = { held_on: string; topic: string | null; visitors: number; recorded: boolean; present: string[]; people: { id: string; name: string }[] }
export type MinistryRow = {
  id: string; department: { id: string; name: string }; unit: string; member: { id: string; name: string; reference: string; phone: string | null }
  role: string; role_label: string; joined_on: string; can_manage: boolean
}
export type LeaderRow = {
  what: 'group' | 'department'; id: string; name: string; unit: string; department: string | null; role: string
  member: { id: string; name: string; phone: string | null; email: string | null }
}

// Part 5a: events and registration.
export type EventRow = {
  id: string; title: string; unit: { id: string; name: string }; venue: string | null; starts_at: string; ends_at: string | null
  status: 'draft' | 'published' | 'cancelled'; registration: boolean; capacity: number | null; waitlist: boolean
  taken?: number; waiting?: number; can_manage?: boolean
}
export type EventTicket = { id: string; name: string; price_minor: number; currency: string; capacity: number | null; is_active: boolean; taken: number | null }
export type EventFull = EventRow & {
  description: string | null; registration_closes_at: string | null; cancel_reason: string | null; tickets: EventTicket[]
  figures: { confirmed: number; waiting: number; checked_in: number; paid_minor: number; unpaid: number; to_refund: number } | null
  paid_by: Record<string, string>; paid_labels?: Record<string, string>; can: { manage: boolean; checkin: boolean; register: boolean }
}
export type EventRegistrationRow = {
  id: string; reference: string; code: string; name: string; member_id: string | null; phone: string | null; email: string | null
  ticket: { id: string; name: string }; seats: number; status: 'confirmed' | 'waiting' | 'cancelled'; amount_minor: number; currency: string
  paid_at: string | null; paid_by: string | null; payment_ref: string | null; receipt_no: string | null; refunded_at: string | null
  checked_in_at: string | null; registered_at: string
}

// Part 5b: service planning and rotas.
export type PersonFound = { id: string; name: string; reference: string; unit: string }
export type PlanRow = {
  id: string; held_on: string; starts_at: string | null; title: string; unit: { id: string; name: string }; status: 'draft' | 'ready'
  theme: string | null; service_time_id: string | null; items?: number; can_manage?: boolean
}
export type PlanItem = {
  id: string; position: number; kind: string; kind_label: string; title: string; song: { id: string; title: string; key: string | null } | null
  member: { id: string; name: string } | null; led_by: string | null; minutes: number | null; notes: string | null
}
export type PlanFull = PlanRow & {
  readings: string | null; notes: string | null; items: PlanItem[]; kinds: Record<string, string>; can: { manage: boolean }
  serving: { id: string; rota: string; rota_id: string; member: string; duty: string | null; status: string }[]
  previous: { id: string; title: string; held_on: string } | null
}
export type SongRow = {
  id: string; title: string; author: string | null; song_key: string | null; language: string | null; notes: string | null; is_active: boolean
  has_lyrics: boolean; uses: number; last_used: string | null
}
export type RotaRow = {
  id: string; name: string; unit: { id: string; name: string }; department: { id: string; name: string } | null; weekday: number | null
  per_day: number; is_active: boolean; team?: number; next_on?: string | null; next?: string[]; can_manage?: boolean
}
export type RotaFull = RotaRow & {
  team: { id: string; name: string; reference: string; phone: string | null; active: boolean; served: number; last: string | null }[]
  days: { on: string; slots: { id: string; member: { id: string; name: string; phone: string | null }; duty: string | null; status: string }[] }[]
  from: string; statuses: Record<string, string>; weekdays: string[]; can: { manage: boolean }
}
