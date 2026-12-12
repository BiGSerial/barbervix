import { AlertTriangle, Lock } from 'lucide-react'
import type { MeOrganization } from '../../api/types'

/** 1.38 (S6): aviso de mensalidade da BarberVix. O texto e quem vê vêm do servidor. */
export function BillingNotice({ org }: { org: MeOrganization }) {
  const n = org.billing_notice
  if (!n) return null
  const Icon = n.read_only ? Lock : AlertTriangle
  return (
    <div role="alert" className={`mb-4 flex items-start gap-3 rounded-xl border p-3 text-sm text-ink ${n.read_only ? 'border-danger/40 bg-danger/10' : 'border-warn/40 bg-warn/10'}`}>
      <Icon className={`mt-0.5 size-4 shrink-0 ${n.read_only ? 'text-danger' : 'text-warn'}`} aria-hidden />
      <span><strong>{n.title}.</strong> {n.message}</span>
    </div>
  )
}
