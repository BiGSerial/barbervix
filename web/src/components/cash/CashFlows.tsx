import { useMutation } from '@tanstack/react-query'
import { Banknote, Calculator, CheckCircle2, CreditCard, Lock, Unlock } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { CashSessionView } from '../../api/types'
import { cx } from '../../lib/cx'
import { MoneyField } from '../forms'
import { Modal } from '../overlay'
import { stepStates } from '../../lib/steps'
import { Done, Steps } from '../steps'
import { Button, Card, ErrorAlert, TextField } from '../ui'

const brl = (cents: number) => (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/** Cédulas e moedas em circulação (Banco Central). */
const PIECES = [20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 25, 10, 5]

/**
 * Ajuda para contar a gaveta: quantas notas e moedas de cada valor. Só facilita a digitação;
 * o valor que vale é o total enviado ao servidor, que confere com o esperado.
 */
export function CashCounter({ onTotal }: { onTotal: (cents: number) => void }) {
  const [qty, setQty] = useState<Record<number, string>>({})
  const total = PIECES.reduce((sum, p) => sum + p * (Number(qty[p]) || 0), 0)
  const set = (p: number, v: string) => {
    const next = { ...qty, [p]: v.replace(/\D/g, '').slice(0, 4) }
    setQty(next)
    onTotal(PIECES.reduce((sum, x) => sum + x * (Number(next[x]) || 0), 0))
  }
  return (
    <div className="rounded-2xl bg-surface-2 p-3">
      <p className="mb-2 text-sm font-medium text-ink">Quantas de cada?</p>
      <div className="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6">
        {PIECES.map((p) => (
          <label key={p} className="flex flex-col gap-1 rounded-xl bg-surface p-2 text-xs text-muted">
            <span className="flex items-center gap-1">{p >= 200 ? <Banknote className="size-3.5" aria-hidden /> : <span aria-hidden className="inline-block size-3 rounded-full border border-current" />}{brl(p)}</span>
            <input inputMode="numeric" value={qty[p] ?? ''} placeholder="0" onChange={(e) => set(p, e.target.value)}
              className="h-9 w-full rounded-lg border border-line bg-surface px-2 text-right text-base tabular-nums text-ink" aria-label={`Quantidade de ${brl(p)}`} />
          </label>
        ))}
      </div>
      <p className="mt-2 text-right text-sm text-muted">Total contado: <strong className="tabular-nums text-ink">{brl(total)}</strong></p>
    </div>
  )
}

/** Abrir o caixa: contar o troco e começar. */
export function OpenCashCard({ orgId, unitId, onOpened }: { orgId: string; unitId: string; onOpened: () => void }) {
  const [cents, setCents] = useState<number | null>(null)
  const [counting, setCounting] = useState(false)
  const open = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/cash/open`, { unit_id: unitId, opening_cents: cents ?? 0 }),
    onSuccess: () => { toast.success('Caixa aberto. Bom trabalho!'); onOpened() },
  })
  return (
    <Card className="flex flex-col gap-4 p-5">
      <div className="flex items-start gap-3">
        <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Unlock className="size-5" aria-hidden /></span>
        <div>
          <h2 className="font-display text-xl font-semibold text-ink">Abrir o caixa</h2>
          <p className="text-muted">Conte o dinheiro que já está na gaveta para dar troco. Se não tiver nada, deixe zero.</p>
        </div>
      </div>
      <ErrorAlert error={open.error} />
      <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
        <div className="w-full sm:w-56"><MoneyField label="Dinheiro na gaveta (troco)" cents={cents} onChange={setCents} /></div>
        <Button variant="secondary" icon={<Calculator className="size-4" aria-hidden />} onClick={() => setCounting((c) => !c)}>{counting ? 'Esconder contagem' : 'Contar notas e moedas'}</Button>
        <Button className="sm:ml-auto" icon={<Unlock className="size-4" aria-hidden />} loading={open.isPending} onClick={() => open.mutate()}>Abrir caixa</Button>
      </div>
      {counting && <CashCounter onTotal={setCents} />}
    </Card>
  )
}

/**
 * Fechar o caixa em 3 passos: dinheiro da gaveta, cartão e Pix, conferir e fechar.
 * Contagem às cegas: quem fecha não vê o esperado. Se não bater, o servidor pede a explicação.
 */
export function CloseCashWizard({ orgId, session, onClose, onClosed }: { orgId: string; session: CashSessionView; onClose: () => void; onClosed: (s: CashSessionView) => void }) {
  const methods = session.methods_to_count ?? []
  const cash = methods.filter((m) => m.kind === 'cash')
  const others = methods.filter((m) => m.kind !== 'cash')
  const titles = ['Dinheiro da gaveta', ...(others.length ? ['Cartão e Pix'] : []), 'Conferir e fechar']
  const [step, setStep] = useState(0)
  const [informed, setInformed] = useState<Record<string, number | null>>({})
  const [notes, setNotes] = useState<Record<string, string>>({})
  const [counting, setCounting] = useState(false)
  const [requestId] = useState(() => crypto.randomUUID())
  const close = useMutation({
    mutationFn: () => api.post<{ data: CashSessionView }>(`/organizations/${orgId}/cash-sessions/${session.id}/close`, {
      request_id: requestId,
      counts: methods.map((m) => ({ method_id: m.id, informed_cents: informed[m.id] ?? 0, justification: notes[m.id]?.trim() || null })),
    }),
    onSuccess: (res) => { toast.success('Caixa fechado.'); onClosed(res.data) },
  })
  const fields = close.error instanceof ApiError ? close.error.fields : {}
  const mismatched = methods.filter((m) => fields[`counts.${m.id}.justification`])
  const last = titles.length - 1
  const kind = titles[step]

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="lg" title="Fechar o caixa"
      description="Conte com calma. O sistema compara com o que foi registrado e mostra o resultado no fim."
      footer={<>
        <Button variant="secondary" onClick={() => (step === 0 ? onClose() : setStep(step - 1))}>{step === 0 ? 'Cancelar' : 'Voltar'}</Button>
        {step < last ? <Button onClick={() => setStep(step + 1)}>Continuar</Button>
          : <Button icon={<Lock className="size-4" aria-hidden />} loading={close.isPending} onClick={() => close.mutate()}>Fechar o caixa</Button>}
      </>}>
      <div className="flex flex-col gap-5">
        <Steps steps={stepStates(titles, step)} label="Fechamento do caixa" />
        {kind === 'Dinheiro da gaveta' && (
          <div className="flex flex-col gap-4">
            <p className="text-ink">Tire todo o dinheiro da gaveta e conte, <strong>incluindo o troco</strong> do começo do dia.</p>
            {cash.map((m) => (
              <div key={m.id} className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div className="w-full sm:w-64"><MoneyField label={`${m.name} contado`} cents={informed[m.id] ?? null} onChange={(v) => setInformed({ ...informed, [m.id]: v })} /></div>
                <Button variant="secondary" icon={<Calculator className="size-4" aria-hidden />} onClick={() => setCounting((c) => !c)}>{counting ? 'Esconder contagem' : 'Contar notas e moedas'}</Button>
              </div>
            ))}
            {counting && cash[0] && <CashCounter onTotal={(v) => setInformed({ ...informed, [cash[0].id]: v })} />}
            {cash.length === 0 && <p className="text-muted">Esta unidade não recebe em dinheiro. Pode continuar.</p>}
          </div>
        )}
        {kind === 'Cartão e Pix' && (
          <div className="flex flex-col gap-4">
            <p className="flex items-start gap-2 text-ink"><CreditCard className="mt-0.5 size-5 shrink-0 text-muted" aria-hidden />
              Abra o relatório do dia na maquininha e o aplicativo do banco. Digite o total de cada forma.</p>
            <div className="grid gap-4 sm:grid-cols-2">
              {others.map((m) => (
                <MoneyField key={m.id} label={m.name} cents={informed[m.id] ?? null} onChange={(v) => setInformed({ ...informed, [m.id]: v })} />
              ))}
            </div>
          </div>
        )}
        {step === last && (
          <div className="flex flex-col gap-4">
            <p className="text-ink">Confira o que você contou antes de fechar:</p>
            <ul className="divide-y divide-line rounded-2xl border border-line">
              {methods.map((m) => (
                <li key={m.id} className="flex items-center justify-between gap-3 p-3">
                  <span className="text-ink">{m.name}</span>
                  <span className="font-semibold tabular-nums text-ink">{brl(informed[m.id] ?? 0)}</span>
                </li>
              ))}
            </ul>
            {mismatched.length > 0 && (
              <div className="flex flex-col gap-3 rounded-2xl bg-warn-soft p-4">
                <p className="font-medium text-ink">O valor não bateu com o registrado em: {mismatched.map((m) => m.name).join(', ')}.</p>
                <p className="text-sm text-ink">Conte de novo (use Voltar). Se estiver certo, explique o motivo para fechar assim mesmo.</p>
                {mismatched.map((m) => (
                  <TextField key={m.id} label={`Explicação · ${m.name}`} maxLength={200} placeholder="Ex.: troco dado a mais, cliente pagou depois…" value={notes[m.id] ?? ''}
                    onChange={(e) => setNotes({ ...notes, [m.id]: e.target.value })} error={fields[`counts.${m.id}.justification`]} />
                ))}
              </div>
            )}
            {close.error && mismatched.length === 0 && <ErrorAlert error={close.error} />}
          </div>
        )}
      </div>
    </Modal>
  )
}

/** Resultado do fechamento em linguagem simples: bateu, sobrou ou faltou, forma por forma. */
export function ClosedSummary({ session }: { session: CashSessionView }) {
  const counts = session.counts ?? []
  const ok = counts.every((c) => c.difference_cents === 0)
  return (
    <div className="flex flex-col gap-4">
      {ok ? <Done icon={<CheckCircle2 className="size-7" aria-hidden />} title="Bateu certinho!">Tudo o que foi contado confere com o que foi registrado no dia.</Done> : (
        <div className="rounded-2xl bg-warn-soft p-4 text-ink">
          <p className="font-semibold">O caixa fechou com diferença.</p>
          <p className="text-sm">Confira na maquininha e no extrato do banco. A explicação dada fica registrada.</p>
        </div>
      )}
      <ul className="divide-y divide-line rounded-2xl border border-line">
        {counts.map((c) => (
          <li key={c.method} className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 p-3">
            <span className="font-medium text-ink">{c.method}</span>
            <span className={cx('text-right font-semibold tabular-nums', c.difference_cents === 0 ? 'text-success' : 'text-warn')}>
              {c.difference_cents === 0 ? 'Bateu' : c.difference_cents > 0 ? `Sobrou ${c.difference_label.replace(/^[-−]\s?/, '')}` : `Faltou ${c.difference_label.replace(/^[-−]\s?/, '')}`}
            </span>
            <span className="text-sm text-muted">Registrado {c.expected_label} · contado {c.informed_label}</span>
            {c.justification && <span className="col-span-2 text-sm text-muted">“{c.justification}”</span>}
          </li>
        ))}
      </ul>
    </div>
  )
}
