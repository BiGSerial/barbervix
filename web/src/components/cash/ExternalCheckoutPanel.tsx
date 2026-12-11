import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, CreditCard, FlaskConical, QrCode, Smartphone } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import type { TabDetail } from '../../api/types'
import { useConfirm } from '../overlay'
import { Badge, Button, ErrorAlert, SelectField, TextField } from '../ui'

type Attempt = {
  id: string; status: string; status_label: string; channel: string; channel_label: string; amount_label: string; simulated: boolean; external_id: string | null
  reason: string | null; origin: 'staff' | 'customer'; terminal: string | null; qr_data: string | null; qr_svg: string | null; expires_at: string
  allowed_actions: ('refresh' | 'cancel' | 'simulate')[]
}
type Info = {
  data: {
    available: boolean; provider: string | null; environment: string | null; notice: string | null
    channels: { key: string; label: string; needs_email: boolean; methods: { id: string; name: string }[] }[]; attempt: Attempt | null
  }
}
type Link = { url: string; qr_svg: string; expires_at: string }
const OPEN = ['queued', 'pending', 'unknown']

/**
 * Cobrança externa (1.33). Simulador fora de produção, ou a conta Mercado Pago da barbearia (maquininha,
 * QR no balcão, Pix). O servidor cria a ordem, reserva a maquininha, consulta e baixa a comanda; esta
 * tela só pede e mostra. Nada aqui confirma pagamento.
 */
