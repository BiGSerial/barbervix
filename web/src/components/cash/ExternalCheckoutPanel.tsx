import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FlaskConical } from 'lucide-react'
import { useEffect, useState } from 'react'
import { api } from '../../api/client'
import type { TabDetail } from '../../api/types'
import { Badge, Button, ErrorAlert, SelectField } from '../ui'

type Attempt = {
  id: string; status: string; status_label: string; channel_label: string; amount_label: string; simulated: boolean; external_id: string | null; reason: string | null
  allowed_actions: ('refresh' | 'cancel' | 'simulate')[]
}
type Info = { data: { available: boolean; notice: string; channels: { key: string; label: string; methods: { id: string; name: string }[] }[]; attempt: Attempt | null } }

/**
 * Cobrança externa (1.33a) — nesta versão só o SIMULADOR. O servidor cria a ordem, consulta a situação e
 * baixa a comanda; esta tela só pede e mostra. Nada aqui confirma pagamento.
 */
export function ExternalCheckoutPanel({ orgId, tab, onPaid }: { orgId: string; tab: TabDetail; onPaid: (tab: TabDetail) => void }) {
  const qc = useQueryClient()
  const key = ['checkout', orgId, tab.id]
  const info = useQuery({
    queryKey: key, queryFn: () => api.get<Info>(`/organizations/${orgId}/tabs/${tab.id}/checkout`),
    refetchInterval: (q) => (q.state.data?.data.attempt?.status === 'pending' ? 3000 : false),
  })
  const d = info.data?.data
  const [channel, setChannel] = useState('pix')
  const methods = d?.channels.find((c) => c.key === channel)?.methods ?? []
  const [methodId, setMethodId] = useState('')
  const method = methods.find((m) => m.id === methodId)?.id ?? methods[0]?.id ?? ''
  const refresh = () => qc.invalidateQueries({ queryKey: key })
  const start = useMutation({ mutationFn: () => api.post(`/organizations/${orgId}/tabs/${tab.id}/checkout`, { version: tab.version, channel, method_id: method }), onSuccess: () => void refresh() })
  const act = useMutation({
    mutationFn: ({ id, action, outcome }: { id: string; action: 'cancel' | 'simulate' | 'refresh'; outcome?: string }) =>
      api.post(`/organizations/${orgId}/checkout-attempts/${id}/${action}`, outcome ? { outcome } : {}),
    onSuccess: () => void refresh(),
  })
  const approved = d?.attempt?.status === 'approved'
  useEffect(() => {
    if (approved) void api.get<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tab.id}`).then((r) => onPaid(r.data))
  }, [approved, orgId, tab.id, onPaid])

  if (!d?.available) return null
  const a = d.attempt
  return (
    <section className="flex flex-col gap-3 rounded-2xl border border-dashed border-warn p-4">
      <div className="flex items-center gap-2">
        <FlaskConical className="size-4 text-warn" aria-hidden />
        <h3 className="flex-1 font-semibold text-ink">Cobrança externa</h3>
        <Badge tone="warn">SIMULADOR</Badge>
      </div>
      <p className="text-sm text-muted">{d.notice}</p>
      {(info.error || start.error || act.error) && <ErrorAlert error={info.error ?? start.error ?? act.error} />}
      {a && a.status === 'pending' ? (
        <div className="flex flex-col gap-2 text-sm">
          <p className="text-ink">{a.channel_label} · {a.amount_label} · <strong>{a.status_label}</strong> <span className="font-mono text-xs text-muted">{a.external_id}</span></p>
          <div className="flex flex-wrap gap-2">
            {a.allowed_actions.includes('simulate') && <>
              <Button variant="secondary" loading={act.isPending && act.variables?.outcome === 'approve'} onClick={() => act.mutate({ id: a.id, action: 'simulate', outcome: 'approve' })}>Simular: cliente pagou</Button>
              <Button variant="secondary" loading={act.isPending && act.variables?.outcome === 'reject'} onClick={() => act.mutate({ id: a.id, action: 'simulate', outcome: 'reject' })}>Simular: recusado</Button>
            </>}
            <Button variant="secondary" onClick={() => act.mutate({ id: a.id, action: 'cancel' })}>Cancelar cobrança</Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap items-end gap-2">
          {a && <p className="w-full text-sm text-muted">Última tentativa: {a.status_label}{a.reason ? ` — ${a.reason}` : ''}</p>}
          <div className="w-36"><SelectField label="Canal" value={channel} onChange={(e) => setChannel(e.target.value)}>{d.channels.map((c) => <option key={c.key} value={c.key}>{c.label}</option>)}</SelectField></div>
          <div className="w-44"><SelectField label="Registrar como" value={method} onChange={(e) => setMethodId(e.target.value)}>{methods.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</SelectField></div>
          <Button variant="secondary" disabled={!method} loading={start.isPending} onClick={() => start.mutate()}>Cobrar no simulador</Button>
        </div>
      )}
    </section>
  )
}
