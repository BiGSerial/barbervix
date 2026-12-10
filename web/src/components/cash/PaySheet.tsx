import { useMutation, useQuery } from '@tanstack/react-query'
import { Plus, Printer, Trash2 } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { PaymentMethodOption, PaymentPreview, TabDetail } from '../../api/types'
import { errorMessage } from '../../lib/errors'
import { MoneyField } from '../forms'
import { Sheet } from '../overlay'
import { Button, ErrorAlert, TextField } from '../ui'
import { ExternalCheckoutPanel } from './ExternalCheckoutPanel'

type Part = { key: string; method_id: string; amount: number | null; received: number | null; reference: string; due_on: string }

/**
 * Recebimento: a pessoa escolhe as formas e os valores; falta pagar, troco e erros vêm da prévia do
 * servidor (F10). Pagamentos são só registrados (ADR-0006).
 */
export function PaySheet({ orgId, tab, methods, onClose, onPaid }: {
  orgId: string; tab: TabDetail; methods: PaymentMethodOption[]; onClose: () => void; onPaid: (tab: TabDetail) => void
}) {
  const [parts, setParts] = useState<Part[]>([{ key: crypto.randomUUID(), method_id: methods[0]?.id ?? '', amount: tab.totals.total_cents || null, received: null, reference: '', due_on: '' }])
  const [requestId] = useState(() => crypto.randomUUID()) // mesmo pedido em repetições (F9)
  const body = useMemo(() => ({
    parts: tab.totals.total_cents === 0 ? [] : parts.map((p) => ({
      method_id: p.method_id, amount_cents: p.amount ?? 0,
      received_cents: kindOf(methods, p.method_id) === 'cash' ? p.received : null,
      reference: p.reference.trim() || null,
      due_on: kindOf(methods, p.method_id) === 'account' ? p.due_on || null : null,
    })),
  }), [parts, methods, tab.totals.total_cents])

  const [debounced, setDebounced] = useState(body)
  useEffect(() => { const id = window.setTimeout(() => setDebounced(body), 250); return () => window.clearTimeout(id) }, [body])
  const preview = useQuery({
    queryKey: ['payment-preview', orgId, tab.id, debounced],
    queryFn: () => api.post<{ data: PaymentPreview }>(`/organizations/${orgId}/tabs/${tab.id}/payment-preview`, debounced),
    placeholderData: (prev) => prev,
  })
  const p = preview.data?.data

  const pay = useMutation({
    mutationFn: () => api.post<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tab.id}/pay`, { version: tab.version, request_id: requestId, ...body }),
    onSuccess: (res) => { toast.success(`Comanda ${res.data.label} paga.`); onPaid(res.data) },
    onError: (e) => { if (!(e instanceof ApiError) || e.status >= 500 || e.status === 0) toast.error(errorMessage(e)) },
  })
  const fieldError = (i: number, f: string) => p?.errors[`parts.${i}.${f}`] ?? (pay.error instanceof ApiError ? pay.error.fields[`parts.${i}.${f}`] : undefined)
  const set = (key: string, patch: Partial<Part>) => setParts((all) => all.map((x) => (x.key === key ? { ...x, ...patch } : x)))

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Receber comanda ${tab.label}`} description={`${tab.name} · total ${tab.totals.total_label}`}
      footer={<>
        <Button variant="secondary" onClick={onClose}>Voltar</Button>
        <Button loading={pay.isPending} disabled={!p?.valid || preview.isFetching} onClick={() => pay.mutate()}>Confirmar recebimento</Button>
      </>}>
      <div className="flex flex-col gap-5">
        <p className="rounded-xl bg-surface-2 p-3 text-sm text-muted">Registre a forma <strong>informada pelo cliente</strong>. O recebimento manual não é confirmado por banco ou operadora: confira na maquininha ou no extrato.</p>
        {pay.error instanceof ApiError && !Object.keys(pay.error.fields).length && <ErrorAlert error={pay.error} />}
        {tab.allowed_actions.includes('external_checkout') && tab.totals.total_cents > 0 && <ExternalCheckoutPanel orgId={orgId} tab={tab} onPaid={onPaid} />}

        {tab.totals.total_cents === 0 ? <p className="text-ink">Comanda sem valor a cobrar (cortesia). Confirme para encerrar.</p> : (
          <ul className="flex flex-col gap-4">
            {parts.map((part, i) => {
              const cash = kindOf(methods, part.method_id) === 'cash'
              return (
                <li key={part.key} className="flex flex-col gap-3 rounded-2xl border border-line p-3">
                  <div className="flex items-center gap-2">
                    <div role="group" aria-label={`Forma ${i + 1}`} className="flex flex-1 flex-wrap gap-1.5">
                      {methods.map((m) => (
                        <button key={m.id} type="button" aria-pressed={part.method_id === m.id} onClick={() => set(part.key, { method_id: m.id, received: null })}
                          className={`min-h-10 rounded-xl border px-3 text-sm font-medium transition ${part.method_id === m.id ? 'border-brand bg-brand text-on-brand' : 'border-line bg-surface text-ink hover:bg-surface-2'}`}>
                          {m.name}
                        </button>
                      ))}
                    </div>
                    {parts.length > 1 && <Button size="icon" variant="ghost" aria-label="Remover forma" onClick={() => setParts((all) => all.filter((x) => x.key !== part.key))}><Trash2 className="size-4" /></Button>}
                  </div>
                  <div className="grid gap-3 sm:grid-cols-2">
                    <MoneyField label="Valor" cents={part.amount} onChange={(v) => set(part.key, { amount: v })} error={fieldError(i, 'amount_cents') ?? fieldError(i, 'method_id')} />
                    {kindOf(methods, part.method_id) === 'account'
                      ? <TextField label="Vencimento do fiado" type="date" required value={part.due_on} onChange={(e) => set(part.key, { due_on: e.target.value })}
                          hint="Até 60 dias. Só para cliente cadastrado." error={fieldError(i, 'due_on')} />
                      : cash
                      ? <MoneyField label="Recebido em dinheiro" cents={part.received} onChange={(v) => set(part.key, { received: v })} hint="Opcional. O troco é calculado." error={fieldError(i, 'received_cents')} />
                      : <TextField label="Referência (opcional)" maxLength={20} placeholder="NSU ou final do Pix" value={part.reference} onChange={(e) => set(part.key, { reference: e.target.value })}
                          hint="Nunca o número do cartão." error={fieldError(i, 'reference')} />}
                  </div>
                </li>
              )
            })}
          </ul>
        )}
        {tab.totals.total_cents > 0 && parts.length < 5 && (
          <Button variant="secondary" icon={<Plus className="size-4" aria-hidden />}
            onClick={() => setParts((all) => [...all, { key: crypto.randomUUID(), method_id: methods.find((m) => !all.some((x) => x.method_id === m.id))?.id ?? methods[0].id, amount: p && p.remaining_cents > 0 ? p.remaining_cents : null, received: null, reference: '', due_on: '' }])}>
            Dividir em outra forma
          </Button>
        )}

        {p && (
          <section aria-live="polite" className="rounded-2xl border border-line p-4">
            <Row label="Total" value={p.total_label} strong />
            <Row label="Informado" value={p.paid_label} />
            <Row label={p.remaining_cents >= 0 ? 'Falta' : 'Passou do total'} value={p.remaining_label} tone={p.remaining_cents === 0 ? 'ok' : 'warn'} />
            {p.change_cents > 0 && <Row label="Troco" value={p.change_label} strong />}
            {p.errors.parts?.map((e) => <p key={e} className="mt-2 text-sm text-danger">{e}</p>)}
          </section>
        )}
      </div>
    </Sheet>
  )
}

function kindOf(methods: PaymentMethodOption[], id: string) {
  return methods.find((m) => m.id === id)?.kind
}

function Row({ label, value, strong, tone }: { label: string; value: string; strong?: boolean; tone?: 'ok' | 'warn' }) {
  return (
    <div className="flex items-baseline justify-between py-1">
      <span className="text-muted">{label}</span>
      <span className={`tabular-nums ${strong ? 'text-xl font-bold text-ink' : ''} ${tone === 'ok' ? 'text-success' : tone === 'warn' ? 'font-semibold text-warn' : 'text-ink'}`}>{value}</span>
    </div>
  )
}

export function ReceiptLink({ orgId, tabId }: { orgId: string; tabId: string }) {
  return (
    <Link to={`/o/${orgId}/recibo/${tabId}`} target="_blank" className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-line px-3 text-sm font-medium text-ink hover:bg-surface-2">
      <Printer className="size-4" aria-hidden /> Recibo
    </Link>
  )
}
