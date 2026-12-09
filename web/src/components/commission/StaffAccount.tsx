import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PackageOpen, ScanBarcode, Search, X } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { AdjustmentRow, ConsumptionRow, Option, ProductRow } from '../../api/types'
import { adjustmentQuery, consumptionQuery } from './accountQueries'
import { cx } from '../../lib/cx'
import { errorMessage } from '../../lib/errors'
import { useDebounced } from '../../lib/hooks'
import { MoneyField } from '../forms'
import { Modal, Sheet } from '../overlay'
import { BarcodeScanner } from '../products/BarcodeScanner'
import { Badge, Button, Card, ErrorAlert, Segmented, SelectField, Skeleton, TextField } from '../ui'

const TONE = { open: 'warn', settled: 'success', cancelled: 'neutral' } as const
const METHODS = [{ value: 'cash', label: 'Dinheiro' }, { value: 'pix', label: 'Pix' }, { value: 'transfer', label: 'Transferência' }, { value: 'other', label: 'Outra' }] as const
type Found = { data: ProductRow[]; meta: { exact_id: string | null } }

/** Invalida tudo que depende da conta do profissional (listas, prévia do acerto, Meus ganhos). */
function useRefreshAccount(orgId: string) {
  const client = useQueryClient()
  return () => {
    for (const key of ['consumptions', 'adjustments', 'payout-preview', 'earnings']) void client.invalidateQueries({ queryKey: [key, orgId] })
  }
}

/** Lista de consumo (1.15): data e hora, produto, quantidade, valor e situação. Cancelar só quando o servidor permite. */
export function ConsumptionTable({ orgId, rows, showProfessional }: { orgId: string; rows: ConsumptionRow[]; showProfessional?: boolean }) {
  const [cancelling, setCancelling] = useState<ConsumptionRow | null>(null)
  if (rows.length === 0) return <p className="p-4 text-sm text-muted">Nenhum consumo no período.</p>
  return (
    <>
      <ul className="divide-y divide-line text-sm">
        {rows.map((c) => (
          <li key={c.id} className={cx('grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-0.5 p-3 sm:px-4', c.status === 'cancelled' && 'text-muted')}>
            <span className="min-w-0">
              <span className={cx('block truncate text-ink', c.status === 'cancelled' && 'text-muted line-through')}>
                {c.quantity}× {c.product}{showProfessional && <span className="text-muted"> · {c.professional.name}</span>}
              </span>
              <span className="block text-xs text-muted">
                {c.at_label} · {c.charged ? `${c.unit_price_label} cada${c.staff_price ? ' (preço da equipe)' : ''}` : c.charged_label}{c.by ? ` · lançado por ${c.by}` : ''}
                {c.cancel_reason ? ` · cancelado: ${c.cancel_reason}` : ''}
              </span>
            </span>
            <span className="flex items-center gap-2">
              <Badge tone={c.charged ? TONE[c.status] : 'neutral'}>{c.status_label}</Badge>
              <span className={cx('w-20 text-right tabular-nums', c.charged ? 'font-semibold text-ink' : 'text-sm text-muted')}>{c.charged ? c.total_label : 'Sem custo'}</span>
              {c.allowed_actions.includes('cancel') && (
                <Button variant="ghost" size="icon" aria-label={`Cancelar consumo de ${c.product}`} onClick={() => setCancelling(c)}><X className="size-4" /></Button>
              )}
            </span>
          </li>
        ))}
      </ul>
      {cancelling && <CancelModal orgId={orgId} path={`consumptions/${cancelling.id}/cancel`} title={`Cancelar ${cancelling.quantity}× ${cancelling.product}`}
        description="O produto volta para o estoque." onClose={() => setCancelling(null)} />}
    </>
  )
}

