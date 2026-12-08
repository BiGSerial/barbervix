import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, FileSignature, ShieldCheck, ThumbsDown } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { PayoutDetail, PayoutRow } from '../../api/types'
import { Sheet } from '../overlay'
import { Badge, Button, Card, ErrorAlert, Skeleton, TextField } from '../ui'
import { SignaturePad } from './SignaturePad'

/** Recibos de acerto (1.14): lista, detalhe, assinatura, contestação e cancelamento. As ações vêm do servidor. */
const TONE = { pending_signature: 'warn', signed: 'success', disputed: 'danger', cancelled: 'neutral' } as const

const pdfUrl = (orgId: string, id: string) => `/api/v1/organizations/${orgId}/commission-payouts/${id}/pdf`

export function PayoutList({ orgId, rows, showProfessional, empty }: { orgId: string; rows: PayoutRow[]; showProfessional?: boolean; empty: string }) {
  const [open, setOpen] = useState<string | null>(null)
  if (rows.length === 0) return <Card><p className="p-4 text-sm text-muted">{empty}</p></Card>
  return (
    <>
      <Card>
        <ul className="divide-y divide-line">
          {rows.map((p) => (
            <li key={p.id}>
              <button type="button" onClick={() => setOpen(p.id)} className="flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4">
                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><FileSignature className="size-5" aria-hidden /></span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-semibold text-ink">{p.code}{showProfessional ? ` · ${p.professional.name}` : ''}</span>
                  <span className="block truncate text-sm text-muted">{p.period_label} · {p.method_label} em {p.paid_on_label}</span>
                </span>
                <span className="flex shrink-0 flex-col items-end gap-1">
                  <span className="font-semibold tabular-nums text-ink">{p.net_label}</span>
                  <Badge tone={TONE[p.status]}>{p.status_label}</Badge>
                </span>
              </button>
            </li>
          ))}
        </ul>
      </Card>
      {open && <PayoutSheet orgId={orgId} id={open} onClose={() => setOpen(null)} />}
    </>
  )
}

