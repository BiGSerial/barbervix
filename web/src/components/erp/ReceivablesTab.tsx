import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { HandCoins, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { MoneyField } from '../forms'
import { Modal } from '../overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, Segmented, SelectField, Switch, TextField } from '../ui'
import { fieldErrors } from '../../lib/errors'
import { cx } from '../../lib/cx'
import { Notice, ReasonModal, Stat } from './common'

type Option = { key: string; label: string }
type Unit = { id: string; name: string; can_manage: boolean }
type Row = {
  id: string; unit: { id: string; name: string }; source: 'card' | 'account' | 'manual'; source_label: string; category_label: string | null
  description: string; client: string | null; gross_label: string; fee_label: string | null; net_cents: number; net_label: string; fee_percent_label: string | null
  competence_label: string; expected_on: string; expected_label: string; installment_label: string | null; status: 'pending' | 'received' | 'cancelled'
  overdue: boolean; status_label: string; received: null | { on_label: string; amount_label: string; at_cash: boolean }; is_reversal: boolean
  cancel_reason: string | null; note: string | null; allowed_actions: ('receive' | 'cancel' | 'unreceive' | 'receive_at_cash')[]
}
type Summary = { count: number; label: string }
type Response = { data: Row[]; meta: { summary: Record<'overdue' | 'next_7_days' | 'pending' | 'account_open', Summary>; categories: Option[]; sources: Option[]; units: Unit[]; today: string; max_installments: number } }
type View = 'pending' | 'overdue' | 'received' | 'cancelled' | 'all'
type MethodOption = { id: string; name: string; kind: string; active: boolean }

/** Contas a receber (1.24): cartão a cair, fiado e entradas avulsas. Status, atraso e totais vêm do servidor. */
export function ReceivablesTab({ orgId, unitId }: { orgId: string; unitId: string }) {
  const [view, setView] = useState<View>('pending')
  const [source, setSource] = useState('')
  const [selected, setSelected] = useState<string[]>([])
  const [modal, setModal] = useState<{ kind: 'new' } | { kind: 'receive'; row: Row } | { kind: 'cancel' | 'unreceive' | 'cash'; row: Row } | null>(null)
  const qc = useQueryClient()
  const params = new URLSearchParams({ view, ...(unitId ? { unit_id: unitId } : {}), ...(source ? { source } : {}) })
  const q = useQuery({ queryKey: ['finance-receivables', orgId, params.toString()], queryFn: () => api.get<Response>(`/organizations/${orgId}/finance/receivables?${params}`) })
  const refresh = () => { setSelected([]); void qc.invalidateQueries({ queryKey: ['finance-receivables', orgId] }); void qc.invalidateQueries({ queryKey: ['finance-ledger', orgId] }) }
  const bulk = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/receivables/receive`, { ids: selected, received_on: q.data?.meta.today }),
    onSuccess: () => { refresh(); toast.success('Recebimentos confirmados.') },
    onError: (e) => toast.error(e instanceof Error ? e.message : 'Não foi possível confirmar.'),
  })
  const meta = q.data?.meta
  const manageable = meta?.units.filter((u) => u.can_manage) ?? []
  const selectable = (r: Row) => r.allowed_actions.includes('receive') && r.net_cents > 0
  return (
    <div className="flex flex-col gap-4">
      {meta && (
        <div className="grid gap-3 grid-cols-[repeat(auto-fit,minmax(12rem,1fr))]">
          <Stat label="Atrasados" value={meta.summary.overdue.label} hint={`${meta.summary.overdue.count} lançamento(s)`} tone={meta.summary.overdue.count > 0 ? 'danger' : undefined} />
          <Stat label="Próximos 7 dias" value={meta.summary.next_7_days.label} hint={`${meta.summary.next_7_days.count} lançamento(s)`} />
          <Stat label="Pendente" value={meta.summary.pending.label} hint={`${meta.summary.pending.count} lançamento(s)`} />
          <Stat label="Fiado em aberto" value={meta.summary.account_open.label} hint={`${meta.summary.account_open.count} cliente(s)/comanda(s)`} />
        </div>
      )}
      <div className="flex flex-wrap items-end gap-3">
        <Segmented label="Mostrar" value={view} onChange={setView} options={[
          { value: 'pending', label: 'Pendentes' }, { value: 'overdue', label: 'Atrasados' }, { value: 'received', label: 'Recebidos' }, { value: 'cancelled', label: 'Cancelados' }, { value: 'all', label: 'Todos' },
        ]} />
        <div className="w-48">
          <SelectField label="Origem" value={source} onChange={(e) => setSource(e.target.value)}>
            <option value="">Todas</option>{meta?.sources.map((s) => <option key={s.key} value={s.key}>{s.label}</option>)}
          </SelectField>
        </div>
        <div className="ml-auto flex gap-2">
          {selected.length > 0 && <Button variant="secondary" loading={bulk.isPending} onClick={() => bulk.mutate()}>Confirmar {selected.length} hoje</Button>}
          {manageable.length > 0 && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setModal({ kind: 'new' })}>Entrada avulsa</Button>}
        </div>
      </div>
      {q.error && <ErrorAlert error={q.error} />}
      {q.isPending ? <ListSkeleton /> : q.data && q.data.data.length === 0 ? (
        <EmptyState icon={<HandCoins className="size-6" aria-hidden />} title="Nada a receber aqui" description="Cartão com prazo ou taxa, fiado e entradas avulsas aparecem nesta lista." />
      ) : (
        <Card className="divide-y divide-line p-0">
          {q.data?.data.map((r) => (
            <div key={r.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
              {selectable(r) && (
                <input type="checkbox" className="size-4" aria-label={`Selecionar ${r.description}`} checked={selected.includes(r.id)}
                  onChange={(e) => setSelected((all) => e.target.checked ? [...all, r.id] : all.filter((x) => x !== r.id))} />
              )}
              <div className="min-w-0 flex-1">
                <p className="truncate font-medium text-ink">{r.description}</p>
                <p className="text-sm text-muted">
                  {r.source_label}{r.category_label && ` · ${r.category_label}`}{r.client && ` · ${r.client}`} · previsto {r.expected_label}
                  {r.fee_label && ` · bruto ${r.gross_label}, taxa ${r.fee_label} (${r.fee_percent_label})`}
                  {r.received && ` · recebido ${r.received.on_label}${r.received.at_cash ? ' no caixa' : ''}`}
                  {r.cancel_reason && ` · ${r.cancel_reason}`}
                </p>
              </div>
              <Badge tone={r.overdue ? 'danger' : r.status === 'received' ? 'success' : r.status === 'cancelled' ? 'neutral' : 'warn'}>{r.status_label}</Badge>
              <span className={cx('w-28 text-right font-semibold tabular-nums', r.net_cents < 0 ? 'text-danger' : 'text-ink')}>{r.received?.amount_label ?? r.net_label}</span>
              <div className="flex gap-1">
                {r.allowed_actions.includes('receive_at_cash') && <Button size="sm" variant="secondary" onClick={() => setModal({ kind: 'cash', row: r })}>Receber no caixa</Button>}
                {r.allowed_actions.includes('receive') && <Button size="sm" variant="ghost" onClick={() => setModal({ kind: 'receive', row: r })}>Recebido</Button>}
                {r.allowed_actions.includes('unreceive') && <Button size="sm" variant="ghost" onClick={() => setModal({ kind: 'unreceive', row: r })}>Desfazer</Button>}
                {r.allowed_actions.includes('cancel') && <Button size="sm" variant="ghost" onClick={() => setModal({ kind: 'cancel', row: r })}>Cancelar</Button>}
              </div>
            </div>
          ))}
        </Card>
      )}
      {modal?.kind === 'new' && meta && <NewReceivableModal orgId={orgId} units={manageable} meta={meta} onClose={() => setModal(null)} onSaved={refresh} />}
      {modal?.kind === 'receive' && meta && <ReceiveModal orgId={orgId} row={modal.row} today={meta.today} onClose={() => setModal(null)} onSaved={refresh} />}
      {modal?.kind === 'cash' && <ReceiveAtCashModal orgId={orgId} row={modal.row} onClose={() => setModal(null)} onSaved={refresh} />}
      {(modal?.kind === 'cancel' || modal?.kind === 'unreceive') && (
        <ReasonModal title={modal.kind === 'cancel' ? 'Cancelar a receber' : 'Desfazer recebimento'} confirmLabel={modal.kind === 'cancel' ? 'Cancelar' : 'Desfazer'}
          description={modal.kind === 'cancel' && modal.row.source === 'account' ? 'Fiado cancelado entra como perda no resultado: a venda aconteceu e não será recebida.' : undefined}
          onConfirm={(reason) => api.post(`/organizations/${orgId}/finance/receivables/${modal.row.id}/${modal.kind}`, { reason }).then(refresh)}
          onClose={() => setModal(null)} />
      )}
    </div>
  )
}

function NewReceivableModal({ orgId, units, meta, onClose, onSaved }: { orgId: string; units: Unit[]; meta: Response['meta']; onClose: () => void; onSaved: () => void }) {
  const [form, setForm] = useState({ unit_id: units[0]?.id ?? '', category: meta.categories[0]?.key ?? '', description: '', amount_cents: null as number | null,
    competence: meta.today.slice(0, 7), expected_on: meta.today, installments: 1 })
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({ mutationFn: () => api.post(`/organizations/${orgId}/finance/receivables`, form), onSuccess: () => { onSaved(); toast.success('Entrada lançada.'); onClose() } })
  const errs = fieldErrors(save.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Entrada avulsa" description="Receitas fora do atendimento. Para aluguel de cadeira todo mês, use Gastos fixos → receita recorrente.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {units.length > 1 && <SelectField label="Unidade" value={form.unit_id} onChange={(e) => set('unit_id', e.target.value)}>{units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</SelectField>}
        <SelectField label="Categoria" value={form.category} onChange={(e) => set('category', e.target.value)} error={errs.category}>{meta.categories.map((c) => <option key={c.key} value={c.key}>{c.label}</option>)}</SelectField>
        <TextField label="Descrição" required maxLength={100} value={form.description} onChange={(e) => set('description', e.target.value)} error={errs.description} />
        <MoneyField label="Valor total" cents={form.amount_cents} onChange={(v) => set('amount_cents', v)} error={errs.amount_cents} />
        <div className="grid gap-4 sm:grid-cols-3">
          <TextField label="Competência" type="month" required value={form.competence} onChange={(e) => set('competence', e.target.value)} error={errs.competence} />
          <TextField label="1ª previsão" type="date" required value={form.expected_on} onChange={(e) => set('expected_on', e.target.value)} error={errs.expected_on} />
          <TextField label="Parcelas" type="number" min={1} max={meta.max_installments} value={String(form.installments)} onChange={(e) => set('installments', Number(e.target.value) || 1)} error={errs.installments} />
        </div>
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>Voltar</Button><Button type="submit" loading={save.isPending}>Lançar</Button></div>
      </form>
    </Modal>
  )
}

function ReceiveModal({ orgId, row, today, onClose, onSaved }: { orgId: string; row: Row; today: string; onClose: () => void; onSaved: () => void }) {
  const [on, setOn] = useState(today)
  const [amount, setAmount] = useState<number | null>(row.net_cents > 0 ? row.net_cents : null)
  const [partial, setPartial] = useState(false)
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/receivables/${row.id}/receive`, { received_on: on, received_cents: row.net_cents > 0 ? amount : null, partial }),
    onSuccess: () => { onSaved(); toast.success('Recebimento registrado.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const diff = amount !== null && row.net_cents > 0 && !partial ? amount - row.net_cents : 0
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Confirmar recebimento" description={`${row.description} · líquido ${row.net_label}`}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <TextField label="Recebido em" type="date" required value={on} onChange={(e) => setOn(e.target.value)} error={errs.received_on} />
        {row.net_cents > 0 && <MoneyField label="Valor recebido" cents={amount} onChange={setAmount} error={errs.received_cents} />}
        {row.net_cents > 0 && <Switch label="Recebimento parcial (o saldo continua a receber)" checked={partial} onChange={setPartial} />}
        {diff !== 0 && <Notice tone="info">{diff > 0 ? 'A diferença entra como juros/multa recebidos.' : 'A diferença entra como desconto concedido.'} O servidor registra o valor exato.</Notice>}
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>Voltar</Button><Button type="submit" loading={save.isPending}>Confirmar</Button></div>
      </form>
    </Modal>
  )
}

function ReceiveAtCashModal({ orgId, row, onClose, onSaved }: { orgId: string; row: Row; onClose: () => void; onSaved: () => void }) {
  const methods = useQuery({
    queryKey: ['payment-methods', orgId, row.unit.id],
    queryFn: () => api.get<{ data: MethodOption[] }>(`/organizations/${orgId}/units/${row.unit.id}/payment-methods`).then((r) => r.data.filter((m) => m.active && m.kind !== 'account')),
  })
  const [method, setMethod] = useState('')
  const [requestId] = useState(() => crypto.randomUUID())
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/receivables/${row.id}/receive-at-cash`, { method_id: method, request_id: requestId }),
    onSuccess: () => { onSaved(); toast.success('Fiado recebido no caixa.'); onClose() },
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Receber fiado no caixa" description={`${row.description} · ${row.net_label}. Entra no caixa aberto, na forma escolhida.`}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <SelectField label="O cliente pagou com" required value={method} onChange={(e) => setMethod(e.target.value)}>
          <option value="">Escolha</option>{methods.data?.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
        </SelectField>
        {save.error && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>Voltar</Button><Button type="submit" loading={save.isPending} disabled={!method}>Receber</Button></div>
      </form>
    </Modal>
  )
}
