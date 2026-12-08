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
}
export type PublicInfo = { installed: boolean; name: string | null; short_name: string | null; has_logo: boolean; product: string }
export type Unit = {
  id: string; parent_id: string | null; level: 'head_office' | 'area' | 'district' | 'assembly'; name: string; code: string
  is_active: boolean; can_view: boolean; can_add_under: boolean; can_change: boolean
}
export type Church = {
  id: string; name: string; short_name: string | null; address: string | null; phone: string | null; email: string | null
  website: string | null; currency: string; timezone: string; uses_areas: boolean; uses_districts: boolean
  setup_completed_at: string | null; has_logo: boolean; levels: Record<string, string>
}
export type Department = { id: string; name: string; code: string; is_active: boolean }
export type Group = {
  id: string; name: string; kind: string; is_active: boolean; unit: { id: string; name: string }
  department: { id: string; name: string } | null; can_manage: boolean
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