export function ExternalCheckoutPanel({ orgId, tab, onPaid }: { orgId: string; tab: TabDetail; onPaid: (tab: TabDetail) => void }) {
  const qc = useQueryClient()
  const key = ['checkout', orgId, tab.id]
  const info = useQuery({
    queryKey: key, queryFn: () => api.get<Info>(`/organizations/${orgId}/tabs/${tab.id}/checkout`),
    refetchInterval: (q) => (OPEN.includes(q.state.data?.data.attempt?.status ?? '') ? 3000 : false),
  })
  const d = info.data?.data
  const [channel, setChannel] = useState('')
  const current = d?.channels.find((c) => c.key === channel) ?? d?.channels[0]
  const methods = current?.methods ?? []
  const [methodId, setMethodId] = useState('')
  const method = methods.find((m) => m.id === methodId)?.id ?? methods[0]?.id ?? ''
  const [email, setEmail] = useState('')
  const [link, setLink] = useState<Link | null>(null)
  const refresh = () => qc.invalidateQueries({ queryKey: key })
  const start = useMutation({
    // e-mail do pagador: só repassado à operadora no Pix (exigência dela); não fica no cadastro
    mutationFn: () => api.post(`/organizations/${orgId}/tabs/${tab.id}/checkout`, { version: tab.version, channel: current?.key, method_id: method, payer_email: current?.needs_email ? email : null }),
    onSuccess: () => { setEmail(''); void refresh() },
  })
  const makeLink = useMutation({
    mutationFn: () => api.post<{ data: Link }>(`/organizations/${orgId}/tabs/${tab.id}/checkout/link`, { version: tab.version }),
    onSuccess: (r) => setLink(r.data),
  })
  const act = useMutation({
    mutationFn: ({ id, action, outcome }: { id: string; action: 'cancel' | 'simulate' | 'refresh'; outcome?: string }) =>
      api.post(`/organizations/${orgId}/checkout-attempts/${id}/${action}`, outcome ? { outcome } : {}),
    onSuccess: () => void refresh(),
  })
  const approved = d?.attempt?.status === 'approved'
  useEffect(() => {
    if (approved) void api.get<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tab.id}`).then((r) => onPaid(r.data))
  }, [approved, orgId, tab.id, onPaid])

  const [confirm, confirmElement] = useConfirm()
  if (!d?.available) return null
  const a = d.attempt
  const askCancel = async (id: string) => {
    if (await confirm({ title: 'Cancelar a cobrança?', confirmLabel: 'Cancelar cobrança',
      description: 'A cobrança aberta na maquininha ou no QR deixa de valer. Se o cliente já tiver pago, confira no aplicativo do provedor antes. A comanda continua aguardando pagamento.' })) act.mutate({ id, action: 'cancel' })
  }
  const simulated = d.provider === 'simulator'
  const copy = (text: string) => void navigator.clipboard?.writeText(text).then(() => toast.success('Copiado.'))
  return (
    <section className={`flex flex-col gap-3 rounded-2xl border p-4 ${simulated ? 'border-dashed border-warn' : 'border-border'}`}>
      {confirmElement}
      <div className="flex items-center gap-2">
        {simulated ? <FlaskConical className="size-4 text-warn" aria-hidden /> : <CreditCard className="size-4 text-brand-text" aria-hidden />}
        <h3 className="flex-1 font-semibold text-ink">Cobrança externa</h3>
        {simulated ? <Badge tone="warn">SIMULADOR</Badge> : <Badge tone={d.environment === 'production' ? 'brand' : 'warn'}>{d.environment === 'production' ? 'Mercado Pago' : 'Mercado Pago · teste'}</Badge>}
      </div>
      {d.notice && <p className="text-sm text-muted">{d.notice}</p>}
      {(info.error || start.error || act.error || makeLink.error) && <ErrorAlert error={info.error ?? start.error ?? act.error ?? makeLink.error} />}
      {a && OPEN.includes(a.status) ? (
        <div className="flex flex-col gap-3 text-sm">
          <p className="text-ink">{a.channel_label} · {a.amount_label} · <strong>{a.status_label}</strong>{a.terminal ? ` · ${a.terminal}` : ''}{a.origin === 'customer' ? ' · pelo cliente' : ''}</p>
          {a.reason && <p className="text-muted">{a.reason}</p>}
          {a.qr_svg && (
            <div className="flex flex-col items-center gap-2 rounded-xl bg-white p-3">
              <img src={a.qr_svg} alt={a.channel === 'pix' ? 'QR Code Pix' : 'QR Code da cobrança'} className="size-56" />
              {a.qr_data && a.channel === 'pix' && <Button size="sm" variant="secondary" icon={<Copy className="size-4" aria-hidden />} onClick={() => copy(a.qr_data!)}>Copiar Pix copia e cola</Button>}
            </div>
          )}
          <div className="flex flex-wrap gap-2">
            {a.allowed_actions.includes('simulate') && <>
              <Button variant="secondary" loading={act.isPending && act.variables?.outcome === 'approve'} onClick={() => act.mutate({ id: a.id, action: 'simulate', outcome: 'approve' })}>Simular: cliente pagou</Button>
              <Button variant="secondary" loading={act.isPending && act.variables?.outcome === 'reject'} onClick={() => act.mutate({ id: a.id, action: 'simulate', outcome: 'reject' })}>Simular: recusado</Button>
            </>}
            {a.allowed_actions.includes('refresh') && <Button variant="secondary" loading={act.isPending && act.variables?.action === 'refresh'} onClick={() => act.mutate({ id: a.id, action: 'refresh' })}>Consultar agora</Button>}
            {a.allowed_actions.includes('cancel') && <Button variant="secondary" onClick={() => void askCancel(a.id)}>Cancelar cobrança</Button>}
          </div>
        </div>
      ) : (
        <div className="flex flex-col gap-3">
          {a && <p className="text-sm text-muted">Última tentativa: {a.status_label}{a.reason ? ` — ${a.reason}` : ''}</p>}
          <div className="flex flex-wrap items-end gap-2">
            <div className="w-44"><SelectField label="Canal" value={current?.key ?? ''} onChange={(e) => setChannel(e.target.value)}>{d.channels.map((c) => <option key={c.key} value={c.key}>{c.label}</option>)}</SelectField></div>
            <div className="w-44"><SelectField label="Registrar como" value={method} onChange={(e) => setMethodId(e.target.value)}>{methods.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</SelectField></div>
            {current?.needs_email && <div className="w-56"><TextField label="E-mail do pagador (Pix)" type="email" autoComplete="off" value={email} onChange={(e) => setEmail(e.target.value)} hint="Exigido pelo Mercado Pago; não fica salvo." /></div>}
            <Button variant="secondary" icon={current?.key === 'point' ? <CreditCard className="size-4" aria-hidden /> : <QrCode className="size-4" aria-hidden />}
              disabled={!method || (current?.needs_email && !email.includes('@'))} loading={start.isPending} onClick={() => start.mutate()}>
              {simulated ? 'Cobrar no simulador' : current?.key === 'point' ? 'Enviar para a maquininha' : 'Gerar cobrança'}
            </Button>
          </div>
          <div className="flex flex-col gap-2 border-t border-border pt-3">
            <Button variant="ghost" icon={<Smartphone className="size-4" aria-hidden />} loading={makeLink.isPending} onClick={() => makeLink.mutate()}>Cliente paga pelo celular</Button>
            {link && (
              <div className="flex flex-col items-center gap-2 rounded-xl bg-white p-3 text-center">
                <img src={link.qr_svg} alt="QR Code do link de pagamento" className="size-48" />
                <p className="text-xs text-muted">O cliente aponta a câmera. Vale até {new Date(link.expires_at).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}.</p>
                <Button size="sm" variant="secondary" icon={<Copy className="size-4" aria-hidden />} onClick={() => copy(link.url)}>Copiar link</Button>
              </div>
            )}
          </div>
        </div>
      )}
    </section>
  )
}
