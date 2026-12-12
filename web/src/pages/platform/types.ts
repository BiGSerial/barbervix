/** Painel BarberVix (1.38): tipos do que o servidor devolve. Situação, rótulos e totais vêm prontos. */
export type Tone = 'neutral' | 'success' | 'warn' | 'danger' | 'brand'

export type Plan = {
  id: string
  name: string
  monthly_price_cents: number
  max_units: number | null
  max_professionals: number | null
  max_storage_mb: number | null
  max_emails_month: number | null
  includes_customization: boolean
  active: boolean
  clients?: number
}

export type Summary = {
  clients: number
  with_plan: number
  monthly_recurring_cents: number
  month_label: string
  month_billed_cents: number
  month_received_cents: number
  overdue_cents: number
  overdue_clients: number
}

export type Limit = { used: number | null; max: number | null; unit: string; over: boolean }

export type Account = {
  organization_id: string
  billable: boolean
  billing: { state: string; label: string; tone: Tone; oldest_due: string | null; days_overdue: number; read_only_on: string | null; overdue_cents: number; rules: string }
  subscription: { plan: Plan; price_cents: number | null; monthly_cents: number; billing_day: number; starts_on: string; grace_until: string | null; notes: string | null } | null
  invoices: {
    id: string; period: string; period_label: string; plan_name: string; amount_cents: number; due_on: string
    status: 'open' | 'paid' | 'void'; status_label: string; status_tone: Tone
    paid_on: string | null; method_label: string | null; reference: string | null; void_reason: string | null
    allowed_actions: ('pay' | 'void' | 'reopen')[]
  }[]
  methods: { key: string; label: string }[]
  usage: {
    days: { day: string; label: string; api_requests: number; site_views: number; active_users: number; emails_sent: number }[]
    month: { api_requests: number; site_views: number; emails_sent: number }
    measured_on: string | null
    database_mb: number | null
    limits: { units: Limit; professionals: Limit; storage: Limit; emails: Limit }
    product: { appointments_month: number; tabs_closed_month: number } | null
  }
  demo_access: {
    owner: { name: string; email: string; password_settable: boolean } | null
    staff: { name: string; email: string; role: string }[]
    staff_password_note: string
  } | null
  allowed_actions: string[]
}

export const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('pt-BR') : '—')
export const count = (n: number) => n.toLocaleString('pt-BR')
