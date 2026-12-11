import { useQuery } from '@tanstack/react-query'
import { BarChart3, Clock, CreditCard, Scissors, Users } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { api } from '../api/client'
import type { Option, ReportOverview } from '../api/types'
import { brl, brlShort } from '../lib/money'
import { BarList, Change, ColumnChart } from './charts'
import { Card, ErrorAlert, Segmented, SelectField, Skeleton } from './ui'

/** Como vai a barbearia (1.36): gráficos da visão geral, calculada no servidor. */
export function OverviewCharts({ orgId }: { orgId: string }) {
  const [days, setDays] = useState<'7' | '30' | '90'>('30')
  const [unitId, setUnitId] = useState('')
  const q = useQuery({
    queryKey: ['overview', orgId, unitId, days],
    queryFn: () => api.get<{ data: ReportOverview; meta: { units: Option[] } }>(`/organizations/${orgId}/reports/overview?days=${days}${unitId ? `&unit_id=${unitId}` : ''}`),
    placeholderData: (prev) => prev,
  })
  const d = q.data?.data
  const today = d?.daily.at(-1)?.date

  return (
    <section aria-labelledby="overview-h" className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 id="overview-h" className="flex items-center gap-2 text-lg font-semibold text-ink"><BarChart3 className="size-5 text-brand-text" aria-hidden /> Como vai a barbearia</h2>
          {d && <p className="text-sm text-muted">{d.unit.name} · {d.period.label} · faturamento = comandas pagas</p>}
        </div>
        <div className="flex flex-wrap items-end gap-3">
          {(q.data?.meta.units.length ?? 0) > 1 && (
            <div className="w-48"><SelectField label="Unidade" value={d?.unit.id ?? ''} onChange={(e) => setUnitId(e.target.value)}>
              {q.data!.meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </SelectField></div>
          )}
          <Segmented label="Período" value={days} onChange={setDays}
            options={[{ value: '7', label: '7 dias' }, { value: '30', label: '30 dias' }, { value: '90', label: '90 dias' }]} />
        </div>
      </div>

      {q.error ? <ErrorAlert error={q.error} /> : !d ? <Skeleton className="h-80" /> : (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Tile label="Faturamento" value={brl(d.totals.revenue_cents)} foot={<Change pct={d.totals.revenue_change_pct} />} />
            <Tile label="Atendimentos" value={d.totals.visits.toLocaleString('pt-BR')} foot={<Change pct={d.totals.visits_change_pct} />} />
            <Tile label="Ticket médio" value={d.totals.average_ticket_cents === null ? '–' : brl(d.totals.average_ticket_cents)} foot={<span className="text-xs text-muted">{d.totals.paid_tabs} comandas pagas</span>} />
            <Tile label="Média por dia" value={brl(Math.round(d.totals.revenue_cents / d.period.days))} foot={<span className="text-xs text-muted">em {d.period.days} dias</span>} />
          </div>

          <Card className="p-5">
            <h3 className="mb-4 font-semibold text-ink">Faturamento por dia</h3>
            <ColumnChart title="Faturamento por dia" height={200} highlightKey={today}
              data={d.daily.map((x) => ({ key: x.date, label: x.label, value: x.revenue_cents, valueLabel: brl(x.revenue_cents), detail: `${x.weekday} · ${x.visits} ${x.visits === 1 ? 'atendimento' : 'atendimentos'}` }))} />
          </Card>

          <div className="grid gap-4 lg:grid-cols-2">
            <Panel icon={<Users className="size-4" aria-hidden />} title="Atendimentos por profissional">
              <BarList title="Atendimentos por profissional"
                items={d.by_professional.map((p) => ({ key: p.id, label: p.name, text: p.name, value: p.visits, valueLabel: `${p.visits}`, detail: brlShort(p.services_cents) }))} />
            </Panel>
            <Panel icon={<Scissors className="size-4" aria-hidden />} title="Serviços mais vendidos">
              <BarList title="Serviços mais vendidos"
                items={d.top_services.map((s) => ({ key: s.name, label: s.name, text: s.name, value: s.count, valueLabel: `${s.count}×`, detail: brlShort(s.cents) }))} />
            </Panel>
            <Panel icon={<Clock className="size-4" aria-hidden />} title="Horário de chegada dos clientes">
              <ColumnChart title="Clientes por horário de chegada" height={140} emptyText="Sem atendimentos no período."
                data={d.by_hour.map((h) => ({ key: String(h.hour), label: h.label, value: h.arrivals, valueLabel: `${h.arrivals} ${h.arrivals === 1 ? 'cliente' : 'clientes'}` }))} />
              <p className="mt-2 text-xs text-muted">Ajuda a decidir quantas pessoas escalar em cada horário.</p>
            </Panel>
            <Panel icon={<BarChart3 className="size-4" aria-hidden />} title="Média por dia da semana">
              <ColumnChart title="Faturamento médio por dia da semana" height={140}
                data={d.by_weekday.map((w) => ({ key: w.label, label: w.label, value: w.average_cents, valueLabel: brl(w.average_cents) }))} />
            </Panel>
            <Panel icon={<CreditCard className="size-4" aria-hidden />} title="Formas de pagamento">
              <BarList title="Valor recebido por forma de pagamento"
                items={d.payment_methods.map((m) => ({ key: m.name, label: m.name, text: m.name, value: m.cents, valueLabel: brl(m.cents),
                  detail: d.totals.revenue_cents > 0 ? `${Math.round((m.cents * 100) / d.totals.revenue_cents)}%` : undefined }))} />
            </Panel>
          </div>
        </>
      )}
    </section>
  )
}

function Tile({ label, value, foot }: { label: string; value: string; foot: ReactNode }) {
  return (
    <Card className="flex flex-col gap-1 p-4">
      <span className="text-xs font-medium text-muted">{label}</span>
      <span className="truncate font-display text-2xl font-semibold tabular-nums text-ink">{value}</span>
      {foot}
    </Card>
  )
}

function Panel({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
  return (
    <Card as="section" className="p-5">
      <h3 className="mb-4 flex items-center gap-2 font-semibold text-ink"><span className="text-brand-text">{icon}</span>{title}</h3>
      {children}
    </Card>
  )
}
