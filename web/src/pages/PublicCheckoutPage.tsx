import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Copy, CreditCard, QrCode } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import { Credit } from '../components/shell/Credit'
import { Badge, Button, ErrorAlert, Loading, TextField } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

type State = {
  organization: string; unit: string; tab_number: number; total_label: string; paid: boolean; simulated: boolean; expires_at: string
  channels: { key: string; label: string; needs_email: boolean }[]
  attempt: {
    status: string; status_label: string; channel: string; qr_data: string | null; qr_svg: string | null; terminal: string | null
    queue_ahead: number | null; reserved_until: string | null; expires_at: string; allowed_actions: ('ready' | 'cancel')[]
  } | null
}
const OPEN = ['queued', 'pending', 'unknown']

/**
 * Autoatendimento do pagamento (1.33d), sem login: o link é a credencial. Mostra só o que o servidor
 * calculou (comanda, total, QR). Nada é guardado no aparelho; a confirmação vem da operadora.
 */
export function PublicCheckoutPage() {
  const { token = '' } = useParams()
  const qc = useQueryClient()
  const key = ['public-checkout', token]
  const path = `/public/checkout/${encodeURIComponent(token)}`
  const info = useQuery({
    queryKey: key, queryFn: () => api.get<{ data: State }>(path), retry: false, gcTime: 0,
    refetchInterval: (q) => (OPEN.includes(q.state.data?.data.attempt?.status ?? '') ? 3000 : false),
  })
  const d = info.data?.data
  useDocumentTitle(d ? `Pagamento · ${d.organization}` : 'Pagamento')
  const [email, setEmail] = useState('')
  const set = (r: { data: State }) => qc.setQueryData(key, r)
  const start = useMutation({ mutationFn: (c: { key: string; needs_email: boolean }) => api.post<{ data: State }>(path, { channel: c.key, payer_email: c.needs_email ? email : null }), onSuccess: set })
  const act = useMutation({ mutationFn: (a: 'ready' | 'cancel') => api.post<{ data: State }>(`${path}/${a}`), onSuccess: set })
  const a = d?.attempt
  const open = a && OPEN.includes(a.status)

  return (
    <div className="flex min-h-dvh flex-col bg-bg">
      <header className="barber-stripes h-2" aria-hidden />
      <main className="mx-auto flex w-full max-w-md flex-1 flex-col gap-6 px-5 py-10">
        {info.isPending ? <Loading /> : info.error ? <ErrorAlert error={info.error} /> : d && (
          <>
            <div>
              <p className="text-sm font-semibold uppercase tracking-wide text-brand-text">{d.organization} · {d.unit}</p>
              <h1 className="mt-1 text-3xl font-semibold text-ink">Comanda #{d.tab_number}</h1>
              <p className="mt-2 text-2xl font-semibold text-ink">{d.total_label}</p>
              {d.simulated && <Badge tone="warn">SIMULADOR — nada é cobrado</Badge>}
            </div>
            {(start.error || act.error) && <ErrorAlert error={start.error ?? act.error} />}

            {d.paid ? (
              <div role="status" className="flex flex-col items-center gap-3 rounded-3xl bg-success-soft p-8 text-center">
                <CheckCircle2 className="size-14 text-success" aria-hidden />
                <p className="text-xl font-semibold text-ink">Pagamento confirmado</p>
                <p className="text-muted">Obrigado! Pode fechar esta página.</p>
              </div>
            ) : open && a ? (
              <div className="flex flex-col gap-4 rounded-3xl border border-border p-5" role="status" aria-live="polite">
                <p className="font-semibold text-ink">{a.status_label}</p>
                {a.status === 'queued' && a.terminal == null && <p className="text-muted">Maquininha ocupada. {a.queue_ahead ? `${a.queue_ahead} pessoa(s) na sua frente.` : 'Você é o próximo.'}</p>}
                {a.status === 'queued' && a.terminal && (
                  <>
                    <p className="text-muted">A maquininha <strong className="text-ink">{a.terminal}</strong> está reservada para você{a.reserved_until ? ` até ${new Date(a.reserved_until).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}` : ''}. Vá até ela e toque abaixo.</p>
                    <Button icon={<CreditCard className="size-4" aria-hidden />} loading={act.isPending && act.variables === 'ready'} onClick={() => act.mutate('ready')}>Estou na maquininha</Button>
                  </>
                )}
                {a.status === 'pending' && a.channel === 'point' && <p className="text-muted">Siga as instruções na maquininha{a.terminal ? ` ${a.terminal}` : ''}.</p>}
                {d.simulated && !a.qr_svg && <p className="text-muted">Simulador: nenhum QR ou código Pix é gerado. A equipe simula o resultado no balcão.</p>}
                {a.qr_svg && (
                  <div className="flex flex-col items-center gap-2 rounded-2xl bg-white p-4">
                    <img src={a.qr_svg} alt="QR Code para pagar" className="size-60" />
                    {a.qr_data && a.channel === 'pix' && <Button variant="secondary" icon={<Copy className="size-4" aria-hidden />} onClick={() => void navigator.clipboard?.writeText(a.qr_data!).then(() => toast.success('Código Pix copiado.'))}>Copiar código Pix</Button>}
                  </div>
                )}
                {a.allowed_actions.includes('cancel') && <Button variant="ghost" loading={act.isPending && act.variables === 'cancel'} onClick={() => act.mutate('cancel')}>Cancelar e escolher outra forma</Button>}
              </div>
            ) : d.channels.length === 0 ? (
              <p className="rounded-2xl bg-surface-2 p-4 text-muted">Este link não aceita mais pagamentos. Peça um novo na recepção.</p>
            ) : (
              <div className="flex flex-col gap-3">
                {a && <p className="text-sm text-muted">Tentativa anterior: {a.status_label}.</p>}
                <p className="font-semibold text-ink">Como você quer pagar?</p>
                {d.channels.some((c) => c.needs_email) && <TextField label="Seu e-mail (só para o Pix)" type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} hint="Exigido pelo Mercado Pago. Não fica salvo na barbearia." />}
                {d.channels.map((c) => (
                  <Button key={c.key} variant="secondary" icon={c.key === 'point' ? <CreditCard className="size-4" aria-hidden /> : <QrCode className="size-4" aria-hidden />}
                    disabled={c.needs_email && !email.includes('@')} loading={start.isPending && start.variables?.key === c.key} onClick={() => start.mutate(c)}>{c.label}</Button>
                ))}
              </div>
            )}
          </>
        )}
      </main>
      <Credit />
    </div>
  )
}
