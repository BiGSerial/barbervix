// Formatos de resposta da API /api/v1 (espelham os Resources do backend).

export type Paginated<T> = {
  data: T[]
  meta: { current_page: number; last_page: number; total: number }
}

export type Palette = {
  base: string
  on_base: string
  hover: string
  text_light: string
  text_dark: string
  soft_light: string
  soft_dark: string
  contrast_on_base: number
}

export type Branding = {
  display_name: string
  color: string
  palette: Palette
  logo_url: string | null
}

export type NavItem = { key: string; label: string; path: string; section: 'main' | 'settings' }

export type MeOrganization = {
  id: string
  name: string
  branding: Branding
  navigation: NavItem[]
  start_path: string | null
  membership_id: string
  role: { key: string; name: string }
  permissions: string[]
  all_units: boolean
  units: { id: string; name: string; timezone: string }[]
}

export type Preferences = {
  theme: 'system' | 'light' | 'dark'
  text_size: 'normal' | 'large' | 'xlarge'
  density: 'comfortable' | 'compact'
  start_page: string | null
  reduce_motion: boolean
}

export type Me = {
  user: { id: string; name: string; email: string; must_change_password: boolean; preferences: Preferences }
  preference_options: { start_page: { key: string; label: string }[] }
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

export type UnitFormOptions = {
  timezones: { key: string; label: string }[]
  states: string[]
  checkin_radius: { min: number; max: number; default: number }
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
  title: string
  changes: { field: string; label: string; from: string | null; to: string | null }[]
  entity: { type: string; id: string } | null
  unit_id: string | null
  actor: { id: string; name: string } | null
  created_at: string
}

export type HomeData = {
  greeting: string
  setup: {
    steps: { key: string; title: string; description: string; done: boolean; path: string }[]
    completed: number
    total: number
  }
  quick_actions: { key: string; label: string; path: string }[]
  stats: { key: string; label: string; value: number; path: string }[]
}

export type BrandingDetails = Branding & {
  default_color: string
  legal_name: string
  allowed_actions: string[]
}

export type CollectionMeta = { allowed_actions: string[] }

export type Option = { id: string; name: string }

export type Service = {
  id: string
  name: string
  description: string | null
  duration_min: number
  buffer_min: number
  price_cents: number
  price_label: string
  status: 'active' | 'inactive'
  units: { id: string; name: string; price_cents: number | null; effective_price_cents: number; effective_price_label: string }[]
  allowed_actions: string[]
}

export type Professional = {
  id: string
  display_name: string
  status: 'active' | 'inactive'
  member: { id: string; name: string } | null
  units: Option[]
  services: { id: string; name: string; custom_duration_min: number | null; duration_min: number }[]
  allowed_actions: string[]
}

export type ProfessionalFormOptions = {
  units: Option[]
  services: { id: string; name: string; duration_min: number }[]
  members: Option[]
}

export type Interval = { start: string; end: string }
export type UnitHoursDay = { weekday: number; label: string; intervals: Interval[] }
export type WorkDay = { weekday: number; label: string; work: Interval[]; breaks: Interval[] }

export type Station = { id: string; unit_id: string; name: string; sector: string | null; status: 'active' | 'inactive'; allowed_actions: string[] }

export type TimeBlock = {
  id: string
  kind: string
  kind_label: string
  unit: Option | null
  professional: Option | null
  station: Option | null
  starts_at: string
  ends_at: string
  all_day: boolean
  period_label: string
  note: string | null
  allowed_actions: string[]
}

export type TimeBlockMeta = {
  allowed_actions: string[]
  kinds: { key: string; label: string; needs_professional: boolean; unit_only: boolean }[]
  units: Option[]
  professionals: { id: string; name: string; unit_ids: string[] }[]
}
