import { useQuery } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { useState } from 'react'
import { api } from '../../api/client'
import { Card, ErrorAlert, ListSkeleton, TextField } from '../ui'
import { cx } from '../../lib/cx'
import { Notice, Stat } from './common'

type Meta = { month: string; month_label: string; units: { id: string; name: string }[]; disclaimer: string }
type Warning = { code: string; message: string }
type Count = { count: number; label: string }
type Panel = {
  revenue: { label: string; variation: string | null }; tabs: { count: number; variation: string | null }; ticket: { label: string | null }
  costs: { label: string }; result: { label: string; cents: number; variation: string | null }; margin: { label: string | null }
  next_7_days: Record<'payable' | 'receivable' | 'overdue_payable' | 'overdue_receivable', Count>
  daily_revenue: { date: string; label: string }[]; expenses_by_account: { name: string; label: string }[]; warnings: Warning[]
}
type Line = { key: string; label: string; cents: number; label_value: string; total: boolean; percent: string | null }
type Dre = { lines: Line[]; outside: { label: string; value: string }[]; warnings: Warning[] }
type Flow = {
  opening_label: string; in_label: string; out_label: string; closing_label: string; unassigned_label: string | null
  rows: { nature: string; label: string; in_label: string | null; out_label: string | null }[]; accounts: { name: string; label: string }[]
}
type Row = { name: string; quantity: number; revenue_label: string; cost_label: string; contribution_label: string; margin: string | null; ticket_label?: string | null }
type Indicators = { services: Row[]; professionals: Row[]; evolution: { month: string; gross_label: string; result_label: string; result_cents: number }[] }

function useMonth() {
  const [month, setMonth] = useState(() => new Date().toLocaleDateString('sv-SE').slice(0, 7))
  return [month, setMonth] as const
}

function MonthPicker({ month, onChange }: { month: string; onChange: (m: string) => void }) {
  return <div className="w-44"><TextField label="Mês" type="month" value={month} onChange={(e) => e.target.value && onChange(e.target.value)} /></div>
}

function Warnings({ items }: { items: Warning[] }) {
  return items.length === 0 ? null : <Notice>{items.map((w) => <span key={w.code} className="block">{w.message}</span>)}</Notice>
}

/** Painel do dono (1.25): números do mês vindos do servidor, com comparação ao mês anterior. */
export function DashboardTab({ orgId, unitId }: { orgId: string; unitId: string }) {
  const [month, setMonth] = useMonth()
  const qs = `month=${month}${unitId ? `&unit_id=${unitId}` : ''}`
  const panel = useQuery({ queryKey: ['finance-dashboard', orgId, qs], queryFn: () => api.get<{ data: Panel; meta: Meta }>(`/organizations/${orgId}/finance/dashboard?${qs}`) })
  const ind = useQuery({ queryKey: ['finance-indicators', orgId, qs], queryFn: () => api.get<{ data: Indicators }>(`/organizations/${orgId}/finance/indicators?${qs}`) })
  const d = panel.data?.data
  const vs = (v: string | null | undefined) => v ? `${v} vs. mês anterior` : 'Sem mês anterior para comparar'
  return (
    <div className="flex flex-col gap-4">
      <MonthPicker month={month} onChange={setMonth} />
      {panel.error && <ErrorAlert error={panel.error} />}
      {panel.isPending ? <ListSkeleton /> : d && (
        <>
          <Warnings items={d.warnings} />
          <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <Stat label="Faturamento" value={d.revenue.label} hint={vs(d.revenue.variation)} />
            <Stat label="Atendimentos pagos" value={String(d.tabs.count)} hint={vs(d.tabs.variation)} />
            <Stat label="Ticket médio" value={d.ticket.label ?? '—'} />
            <Stat label="Custos e despesas" value={d.costs.label} />
            <Stat label="Resultado" value={d.result.label} hint={vs(d.result.variation)} tone={d.result.cents < 0 ? 'danger' : 'success'} />
            <Stat label="Margem" value={d.margin.label ?? '—'} />
          </div>
          <div className="grid gap-3 sm:grid-cols-4">
            <Stat label="A pagar em 7 dias" value={d.next_7_days.payable.label} hint={`${d.next_7_days.payable.count} conta(s)`} />
            <Stat label="A receber em 7 dias" value={d.next_7_days.receivable.label} hint={`${d.next_7_days.receivable.count} lançamento(s)`} />
            <Stat label="Contas vencidas" value={d.next_7_days.overdue_payable.label} hint={`${d.next_7_days.overdue_payable.count} conta(s)`} tone={d.next_7_days.overdue_payable.count > 0 ? 'danger' : undefined} />
            <Stat label="Recebimentos atrasados" value={d.next_7_days.overdue_receivable.label} hint={`${d.next_7_days.overdue_receivable.count} lançamento(s)`} tone={d.next_7_days.overdue_receivable.count > 0 ? 'warn' : undefined} />
          </div>
          <div className="grid gap-4 lg:grid-cols-2">
            <SimpleTable title="Faturamento por dia" head={['Dia', 'Valor']} rows={d.daily_revenue.map((r) => [r.date, r.label])} />
            <SimpleTable title="Custos e despesas por conta" head={['Conta', 'Valor']} rows={d.expenses_by_account.map((r) => [r.name, r.label])} />
          </div>
        </>
      )}
      {ind.data && (
        <>
          <SimpleTable title="Rentabilidade por serviço" head={['Serviço', 'Qtd.', 'Receita', 'Material + comissão', 'Contribuição', 'Margem']}
            rows={ind.data.data.services.map((r) => [r.name, String(r.quantity), r.revenue_label, r.cost_label, r.contribution_label, r.margin ?? '—'])} />
          <SimpleTable title="Por profissional" head={['Profissional', 'Itens', 'Receita', 'Ticket', 'Material + comissão', 'Contribuição']}
            rows={ind.data.data.professionals.map((r) => [r.name, String(r.quantity), r.revenue_label, r.ticket_label ?? '—', r.cost_label, r.contribution_label])} />
          <SimpleTable title="Evolução mensal (12 meses)" head={['Mês', 'Movimento bruto', 'Resultado']}
            rows={ind.data.data.evolution.map((r) => [r.month, r.gross_label, r.result_label])} />
        </>
      )}
      {panel.data && <p className="text-xs text-muted">{panel.data.meta.disclaimer}</p>}
    </div>
  )
}

