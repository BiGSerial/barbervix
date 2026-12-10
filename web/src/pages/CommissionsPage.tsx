import { useQuery, useQueryClient } from '@tanstack/react-query'
import { FilePlus2, HandCoins } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { api } from '../api/client'
import type { CommissionStatement, Option, PayoutRow } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { NewPayoutSheet } from '../components/commission/NewPayoutSheet'
import { PayoutList } from '../components/commission/Payouts'
import { StaffAccountSection } from '../components/commission/StaffAccount'
import { Badge, Button, Card, EmptyState, ErrorAlert, PageHeader, SelectField, Skeleton, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

type Response = { data: CommissionStatement; meta: { scope: 'all' | 'own'; units: Option[]; professionals: Option[] } }

/** Demonstrativo previsto × liberado (1.8). Todos os valores vêm do servidor. */
export function CommissionsPage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Comissões')
  const [filters, setFilters] = useState({ from: '', to: '', unit_id: '', professional_id: '' })
  const query = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '')).toString()
  const res = useQuery({
    queryKey: ['commissions', org.id, query],
    queryFn: () => api.get<Response>(`/organizations/${org.id}/commissions${query ? `?${query}` : ''}`),
    placeholderData: (prev) => prev,
  })
  const data = res.data?.data
  const meta = res.data?.meta
  const set = (patch: Partial<typeof filters>) => setFilters({ ...filters, ...patch })
  const client = useQueryClient()
  const payouts = useQuery({
    queryKey: ['payouts', org.id, filters.unit_id, filters.professional_id], enabled: meta?.scope === 'all',
    queryFn: () => api.get<{ data: PayoutRow[]; meta: { can_create: boolean } }>(`/organizations/${org.id}/commission-payouts?${new URLSearchParams(Object.entries({ unit_id: filters.unit_id, professional_id: filters.professional_id }).filter(([, v]) => v !== ''))}`),
  })
  // ?pagar=1 (atalho da rotina no Início) abre direto o passo a passo.
  const [params, setParams] = useSearchParams()
  const [creating, setCreatingState] = useState<{ today: string; professional?: string } | null>(() => params.get('pagar') === '1' ? { today: new Date().toLocaleDateString('sv-SE') } : null)
  const setCreating = (v: { today: string; professional?: string } | null) => { setCreatingState(v); if (!v && params.has('pagar')) setParams({}, { replace: true }) }
  const canPay = meta?.scope === 'all' && (payouts.data?.meta.can_create ?? false)
  const startPay = (professional?: string) => setCreating({ today: new Date().toLocaleDateString('sv-SE'), professional })

  return (
    <>
      <PageHeader title={meta?.scope === 'own' ? 'Minha comissão' : 'Comissões'} description={data?.explanation}
        action={canPay && <Button icon={<HandCoins className="size-4" aria-hidden />} onClick={() => startPay()}>Pagar profissional</Button>} />
      <div className="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <TextField label="De" type="date" value={filters.from || data?.period.from || ''} onChange={(e) => set({ from: e.target.value })} />
        <TextField label="Até" type="date" value={filters.to || data?.period.to || ''} onChange={(e) => set({ to: e.target.value })} />
        {(meta?.units.length ?? 0) > 1 && (
          <SelectField label="Unidade" value={filters.unit_id} onChange={(e) => set({ unit_id: e.target.value })}>
            <option value="">Todas</option>
            {meta!.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
        {meta?.scope === 'all' && (
          <SelectField label="Profissional" value={filters.professional_id} onChange={(e) => set({ professional_id: e.target.value })}>
            <option value="">Todos</option>
            {meta.professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
        )}
      </div>

      {res.isPending ? <Skeleton className="h-64 w-full rounded-2xl" /> : res.error ? <ErrorAlert error={res.error} /> : data && (
        <div className="flex flex-col gap-6">
          {data.notice && <p className="rounded-xl bg-warn-soft p-3 text-sm text-warn">{data.notice}</p>}
          <div className="grid gap-3 sm:grid-cols-2">
            <Total label="Previsto" hint="Caixa ainda aberto" value={data.totals.expected_label} />
            <Total label="Liberado" hint="Caixa fechado e conferido" value={data.totals.released_label} strong />
          </div>
          {meta?.scope === 'all' && (
            <section>
              <div className="mb-2 flex items-center justify-between gap-3">
                <h2 className="font-display text-lg font-semibold text-ink">Pagamentos e recibos</h2>
                {canPay && (
                  <Button size="sm" variant="secondary" icon={<FilePlus2 className="size-4" aria-hidden />} onClick={() => startPay()}>Novo recibo</Button>
                )}
              </div>
              {payouts.isPending ? <Skeleton className="h-20 w-full rounded-2xl" /> : payouts.error ? <ErrorAlert error={payouts.error} />
                : <PayoutList orgId={org.id} rows={payouts.data?.data ?? []} showProfessional empty="Nenhum acerto ainda. Depois de fechar o caixa, a comissão liberada pode ser acertada aqui." />}
            </section>
          )}
          {meta?.scope === 'all' && (
            <StaffAccountSection orgId={org.id} units={meta.units} professionals={meta.professionals} canAdjust={payouts.data?.meta.can_create ?? false}
              filters={{ unit_id: filters.unit_id, professional_id: filters.professional_id, from: filters.from || data.period.from, to: filters.to || data.period.to }} />
          )}
          {data.professionals.length === 0 ? (
            <EmptyState icon={<HandCoins className="size-6" aria-hidden />} title="Nenhuma comissão no período" description={`Período: ${data.period.label}.`} />
          ) : data.professionals.map((g) => (
            <section key={g.professional.id}>
              <div className="mb-2 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <h2 className="font-display text-lg font-semibold text-ink">{g.professional.name}</h2>
                <span className="text-sm text-muted">base {g.base_label} · previsto <strong className="text-ink">{g.expected_label}</strong> · liberado <strong className="text-ink">{g.released_label}</strong></span>
                {g.without_rule > 0 && <Badge tone="warn">{g.without_rule} sem regra</Badge>}
                {canPay && g.released_cents > 0 && <Button size="sm" variant="secondary" className="ml-auto" onClick={() => startPay(g.professional.id)}>Pagar {g.professional.name.split(' ')[0]}</Button>}
              </div>
              <Card>
                <ul className="divide-y divide-line text-sm">
                  {g.entries.map((e) => (
                    <li key={e.id} className={cx('grid grid-cols-[3rem_1fr_auto] items-center gap-3 p-3 sm:grid-cols-[3rem_1fr_7rem_6rem_6rem] sm:px-4', e.status === 'cancelled' && 'text-muted line-through')}>
                      <span className="tabular-nums text-muted">{e.date_label}</span>
                      <span className="min-w-0">
                        <span className="block truncate text-ink">{e.tab_label} · {e.item}</span>
                        <span className={cx('block truncate text-xs', e.without_rule ? 'text-warn' : 'text-muted')}>{e.rule}</span>
                      </span>
                      <span className="hidden text-right tabular-nums text-muted sm:block">{e.base_label}</span>
                      <span className="hidden sm:block"><Badge tone={e.status === 'released' ? 'success' : e.status === 'expected' ? 'brand' : 'neutral'}>{e.status_label}</Badge></span>
                      <span className={cx('text-right font-semibold tabular-nums', e.amount_cents < 0 ? 'text-danger' : 'text-ink')}>{e.amount_label}</span>
                    </li>
                  ))}
                </ul>
              </Card>
            </section>
          ))}
        </div>
      )}
      {creating && meta && canPay && (
        <NewPayoutSheet orgId={org.id} units={meta.units} professionals={meta.professionals} today={creating.today} initialProfessional={creating.professional}
          onClose={() => setCreating(null)} onSaved={() => { void client.invalidateQueries({ queryKey: ['payouts', org.id] }); void client.invalidateQueries({ queryKey: ['commissions', org.id] }) }} />
      )}
    </>
  )
}

function Total({ label, hint, value, strong }: { label: string; hint: string; value: string; strong?: boolean }) {
  return (
    <Card className="p-4">
      <p className="text-sm text-muted">{label} <span className="text-xs">· {hint}</span></p>
      <p className={cx('mt-1 font-display text-3xl font-bold tabular-nums', strong ? 'text-success' : 'text-ink')}>{value}</p>
    </Card>
  )
}
