// Formatos de resposta da API /api/v1 (espelham os Resources do backend).

export type Paginated<T> = {
  data: T[]
  meta: { current_page: number; last_page: number; total: number }
}

export type MeOrganization = {
  id: string
  name: string
  membership_id: string
  role: { key: string; name: string }
  permissions: string[]
  all_units: boolean
  units: { id: string; name: string; timezone: string }[]
}

export type Me = {
  user: { id: string; name: string; email: string; must_change_password: boolean }
  organizations: MeOrganization[]
}

export type Unit = {
  id: string
  name: string
  timezone: string
  phone: string | null
  address_line: string | null
  city: string | null
  state: string | null
  latitude: number | null
  longitude: number | null
  checkin_radius_m: number
  status: 'active' | 'inactive'
  allowed_actions: string[]
}

export type Role = {
  id: string
  key: string
  name: string
  is_system: boolean
  permissions: { key: string; label: string }[]
  assignable: boolean
}

export type Member = {
  id: string
  user: { id: string; name: string; email: string | null }
  role: { id: string; key: string; name: string }
  all_units: boolean
  units: { id: string; name: string }[]
  status: 'active' | 'disabled'
  is_me: boolean
  allowed_actions: string[]
}

export type AuditEntry = {
  id: string
  action: string
  entity: { type: string; id: string } | null
  unit_id: string | null
  actor: { id: string; name: string } | null
  old_values: Record<string, unknown> | null
  new_values: Record<string, unknown> | null
  request_id: string | null
  created_at: string
}

export type CollectionMeta = { allowed_actions: string[] }