/** Vales e bônus registrados (1.15): data, forma, valor e situação. */
export function AdjustmentTable({ orgId, rows, showProfessional }: { orgId: string; rows: AdjustmentRow[]; showProfessional?: boolean }) {
  const [cancelling, setCancelling] = useState<AdjustmentRow | null>(null)
  if (rows.length === 0) return <p className="p-4 text-sm text-muted">Nenhum vale ou bônus no período.</p>
  return (
    <>
      <ul className="divide-y divide-line text-sm">
        {rows.map((a) => (
          <li key={a.id} className="grid grid-cols-[1fr_auto] items-center gap-x-3 p-3 sm:px-4">
            <span className="min-w-0">
              <span className={cx('block truncate text-ink', a.status === 'cancelled' && 'text-muted line-through')}>
                {a.kind_label}: {a.description}{showProfessional && <span className="text-muted"> · {a.professional.name}</span>}
              </span>
              <span className="block text-xs text-muted">
                {a.date_label}{a.method_label ? ` · ${a.method_label}` : ''} · registrado em {a.registered_label}{a.by ? ` por ${a.by}` : ''}
                {a.cancel_reason ? ` · cancelado: ${a.cancel_reason}` : ''}
              </span>
            </span>
            <span className="flex items-center gap-2">
              <Badge tone={TONE[a.status]}>{a.status_label}</Badge>
              <span className={cx('w-24 text-right font-semibold tabular-nums', a.kind === 'bonus' ? 'text-success' : 'text-ink')}>{a.amount_label}</span>
              {a.allowed_actions.includes('cancel') && (
                <Button variant="ghost" size="icon" aria-label={`Cancelar ${a.kind_label}`} onClick={() => setCancelling(a)}><X className="size-4" /></Button>
              )}
            </span>
          </li>
        ))}
      </ul>
      {cancelling && <CancelModal orgId={orgId} path={`adjustments/${cancelling.id}/cancel`} title={`Cancelar ${cancelling.kind_label.toLowerCase()}`}
        description="O lançamento fica no histórico como cancelado e não entra no acerto." onClose={() => setCancelling(null)} />}
    </>
  )
}

