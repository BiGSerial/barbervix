import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowDownToLine, ArrowUpFromLine, ChevronRight, CreditCard, HandCoins, Lock, ReceiptText, Scissors, Unlock, Wallet } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import type { CashSessionView, CashState, Option } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { MoneyField } from '../components/forms'
import { Modal, Sheet } from '../components/overlay'
import { TabSheet } from '../components/tabs/TabSheet'
import { ClosedSummary, CloseCashWizard, OpenCashCard } from '../components/cash/CashFlows'
import { Badge, Button, Card, EmptyState, ErrorAlert, PageHeader, SelectField, Skeleton, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'
import { useUnitRealtime } from '../lib/realtime'

type Response = { data: CashState; meta: { units: Option[] } }

export function CashPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Caixa')
  const [unitId, setUnitId] = useState('')
  const [params, setParams] = useSearchParams()
  const [movement, setMovement] = useState<'supply' | 'withdrawal' | null>(null)
  const [closing, setClosing] = useState(false)
  const [closed, setClosed] = useState<CashSessionView | null>(null)
  const tabId = params.get('comanda')

  const state = useQuery({
    queryKey: ['cash', org.id, unitId],
    queryFn: () => api.get<Response>(`/organizations/${org.id}/cash${unitId ? `?unit_id=${unitId}` : ''}`),
    placeholderData: (prev) => prev,
    refetchInterval: 30_000,
  })
  const data = state.data?.data
  useUnitRealtime(org.id, data?.unit.id)
  const refresh = () => void client.invalidateQueries({ queryKey: ['cash', org.id] })
  const session = data?.session

  return (
    <>
      <PageHeader title="Caixa" description={data?.notice ?? 'Formas de pagamento apenas registradas pelo caixa.'}
        action={session && (
          <div className="flex flex-wrap gap-2">
            {session.allowed_actions?.includes('supply') && <Button variant="secondary" icon={<ArrowDownToLine className="size-4" aria-hidden />} onClick={() => setMovement('supply')}>Colocar dinheiro</Button>}
            {session.allowed_actions?.includes('withdrawal') && <Button variant="secondary" icon={<ArrowUpFromLine className="size-4" aria-hidden />} onClick={() => setMovement('withdrawal')}>Tirar dinheiro</Button>}
            {session.allowed_actions?.includes('close') && <Button icon={<Lock className="size-4" aria-hidden />} onClick={() => setClosing(true)}>Fechar caixa</Button>}
          </div>
        )} />
      {(state.data?.meta.units.length ?? 0) > 1 && (
        <div className="mb-4 max-w-xs"><SelectField label="Unidade" value={data?.unit.id ?? ''} onChange={(e) => setUnitId(e.target.value)}>
          {state.data!.meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </SelectField></div>
      )}

      {state.isPending ? <Skeleton className="h-64 w-full rounded-2xl" /> : state.error ? <ErrorAlert error={state.error} /> : data && (
        <div className="flex flex-col gap-6">
          <StatusStrip state={data} />
          {!session && <OpenCashCard orgId={org.id} unitId={data.unit.id} onOpened={refresh} />}
          {data.summary && (
            <section aria-label="Resumo do caixa" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
              <Kpi icon={<HandCoins className="size-5" aria-hidden />} tone={data.summary.pending_count > 0 ? 'warn' : 'neutral'}
                value={String(data.summary.pending_count)} label={data.summary.pending_count === 1 ? 'comanda para receber' : 'comandas para receber'}
                hint={data.summary.pending_count > 0 ? `${data.summary.pending_total_label} no total` : 'Nada esperando'} />
              <Kpi icon={<Scissors className="size-5" aria-hidden />} value={String(data.summary.open_tabs_count)}
                label="em atendimento" hint="Vão chegar ao caixa ao terminar" />
              <Kpi icon={<ReceiptText className="size-5" aria-hidden />} tone="success" value={String(data.summary.paid_tabs_count)}
                label={data.summary.paid_tabs_count === 1 ? 'comanda recebida' : 'comandas recebidas'} hint={session ? 'Neste caixa' : 'Abra o caixa para receber'} />
              <Kpi icon={<CreditCard className="size-5" aria-hidden />} value={String(data.summary.payments_count)}
                label={data.summary.payments_count === 1 ? 'pagamento registrado' : 'pagamentos registrados'} hint="Cada forma conta como um" />
            </section>
          )}
          {session?.expected && (
            <section aria-labelledby="expected-h">
              <h2 id="expected-h" className="mb-2 text-sm font-semibold text-muted">Esperado agora, por forma <span className="font-normal">(só gerência; quem fecha conta às cegas)</span></h2>
              <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
                {session.expected.map((e) => {
                  const drawer = session.methods_to_count?.find((m) => m.id === e.method_id)?.kind === 'cash'
                  return (
                  <li key={e.method_id} className={cx('rounded-2xl border border-line bg-surface p-4 shadow-card', drawer && 'border-brand/40 bg-brand-soft')}>
                    <p className="text-sm text-muted">{drawer ? `${e.method} na gaveta` : e.method}</p>
                    <p className="mt-1 font-display text-2xl font-semibold tabular-nums text-ink">{e.expected_label}</p>
                    <p className="text-xs text-muted">recebido {e.payments_label}</p>
                  </li>
                  )
                })}
              </ul>
            </section>
          )}

          <div className="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[1.1fr_1fr]">
            <section>
              <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold text-muted">Aguardando pagamento <Badge>{data.pending_tabs.length}</Badge></h2>
              <Card>
                {data.pending_tabs.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma comanda para receber.</p> : (
                  <ul className="divide-y divide-line">
                    {data.pending_tabs.map((t) => (
                      <li key={t.id}>
                        <button type="button" onClick={() => setParams({ comanda: t.id }, { replace: true })} className="flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4">
                          <span className="grid size-10 place-items-center rounded-xl bg-warn-soft font-bold tabular-nums text-warn">{t.label}</span>
                          <span className="min-w-0 flex-1"><span className="block truncate font-semibold text-ink">{t.name}</span>
                            <span className="block truncate text-sm text-muted">{t.professional?.name} · {t.date.split('-').reverse().slice(0, 2).join('/')}</span></span>
                          <span className="font-semibold tabular-nums text-ink">{t.total_label}</span>
                          {session && <span className="rounded-xl bg-brand px-3 py-2 text-sm font-semibold text-on-brand">Receber</span>}
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            </section>

            {session && (
              <section className="flex flex-col gap-6">
                <div>
                  <h2 className="mb-2 text-sm font-semibold text-muted">Últimos movimentos</h2>
                  <Card><Movements session={session} onOpenTab={(id) => setParams({ comanda: id }, { replace: true })} /></Card>
                </div>
              </section>
            )}
          </div>

          {data.history.length > 0 && (
            <section>
              <h2 className="mb-2 text-sm font-semibold text-muted">Fechamentos recentes</h2>
              <Card><ul className="divide-y divide-line">
                {data.history.map((h) => (
                  <li key={h.id}>
                    <button type="button" className="flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4" onClick={async () => setClosed((await api.get<{ data: CashSessionView }>(`/organizations/${org.id}/cash-sessions/${h.id}`)).data)}>
                      <span className="min-w-0 flex-1 text-ink">{h.opened_label} → {h.closed_label} <span className="text-muted">· {h.closed_by}</span></span>
                      <Badge tone={h.difference_cents === 0 ? 'success' : 'warn'}>{h.difference_cents === 0 ? 'Sem diferença' : `Diferença ${h.difference_label}`}</Badge>
                    </button>
                  </li>
                ))}
              </ul></Card>
            </section>
          )}
          {!session && data.history.length === 0 && data.pending_tabs.length === 0 && (
            <EmptyState icon={<Wallet className="size-6" aria-hidden />} title="Tudo em dia" description="Abra o caixa para começar a receber." />
          )}
        </div>
      )}

      {tabId && <TabSheet orgId={org.id} tabId={tabId} onClose={() => { setParams({}, { replace: true }); refresh() }} />}
      {movement && session && <MovementDialog orgId={org.id} sessionId={session.id} kind={movement} onClose={() => setMovement(null)} onDone={() => { setMovement(null); refresh() }} />}
      {closing && session && <CloseCashWizard orgId={org.id} session={session} onClose={() => setClosing(false)} onClosed={(s) => { setClosing(false); setClosed(s); refresh() }} />}
      {closed && <ClosedReport session={closed} onClose={() => setClosed(null)} onOpenTab={(id) => { setClosed(null); setParams({ comanda: id }, { replace: true }) }} />}
    </>
  )
}

/** Faixa no topo: o caixa está aberto ou fechado, desde quando e por quem. */
function StatusStrip({ state }: { state: CashState }) {
  const s = state.session
  if (!s) {
    return (
      <div role="status" className="flex flex-wrap items-center gap-3 rounded-2xl border border-warn/40 bg-warn-soft p-4">
        <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-surface text-warn"><Lock className="size-5" aria-hidden /></span>
        <div className="min-w-0 flex-1">
          <p className="font-display text-lg font-semibold text-ink">Caixa fechado · {state.unit.name}</p>
          <p className="text-sm text-muted">{(state.summary?.pending_count ?? 0) > 0
            ? `Há ${state.summary!.pending_count} ${state.summary!.pending_count === 1 ? 'comanda esperando' : 'comandas esperando'} pagamento. Abra o caixa para receber.`
            : 'Abra o caixa contando o troco da gaveta.'}</p>
        </div>
      </div>
    )
  }
  return (
    <div role="status" className="flex flex-wrap items-center gap-3 rounded-2xl border border-success/40 bg-success-soft p-4">
      <span className="relative grid size-11 shrink-0 place-items-center rounded-xl bg-surface text-success">
        <Unlock className="size-5" aria-hidden />
        <span aria-hidden className="absolute -right-0.5 -top-0.5 size-3 animate-pulse rounded-full bg-success ring-2 ring-surface" />
      </span>
      <div className="min-w-0 flex-1">
        <p className="font-display text-lg font-semibold text-ink">
          Caixa aberto{state.summary?.opened_time ? ` desde ${state.summary.opened_time}` : ''} · {state.unit.name}
        </p>
        <p className="text-sm text-muted">
          por {s.opened_by ?? '—'}{state.summary?.open_for_label ? ` · ${state.summary.open_for_label}` : ''} · começou com {s.opening_label} de troco
        </p>
      </div>
    </div>
  )
}

function Kpi({ icon, value, label, hint, tone = 'neutral' }: { icon: ReactNode; value: string; label: string; hint: string; tone?: 'neutral' | 'warn' | 'success' }) {
  return (
    <div className="flex items-start gap-3 rounded-2xl border border-line bg-surface p-4 shadow-card">
      <span className={cx('grid size-10 shrink-0 place-items-center rounded-xl',
        tone === 'warn' ? 'bg-warn-soft text-warn' : tone === 'success' ? 'bg-success-soft text-success' : 'bg-brand-soft text-brand-text')}>{icon}</span>
      <div className="min-w-0">
        <p className="font-display text-3xl font-semibold leading-none tabular-nums text-ink">{value}</p>
        <p className="mt-1 text-sm font-medium text-ink">{label}</p>
        <p className="text-xs text-muted">{hint}</p>
      </div>
    </div>
  )
}

function MovementDialog({ orgId, sessionId, kind, onClose, onDone }: { orgId: string; sessionId: string; kind: 'supply' | 'withdrawal'; onClose: () => void; onDone: () => void }) {
  const [cents, setCents] = useState<number | null>(null)
  const [reason, setReason] = useState('')
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/cash-sessions/${sessionId}/movements`, { kind, amount_cents: cents ?? 0, reason }),
    onSuccess: () => { toast.success(kind === 'supply' ? 'Reforço registrado.' : 'Sangria registrada.'); onDone() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : {}
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={kind === 'supply' ? 'Colocar dinheiro na gaveta' : 'Tirar dinheiro da gaveta'}
      description={kind === 'supply' ? 'Reforço: quando você põe mais troco no caixa.' : 'Sangria: quando você tira dinheiro do caixa, por exemplo para depositar ou pagar uma conta.'}>
      <div className="flex flex-col gap-4">
        {save.error instanceof ApiError && !Object.keys(fields).length && <ErrorAlert error={save.error} />}
        <MoneyField label="Valor" cents={cents} onChange={setCents} error={fields.amount_cents} />
        <TextField label="Motivo" maxLength={200} placeholder={kind === 'supply' ? 'Ex.: troco extra' : 'Ex.: depósito no banco'} value={reason} onChange={(e) => setReason(e.target.value)} error={fields.reason} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button loading={save.isPending} disabled={!cents || reason.trim().length < 3} onClick={() => save.mutate()}>Registrar</Button></div>
      </div>
    </Modal>
  )
}

/** Movimento do caixa (1.22): cada pagamento abre a comanda com o que foi comprado. */
function Movements({ session, onOpenTab }: { session: CashSessionView; onOpenTab: (tabId: string) => void }) {
  if ((session.payments?.length ?? 0) + (session.movements?.length ?? 0) === 0) return <p className="p-4 text-sm text-muted">Nada registrado ainda.</p>
  return (
    <ul className="divide-y divide-line text-sm">
      {session.movements?.map((m) => (
        <li key={m.id} className="flex items-center gap-3 p-3 sm:px-4">
          <span className="w-12 tabular-nums text-muted">{m.time}</span>
          <span className="min-w-0 flex-1 truncate text-ink">{m.kind_label} · {m.reason}</span>
          <span className={cx('font-semibold tabular-nums', m.kind === 'supply' ? 'text-success' : 'text-danger')}>{m.kind === 'supply' ? '+' : '−'} {m.amount_label}</span>
        </li>
      ))}
      {session.payments?.map((p) => {
        const body = (
          <>
            <span className="w-12 tabular-nums text-muted">{p.time}</span>
            <span className="min-w-0 flex-1 truncate text-ink">{p.tab.label} {p.tab.name} · {p.method}{p.kind === 'reversal' ? ' (estorno)' : ''}{p.change_label ? ` · troco ${p.change_label}` : ''}</span>
            <span className={cx('font-semibold tabular-nums', p.amount_cents < 0 ? 'text-danger' : 'text-ink')}>{p.amount_label}</span>
            {p.tab.can_open && <ChevronRight className="size-4 text-muted" aria-hidden />}
          </>
        )
        return (
          <li key={p.id}>
            {p.tab.can_open ? (
              <button type="button" onClick={() => onOpenTab(p.tab.id)} aria-label={`Ver comanda ${p.tab.label} de ${p.tab.name}`}
                className="flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4">{body}</button>
            ) : <div className="flex items-center gap-3 p-3 sm:px-4">{body}</div>}
          </li>
        )
      })}
    </ul>
  )
}

function ClosedReport({ session, onClose, onOpenTab }: { session: CashSessionView; onClose: () => void; onOpenTab: (tabId: string) => void }) {
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Fechamento do caixa" description={`${session.opened_label} → ${session.closed_label} · ${session.closed_by ?? ''}`}>
      <ClosedSummary session={session} />
      <details className="mt-4 text-sm"><summary className="cursor-pointer font-medium text-ink">Ver tabela completa</summary>
      <table className="mt-2 w-full text-sm">
        <thead><tr className="text-left text-muted"><th className="py-2">Forma</th><th className="text-right">Esperado</th><th className="text-right">Informado</th><th className="text-right">Diferença</th></tr></thead>
        <tbody className="divide-y divide-line">
          {session.counts?.map((c) => (
            <tr key={c.method}>
              <td className="py-2 text-ink">{c.method}{c.justification && <span className="block text-xs text-muted">{c.justification}</span>}</td>
              <td className="text-right tabular-nums">{c.expected_label}</td>
              <td className="text-right tabular-nums">{c.informed_label}</td>
              <td className={cx('text-right font-semibold tabular-nums', c.difference_cents === 0 ? 'text-success' : 'text-warn')}>{c.difference_label}</td>
            </tr>
          ))}
        </tbody>
      </table>
      </details>
      <p className="mt-4 text-xs text-muted">Formas informadas pelo caixa. Sem integração bancária: diferenças devem ser conferidas na maquininha e no extrato.</p>
      <h3 className="mb-2 mt-6 font-semibold text-ink">Movimento</h3>
      <div className="rounded-xl border border-line"><Movements session={session} onOpenTab={onOpenTab} /></div>
    </Sheet>
  )
}