function PayoutSheet({ orgId, id, onClose }: { orgId: string; id: string; onClose: () => void }) {
  const client = useQueryClient()
  const key = ['payout', orgId, id]
  const res = useQuery({ queryKey: key, queryFn: () => api.get<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts/${id}`) })
  const p = res.data?.data
  const [mode, setMode] = useState<'view' | 'sign' | 'dispute' | 'cancel'>('view')
  const [signature, setSignature] = useState<string | null>(null)
  const [password, setPassword] = useState('')
  const [accepted, setAccepted] = useState(false)
  const [reason, setReason] = useState('')
  const done = (msg: string) => (r: { data: PayoutDetail }) => {
    client.setQueryData(key, r)
    void client.invalidateQueries({ queryKey: ['payouts', orgId] })
    void client.invalidateQueries({ queryKey: ['earnings', orgId] })
    setMode('view'); setPassword(''); setReason('')
    toast.success(msg)
  }
  const sign = useMutation({
    mutationFn: () => api.post<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts/${id}/sign`, { password, signature, accepted }),
    onSuccess: done('Recibo assinado. A gerência já tem a cópia.'),
  })
  const dispute = useMutation({ mutationFn: () => api.post<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts/${id}/dispute`, { reason }), onSuccess: done('Contestação enviada à gerência.') })
  const cancel = useMutation({ mutationFn: () => api.post<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts/${id}/cancel`, { reason }), onSuccess: done('Recibo cancelado.') })
  const fields = sign.error instanceof ApiError ? sign.error.fields : undefined

  const footer = p && (
    mode === 'sign' ? <>
      <Button variant="secondary" onClick={() => setMode('view')}>Voltar</Button>
      <Button icon={<FileSignature className="size-4" aria-hidden />} loading={sign.isPending} disabled={!signature || !accepted || password === ''} onClick={() => sign.mutate()}>Assinar recibo</Button>
    </> : mode === 'dispute' || mode === 'cancel' ? <>
      <Button variant="secondary" onClick={() => setMode('view')}>Voltar</Button>
      <Button variant="danger" loading={dispute.isPending || cancel.isPending} disabled={reason.trim().length < (mode === 'dispute' ? 5 : 3)}
        onClick={() => (mode === 'dispute' ? dispute.mutate() : cancel.mutate())}>{mode === 'dispute' ? 'Enviar contestação' : 'Cancelar recibo'}</Button>
    </> : <>
      {p.allowed_actions.includes('cancel') && <Button variant="ghost" onClick={() => setMode('cancel')}>Cancelar recibo</Button>}
      {p.allowed_actions.includes('dispute') && <Button variant="secondary" icon={<ThumbsDown className="size-4" aria-hidden />} onClick={() => setMode('dispute')}>Contestar</Button>}
      <a href={pdfUrl(orgId, id)} download className="inline-flex min-h-[var(--control-h)] items-center gap-2 rounded-xl border border-line px-4 font-medium text-ink hover:bg-surface-2">
        <Download className="size-4" aria-hidden /> Baixar PDF
      </a>
      {p.allowed_actions.includes('sign') && <Button icon={<FileSignature className="size-4" aria-hidden />} onClick={() => setMode('sign')}>Assinar</Button>}
    </>
  )

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={p ? `Recibo ${p.code}` : 'Recibo'} description={p ? `${p.professional.name} · ${p.unit.name}` : undefined} footer={footer}>
      {res.isPending ? <Skeleton className="h-64 w-full rounded-2xl" /> : res.error ? <ErrorAlert error={res.error} /> : p && (
        <div className="flex flex-col gap-5">
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone={TONE[p.status]}>{p.status_label}</Badge>
            <span className="text-sm text-muted">Emitido em {p.issued_label} por {p.document.issued.by}</span>
          </div>
          {p.dispute_reason && <p className="rounded-xl bg-danger-soft p-3 text-sm text-danger"><strong>Contestação:</strong> {p.dispute_reason}</p>}
          {p.cancel_reason && <p className="rounded-xl bg-surface-2 p-3 text-sm text-ink"><strong>Cancelado:</strong> {p.cancel_reason}</p>}

          <Card className="p-4">
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-sm">
              <dt className="text-muted">Período</dt><dd className="text-ink">{p.document.period.from} a {p.document.period.to}</dd>
              <dt className="text-muted">Serviços</dt><dd className="text-ink">{p.document.services} · produção {p.document.base}</dd>
              <dt className="text-muted">Pagamento</dt><dd className="text-ink">{p.document.payment.method} em {p.document.payment.paid_on}{p.document.payment.note ? ` · ${p.document.payment.note}` : ''}</dd>
            </dl>
            <ul className="mt-4 divide-y divide-line border-t border-line text-sm">
              <li className="flex justify-between py-2"><span>Comissão liberada</span><span className="tabular-nums">{p.document.totals.commission}</span></li>
              {p.document.lines.map((l, i) => (
                <li key={i} className="flex justify-between gap-3 py-2">
                  <span className="min-w-0">{l.date && <span className="text-muted">{l.date} · </span>}{l.kind}: {l.description}{l.method ? <span className="text-muted"> ({l.method})</span> : null}</span>
                  <span className="shrink-0 tabular-nums">{l.amount}</span>
                </li>
              ))}
              {p.document.totals.consumption && p.document.consumptions && p.document.consumptions.length > 0 && (
                <li className="flex justify-between py-2"><span>Consumo de produtos</span><span className="tabular-nums">− {p.document.totals.consumption}</span></li>
              )}
              <li className="flex justify-between py-2 text-base font-bold text-ink"><span>Valor líquido</span><span className="tabular-nums">{p.document.totals.net}</span></li>
            </ul>
          </Card>

          {p.status === 'signed' && (
            <p className="flex items-start gap-2 rounded-xl bg-success-soft p-3 text-sm text-ink">
              <ShieldCheck className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />
              <span>Assinado por <strong>{p.signer_name}</strong> em {p.signed_label}. Código de verificação <strong className="tabular-nums">{p.verification_code}</strong>.</span>
            </p>
          )}

          {mode === 'sign' && (
            <section className="flex flex-col gap-4" aria-label="Assinar recibo">
              <ErrorAlert error={sign.error} />
              <label className="flex items-start gap-3 rounded-xl border border-line p-3 text-sm text-ink">
                <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" checked={accepted} onChange={(e) => setAccepted(e.target.checked)} />
                <span>{p.declaration}</span>
              </label>
              <SignaturePad onChange={setSignature} />
              {fields?.signature && <p className="text-sm text-danger">{fields.signature.join(' ')}</p>}
              <TextField label="Sua senha do BarberVix" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)}
                error={fields?.password} hint="Confirma que é você quem está assinando." />
              <p className="text-xs text-muted">{p.document.legal}</p>
            </section>
          )}
          {(mode === 'dispute' || mode === 'cancel') && (
            <section className="flex flex-col gap-3">
              <ErrorAlert error={mode === 'dispute' ? dispute.error : cancel.error} />
              <TextField label={mode === 'dispute' ? 'O que está errado?' : 'Motivo do cancelamento'} maxLength={mode === 'dispute' ? 300 : 200} value={reason}
                onChange={(e) => setReason(e.target.value)} hint={mode === 'dispute' ? 'A gerência vê o motivo e refaz o acerto.' : 'Os lançamentos voltam a ficar disponíveis para outro acerto.'} />
            </section>
          )}
          {mode === 'view' && <ItemizedReceipt doc={p.document} />}
          {mode === 'view' && p.document.days.length > 0 && (
            <details className="text-sm">
              <summary className="cursor-pointer font-medium text-ink">Serviços por dia ({p.document.days.length})</summary>
              <ul className="mt-2 divide-y divide-line">
                {p.document.days.map((d) => <li key={d.date} className="flex justify-between py-1.5"><span>{d.date} · {d.services} serv.</span><span className="tabular-nums">{d.commission}</span></li>)}
              </ul>
            </details>
          )}
        </div>
      )}
    </Sheet>
  )
}

