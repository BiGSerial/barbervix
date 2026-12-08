import { useQuery } from '@tanstack/react-query'
import { ReceiptText, Search } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { api } from '../api/client'
import type { Option, TabSummary } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { TabSheet } from '../components/tabs/TabSheet'
import { Badge, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'
import { useUnitRealtime } from '../lib/realtime'

type Response = { data: TabSummary[]; meta: { unit: Option; date: string; units: Option[] } }

const FILTERS = [
  { value: 'all', label: 'Todas' },
  { value: 'open', label: 'Abertas' },
  { value: 'closed', label: 'Aguardando pagamento' },
  { value: 'cancelled', label: 'Canceladas' },
] as const
const TONE = { open: 'brand', closed: 'warn', paid: 'success', cancelled: 'danger' } as const

export function TabsPage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Comandas')
  const [params, setParams] = useSearchParams()
  const [unitId, setUnitId] = useState('')
  const [status, setStatus] = useState<(typeof FILTERS)[number]['value']>('all')
  const [q, setQ] = useState('')
  const openId = params.get('comanda')

  const list = useQuery({
    queryKey: ['tabs', org.id, unitId, status, q],
    queryFn: () => api.get<Response>(`/organizations/${org.id}/tabs?${new URLSearchParams({ ...(unitId ? { unit_id: unitId } : {}), status, ...(q ? { q } : {}) })}`),
    placeholderData: (prev) => prev,
    refetchInterval: 30_000,
  })
  useUnitRealtime(org.id, list.data?.meta.unit.id)
  const open = (id: string | null) => setParams(id ? { comanda: id } : {}, { replace: true })

  return (
    <>
      <PageHeader title="Comandas" description="Do dia, por unidade. A comanda nasce quando o atendimento começa." />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {(list.data?.meta.units.length ?? 0) > 1 && (
          <div className="w-48"><SelectField label="Unidade" value={list.data?.meta.unit.id ?? ''} onChange={(e) => setUnitId(e.target.value)}>
            {list.data!.meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField></div>
        )}
        <div className="relative w-64">
          <TextField label="Buscar" placeholder="Número ou nome" value={q} onChange={(e) => setQ(e.target.value)} />
          <Search className="pointer-events-none absolute right-3 bottom-3 size-4 text-muted" aria-hidden />
        </div>
        <div role="group" aria-label="Situação" className="flex flex-wrap gap-1 rounded-2xl bg-surface-2 p-1">
          {FILTERS.map((f) => (
            <button key={f.value} type="button" aria-pressed={status === f.value} onClick={() => setStatus(f.value)}
              className={cx('min-h-[var(--control-h)] rounded-xl px-3 text-sm font-medium transition', status === f.value ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}>
              {f.label}
            </button>
          ))}
        </div>
      </div>

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <EmptyState icon={<ReceiptText className="size-6" aria-hidden />} title="Nenhuma comanda" description="Quando um atendimento começa, a comanda aparece aqui." />
      ) : (
        <Card><ul className="divide-y divide-line">
          {list.data.data.map((t) => (
            <li key={t.id}>
              <button type="button" onClick={() => open(t.id)} className="flex w-full items-center gap-3 p-3 text-left transition hover:bg-surface-2 sm:px-4">
                <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-soft font-bold tabular-nums text-brand-text">{t.label}</span>
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold text-ink">{t.name}</p>
                  <p className="truncate text-sm text-muted">{t.professional?.name ?? 'Sem profissional'} · {t.items_count} {t.items_count === 1 ? 'serviço' : 'serviços'} · aberta às {t.opened_time}</p>
                </div>
                <Badge tone={TONE[t.status]}>{t.status_label}</Badge>
                <span className="w-24 text-right font-semibold tabular-nums text-ink">{t.total_label}</span>
              </button>
            </li>
          ))}
        </ul></Card>
      )}
      {openId && <TabSheet orgId={org.id} tabId={openId} onClose={() => open(null)} />}
    </>
  )
}