/** DRE gerencial por competência e fluxo de caixa por liquidação (1.25), com exportação (F32). */
export function DreTab({ orgId, unitId }: { orgId: string; unitId: string }) {
  const [month, setMonth] = useMonth()
  const qs = `month=${month}${unitId ? `&unit_id=${unitId}` : ''}`
  const dre = useQuery({ queryKey: ['finance-dre', orgId, qs], queryFn: () => api.get<{ data: Dre; meta: Meta }>(`/organizations/${orgId}/finance/dre?${qs}`) })
  const flow = useQuery({ queryKey: ['finance-flow', orgId, qs], queryFn: () => api.get<{ data: Flow }>(`/organizations/${orgId}/finance/cash-flow?${qs}`) })
  const base = `/api/v1/organizations/${orgId}/finance`
  const link = 'inline-flex min-h-[var(--control-h)] items-center gap-2 rounded-xl border border-line px-4 text-sm font-medium text-ink hover:bg-surface-2'
  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-3">
        <MonthPicker month={month} onChange={setMonth} />
        <div className="ml-auto flex flex-wrap gap-2">
          <a className={link} href={`${base}/dre.pdf?${qs}`} download><Download className="size-4" aria-hidden />PDF</a>
          <a className={link} href={`${base}/dre.csv?${qs}`} download><Download className="size-4" aria-hidden />Planilha DRE</a>
          <a className={link} href={`${base}/dre.csv?${qs}&sheet=entries`} download><Download className="size-4" aria-hidden />Lançamentos</a>
        </div>
      </div>
      {dre.error && <ErrorAlert error={dre.error} />}
      {dre.isPending ? <ListSkeleton /> : dre.data && (
        <>
          <Warnings items={dre.data.data.warnings} />
          <Card className="p-0">
            <table className="w-full text-sm">
              <caption className="px-4 pt-3 text-left font-semibold text-ink">DRE gerencial · {dre.data.meta.month_label} (competência)</caption>
              <tbody>
                {dre.data.data.lines.map((l) => (
                  <tr key={l.key} className={cx('border-b border-line', l.total && 'bg-surface-2 font-semibold')}>
                    <td className="px-4 py-2 text-ink">{l.label}</td>
                    <td className={cx('px-4 py-2 text-right tabular-nums', l.cents < 0 ? 'text-danger' : 'text-ink')}>{l.label_value}</td>
                    <td className="w-24 px-4 py-2 text-right tabular-nums text-muted">{l.percent ?? ''}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Card>
          <SimpleTable title="Fora do resultado" head={['Item', 'Valor']} rows={dre.data.data.outside.map((o) => [o.label, o.value])} />
        </>
      )}
      {flow.data && (
        <>
          <div className="grid gap-3 sm:grid-cols-4">
            <Stat label="Saldo inicial" value={flow.data.data.opening_label} />
            <Stat label="Entradas" value={flow.data.data.in_label} />
            <Stat label="Saídas" value={flow.data.data.out_label} />
            <Stat label="Saldo final" value={flow.data.data.closing_label} hint={flow.data.data.unassigned_label ? `${flow.data.data.unassigned_label} sem conta informada` : undefined} />
          </div>
          <SimpleTable title="Fluxo de caixa por natureza (liquidação)" head={['Natureza', 'Entradas', 'Saídas']}
            rows={flow.data.data.rows.map((r) => [r.label, r.in_label ?? '—', r.out_label ?? '—'])} />
          {flow.data.data.accounts.length > 0 && <SimpleTable title="Saldo por conta financeira" head={['Conta', 'Saldo']} rows={flow.data.data.accounts.map((a) => [a.name, a.label])} />}
        </>
      )}
      {dre.data && <p className="text-xs text-muted">{dre.data.meta.disclaimer}</p>}
    </div>
  )
}

function SimpleTable({ title, head, rows }: { title: string; head: string[]; rows: string[][] }) {
  return (
    <Card className="overflow-x-auto p-0">
      <table className="w-full text-sm">
        <caption className="px-4 pt-3 text-left font-semibold text-ink">{title}</caption>
        <thead><tr className="border-b border-line text-muted">{head.map((h, i) => <th key={h} className={cx('px-4 py-2 font-medium', i === 0 ? 'text-left' : 'text-right')}>{h}</th>)}</tr></thead>
        <tbody>
          {rows.length === 0 ? <tr><td colSpan={head.length} className="px-4 py-3 text-muted">Sem dados no período.</td></tr> : rows.map((r, i) => (
            <tr key={`${r[0]}-${i}`} className="border-b border-line last:border-0">
              {r.map((c, j) => <td key={`${head[j]}-${i}`} className={cx('px-4 py-2', j === 0 ? 'text-ink' : 'text-right tabular-nums text-ink')}>{c}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </Card>
  )
}
