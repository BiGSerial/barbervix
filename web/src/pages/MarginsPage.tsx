import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { TrendingUp } from 'lucide-react'
import { useState } from 'react'
import { api } from '../api/client'
import type { MarginLine, ServiceMarginReport } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { Badge, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

/**
 * Margem dos serviços (1.16): receita, custo do material (ficha técnica), comissão e margem por
 * serviço no período. Tudo calculado no servidor; a tela só escolhe unidade e período.
 */
export function MarginsPage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Margem dos serviços')
  const [unitId, setUnitId] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const params = new URLSearchParams(Object.entries({ unit_id: unitId, from, to }).filter(([, v]) => v !== ''))
  const report = useQuery({
    queryKey: ['service-margins', org.id, unitId, from, to],
    queryFn: () => api.get<ServiceMarginReport>(`/organizations/${org.id}/reports/service-margins?${params}`),
    placeholderData: keepPreviousData,
  })
  const r = report.data?.data

  return (
    <>
      <PageHeader title="Margem dos serviços" description="Quanto sobra de cada serviço depois do material (ficha técnica) e da comissão. Comandas pagas no período." />
      <div className="mb-5 grid gap-3 sm:grid-cols-3">
        <SelectField label="Unidade" value={unitId || r?.unit.id || ''} onChange={(e) => setUnitId(e.target.value)}>
          {(report.data?.meta.units ?? []).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </SelectField>
        <TextField label="De" type="date" value={from || r?.from || ''} onChange={(e) => setFrom(e.target.value)} />
        <TextField label="Até" type="date" value={to || r?.to || ''} onChange={(e) => setTo(e.target.value)} />
      </div>
      <ErrorAlert error={report.error} className="mb-4" />
      {report.isPending ? <ListSkeleton /> : r && (
        r.services.length === 0 && r.products.length === 0
          ? <EmptyState icon={<TrendingUp className="size-6" />} title="Nenhuma comanda paga no período" description="Escolha outro período ou outra unidade." />
          : (
            <div className="flex flex-col gap-6">
              {r.warnings.map((w) => <Badge key={w} tone="warn">{w}</Badge>)}
              <Card className="overflow-x-auto">
                <table className="w-full min-w-[44rem] text-sm">
                  <caption className="sr-only">Margem por serviço</caption>
                  <thead>
                    <tr className="border-b border-line text-left text-muted">
                      <th scope="col" className="p-3 font-medium">Serviço</th>
                      <th scope="col" className="p-3 text-right font-medium">Qtd.</th>
                      <th scope="col" className="p-3 text-right font-medium">Receita</th>
                      <th scope="col" className="p-3 text-right font-medium">Material</th>
                      <th scope="col" className="p-3 text-right font-medium">Comissão</th>
                      <th scope="col" className="p-3 text-right font-medium">Margem</th>
                    </tr>
                  </thead>
                  <tbody>
                    {r.services.map((s) => <Line key={s.service_id} line={s} />)}
                  </tbody>
                  <tfoot><Line line={r.totals} total /></tfoot>
                </table>
              </Card>
              {r.products.length > 0 && (
                <section>
                  <h2 className="mb-3 font-semibold text-ink">Produtos vendidos</h2>
                  <Card className="overflow-x-auto">
                    <table className="w-full min-w-[36rem] text-sm">
                      <thead>
                        <tr className="border-b border-line text-left text-muted">
                          <th scope="col" className="p-3 font-medium">Produto</th>
                          <th scope="col" className="p-3 text-right font-medium">Qtd.</th>
                          <th scope="col" className="p-3 text-right font-medium">Receita</th>
                          <th scope="col" className="p-3 text-right font-medium">Custo</th>
                          <th scope="col" className="p-3 text-right font-medium">Margem</th>
                        </tr>
                      </thead>
                      <tbody>
                        {r.products.map((p) => (
                          <tr key={p.product_id} className="border-b border-line last:border-0">
                            <th scope="row" className="p-3 text-left font-medium text-ink">{p.name}</th>
                            <td className="p-3 text-right tabular-nums">{p.quantity}</td>
                            <td className="p-3 text-right tabular-nums">{p.revenue_label}</td>
                            <td className="p-3 text-right tabular-nums">{p.cost_label}</td>
                            <td className="p-3 text-right tabular-nums">{p.margin_label ?? '—'}{p.margin_percent_label && <span className="ml-1 text-muted">({p.margin_percent_label})</span>}</td>
                          </tr>
                        ))}
                      </tbody>
                      <tfoot>
                        <tr className="border-t border-line font-semibold text-ink">
                          <th scope="row" className="p-3 text-left">Total</th>
                          <td className="p-3 text-right tabular-nums">{r.product_totals.quantity}</td>
                          <td className="p-3 text-right tabular-nums">{r.product_totals.revenue_label}</td>
                          <td className="p-3 text-right tabular-nums">{r.product_totals.cost_label}</td>
                          <td className="p-3 text-right tabular-nums">{r.product_totals.margin_label}</td>
                        </tr>
                      </tfoot>
                    </table>
                  </Card>
                </section>
              )}
              <p className="text-sm text-muted">{r.tab_count} comanda(s) paga(s). A margem não desconta impostos, taxas, aluguel nem salários.</p>
            </div>
          )
      )}
    </>
  )
}

function Line({ line, total }: { line: MarginLine; total?: boolean }) {
  return (
    <tr className={cx(total ? 'border-t border-line font-semibold text-ink' : 'border-b border-line last:border-0')}>
      <th scope="row" className="p-3 text-left font-medium text-ink">
        {line.name}
        {line.without_sheet > 0 && !total && <span className="ml-2 align-middle"><Badge tone="warn">{line.without_sheet} sem ficha</Badge></span>}
      </th>
      <td className="p-3 text-right tabular-nums">{line.quantity}</td>
      <td className="p-3 text-right tabular-nums">{line.revenue_label}</td>
      <td className="p-3 text-right tabular-nums">{line.material_label}</td>
      <td className="p-3 text-right tabular-nums">{line.commission_label}</td>
      <td className={cx('p-3 text-right tabular-nums', line.margin_cents < 0 && 'text-danger')}>
        {line.margin_label}{line.margin_percent_label && <span className="ml-1 font-normal text-muted">({line.margin_percent_label})</span>}
      </td>
    </tr>
  )
}
