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
  /** Tema de fundo da barbearia e seus tons (1.21). */
  theme: string
  tones: { light: Tones; dark: Tones }
}

export type Tones = { bg: string; surface: string; surface_2: string; line: string; ink: string; muted: string }

export type Branding = {
  display_name: string
  color: string
  palette: Palette
  logo_url: string | null
  tv_theme: 'dark' | 'light'
}

export type NavItem = { key: string; label: string; path: string; section: string; section_label: string | null }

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
  /** S4: barbearia de demonstração (null nas reais) */
  demo: { restored_at: string | null; can_restore: boolean } | null
}

export type Preferences = {
  theme: 'system' | 'light' | 'dark'
  text_size: 'normal' | 'large' | 'xlarge'
  density: 'comfortable' | 'compact'
  start_page: string | null
  reduce_motion: boolean
}

export type Me = {
  user: { id: string; name: string; email: string; must_change_password: boolean; platform_admin: boolean; preferences: Preferences; photo_url: string | null; photo_visibility: 'team' | 'team_and_tv' }
  preference_options: { start_page: { key: string; label: string }[] }
  organizations: MeOrganization[]
  invitations: MyInvitation[]
}

/** Convite pendente para a própria pessoa (1.1c). */
export type MyInvitation = {
  id: string
  organization: { name: string; branding: Branding }
  role: { name: string }
  expires_at: string
}

/** Convite visto pela gestão da equipe. */
export type Invitation = {
  id: string
  name: string
  email: string
  role: { id: string; key: string; name: string }
  all_units: boolean
  units: { id: string; name: string }[]
  status: 'pending' | 'expired' | 'accepted' | 'declined' | 'revoked'
  expires_at: string
  created_at: string
  allowed_actions: string[]
}

/** Convite aberto pelo link do e-mail. */
export type PublicInvitation = {
  organization: { id: string; name: string; branding: Branding }
  role: { name: string }
  name: string
  email_masked: string
  status: Invitation['status']
  expires_at: string
  account_exists: boolean
  signed_in_as_invitee: boolean | null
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
  slot_interval_min: number
  late_tolerance_min: number
  checkin_deadline_min: number
  appointment_priority: 'from_check_in' | 'from_start'
  panel_name_format: string
  status: 'active' | 'inactive'
  allowed_actions: string[]
}

export type UnitFormOptions = {
  timezones: { key: string; label: string }[]
  states: string[]
  checkin_radius: { min: number; max: number; default: number }
  slot_intervals: { value: number; label: string }[]
  slot_interval_default: number
  late_tolerances: { value: number; label: string }[]
  panel_name_formats: { value: string; label: string }[]
  late_tolerance_default: number
  checkin_deadlines: { value: number; label: string }[]
  checkin_deadline_default: number
  appointment_priorities: { value: string; label: string }[]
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
  user: { id: string; name: string; email: string | null; photo_url: string | null }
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
  /** 1.34: tarefas de rotina, cada uma abre um passo a passo. */
  routine: { key: string; label: string; hint: string; path: string }[]
  stats: { key: string; label: string; value: number; path: string }[]
}

