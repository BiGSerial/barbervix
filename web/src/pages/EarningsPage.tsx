import { useQuery } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, CupSoda, PiggyBank } from 'lucide-react'
import { useState } from 'react'
import { api } from '../api/client'
import type { Earnings } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { PayoutList } from '../components/commission/Payouts'
import { adjustmentQuery, consumptionQuery } from '../components/commission/accountQueries'
import { AdjustmentTable, ConsumptionSheet, ConsumptionTable } from '../components/commission/StaffAccount'
import { Button, Card, EmptyState, ErrorAlert, PageHeader, Skeleton } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

/** Meus ganhos (1.14, R17): resumo do mês, recibos para assinar e histórico. Tudo calculado no servidor. */
export function EarningsPage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Meus ganhos')
  const [month, setMonth] = useState<string | null>(null)
  const res = useQuery({
    queryKey: ['earnings', org.id, month],
    queryFn: () => api.get<{ data: Earnings | null; meta?: { notice: string } }>(`/organizations/${org.id}/my-earnings${month ? `?month=${month}` : ''}`),
    placeholderData: (prev) => prev,
  })
  const data = res.data?.data
  const shift = (delta: number) => {
    if (!data) return
    const [y, m] = data.month.split('-').map(Number)
    const d = new Date(y, m - 1 + delta, 1)
    setMonth(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`)
  }
  const pending = data?.payouts.filter((p) => p.allowed_actions.includes('sign')) ?? []
  // Mês exibido (vem do servidor) → período das listas da conta.
  const range = data ? { from: `${data.month}-01`, to: lastDay(data.month) } : { from: '', to: '' }
  const consumptions = useQuery({ ...consumptionQuery(org.id, range), enabled: !!data })
  const adjustments = useQuery({ ...adjustmentQuery(org.id, range), enabled: !!data })
  const [launching, setLaunching] = useState(false)

  return (
    <>
      <PageHeader title="Meus ganhos" description="Sua produção, comissão e os recibos do que a barbearia pagou a você." />
      {res.isPending ? <Skeleton className="h-64 w-full rounded-2xl" /> : res.error ? <ErrorAlert error={res.error} /> : !data ? (
        <EmptyState icon={<PiggyBank className="size-6" aria-hidden />} title="Sem profissional vinculado" description={res.data?.meta?.notice} />
      ) : (
        <div className="flex flex-col gap-6">
          <div className="flex items-center gap-1 self-start rounded-2xl border border-line bg-surface p-1">
            <Button variant="ghost" size="icon" aria-label="Mês anterior" onClick={() => shift(-1)}><ChevronLeft className="size-5" /></Button>
            <span className="min-w-40 text-center font-semibold text-ink">{data.month_label}</span>
            <Button variant="ghost" size="icon" aria-label="Próximo mês" onClick={() => shift(1)}><ChevronRight className="size-5" /></Button>
          </div>

          {pending.length > 0 && (
            <p className="rounded-xl bg-warn-soft p-3 text-sm text-warn">
              {pending.length === 1 ? 'Você tem 1 recibo para conferir e assinar.' : `Você tem ${pending.length} recibos para conferir e assinar.`}
            </p>
          )}

          <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <Card className="p-4">
              <p className="text-sm text-muted">Serviços</p>
              <p className="mt-1 font-display text-3xl font-bold tabular-nums text-ink">{data.services}</p>
            </Card>
            {data.cards.map((c) => (
              <Card key={c.label} className="p-4">
                <p className="text-sm text-muted">{c.label}</p>
                <p className={cx('mt-1 font-display text-2xl font-bold tabular-nums sm:text-3xl', c.label === 'Recebido' ? 'text-success' : 'text-ink')}>{c.value}</p>
                {c.hint && <p className="mt-0.5 text-xs text-muted">{c.hint}</p>}
              </Card>
            ))}
          </div>

          <section>
            <h2 className="mb-2 font-display text-lg font-semibold text-ink">Recibos</h2>
            <PayoutList orgId={org.id} rows={data.payouts} empty="Nenhum recibo neste mês." />
          </section>

          <section>
            <div className="mb-2 flex items-center justify-between gap-3">
              <h2 className="font-display text-lg font-semibold text-ink">Minha conta</h2>
              <Button size="sm" variant="secondary" icon={<CupSoda className="size-4" aria-hidden />} disabled={!consumptions.data?.meta.units.length}
                onClick={() => setLaunching(true)}>Lancei um consumo</Button>
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
              <Card>
                <p className="border-b border-line px-4 py-2 text-sm font-semibold text-ink">Consumo de produtos</p>
                {consumptions.isPending ? <Skeleton className="m-4 h-12" /> : consumptions.error ? <ErrorAlert error={consumptions.error} /> : <ConsumptionTable orgId={org.id} rows={consumptions.data?.data ?? []} />}
              </Card>
              <Card>
                <p className="border-b border-line px-4 py-2 text-sm font-semibold text-ink">Vales e bônus</p>
                {adjustments.isPending ? <Skeleton className="m-4 h-12" /> : adjustments.error ? <ErrorAlert error={adjustments.error} /> : <AdjustmentTable orgId={org.id} rows={adjustments.data?.data ?? []} />}
              </Card>
            </div>
            <p className="mt-2 text-xs text-muted">O que está "em aberto" é descontado (ou somado, no caso de bônus) no próximo acerto e aparece discriminado no recibo.</p>
          </section>

          <section>
            <h2 className="mb-2 font-display text-lg font-semibold text-ink">Por dia</h2>
            <Card>
              {data.days.length === 0 ? <p className="p-4 text-sm text-muted">Nenhum serviço pago neste mês.</p> : (
                <ul className="divide-y divide-line text-sm">
                  {data.days.map((d) => (
                    <li key={d.date} className="grid grid-cols-[1fr_auto_auto] items-center gap-4 p-3 sm:px-4">
                      <span className="text-ink">{d.date_label} <span className="text-muted">· {d.services} {d.services === 1 ? 'serviço' : 'serviços'}</span></span>
                      <span className="hidden tabular-nums text-muted sm:block">{d.base_label}</span>
                      <span className="font-semibold tabular-nums text-ink">{d.commission_label}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </section>
        </div>
      )}
      {launching && consumptions.data && <ConsumptionSheet orgId={org.id} units={consumptions.data.meta.units} professionals={[]} onClose={() => setLaunching(false)} />}
    </>
  )
}

function lastDay(month: string): string {
  const [y, m] = month.split('-').map(Number)
  return `${month}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`
}
