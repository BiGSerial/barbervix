import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, CalendarClock, CheckCircle2, ChevronLeft, ChevronRight, Download, HandCoins, Receipt, TrendingDown, TrendingUp } from 'lucide-react'
import { Link } from 'react-router'
import { type ReactNode, useState } from 'react'
import { api } from '../../api/client'
import { Button, Card, ErrorAlert, ListSkeleton } from '../ui'
import { cx } from '../../lib/cx'
import { Notice, Stat } from './common'

type Meta = { month: string; month_label: string; units: { id: string; name: string }[]; disclaimer: string }
type Warning = { code: string; message: string }
type Count = { count: number; label: string }
type Panel = {
  revenue: { label: string; variation: string | null }; tabs: { count: number; variation: string | null }; ticket: { label: string | null }
  costs: { label: string }; result: { label: string; cents: number; variation: string | null }; margin: { label: string | null }
  next_7_days: Record<'payable' | 'receivable' | 'overdue_payable' | 'overdue_receivable', Count>
  daily_revenue: { date: string; label: string; cents: number }[]; expenses_by_account: { name: string; label: string; cents: number }[]; warnings: Warning[]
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

function shiftMonth(month: string, delta: number) {
  const [y, m] = month.split('-').map(Number)
  const d = new Date(y, m - 1 + delta, 1)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

/** Mês com setas: mais rápido que o seletor de data e sem digitação. */
export function MonthPicker({ month, onChange }: { month: string; onChange: (m: string) => void }) {
  const [y, m] = month.split('-').map(Number)
  const label = new Date(y, m - 1, 1).toLocaleDateString('pt-BR', { month: 'long', year: 'numeric' })
  return (
    <div className="inline-flex items-center gap-1 self-start rounded-2xl border border-line bg-surface p-1" role="group" aria-label="Mês">
      <Button variant="ghost" size="icon" aria-label="Mês anterior" onClick={() => onChange(shiftMonth(month, -1))}><ChevronLeft className="size-5" /></Button>
      <span className="min-w-40 text-center font-semibold text-ink first-letter:uppercase" aria-live="polite">{label}</span>
      <Button variant="ghost" size="icon" aria-label="Próximo mês" onClick={() => onChange(shiftMonth(month, 1))}><ChevronRight className="size-5" /></Button>
    </div>
  )
}

function Warnings({ items }: { items: Warning[] }) {
  return items.length === 0 ? null : <Notice>{items.map((w) => <span key={w.code} className="block">{w.message}</span>)}</Notice>
}

/** Atalho para outra parte do financeiro ou do sistema (pendências do resumo). */
export type FinanceGo = (area: string, sub?: string, opts?: { billView?: 'overdue' | 'open' }) => void

type Todo = { key: string; tone: 'danger' | 'warn' | 'info'; icon: ReactNode; title: string; detail?: string; action: ReactNode }

/**
 * Resumo do mês em linguagem simples (1.25): quanto entrou, quanto saiu, o que sobrou e o que pede atenção.
 * Todos os valores vêm do servidor; aqui só se escolhe a frase e o destino de cada atalho.
 */
export function DashboardTab({ orgId, unitId, base, go }: { orgId: string; unitId: string; base: string; go: FinanceGo }) {
  const [month, setMonth] = useMonth()
  const qs = `month=${month}${unitId ? `&unit_id=${unitId}` : ''}`
  const panel = useQuery({ queryKey: ['finance-dashboard', orgId, qs], queryFn: () => api.get<{ data: Panel; meta: Meta }>(`/organizations/${orgId}/finance/dashboard?${qs}`) })
  const ind = useQuery({ queryKey: ['finance-indicators', orgId, qs], queryFn: () => api.get<{ data: Indicators }>(`/organizations/${orgId}/finance/indicators?${qs}`) })
  const d = panel.data?.data
  const monthName = panel.data?.meta.month_label ?? ''
  const vs = (v: string | null | undefined) => v ? `${v} em relação ao mês anterior` : undefined

  const todos: Todo[] = []
  if (d) {
    const n = d.next_7_days
    const link = (label: string, onClick: () => void) => <Button size="sm" variant="secondary" onClick={onClick}>{label}</Button>
    const to = (label: string, path: string) => <Link to={`${base}/${path}`} className="inline-flex min-h-9 items-center rounded-xl border border-line px-3 text-sm font-medium text-ink hover:bg-surface-2">{label}</Link>
    if (n.overdue_payable.count > 0) todos.push({ key: 'overdue', tone: 'danger', icon: <AlertTriangle className="size-5" />, title: `${n.overdue_payable.count} conta(s) vencida(s)`, detail: `Total de ${n.overdue_payable.label}.`, action: link('Ver e pagar', () => go('accounts', 'payable', { billView: 'overdue' })) })
    if (n.payable.count > 0) todos.push({ key: 'payable', tone: 'warn', icon: <CalendarClock className="size-5" />, title: `${n.payable.count} conta(s) para pagar nos próximos 7 dias`, detail: `Total de ${n.payable.label}.`, action: link('Ver contas', () => go('accounts', 'payable', { billView: 'open' })) })
    if (n.overdue_receivable.count > 0) todos.push({ key: 'late-in', tone: 'warn', icon: <HandCoins className="size-5" />, title: `${n.overdue_receivable.count} recebimento(s) atrasado(s)`, detail: `Total de ${n.overdue_receivable.label}.`, action: link('Ver', () => go('accounts', 'receivable')) })
    if (n.receivable.count > 0) todos.push({ key: 'in', tone: 'info', icon: <HandCoins className="size-5" />, title: `${n.receivable.count} recebimento(s) previsto(s) em 7 dias`, detail: `Total de ${n.receivable.label}.`, action: link('Ver', () => go('accounts', 'receivable')) })
    for (const w of d.warnings) {
      const action = w.code === 'services_without_sheet' ? to('Abrir serviços', 'servicos')
        : w.code === 'products_without_cost' ? to('Abrir produtos', 'produtos')
        : w.code === 'pending_contracts' ? to('Abrir profissionais', 'profissionais')
        : w.code === 'open_bills' ? link('Ver contas', () => go('accounts', 'payable', { billView: 'open' })) : null
      if (w.code === 'open_bills' && n.payable.count + n.overdue_payable.count > 0) continue // já listado acima
      todos.push({ key: w.code, tone: 'info', icon: <Receipt className="size-5" />, title: w.message, action })
    }
  }

  return (
    <div className="flex flex-col gap-5">
      <MonthPicker month={month} onChange={setMonth} />
      {panel.error && <ErrorAlert error={panel.error} />}
      {panel.isPending ? <ListSkeleton /> : d && (
        <>
          {/* O essencial: entrou, saiu, sobrou. */}
          <Card className="grid gap-0 overflow-hidden p-0 md:grid-cols-3">
            <Big label="Entrou" sub="Atendimentos, produtos e outras receitas" value={d.revenue.label} hint={vs(d.revenue.variation)} icon={<TrendingUp className="size-5" />} />
            <Big label="Saiu" sub="Contas, comissões, material e outras despesas" value={d.costs.label} icon={<TrendingDown className="size-5" />} />
            <Big label={d.result.cents < 0 ? 'Faltou' : 'Sobrou'} sub={d.result.cents < 0 ? `Em ${monthName}, saiu mais do que entrou.` : `O que ficou para a barbearia em ${monthName}.`}
              value={d.result.label.replace(/^[-−]\s?/, '')} tone={d.result.cents < 0 ? 'danger' : 'success'} hint={vs(d.result.variation)} />
          </Card>
          <dl className="grid grid-cols-3 gap-3 text-center sm:max-w-xl">
            <Mini label="Atendimentos pagos" value={String(d.tabs.count)} />
            <Mini label="Valor médio" value={d.ticket.label ?? '—'} />
            <Mini label="Margem" value={d.margin.label ?? '—'} />
          </dl>

          <section aria-labelledby="todo-h" className="flex flex-col gap-3">
            <h2 id="todo-h" className="text-lg font-semibold text-ink">Precisa da sua atenção</h2>
            {todos.length === 0 ? (
              <Card className="flex items-center gap-3 p-4 text-ink"><CheckCircle2 className="size-5 text-success" aria-hidden />Tudo em dia por aqui.</Card>
            ) : (
              <ul className="grid gap-2 2xl:grid-cols-2">
                {todos.map((t) => (
                  <li key={t.key}>
                    <Card className="grid h-full grid-cols-[auto_1fr] items-center gap-x-3 gap-y-2 p-4 sm:grid-cols-[auto_1fr_auto]">
                      <span aria-hidden className={cx('grid size-10 shrink-0 place-items-center rounded-xl', t.tone === 'danger' ? 'bg-danger-soft text-danger' : t.tone === 'warn' ? 'bg-warn-soft text-warn' : 'bg-surface-2 text-muted')}>{t.icon}</span>
                      <div className="min-w-0 flex-1">
                        <p className="font-medium text-ink">{t.title}</p>
                        {t.detail && <p className="text-sm text-muted">{t.detail}</p>}
                      </div>
                      {t.action && <div className="col-start-2 sm:col-start-3">{t.action}</div>}
                    </Card>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <div className="grid gap-4 xl:grid-cols-5">
            <Card className="p-4 xl:col-span-3">
              <h2 className="font-semibold text-ink">Quanto entrou por dia</h2>
              <DailyBars month={month} rows={d.daily_revenue} />
            </Card>
            <Card className="p-4 xl:col-span-2">
              <h2 className="font-semibold text-ink">Para onde foi o dinheiro</h2>
              <ShareBars rows={d.expenses_by_account} />
            </Card>
          </div>
        </>
      )}
      {(d || ind.data) && (
        <details className="group rounded-2xl border border-line bg-surface">
          <summary className="cursor-pointer list-none px-4 py-3 font-medium text-ink marker:hidden">
            <span className="inline-flex items-center gap-2"><ChevronRight className="size-4 transition group-open:rotate-90" aria-hidden />Ver os números em detalhe (por dia, serviço, profissional e mês)</span>
          </summary>
          <div className="flex flex-col gap-4 border-t border-line p-4">
            {d && (
              <div className="grid gap-4 lg:grid-cols-2">
                <SimpleTable title="Faturamento por dia" head={['Dia', 'Valor']} rows={d.daily_revenue.map((r) => [r.date, r.label])} />
                <SimpleTable title="Custos e despesas por conta" head={['Conta', 'Valor']} rows={d.expenses_by_account.map((r) => [r.name, r.label])} />
              </div>
            )}
            {ind.data && (
              <>
                <SimpleTable title="Rentabilidade por serviço" head={['Serviço', 'Qtd.', 'Receita', 'Material + comissão', 'Contribuição', 'Margem']}
                  rows={ind.data.data.services.map((r) => [r.name, String(r.quantity), r.revenue_label, r.cost_label, r.contribution_label, r.margin ?? '—'])} />
                <SimpleTable title="Por profissional" head={['Profissional', 'Itens', 'Receita', 'Valor médio', 'Material + comissão', 'Contribuição']}
                  rows={ind.data.data.professionals.map((r) => [r.name, String(r.quantity), r.revenue_label, r.ticket_label ?? '—', r.cost_label, r.contribution_label])} />
                <SimpleTable title="Evolução mensal (12 meses)" head={['Mês', 'Movimento bruto', 'Resultado']}
                  rows={ind.data.data.evolution.map((r) => [r.month, r.gross_label, r.result_label])} />
              </>
            )}
          </div>
        </details>
      )}
      {panel.data && <p className="text-xs text-muted">{panel.data.meta.disclaimer}</p>}
    </div>
  )
}

function Big({ label, sub, value, hint, icon, tone }: { label: string; sub: string; value: string; hint?: string; icon?: ReactNode; tone?: 'danger' | 'success' }) {
  return (
    <div className={cx('flex flex-col gap-1 border-line p-5 max-md:border-b md:border-r md:last:border-r-0', tone === 'danger' && 'bg-danger-soft', tone === 'success' && 'bg-success-soft')}>
      <p className="flex items-center gap-2 font-medium text-muted">{icon}{label}</p>
      <p className={cx('whitespace-nowrap text-3xl font-semibold tabular-nums tracking-tight 2xl:text-4xl', tone === 'danger' ? 'text-danger' : tone === 'success' ? 'text-success' : 'text-ink')}>{value}</p>
      <p className="text-sm text-muted">{sub}</p>
      {hint && <p className="text-xs text-muted">{hint}</p>}
    </div>
  )
}

function Mini({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl bg-surface-2 px-3 py-2">
      <dt className="text-xs text-muted">{label}</dt>
      <dd className="whitespace-nowrap font-semibold tabular-nums text-ink">{value}</dd>
    </div>
  )
}

/** Uma barra fina para cada dia do mês (dia sem movimento fica vazio); o valor aparece ao passar o mouse ou focar. */
function DailyBars({ month, rows }: { month: string; rows: { date: string; label: string; cents: number }[] }) {
  if (rows.length === 0) return <p className="mt-3 text-sm text-muted">Nada registrado neste mês.</p>
  const [y, m] = month.split('-').map(Number)
  const days = new Date(y, m, 0).getDate()
  const byDay = new Map(rows.map((r) => [Number(r.date.slice(0, 2)), r]))
  const max = Math.max(...rows.map((r) => r.cents), 1)
  return (
    <ul className="mb-5 mt-4 flex h-44 items-end gap-[2px]" aria-label="Faturamento por dia">
      {Array.from({ length: days }, (_, i) => i + 1).map((day) => {
        const r = byDay.get(day)
        const tick = day === 1 || day % 5 === 0
        return (
          <li key={day} className="group relative flex h-full min-w-0 flex-1 flex-col items-center justify-end"
            tabIndex={r ? 0 : undefined} aria-label={r ? `${r.date}: ${r.label}` : undefined} aria-hidden={r ? undefined : true}>
            {r && <span className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-lg bg-ink px-2 py-1 text-xs text-surface group-hover:block group-focus:block">{r.date} · {r.label}</span>}
            <span className="block w-full max-w-5 rounded-t-[4px] bg-brand transition group-hover:opacity-80" style={{ height: r ? `${Math.max(2, (r.cents / max) * 100)}%` : 0 }} />
            {tick && <span className="absolute left-1/2 top-full mt-1 -translate-x-1/2 text-[10px] leading-3 text-muted">{day}</span>}
          </li>
        )
      })}
    </ul>
  )
}

/** Barras horizontais: quanto cada tipo de gasto pesou no mês. */
function ShareBars({ rows }: { rows: { name: string; label: string; cents: number }[] }) {
  if (rows.length === 0) return <p className="mt-3 text-sm text-muted">Nenhum gasto neste mês.</p>
  const max = Math.max(...rows.map((r) => r.cents), 1)
  return (
    <ul className="mt-4 flex flex-col gap-3">
      {rows.map((r) => (
        <li key={r.name}>
          <div className="flex justify-between gap-3 text-sm"><span className="truncate text-ink">{r.name}</span><span className="shrink-0 tabular-nums text-ink">{r.label}</span></div>
          <div className="mt-1 h-2 rounded-full bg-surface-2"><div className="h-2 rounded-full bg-brand" style={{ width: `${Math.max(2, (r.cents / max) * 100)}%` }} /></div>
        </li>
      ))}
    </ul>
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
          <div className="grid gap-3 grid-cols-[repeat(auto-fit,minmax(12rem,1fr))]">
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