/** Serviços e consumo discriminados (recibo versão 2, 1.15 K12–K13). Recibos antigos não têm. */
function ItemizedReceipt({ doc }: { doc: PayoutDetail['document'] }) {
  if (!doc.service_items && !doc.consumption_items) return null
  return (
    <div className="flex flex-col gap-4 text-sm">
      {doc.service_items && doc.service_items.length > 0 && (
        <section>
          <h3 className="mb-1 font-semibold text-ink">Serviços</h3>
          <table className="w-full">
            <thead><tr className="text-left text-xs text-muted"><th className="py-1 font-medium">Serviço</th><th className="py-1 text-right font-medium">Qtd.</th><th className="py-1 text-right font-medium">Comissão</th></tr></thead>
            <tbody className="divide-y divide-line">
              {doc.service_items.map((s) => <tr key={s.name}><td className="py-1.5">{s.name}</td><td className="py-1.5 text-right tabular-nums">{s.quantity}</td><td className="py-1.5 text-right tabular-nums">{s.commission}</td></tr>)}
              <tr className="font-semibold text-ink"><td className="py-1.5">Total</td><td className="py-1.5 text-right tabular-nums">{doc.service_quantity}</td><td className="py-1.5 text-right tabular-nums">{doc.totals.commission}</td></tr>
            </tbody>
          </table>
        </section>
      )}
      {doc.consumption_items && doc.consumption_items.length > 0 && (
        <section>
          <h3 className="mb-1 font-semibold text-ink">Consumo de produtos</h3>
          <table className="w-full">
            <thead><tr className="text-left text-xs text-muted"><th className="py-1 font-medium">Produto</th><th className="py-1 text-right font-medium">Qtd.</th><th className="py-1 text-right font-medium">Valor</th></tr></thead>
            <tbody className="divide-y divide-line">
              {doc.consumption_items.map((c) => <tr key={c.name}><td className="py-1.5">{c.name}</td><td className="py-1.5 text-right tabular-nums">{c.quantity}</td><td className="py-1.5 text-right tabular-nums">{c.total}</td></tr>)}
              <tr className="font-semibold text-ink"><td className="py-1.5">Total</td><td className="py-1.5 text-right tabular-nums">{doc.consumption_quantity}</td><td className="py-1.5 text-right tabular-nums">{doc.totals.consumption}</td></tr>
            </tbody>
          </table>
          <details className="mt-2">
            <summary className="cursor-pointer text-muted">Lançamentos com data e hora ({doc.consumptions?.length ?? 0})</summary>
            <ul className="mt-1 divide-y divide-line">
              {doc.consumptions?.map((c, i) => <li key={i} className="flex justify-between gap-3 py-1.5"><span>{c.at} · {c.quantity}× {c.product}</span><span className="tabular-nums">{c.total}</span></li>)}
            </ul>
          </details>
        </section>
      )}
    </div>
  )
}