function CancelModal({ orgId, path, title, description, onClose }: { orgId: string; path: string; title: string; description: string; onClose: () => void }) {
  const [reason, setReason] = useState('')
  const refresh = useRefreshAccount(orgId)
  const cancel = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/${path}`, { reason: reason.trim() }),
    onSuccess: () => { toast.success('Cancelado.'); refresh(); onClose() },
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title} description={description}>
      <div className="flex flex-col gap-4">
        <ErrorAlert error={cancel.error} />
        <TextField label="Motivo" maxLength={200} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Voltar</Button>
          <Button variant="danger" loading={cancel.isPending} disabled={reason.trim().length < 3} onClick={() => cancel.mutate()}>Cancelar lançamento</Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Lançar consumo (1.15, K1–K5). Sem lista de profissionais, lança para o próprio acesso.
 * Preço (da equipe ou normal), data/hora e baixa do estoque são do servidor.
 */
export function ConsumptionSheet({ orgId, units, professionals, onClose }: {
  orgId: string; units: Option[]; professionals: Option[]; onClose: () => void
}) {
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [professionalId, setProfessionalId] = useState('')
  const [search, setSearch] = useState('')
  const q = useDebounced(search.trim(), 250)
  const [chosen, setChosen] = useState<ProductRow | null>(null)
  const [quantity, setQuantity] = useState('1')
  const [scanning, setScanning] = useState(false)
  const [requestId] = useState(() => crypto.randomUUID())
  const refresh = useRefreshAccount(orgId)
  const forOthers = professionals.length > 0
  const base = `/organizations/${orgId}/consumptions/products?unit_id=${unitId}`
  const list = useQuery({ queryKey: ['consumption-products', orgId, unitId, q], enabled: !!unitId, queryFn: () => api.get<Found>(`${base}&${new URLSearchParams(q ? { q } : {})}`), placeholderData: (p) => p })
  const lookup = useMutation({
    mutationFn: (code: string) => api.get<Found>(`${base}&${new URLSearchParams({ code })}`),
    onSuccess: (res) => { const hit = res.data.find((p) => p.id === res.meta.exact_id); if (hit) setChosen(hit); else toast.error('Nenhum produto ativo com esse código.') },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const save = useMutation({
    mutationFn: () => api.post<{ data: ConsumptionRow }>(`/organizations/${orgId}/consumptions`, {
      id: requestId, unit_id: unitId, product_id: chosen!.id, quantity: Number(quantity), professional_id: forOthers ? professionalId : null,
    }),
    onSuccess: (r) => { toast.success(r.data.charged ? `${r.data.quantity}× ${r.data.product} lançado na conta de ${r.data.professional.name} (${r.data.total_label}).` : `${r.data.quantity}× ${r.data.product} retirado por ${r.data.professional.name}: material da barbearia.`); refresh(); onClose() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : undefined
  const onSearch = (e: FormEvent) => {
    e.preventDefault()
    const rows = list.data?.data ?? []
    if (search.trim() && rows.length === 1 && q === search.trim()) setChosen(rows[0])
    else if (search.trim()) lookup.mutate(search.trim())
  }
  const max = Math.min(10, chosen?.stock.quantity ?? 0)

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={forOthers ? 'Lançar retirada' : 'Peguei um produto'}
      description="O valor é descontado no próximo acerto. Data e hora são registradas na hora do lançamento."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button>
        <Button loading={save.isPending} disabled={!chosen || max === 0 || (forOthers && !professionalId)} onClick={() => save.mutate()}>Lançar na conta</Button></>}>
      <div className="flex flex-col gap-4">
        <ErrorAlert error={save.error} />
        {units.length > 1 && (
          <SelectField label="Unidade" value={unitId} onChange={(e) => { setUnitId(e.target.value); setChosen(null) }}>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
        {forOthers && (
          <SelectField label="Profissional" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)} error={fields?.professional_id}>
            <option value="">Escolha…</option>
            {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
        )}
        {chosen ? (
          <>
            <div className="flex items-center gap-3 rounded-2xl border border-line p-3">
              <div className="min-w-0 flex-1">
                <p className="truncate font-semibold text-ink">{chosen.name}</p>
                <p className="text-sm text-muted">
                  {chosen.staff_withdrawal === 'free' ? 'Material da barbearia: sem custo para você'
                    : chosen.has_staff_price ? <>{chosen.staff_price_label} <span className="line-through">{chosen.price_label}</span> · preço da equipe</> : chosen.staff_price_label}
                  {' '}· {chosen.stock.quantity} em estoque
                </p>
              </div>
              <Button size="sm" variant="ghost" onClick={() => setChosen(null)}>Trocar</Button>
            </div>
            {max === 0 ? <p role="alert" className="rounded-xl bg-warn-soft p-3 text-sm text-ink">Sem estoque nesta unidade.</p> : (
              <SelectField label="Quantidade" value={quantity} onChange={(e) => setQuantity(e.target.value)}>
                {Array.from({ length: max }, (_, i) => <option key={i + 1} value={i + 1}>{i + 1}</option>)}
              </SelectField>
            )}
          </>
        ) : (
          <>
            <form onSubmit={onSearch} className="flex gap-2" role="search">
              <div className="relative flex-1">
                <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
                <input type="search" aria-label="Buscar produto por nome ou código" placeholder="Nome ou código (pode bipar)" autoComplete="off"
                  value={search} onChange={(e) => setSearch(e.target.value)}
                  className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
              </div>
              <Button type="button" variant="secondary" icon={<ScanBarcode className="size-5" aria-hidden />} onClick={() => setScanning(true)}>Ler</Button>
            </form>
            <ul className="max-h-80 divide-y divide-line overflow-y-auto rounded-2xl border border-line" aria-label="Produtos">
              {(list.data?.data ?? []).map((p) => (
                <li key={p.id}>
                  <button type="button" onClick={() => setChosen(p)} className={cx('flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2', p.stock.quantity <= 0 && 'opacity-60')}>
                    <span className="min-w-0 flex-1"><span className="block truncate font-medium text-ink">{p.name}</span>
                      <span className="text-sm text-muted">{p.staff_withdrawal === 'free' ? 'Material da barbearia' : `${p.staff_price_label}${p.has_staff_price ? ' · preço da equipe' : ''}`}</span></span>
                    <span className="text-sm tabular-nums text-muted">{p.stock.quantity} un.</span>
                  </button>
                </li>
              ))}
              {list.data && list.data.data.length === 0 && (
                <li className="flex items-center gap-2 p-4 text-sm text-muted"><PackageOpen className="size-4" aria-hidden /> {q ? 'Nada encontrado.' : 'Nenhum produto ativo cadastrado.'}</li>
              )}
            </ul>
          </>
        )}
      </div>
      <BarcodeScanner open={scanning} onClose={() => setScanning(false)} title="Ler código do produto"
        onDetected={(code) => { setScanning(false); setSearch(code); lookup.mutate(code) }} />
    </Sheet>
  )
}

/** Registrar vale/adiantamento ou bônus com a data em que aconteceu (1.15, K17–K18). */
export function AdjustmentSheet({ orgId, units, professionals, today, onClose }: {
  orgId: string; units: Option[]; professionals: Option[]; today: string; onClose: () => void
}) {
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [professionalId, setProfessionalId] = useState('')
  const [kind, setKind] = useState<'advance' | 'bonus'>('advance')
  const [amount, setAmount] = useState<number | null>(null)
  const [method, setMethod] = useState<(typeof METHODS)[number]['value']>('cash')
  const [description, setDescription] = useState('')
  const [date, setDate] = useState(today)
  const refresh = useRefreshAccount(orgId)
  const save = useMutation({
    mutationFn: () => api.post<{ data: AdjustmentRow }>(`/organizations/${orgId}/adjustments`, {
      unit_id: unitId, professional_id: professionalId, kind, amount_cents: amount, method: kind === 'advance' ? method : null,
      description: description.trim(), occurred_on: date,
    }),
    onSuccess: (r) => { toast.success(`${r.data.kind_label} de ${r.data.professional.name} registrado.`); refresh(); onClose() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : undefined

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Registrar vale ou bônus" description="Fica na conta do profissional e entra no próximo acerto."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button>
        <Button loading={save.isPending} disabled={!professionalId || !amount || description.trim().length < 3 || !date} onClick={() => save.mutate()}>Registrar</Button></>}>
      <div className="flex flex-col gap-4">
        <ErrorAlert error={save.error} />
        {units.length > 1 && (
          <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
        <SelectField label="Profissional" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)} error={fields?.professional_id}>
          <option value="">Escolha…</option>
          {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <Segmented label="Tipo" value={kind} onChange={setKind} options={[{ value: 'advance', label: 'Vale/adiantamento' }, { value: 'bonus', label: 'Bônus' }]} />
        <MoneyField label="Valor" cents={amount} onChange={setAmount} error={fields?.amount_cents} />
        {kind === 'advance' && (
          <>
            <Segmented label="Como foi pago" value={method} onChange={setMethod} options={METHODS.map((m) => ({ value: m.value, label: m.label }))} />
            <p className="-mt-2 text-xs text-muted">Só registro: o BarberVix não faz o pagamento.</p>
          </>
        )}
        <TextField label="Descrição" maxLength={120} placeholder={kind === 'advance' ? 'Ex.: Vale para o almoço' : 'Ex.: Meta da semana'}
          value={description} onChange={(e) => setDescription(e.target.value)} error={fields?.description} />
        <TextField label="Data" type="date" max={today} value={date} onChange={(e) => setDate(e.target.value)} error={fields?.occurred_on}
          hint="Quando o vale foi entregue ou o bônus foi combinado (até 31 dias atrás)." />
      </div>
    </Sheet>
  )
}

/** Bloco "Conta da equipe" da gerência: vales/bônus e consumo do período, com os botões de lançamento. */
export function StaffAccountSection({ orgId, units, professionals, filters, canAdjust }: {
  orgId: string; units: Option[]; professionals: Option[]; filters: Record<string, string>; canAdjust: boolean
}) {
  const consumptions = useQuery(consumptionQuery(orgId, filters))
  const adjustments = useQuery(adjustmentQuery(orgId, filters))
  const [open, setOpen] = useState<'consumption' | 'adjustment' | null>(null)
  const [today] = useState(() => new Date().toLocaleDateString('sv-SE'))
  return (
    <section>
      <div className="mb-2 flex flex-wrap items-center justify-between gap-3">
        <h2 className="font-display text-lg font-semibold text-ink">Conta da equipe</h2>
        <div className="flex gap-2">
          <Button size="sm" variant="secondary" onClick={() => setOpen('consumption')}>Lançar retirada</Button>
          {canAdjust && <Button size="sm" onClick={() => setOpen('adjustment')}>Registrar vale ou bônus</Button>}
        </div>
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card>
          <p className="border-b border-line px-4 py-2 text-sm font-semibold text-ink">Vales e bônus</p>
          {adjustments.isPending ? <Skeleton className="m-4 h-16" /> : adjustments.error ? <ErrorAlert error={adjustments.error} />
            : <AdjustmentTable orgId={orgId} rows={adjustments.data?.data ?? []} showProfessional />}
        </Card>
        <Card>
          <p className="flex justify-between border-b border-line px-4 py-2 text-sm font-semibold text-ink">
            <span>Consumo de produtos</span>{consumptions.data && <span className="font-normal text-muted">em aberto {consumptions.data.meta.open_label}</span>}
          </p>
          {consumptions.isPending ? <Skeleton className="m-4 h-16" /> : consumptions.error ? <ErrorAlert error={consumptions.error} />
            : <ConsumptionTable orgId={orgId} rows={consumptions.data?.data ?? []} showProfessional />}
        </Card>
      </div>
      {open === 'consumption' && <ConsumptionSheet orgId={orgId} units={units} professionals={professionals} onClose={() => setOpen(null)} />}
      {open === 'adjustment' && <AdjustmentSheet orgId={orgId} units={units} professionals={professionals} today={today} onClose={() => setOpen(null)} />}
    </section>
  )
}

/** Consumo da equipe a partir de Produtos (recepção): lista do mês na unidade e "Lançar consumo". */
export function TeamConsumptionSheet({ orgId, unit, onClose }: { orgId: string; unit: Option; onClose: () => void }) {
  const res = useQuery(consumptionQuery(orgId, { unit_id: unit.id }))
  const [launching, setLaunching] = useState(false)
  const meta = res.data?.meta
  return (
    <Sheet open onOpenChange={(o) => !o && !launching && onClose()} title="Retiradas da equipe" description={`${unit.name} · mês atual. O que é cobrado entra no acerto; material da barbearia fica só registrado.`}
      footer={<><Button variant="secondary" onClick={onClose}>Fechar</Button>
        {meta?.can_create_for_others && <Button onClick={() => setLaunching(true)}>Lançar retirada</Button>}</>}>
      {res.isPending ? <Skeleton className="h-40 w-full rounded-2xl" /> : res.error ? <ErrorAlert error={res.error} /> : (
        <div className="flex flex-col gap-3">
          <p className="text-sm text-muted">Em aberto: <strong className="text-ink">{meta?.open_label}</strong> · total do mês {meta?.total_label}</p>
          <Card><ConsumptionTable orgId={orgId} rows={res.data?.data ?? []} showProfessional /></Card>
        </div>
      )}
      {launching && meta && <ConsumptionSheet orgId={orgId} units={[unit]} professionals={meta.professionals} onClose={() => setLaunching(false)} />}
    </Sheet>
  )
}