export type BrandingDetails = Branding & {
  default_color: string
  legal_name: string
  allowed_actions: string[]
  saved_theme: string
  saved_tv_theme: 'dark' | 'light'
  customization: boolean
  theme_options: { value: string; label: string; swatch: string[] }[]
  site: SiteSettings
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

export type Client = {
  id: string
  name: string
  display_name: string | null
  photo?: { version: number | null; consent_label: string } | null
  phone: string | null
  phone_label: string | null
  email: string | null
  status: 'active' | 'inactive'
  site_signup?: boolean
  deletion_requested?: boolean
  allowed_actions: string[]
}

export type Appointment = {
  id: string
  unit: Option
  professional: Option
  client: { id: string; name: string; phone_label: string | null }
  starts_at: string
  ends_at: string
  date: string
  time: string
  when_label: string
  duration_min: number
  status: 'scheduled' | 'cancelled' | 'no_show' | 'completed'
  status_label: string
  presence: { status: string | null; label: string | null; late: boolean }
  services: { service_id: string; name: string; duration_min: number; price_label: string }[]
  estimated_total_cents: number
  estimated_total_label: string
  note: string | null
  cancellation: { reason_label: string | null; note: string | null } | null
  allowed_actions: string[]
}

export type MinuteRange = { start_min: number; end_min: number }

export type AgendaColumn = {
  id: string
  name: string
  active: boolean
  work: MinuteRange[]
  breaks: MinuteRange[]
  blocks: (MinuteRange & { label: string })[]
  appointments: (MinuteRange & { blocked_until_min: number; other_unit: string | null; appointment: Appointment | null })[]
}

export type AgendaDay = {
  unit: { id: string; name: string; timezone: string }
  date: string
  date_label: string
  previous_date: string
  next_date: string
  today: string
  is_today: boolean
  now_min: number | null
  range: MinuteRange
  slot_interval_min: number
  closed_label: string | null
  scope: 'unit' | 'own'
  professionals: AgendaColumn[]
  allowed_actions: string[]
}

export type Availability = {
  date: string
  date_label: string
  estimated_total_label: string
  professionals: { id: string; name: string; duration_min: number; slots: string[]; reason: string | null; reason_label: string | null }[]
  times: { time: string; professional_ids: string[] }[]
  message: string | null
}

export type Visit = {
  id: string
  position: number | null
  name: string
  public_name: string
  status: 'waiting' | 'called' | 'in_service' | 'done' | 'missed' | 'left'
  status_label: string
  kind: 'appointment' | 'walk_in'
  kind_label: string
  method_label: string | null
  late: boolean
  /** 1.18b: prioridade do agendamento ou dada pela recepção. */
  priority: boolean
  priority_label: string | null
  services: string[]
  preferred_professional: Option | null
  professional: Option | null
  station: Option | null
  checked_in_time: string
  waiting_min: number | null
  called_time: string | null
  call_count: number
  display_name: string | null
  second_call: boolean
  tab: { id: string; label: string; status: string } | null
  can_open_tab: boolean
  allowed_actions: string[]
  /** Com quem e quando (1.18), só para quem aguarda. */
  plan: QueuePlan | null
}

export type QueuePlan = {
  kind: 'preferred' | 'suggested' | 'unassigned'
  professional_id: string | null
  professional_name: string | null
  time: string | null
  wait_min: number | null
  label: string
  sentence?: string
}

export type QueueClosure = { id: string; closed_time: string; label: string }

export type DayStation = {
  professional_id: string
  station: { id: string; name: string; sector: string | null } | null
  suggested_station_id: string | null
  needs_choice: boolean
  shared_with: string[]
  stations: { id: string; name: string; sector: string | null }[]
}

export type QueueBoard = {
  unit: Option
  waiting: Visit[]
  active: Visit[]
  finished: Visit[]
  expected: Appointment[]
  professionals: {
    id: string; name: string; is_me: boolean; photo_url: string | null; can_call: boolean; busy: boolean; waiting_for: number; day_station_id: string | null
    free_label: string | null; queue_closed: QueueClosure | null; allowed_actions: string[]
  }[]
  stations: Option[]
  queue_closed: QueueClosure | null
  unassigned: number
  allowed_actions: string[]
  /** 1.36: 'own' = visão do profissional, só com os clientes dele. */
  scope: 'own' | 'unit'
  others_waiting: number | null
}

/** Meu dia (1.36): números do próprio profissional. */
export type MyDay = {
  unit: Option
  today: { done: number; service_minutes: number; average_minutes: number | null; services_cents: number }
  week: { date: string; label: string; done: number; services_cents: number }[]
  week_total: { done: number; services_cents: number }
  top_services: { name: string; count: number }[]
}

/** Meu perfil (1.36). */
export type ProfessionalProfile = {
  id: string
  display_name: string
  name: string
  photo_url: string | null
  photo_visibility: string
  headline: string | null
  bio: string | null
  since_label: string
  units: Option[]
  services: { id: string; name: string; price_cents: number; duration_min: number }[]
  numbers: { total_done: number; month_done: number; clients: number; returning_clients: number }
  top_services: { name: string; count: number }[]
}

/** Visão geral com gráficos (1.36). */
export type ReportOverview = {
  unit: Option
  period: { days: number; from: string; to: string; label: string }
  totals: { revenue_cents: number; visits: number; average_ticket_cents: number | null; paid_tabs: number; revenue_change_pct: number | null; visits_change_pct: number | null }
  daily: { date: string; label: string; weekday: string; revenue_cents: number; visits: number }[]
  by_weekday: { label: string; average_cents: number }[]
  by_professional: { id: string; name: string; visits: number; services_cents: number }[]
  top_services: { name: string; count: number; cents: number }[]
  payment_methods: { name: string; cents: number }[]
  by_hour: { hour: number; label: string; arrivals: number }[]
}

export type PublicCheckIn = {
  organization: { name: string; palette: Palette }
  unit: { name: string; city: string | null }
  first_name: string
  display_name: string | null
  when_label: string
  state: 'open' | 'checked_in' | 'closed' | 'too_early' | 'reception_only'
  presence_label: string | null
  deadline_label: string
  opens_at: string
  /** 1.36: o que o cliente vê do próprio horário. */
  professional: { name: string; photo_url: string | null }
  services: { name: string; duration_min: number }[]
  estimated_total_label: string
  queue: { status: 'waiting' | 'called' | 'in_service' | 'done' | 'missed' | 'left'; label: string; ahead: number | null; eta: string | null; station: string | null } | null
  radius_m: number
}

export type DisplayScreen = {
  id: string
  unit: Option
  name: string
  sectors: string[]
  show_professional: boolean
  sound: boolean
  highlight_sec: number
  history_count: number
  layout: 'professionals' | 'calls'
  status: 'active' | 'inactive'
  connection: 'paired' | 'pairing' | 'unpaired' | 'inactive'
  connection_label: string
  last_seen_label: string | null
  allowed_actions: string[]
}

export type TvCall = {
  call_key: string; name: string; station: string | null; professional: string | null; professional_id?: string | null; time: string
  location: string | null; second_call: boolean; status: 'called' | 'in_service' | 'done'; status_label: string
  /** 1.35: avatares. Foto do cliente só com consentimento (caminho da API da TV). */
  professional_initials?: string | null; professional_photo_url?: string | null
  client_initials: string; client_photo: string | null
}

export type TvPromotion = { id: string; title: string; body: string | null; highlight: string | null; image: string | null }

export type TvCard = { id: string; name: string; initials: string; photo_url: string | null; status: 'calling' | 'in_service' | 'break' | 'away' | 'available'; status_label: string; detail: string | null; queue: number }

export type TvState = {
  display: { name: string; sound: boolean; highlight_sec: number; show_professional: boolean; layout: 'professionals' | 'calls' }
  unit: { id: string; name: string; timezone: string }
  cards: TvCard[] | null
  general_queue: number | null
  queue_closed: boolean
  current: TvCall | null
  history: TvCall[]
  promotions: TvPromotion[]
  promotion_seconds: number
  server_time: string
  organization: { name: string; palette: Palette; has_logo: boolean; tv_theme: 'dark' | 'light' }
  realtime: { key: string; host: string; port: number; scheme: string; channel: string } | null
}

export type TabSummary = {
  id: string
  number: number
  label: string
  status: 'open' | 'closed' | 'paid' | 'cancelled'
  status_label: string
  name: string
  client: Option | null
  professional: Option | null
  unit: Option
  date: string
  kind_label: string
  items_count: number
  total_cents: number
  total_label: string
  opened_time: string
}

export type TabItem = {
  id: string
  service_id: string | null
  product_id: string | null
  kind: 'service' | 'product'
  kind_label: string
  name: string
  quantity: number
  price_label: string
  gross_cents: number
  gross_label: string
  discount_cents: number
  discount_label: string | null
  courtesy: boolean
  adjust_reason: string | null
  net_cents: number
  final_cents: number
  final_label: string
  professional: Option | null
  allowed_actions: string[]
}

export type FiscalPartyRef = { id: string; name: string; tax_id_masked: string | null }
export type TabFiscalParties = {
  payer: FiscalPartyRef | null
  tax_taker: (FiscalPartyRef & { kind: 'person' | 'company'; fiscal_address_complete: boolean }) | null
  can_edit: boolean
}

export type TabDetail = TabSummary & {
  fiscal_parties: TabFiscalParties
  version: number
  items: TabItem[]
  totals: {
    gross_cents: number; item_discounts_cents: number; courtesies_cents: number; subtotal_cents: number
    discount_cents: number; surcharge_cents: number; total_cents: number
    gross_label: string; item_discounts_label: string; courtesies_label: string; subtotal_label: string
    discount_label: string; surcharge_label: string; total_label: string
  }
  discount_reason: string | null
  surcharge_reason: string | null
  times: { checked_in: string | null; called: string | null; started: string | null; finished: string | null; waiting_min: number | null; duration_min: number | null; in_progress: boolean }
  visit_status_label: string
  cancel_reason: string | null
  paid_label: string | null
  payments: { id: string; kind: string; kind_label: string; method: string; amount_label: string; change_label: string | null; reference: string | null; reason: string | null; by: string | null; time: string | null }[]
  allowed_actions: string[]
  options: { services: { id: string; name: string; price_label: string }[]; professionals: Option[] } | null
}

export type CashSessionView = {
  id: string
  unit: Option
  status: 'open' | 'closed'
  status_label: string
  opened_by: string | null
  opened_label: string
  opening_label: string
  closed_by: string | null
  closed_label: string | null
  difference_cents: number
  difference_label: string | null
  movements?: { id: string; kind: string; kind_label: string; amount_label: string; reason: string; by: string | null; time: string }[]
  payments?: { id: string; kind: string; tab: { id: string; label: string; name: string; can_open: boolean }; method: string; amount_cents: number; amount_label: string; change_label: string | null; reference: string | null; reason: string | null; by: string | null; time: string }[]
  expected?: { method_id: string; method: string; payments_label: string; expected_cents: number; expected_label: string }[] | null
  methods_to_count?: { id: string; name: string; kind: string }[]
  counts?: { method: string; expected_label: string; informed_label: string; difference_cents: number; difference_label: string; justification: string | null }[]
  allowed_actions?: string[]
}

export type PaymentMethodOption = { id: string; name: string; kind: string }

export type CashSummary = {
  pending_count: number
  pending_total_label: string
  open_tabs_count: number
  payments_count: number
  paid_tabs_count: number
  open_for_label: string | null
  opened_time: string | null
}

export type CashState = {
  unit: Option
  summary?: CashSummary
  session: CashSessionView | null
  pending_tabs: TabSummary[]
  payment_methods: PaymentMethodOption[]
  history: CashSessionView[]
  allowed_actions: string[]
  notice: string
}

export type PaymentPreview = {
  total_cents: number; total_label: string; paid_label: string; remaining_cents: number; remaining_label: string
  change_cents: number; change_label: string; errors: Record<string, string[]>; valid: boolean
}

export type Receipt = {
  organization: { name: string; legal_name: string; logo_url: string | null }
  unit: { name: string; address: string }
  number: string
  date_label: string
  client: string
  items: { name: string; professional: string | null; gross_label: string; adjust_label: string | null }[]
  totals: { label: string; value: string }[]
  total_label: string
  payments: { method: string; amount_label: string; received_label: string | null; change_label: string | null; reference: string | null }[]
  notice: string
}

export type CommissionEntryView = {
  id: string; date_label: string; tab_label: string; item: string; rule: string; without_rule: boolean
  base_label: string; amount_cents: number; amount_label: string; status: 'expected' | 'released' | 'cancelled'; status_label: string
}

export type CommissionStatement = {
  period: { from: string; to: string; label: string }
  totals: { expected_label: string; released_label: string }
  professionals: {
    professional: Option; expected_cents: number; expected_label: string; released_cents: number; released_label: string
    base_label: string; without_rule: number; entries: CommissionEntryView[]
  }[]
  notice: string | null
  explanation: string
}

export type CommissionRuleView = {
  id: string; value_label: string; label: string
  scope: { unit: string; professional: string; service: string }
  specificity: number; pays_courtesy: boolean; period_label: string
  state: 'current' | 'future' | 'ended'; state_label: string; allowed_actions: string[]
}

export type StockLevel = { quantity: number; min: number; level: 'out' | 'low' | null; level_label: string | null }

export type ProductRow = {
  id: string
  name: string
  barcode: string | null
  /** Vazio para insumo (1.16). */
  price_cents: number | null
  price_label: string | null
  usage: 'sale' | 'supply' | 'both'
  usage_label: string
  for_sale: boolean
  status: 'active' | 'inactive'
  status_label: string
  stock: StockLevel
  cost_cents?: number | null
  cost_label?: string | null
  /** Preço para a equipe (1.15): o que o colaborador paga no consumo. */
  staff_price_cents: number | null
  staff_price_label: string | null
  /** De onde vem o preço da equipe: valor fixo ou regra da barbearia (1.20). */
  staff_price_source: string
  has_staff_price: boolean
  package_units: number | null
  package_label: string | null
  category: Option | null
  staff_withdrawal: 'charged' | 'free'
  staff_withdrawal_label: string
  // Só para quem vê custo (1.20)
  pricing?: 'fixed' | 'markup'
  pricing_label?: string
  markup_percent?: number | null
  effective_markup?: number
  margin?: Margin
  staff_price_warning?: string | null
}

export type Margin = { markup_label: string | null; margin_label: string | null; profit_label: string | null }

export type CostHistoryRow = { id: string; date: string; unit_cost_label: string; package_label: string | null; variation_label: string | null; direction: -1 | 0 | 1 | null; unit: string | null }

export type PricingPolicy = {
  default_markup_percent: number
  rounding: string
  staff_rule: 'sale' | 'cost' | 'cost_plus'
  staff_markup_percent: number
  example: string
  options: { rounding: { value: string; label: string }[]; staff_rule: { value: string; label: string }[] }
}

export type PriceSuggestion = { markup_percent: number; suggested_cents: number | null; suggested_label: string | null; suggested_margin: Margin; price_margin: Margin; below_cost: boolean }

export type RepricePreview = {
  items: { id: string; name: string; old_label: string; new_label: string; change_label: string; cost_label: string | null; margin: Margin }[]
  skipped: { id: string; name: string; reason: string }[]
  preview_id: string
  summary: string
  rule_label: string
}

export type ProductDetail = ProductRow & {
  unit: Option
  units: { id: string; name: string; quantity: number; level_label: string | null }[]
  movements: { id: string; kind: string; kind_label: string; quantity: number; quantity_label: string; balance_after: number; reason: string | null; tab_label: string | null; cost_label: string | null; package_label: string | null; by: string | null; time: string }[]
  allowed_actions: string[]
  cost_history?: CostHistoryRow[]
  forecast?: { out: number; per_day_label: string | null; days_left: number | null; label: string; restock: boolean }
  withdrawals?: { professional: string; withdrawn: number; expected_label: string; difference_label: string; over: boolean }[]
}

export type ProductCategory = { id: string; name: string; status: 'active' | 'inactive'; products: number }

export type ProductList = { data: ProductRow[]; meta: { exact_id: string | null; unit: Option; units: Option[]; categories: ProductCategory[]; allowed_actions: string[] } }

/** Acerto de comissão e recibo (1.14). */
export type PayoutRow = {
  id: string
  code: string
  professional: Option
  unit: Option
  period_label: string
  net_cents: number
  net_label: string
  method_label: string
  paid_on_label: string
  status: 'pending_signature' | 'signed' | 'disputed' | 'cancelled'
  status_label: string
  issued_label: string
  signed_label: string | null
  allowed_actions: ('pdf' | 'sign' | 'dispute' | 'cancel')[]
}

export type PayoutDocument = {
  code: string
  organization: { name: string; legal_name: string }
  unit: { name: string; address: string }
  professional: { name: string; full_name: string | null }
  period: { from: string; to: string }
  services: number
  base: string
  days: { date: string; services: number; base: string; commission: string }[]
  lines: { kind: string; description: string; amount: string; date?: string; method?: string | null }[]
  totals: { commission: string; bonus: string; advance: string; net: string; consumption?: string }
  /** Versão 2 (1.15): serviços e consumo discriminados. Recibos antigos não têm. */
  version?: number
  service_items?: { name: string; quantity: number; base: string; commission: string }[]
  service_quantity?: number
  consumption_items?: { name: string; quantity: number; total: string }[]
  consumption_quantity?: number
  consumptions?: { at: string; product: string; quantity: number; unit_price: string; total: string }[]
  payment: { method: string; paid_on: string; note: string | null }
  issued: { by: string; at: string }
  declaration: string
  legal: string
}

export type PayoutDetail = PayoutRow & {
  document: PayoutDocument
  document_hash: string
  intact: boolean
  declaration: string
  verification_code: string | null
  signer_name: string | null
  dispute_reason: string | null
  cancel_reason: string | null
}

export type PayoutPreview = {
  count: number
  from: string | null
  to: string | null
  commission_cents: number
  commission_label: string
  expected_label: string
  notice: string | null
  bonus_label: string
  advance_label: string
  adjustment_count: number
  consumption_count: number
  consumption_cents: number
  consumption_label: string
  net_cents: number
  net_label: string
  can_issue: boolean
  problem: string | null
}

export type Earnings = {
  month: string
  month_label: string
  services: number
  cards: { label: string; value: string; cents: number; hint: string | null }[]
  days: { date: string; date_label: string; services: number; base_label: string; commission_label: string }[]
  payouts: PayoutRow[]
}

/** Consumo do profissional (1.15). */
export type ConsumptionRow = {
  id: string
  professional: Option
  product: string
  quantity: number
  unit_price_label: string
  total_cents: number
  total_label: string
  staff_price: boolean
  /** false = material da barbearia: sem valor, fora do acerto (1.20b). */
  charged: boolean
  charged_label: string | null
  at_label: string
  by: string | null
  status: 'open' | 'settled' | 'cancelled'
  status_label: string
  cancel_reason: string | null
  allowed_actions: 'cancel'[]
}

export type ConsumptionList = {
  data: ConsumptionRow[]
  meta: { from: string; to: string; open_label: string; total_label: string; can_create_for_others: boolean; own_professional_id: string | null; units: Option[]; professionals: Option[] }
}

/** Vale/adiantamento ou bônus registrado na conta do profissional (1.15). */
export type AdjustmentRow = {
  id: string
  professional: Option
  kind: 'advance' | 'bonus'
  kind_label: string
  amount_cents: number
  amount_label: string
  method_label: string | null
  description: string
  date_label: string
  registered_label: string
  by: string | null
  status: 'open' | 'settled' | 'cancelled'
  status_label: string
  cancel_reason: string | null
  allowed_actions: 'cancel'[]
}

export type AdjustmentList = { data: AdjustmentRow[]; meta: { from: string; to: string; can_manage: boolean; max_days_back: number } }

/** Ficha técnica do serviço (1.16). Custos só vêm para quem vê o custo dos produtos. */
export type SupplyItem = {
  product_id: string
  product_name: string
  product_active: boolean
  mode: 'quantity' | 'yield'
  /** "0,5" (milésimos já formatados pelo servidor). */
  quantity: string | null
  yield_count: number | null
  usage_label: string
  cost_cents?: number | null
  cost_label?: string
  product_cost_label?: string | null
}

export type ServiceSupplies = {
  service_id: string
  has_supplies: boolean
  with_cost: boolean
  items: SupplyItem[]
  warnings: string[]
  total_cents?: number
  total_label?: string
  complete?: boolean
  margins: { unit_id: string; unit_name: string; price_label: string; margin_cents: number; margin_label: string; margin_percent_label: string | null }[]
  allowed_actions: string[]
}

export type MarginLine = {
  name: string
  quantity: number
  without_sheet: number
  revenue_label: string
  material_label: string
  commission_label: string
  margin_cents: number
  margin_label: string
  margin_percent_label: string | null
}

export type ServiceMarginReport = {
  data: {
    unit: Option
    from: string
    to: string
    tab_count: number
    services: (MarginLine & { service_id: string })[]
    totals: MarginLine
    products: { product_id: string; name: string; quantity: number; revenue_label: string; cost_label: string; margin_label: string | null; margin_percent_label: string | null }[]
    product_totals: { quantity: number; revenue_label: string; cost_label: string; margin_label: string }
    warnings: string[]
  }
  meta: { units: Option[] }
}

/** 1.19: pedido de folga ou férias. */
export type TimeOffRequest = {
  id: string
  kind: 'day_off' | 'vacation'
  kind_label: string
  period_label: string
  start_date: string
  end_date: string
  note: string | null
  status: 'pending' | 'approved' | 'rejected' | 'cancelled'
  status_label: string
  decision_note: string | null
  allowed_actions: string[]
  professional?: Option
  requested_at?: string
  decided_by?: string | null
  appointments_in_period?: number
}

/** 1.19: Meus horários (próximos 14 dias do próprio barbeiro). */
export type MySchedule = {
  professional: Option
  unit: Option
  units: Option[]
  today: string
  max_date: string
  day_closed: boolean
  approves_own: boolean
  days: {
    date: string
    label: string
    work: string[]
    off_label: string | null
    appointments: number
    blocks: { id: string; label: string; kind_label: string; note: string | null; removable: boolean }[]
    extras: { id: string; label: string }[]
  }[]
  requests: TimeOffRequest[]
  allowed_actions: string[]
}

export type DisplayPromotionItem = {
  id: string
  unit: Option | null
  title: string
  body: string | null
  highlight: string | null
  starts_on: string | null
  ends_on: string | null
  period_label: string
  position: number
  status: 'active' | 'inactive'
  situation: 'showing' | 'scheduled' | 'ended' | 'paused'
  situation_label: string
  has_image: boolean
  image_version: number | null
  allowed_actions: string[]
}

/* 1.37: páginas públicas, cadastros e área do cliente */

export type PublicSite = {
  subdomain: string
  name: string
  palette: Palette
  theme: string
  logo_url: string | null
  client_signup: boolean
  units: { id: string; name: string; address: string | null; phone: string | null; whatsapp: string | null; hours: { label: string; text: string }[] }[]
  services: { name: string; description: string | null; duration_min: number; price_label: string | null }[]
  team: { name: string; photo_url: string | null }[]
}

export type ClientAreaData = {
  site: Pick<PublicSite, 'subdomain' | 'name' | 'palette' | 'theme' | 'logo_url' | 'units'>
  client: { name: string; first_name: string; email: string | null; phone: string | null; since: string | null; contact_consent: boolean; deletion_requested: boolean }
  upcoming: { id: string; date_label: string; time: string; unit: string; professional: string; services: string[]; estimated_total_label: string; check_in_path: string }[]
  history: { date_label: string; unit: string; professional: string | null; services: string[] }[]
}

export type MyRequests = {
  join_requests: { id: string; organization: { name: string; logo_url: string | null }; status: string; status_label: string; created_at: string; allowed_actions: string[] }[]
  organization_requests: { id: string; name: string; address: string; city: string | null; status: string; status_label: string; reason: string | null; created_at: string; allowed_actions: string[] }[]
  domain: string
}

export type JoinRequestRow = { id: string; name: string; email: string; message: string | null; created_at: string; allowed_actions: string[] }

export type OrganizationRequestRow = { id: string; name: string; subdomain: string; address: string; city: string | null; owner_name: string; owner_email: string; created_at: string; allowed_actions: string[] }

export type SiteSettings = { enabled: boolean; show_prices: boolean; client_signup: boolean; subdomain: string | null; url: string | null; path: string | null }
