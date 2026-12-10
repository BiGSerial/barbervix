import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, Plus, Repeat, Wallet } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import { can as can_, useCurrentOrg } from '../auth/session'
import { ClosingTab } from '../components/erp/ClosingTab'
import { NfseTab } from '../components/erp/NfseTab'
import { DocumentsPanel } from '../components/erp/DocumentsPanel'
import { FinanceSetupTab, LedgerTab } from '../components/erp/LedgerTabs'
import { ReceivablesTab } from '../components/erp/ReceivablesTab'
import { ReconciliationTab } from '../components/erp/ReconciliationTab'
import { DashboardTab, DreTab } from '../components/erp/ReportTabs'
import { MoneyField, Tabs } from '../components/forms'
import { Modal, Sheet } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, Segmented, SelectField, Switch, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { fieldErrors } from '../lib/errors'

type Option = { key: string; label: string }
type Category = Option & { hint: string | null; in_dre: boolean }
type Bill = {
  id: string; unit: { id: string; name: string }; category: string; category_label: string; in_dre: boolean; description: string; person: string | null
  amount_cents: number; amount_label: string; competence: string; competence_label: string; due_on: string; due_label: string; note: string | null
  recurring: boolean; status: 'open' | 'paid' | 'cancelled'; overdue: boolean; status_label: string; salary: boolean; cancel_reason: string | null
  paid: null | { on_label: string; method: string; amount_label: string; deductions_label: string | null; difference_label: string | null; from_cash: boolean; note: string | null }
  allowed_actions: ('edit' | 'pay' | 'cancel' | 'unpay')[]
}
type Deduction = { id: string; label: string; date_label: string; amount_cents: number; amount_label: string }
type BillDetail = Bill & { deductions: { available: boolean; adjustments: Deduction[]; consumptions: Deduction[] } }
type BillsResponse = {
  data: Bill[]
  meta: {
    summary: { overdue: { count: number; label: string }; next_7_days: { count: number; label: string }; open: { count: number; label: string }; paid_this_month: string }
    categories: Category[]; methods: Option[]; units: { id: string; name: string; can_manage: boolean }[]; today: string; max_paid_days_back: number
  }
}
type Recurring = {
  id: string; category: string; category_label: string; description: string; person: string | null; amount_cents: number; amount_label: string
  due_day: number; starts_on: string; starts_label: string; ends_on: string | null; ends_label: string | null; active: boolean; allowed_actions: string[]
}
type RecurringResponse = { data: Recurring[]; meta: { can_manage: boolean; categories: Category[]; members: { id: string; name: string }[]; monthly_total_label: string; max_months_back: number; current_month: string } }

type View = 'open' | 'overdue' | 'paid' | 'cancelled' | 'all'
const VIEWS: { value: View; label: string }[] = [
  { value: 'open', label: 'Em aberto' }, { value: 'overdue', label: 'Vencidas' }, { value: 'paid', label: 'Pagas' }, { value: 'cancelled', label: 'Canceladas' }, { value: 'all', label: 'Todas' },
]

type Area = 'summary' | 'accounts' | 'nfse' | 'accountant' | 'more'
type SubDef = { value: string; label: string; help: string }

/**
 * Financeiro em linguagem de dono: primeiro o resumo do mês, depois as contas do dia a dia,
 * as notas fiscais, o que vai para o contador e, por último, relatórios e ajustes.
 * A área e a seção ficam no endereço (?area=…&ver=…), para voltar ao mesmo lugar e para os atalhos.
 */
export function FinancePage() {
  const org = useCurrentOrg()!
  const [params, setParams] = useSearchParams()
  const [unitId, setUnitId] = useState('')
  const [view, setView] = useState<View>('open')
  const bills = useQuery({
    queryKey: ['finance-bills', org.id, unitId, view],
    queryFn: () => api.get<BillsResponse>(`/organizations/${org.id}/finance/bills?view=${view}${unitId ? `&unit_id=${unitId}` : ''}`),
  })
  const meta = bills.data?.meta
  const units = meta?.units ?? []
  const manageable = units.filter((u) => u.can_manage)
  const base = `/o/${org.id}`

  const subs: Record<Area, SubDef[]> = {
    summary: [],
    accounts: [
      { value: 'payable', label: 'A pagar', help: 'Contas da barbearia: aluguel, luz, fornecedores, salários. Marque como paga quando pagar.' },
      { value: 'receivable', label: 'A receber', help: 'Dinheiro que ainda vai entrar: cartão a cair na conta, fiado, aluguel de cadeira.' },
      { value: 'recurring', label: 'Fixas todo mês', help: 'Cadastre uma vez e a conta de cada mês aparece sozinha em "A pagar".' },
    ],
    nfse: [],
    accountant: [
      ...(can_(org, 'accounting.view') ? [{ value: 'closing', label: 'Fechar o mês', help: 'Confira o mês e gere o pacote para o contador. Depois de fechado, o mês não muda mais.' }] : []),
      ...(can_(org, 'documents.view') ? [{ value: 'documents', label: 'Notas e comprovantes', help: 'Guarde aqui as notas de compra e os comprovantes. Eles vão junto no pacote do contador.' }] : []),
    ],
    more: [
      { value: 'dre', label: 'Resultado e fluxo de caixa', help: 'Os relatórios que o contador costuma pedir (DRE e fluxo de caixa), com PDF e planilha.' },
      { value: 'ledger', label: 'Lançamentos avulsos', help: 'Dinheiro que não passou pelo caixa nem por uma conta: aporte, empréstimo, retirada do dono, ajustes.' },
      { value: 'reconciliation', label: 'Conferir com o banco', help: 'Compare o extrato do banco com o que está registrado aqui.' },
      { value: 'setup', label: 'Contas bancárias e categorias', help: 'Onde o dinheiro fica (caixa, banco) e as categorias usadas nos relatórios.' },
    ],
  }
  const areas: { value: Area; label: string }[] = [
    { value: 'summary', label: 'Resumo' },
    { value: 'accounts', label: 'Contas' },
    ...(can_(org, 'nfse.view') ? [{ value: 'nfse' as const, label: 'Notas fiscais' }] : []),
    ...(subs.accountant.length > 0 ? [{ value: 'accountant' as const, label: 'Contador' }] : []),
    { value: 'more', label: 'Relatórios e ajustes' },
  ]
  const wanted = params.get('area') as Area | null
  const area: Area = areas.some((a) => a.value === wanted) ? wanted! : 'summary'
  const sub = subs[area].find((x) => x.value === params.get('ver')) ?? subs[area][0]
  const go = (a: string, s?: string, opts?: { billView?: 'overdue' | 'open' }) => {
    if (opts?.billView) setView(opts.billView)
    setParams(s ? { area: a, ver: s } : { area: a })
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }
  const tab = area === 'summary' ? 'dashboard' : area === 'nfse' ? 'nfse' : area === 'accounts' && sub?.value === 'payable' ? 'bills' : sub?.value

  return (
    <div className="flex flex-col gap-5">
      <PageHeader title="Financeiro" description="Quanto entrou, quanto saiu e o que falta pagar ou receber. Aqui você registra e acompanha; nenhum dinheiro é movimentado pelo sistema." />
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-0 max-w-full flex-1 [&>[role=tablist]]:mb-0 sm:flex-none">
          <Tabs value={area} onChange={(a) => go(a)} tabs={areas} />
        </div>
        {units.length > 1 && (
          <div className="w-full sm:ml-auto sm:w-56">
            <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>
              {tab !== 'recurring' && <option value="">Todas as unidades</option>}
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </SelectField>
          </div>
        )}
      </div>
      {subs[area].length > 0 && sub && (
        <div className="flex flex-col gap-2">
          {subs[area].length > 1 && (
            <div role="tablist" aria-label="Seção" className="flex flex-wrap gap-2">
              {subs[area].map((x) => (
                <button key={x.value} type="button" role="tab" aria-selected={x.value === sub.value} onClick={() => go(area, x.value)}
                  className={cx('min-h-9 rounded-full border px-4 text-sm font-medium transition',
                    x.value === sub.value ? 'border-transparent bg-ink text-surface' : 'border-line text-muted hover:bg-surface-2 hover:text-ink')}>
                  {x.label}
                </button>
              ))}
            </div>
          )}
          <p className="text-sm text-muted">{sub.help}</p>
        </div>
      )}
      {bills.error && <ErrorAlert error={bills.error} />}
      {tab === 'dashboard' && <DashboardTab orgId={org.id} unitId={unitId} base={base} go={go} />}
      {tab === 'bills' && <BillsTab orgId={org.id} data={bills.data} loading={bills.isPending} view={view} onView={setView} manageable={manageable} />}
      {tab === 'receivable' && <ReceivablesTab orgId={org.id} unitId={unitId} />}
      {tab === 'recurring' && meta && <RecurringTab orgId={org.id} unitId={unitId || units[0]?.id} />}
      {tab === 'nfse' && <NfseTab orgId={org.id} />}
      {tab === 'closing' && <ClosingTab orgId={org.id} />}
      {tab === 'documents' && <DocumentsPanel orgId={org.id} unitId={unitId || undefined} />}
      {tab === 'dre' && <DreTab orgId={org.id} unitId={unitId} />}
      {tab === 'ledger' && meta && <LedgerTab orgId={org.id} unitId={unitId} units={units} />}
      {tab === 'reconciliation' && <ReconciliationTab orgId={org.id} />}
      {tab === 'setup' && <FinanceSetupTab orgId={org.id} />}
    </div>
  )
}

function Stat({ label, value, hint, tone }: { label: string; value: string; hint?: string; tone?: 'danger' | 'warn' }) {
  return (
    <Card className="p-4">
      <p className="text-sm text-muted">{label}</p>
      <p className={cx('mt-1 whitespace-nowrap text-2xl font-semibold tabular-nums', tone === 'danger' ? 'text-danger' : 'text-ink')}>{value}</p>
      {hint && <p className="text-xs text-muted">{hint}</p>}
    </Card>
  )
}

function BillsTab({ orgId, data, loading, view, onView, manageable }: {
  orgId: string; data?: BillsResponse; loading: boolean; view: View; onView: (v: View) => void; manageable: { id: string; name: string }[]
}) {
  const [open, setOpen] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const s = data?.meta.summary
  return (
    <>
      {s && (
        <div className="grid grid-cols-[repeat(auto-fit,minmax(12rem,1fr))] gap-3">
          <Stat label="Vencidas" value={s.overdue.label} hint={`${s.overdue.count} conta(s)`} tone={s.overdue.count > 0 ? 'danger' : undefined} />
          <Stat label="Vencem em 7 dias" value={s.next_7_days.label} hint={`${s.next_7_days.count} conta(s)`} />
          <Stat label="Em aberto" value={s.open.label} hint={`${s.open.count} conta(s)`} />
          <Stat label="Pago neste mês" value={s.paid_this_month} />
        </div>
      )}
      <div className="flex flex-wrap items-center gap-3">
        <Segmented label="Mostrar" value={view} options={VIEWS} onChange={onView} />
        {manageable.length > 0 && <Button className="ml-auto" icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Nova conta</Button>}
      </div>
      <Card>
        {loading ? <ListSkeleton /> : !data || data.data.length === 0 ? (
          <EmptyState icon={<Wallet className="size-6" aria-hidden />} title="Nenhuma conta aqui"
            description={view === 'open' ? 'Cadastre os gastos fixos (aluguel, luz, salários) e as contas do mês aparecem sozinhas.' : undefined} />
        ) : (
          <ul className="divide-y divide-line">
            {data.data.map((b) => (
              <li key={b.id}>
                <button type="button" onClick={() => setOpen(b.id)} className="grid w-full grid-cols-[1fr_auto] items-center gap-x-3 gap-y-0.5 p-3 text-left hover:bg-surface-2 sm:px-4">
                  <span className="min-w-0">
                    <span className={cx('flex items-center gap-1.5 truncate font-medium text-ink', b.status === 'cancelled' && 'text-muted line-through')}>
                      {b.recurring && <Repeat className="size-3.5 shrink-0 text-muted" aria-label="Gasto fixo" />}{b.description}
                    </span>
                    <span className="block truncate text-xs text-muted">
                      {b.category_label}{b.person ? ` · ${b.person}` : ''} · referente a {b.competence_label} · vence {b.due_label}
                      {data.meta.units.length > 1 ? ` · ${b.unit.name}` : ''}
                    </span>
                  </span>
                  <span className="flex items-center gap-2">
                    <Badge tone={b.overdue ? 'danger' : b.status === 'paid' ? 'success' : b.status === 'cancelled' ? 'neutral' : 'warn'}>{b.status_label}</Badge>
                    <span className="w-28 text-right font-semibold tabular-nums text-ink">{b.paid?.amount_label ?? b.amount_label}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </Card>
      {open && data && <BillSheet orgId={orgId} id={open} meta={data.meta} onClose={() => setOpen(null)} />}
      {creating && data && <BillForm orgId={orgId} meta={data.meta} units={manageable} onClose={() => setCreating(false)} />}
    </>
  )
}

function useRefresh(orgId: string) {
  const client = useQueryClient()
  return () => {
    for (const k of ['finance-bills', 'finance-bill', 'finance-recurring']) void client.invalidateQueries({ queryKey: [k, orgId] })
    void client.invalidateQueries({ queryKey: ['cash'] })
  }
}

function BillSheet({ orgId, id, meta, onClose }: { orgId: string; id: string; meta: BillsResponse['meta']; onClose: () => void }) {
  const org = useCurrentOrg()
  const q = useQuery({ queryKey: ['finance-bill', orgId, id], queryFn: () => api.get<{ data: BillDetail }>(`/organizations/${orgId}/finance/bills/${id}`) })
  const b = q.data?.data
  const [mode, setMode] = useState<null | 'pay' | 'edit' | 'cancel' | 'unpay'>(null)
  const can = (a: Bill['allowed_actions'][number]) => b?.allowed_actions.includes(a) ?? false
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={b?.description ?? 'Conta'} description={b ? `${b.category_label}${b.person ? ` · ${b.person}` : ''}` : undefined}
      footer={b && b.allowed_actions.length > 0 ? (
        <div className="flex flex-wrap justify-end gap-2">
          {can('cancel') && <Button variant="secondary" onClick={() => setMode('cancel')}>Cancelar conta</Button>}
          {can('edit') && <Button variant="secondary" onClick={() => setMode('edit')}>Editar</Button>}
          {can('unpay') && <Button variant="secondary" onClick={() => setMode('unpay')}>Desfazer baixa</Button>}
          {can('pay') && <Button onClick={() => setMode('pay')}>Pagar</Button>}
        </div>
      ) : undefined}>
      {q.error && <ErrorAlert error={q.error} />}
      {b && (
        <div className="flex flex-col gap-4 text-sm">
          <dl className="grid grid-cols-2 gap-3 rounded-xl bg-surface-2 p-3">
            <div><dt className="text-muted">Valor</dt><dd className="text-lg font-semibold tabular-nums text-ink">{b.amount_label}</dd></div>
            <div><dt className="text-muted">Situação</dt><dd><Badge tone={b.overdue ? 'danger' : b.status === 'paid' ? 'success' : b.status === 'cancelled' ? 'neutral' : 'warn'}>{b.status_label}</Badge></dd></div>
            <div><dt className="text-muted">Competência</dt><dd className="text-ink">{b.competence_label}</dd></div>
            <div><dt className="text-muted">Vencimento</dt><dd className="text-ink">{b.due_label}</dd></div>
            <div><dt className="text-muted">Unidade</dt><dd className="text-ink">{b.unit.name}</dd></div>
            <div><dt className="text-muted">Origem</dt><dd className="text-ink">{b.recurring ? 'Gasto fixo' : 'Lançada à mão'}</dd></div>
          </dl>
          {!b.in_dre && <p className="rounded-xl bg-warn-soft p-3 text-ink">Compra de estoque não entra no resultado do mês: o custo do que foi vendido já é descontado na venda.</p>}
          {b.note && <p className="text-ink"><span className="text-muted">Observação:</span> {b.note}</p>}
          {b.paid && (
            <div className="rounded-xl border border-line p-3">
              <p className="font-semibold text-ink">Paga em {b.paid.on_label} · {b.paid.method}</p>
              <p className="text-muted">Valor pago {b.paid.amount_label}{b.paid.deductions_label ? ` · descontos ${b.paid.deductions_label}` : ''}{b.paid.difference_label ? ` · diferença ${b.paid.difference_label}` : ''}</p>
              {b.paid.from_cash && <p className="text-muted">Saiu do caixa como sangria.</p>}
              {b.paid.note && <p className="text-muted">{b.paid.note}</p>}
              {[...b.deductions.adjustments, ...b.deductions.consumptions].length > 0 && (
                <ul className="mt-2 text-muted">{[...b.deductions.adjustments, ...b.deductions.consumptions].map((d) => <li key={d.id}>{d.date_label} · {d.label} · {d.amount_label}</li>)}</ul>
              )}
            </div>
          )}
          {b.cancel_reason && <p className="text-muted">Cancelada: {b.cancel_reason}</p>}
          {can_(org, 'documents.view') && <DocumentsPanel orgId={orgId} attachableType="bill" attachableId={b.id} compact />}
        </div>
      )}
      {b && mode === 'pay' && <PayForm orgId={orgId} bill={b} meta={meta} onClose={() => setMode(null)} />}
      {b && mode === 'edit' && <BillForm orgId={orgId} meta={meta} units={[b.unit]} bill={b} onClose={() => setMode(null)} />}
      {b && (mode === 'cancel' || mode === 'unpay') && <ReasonForm orgId={orgId} bill={b} action={mode} onClose={() => setMode(null)} />}
    </Sheet>
  )
}

function PayForm({ orgId, bill, meta, onClose }: { orgId: string; bill: BillDetail; meta: BillsResponse['meta']; onClose: () => void }) {
  const refresh = useRefresh(orgId)
  const candidates = [...bill.deductions.adjustments.map((d) => ({ ...d, kind: 'adjustment' as const })), ...bill.deductions.consumptions.map((d) => ({ ...d, kind: 'consumption' as const }))]
  const [selected, setSelected] = useState<string[]>(candidates.map((c) => c.id))
  const [paidOn, setPaidOn] = useState(meta.today)
  const [method, setMethod] = useState(meta.methods[1]?.key ?? 'pix')
  const [paid, setPaid] = useState<number | null>(null)
  const [note, setNote] = useState('')
  const pay = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/bills/${bill.id}/pay`, {
      paid_on: paidOn, method, paid_cents: paid, note: note || null,
      adjustment_ids: candidates.filter((c) => c.kind === 'adjustment' && selected.includes(c.id)).map((c) => c.id),
      consumption_ids: candidates.filter((c) => c.kind === 'consumption' && selected.includes(c.id)).map((c) => c.id),
    }),
    onSuccess: () => { refresh(); toast.success('Conta paga.'); onClose() },
  })
  const errs = fieldErrors(pay.error)
  const submit = (e: FormEvent) => { e.preventDefault(); pay.mutate() }
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={`Pagar ${bill.description}`} description={`Valor da conta: ${bill.amount_label}`} size="md"
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="pay-bill-form" loading={pay.isPending}>Confirmar pagamento</Button>
      </>}>
      <form id="pay-bill-form" className="flex flex-col gap-4" onSubmit={submit}>
        {bill.deductions.available && (
          <fieldset className="flex flex-col gap-2">
            <legend className="mb-1 text-sm font-medium text-ink">Descontar do salário</legend>
            {candidates.length === 0 ? <p className="text-sm text-muted">Nenhum vale ou consumo em aberto até o fim deste mês.</p> : candidates.map((c) => (
              <label key={c.id} className="flex items-center gap-3 rounded-xl border border-line p-2 text-sm">
                <input type="checkbox" className="size-4 accent-brand" checked={selected.includes(c.id)}
                  onChange={(e) => setSelected((s) => e.target.checked ? [...s, c.id] : s.filter((x) => x !== c.id))} />
                <span className="min-w-0 flex-1 truncate text-ink">{c.date_label} · {c.label}</span>
                <span className="tabular-nums text-ink">{c.amount_label}</span>
              </label>
            ))}
            <p className="text-xs text-muted">O que for descontado aqui não entra no acerto de comissão. O servidor calcula o líquido.</p>
          </fieldset>
        )}
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Data do pagamento" type="date" value={paidOn} max={meta.today} required onChange={(e) => setPaidOn(e.target.value)} error={errs.paid_on} />
          <SelectField label="Forma" value={method} onChange={(e) => setMethod(e.target.value)} error={errs.method}>
            {meta.methods.map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
          </SelectField>
        </div>
        {method === 'cash_drawer' && <p className="rounded-xl bg-warn-soft p-3 text-sm text-ink">Sai da gaveta como sangria no caixa aberto da unidade.</p>}
        <div className="grid gap-4 sm:grid-cols-2">
          <MoneyField label="Valor pago (opcional)" cents={paid} onChange={setPaid} error={errs.paid_cents}
            hint="Vazio: valor da conta menos os descontos. Informe se houve juros ou desconto." />
          <TextField label="Observação (opcional)" value={note} maxLength={200} onChange={(e) => setNote(e.target.value)} error={errs.note} />
        </div>
        {pay.error && Object.keys(errs).length === 0 && <ErrorAlert error={pay.error} />}
      </form>
    </Modal>
  )
}

function ReasonForm({ orgId, bill, action, onClose }: { orgId: string; bill: Bill; action: 'cancel' | 'unpay'; onClose: () => void }) {
  const refresh = useRefresh(orgId)
  const [reason, setReason] = useState('')
  const m = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/bills/${bill.id}/${action}`, { reason }),
    onSuccess: () => { refresh(); toast.success(action === 'cancel' ? 'Conta cancelada.' : 'Baixa desfeita.'); onClose() },
  })
  const errs = fieldErrors(m.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={action === 'cancel' ? 'Cancelar conta' : 'Desfazer baixa'}
      description={action === 'unpay' && bill.paid?.from_cash ? 'O dinheiro que saiu do caixa não volta sozinho: se ele voltar para a gaveta, registre um reforço no caixa.' : 'O motivo fica no histórico.'}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); m.mutate() }}>
        <TextField label="Motivo" value={reason} required minLength={3} maxLength={200} autoFocus onChange={(e) => setReason(e.target.value)} error={errs.reason} />
        {m.error && !errs.reason && <ErrorAlert error={m.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" variant="danger" loading={m.isPending}>{action === 'cancel' ? 'Cancelar conta' : 'Desfazer baixa'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function BillForm({ orgId, meta, units, bill, onClose }: { orgId: string; meta: BillsResponse['meta']; units: { id: string; name: string }[]; bill?: Bill; onClose: () => void }) {
  const refresh = useRefresh(orgId)
  const [form, setForm] = useState({
    unit_id: bill?.unit.id ?? units[0]?.id ?? '', category: bill?.category ?? 'other_expense', description: bill?.description ?? '',
    amount_cents: bill?.amount_cents ?? null as number | null, competence: bill?.competence ?? meta.today.slice(0, 7), due_on: bill?.due_on ?? meta.today, note: bill?.note ?? '',
  })
  const save = useMutation({
    mutationFn: () => bill
      ? api.patch(`/organizations/${orgId}/finance/bills/${bill.id}`, { ...form, unit_id: undefined, category: bill.salary ? undefined : form.category, note: form.note || null })
      : api.post(`/organizations/${orgId}/finance/bills`, { ...form, note: form.note || null }),
    onSuccess: () => { refresh(); toast.success(bill ? 'Conta alterada.' : 'Conta lançada.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const category = meta.categories.find((c) => c.key === form.category)
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={bill ? 'Editar conta' : 'Nova conta a pagar'} description="Para gastos que se repetem todo mês, use Gastos fixos.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {!bill && units.length > 1 && (
          <SelectField label="Unidade" value={form.unit_id} onChange={(e) => set('unit_id', e.target.value)}>{units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</SelectField>
        )}
        {!bill?.salary && (
          <SelectField label="Categoria" value={form.category} onChange={(e) => set('category', e.target.value)} error={errs.category} hint={category?.hint ?? undefined}>
            {meta.categories.map((c) => <option key={c.key} value={c.key}>{c.label}</option>)}
          </SelectField>
        )}
        <TextField label="Descrição" value={form.description} required maxLength={80} onChange={(e) => set('description', e.target.value)} error={errs.description} />
        <MoneyField label="Valor" cents={form.amount_cents} onChange={(v) => set('amount_cents', v)} error={errs.amount_cents} />
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Competência (mês)" type="month" value={form.competence} required onChange={(e) => set('competence', e.target.value)} error={errs.competence} />
          <TextField label="Vencimento" type="date" value={form.due_on} required onChange={(e) => set('due_on', e.target.value)} error={errs.due_on} />
        </div>
        <TextField label="Observação (opcional)" value={form.note} maxLength={200} onChange={(e) => set('note', e.target.value)} error={errs.note} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" loading={save.isPending}>Salvar</Button>
        </div>
      </form>
    </Modal>
  )
}

function RecurringTab({ orgId, unitId }: { orgId: string; unitId?: string }) {
  const [direction, setDirection] = useState<'out' | 'in'>('out') // 1.24: receita recorrente (ex.: aluguel de cadeira)
  const q = useQuery({
    queryKey: ['finance-recurring', orgId, unitId, direction], enabled: !!unitId,
    queryFn: () => api.get<RecurringResponse>(`/organizations/${orgId}/finance/recurring?unit_id=${unitId}&direction=${direction}`),
  })
  const [editing, setEditing] = useState<Recurring | 'new' | null>(null)
  const data = q.data
  return (
    <>
      <div className="flex flex-wrap items-center gap-3">
        <Segmented label="Tipo" value={direction} onChange={setDirection} options={[{ value: 'out', label: 'Despesas' }, { value: 'in', label: 'Receitas' }]} />
        <p className="text-sm text-muted">{direction === 'in' ? 'Cada receita fixa gera o a receber do mês sozinha.' : 'Cada gasto fixo gera a conta do mês sozinho.'} {data && <>Total mensal ativo: <strong className="text-ink">{data.meta.monthly_total_label}</strong></>}</p>
        {data?.meta.can_manage && <Button className="ml-auto" icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>{direction === 'in' ? 'Nova receita fixa' : 'Novo gasto fixo'}</Button>}
      </div>
      {q.error && <ErrorAlert error={q.error} />}
      <Card>
        {q.isPending ? <ListSkeleton /> : !data || data.data.length === 0 ? (
          <EmptyState icon={<CalendarClock className="size-6" aria-hidden />} title="Nenhum gasto fixo" description="Aluguel, luz, internet, contador, salários: cadastre uma vez e acompanhe todo mês." />
        ) : (
          <ul className="divide-y divide-line">
            {data.data.map((r) => (
              <li key={r.id}>
                <button type="button" disabled={!r.allowed_actions.includes('edit')} onClick={() => setEditing(r)}
                  className="grid w-full grid-cols-[1fr_auto] items-center gap-x-3 p-3 text-left enabled:hover:bg-surface-2 sm:px-4">
                  <span className="min-w-0">
                    <span className={cx('block truncate font-medium', r.active ? 'text-ink' : 'text-muted line-through')}>{r.description}</span>
                    <span className="block truncate text-xs text-muted">
                      {r.category_label}{r.person ? ` · ${r.person}` : ''} · todo dia {r.due_day} · desde {r.starts_label}{r.ends_label ? ` até ${r.ends_label}` : ''}
                    </span>
                  </span>
                  <span className="flex items-center gap-2">
                    {!r.active && <Badge>Desativado</Badge>}
                    <span className="w-28 text-right font-semibold tabular-nums text-ink">{r.amount_label}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </Card>
      {editing && data && unitId && <RecurringForm orgId={orgId} unitId={unitId} meta={data.meta} entry={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} />}
    </>
  )
}

function RecurringForm({ orgId, unitId, meta, entry, onClose }: { orgId: string; unitId: string; meta: RecurringResponse['meta']; entry?: Recurring; onClose: () => void }) {
  const refresh = useRefresh(orgId)
  const [form, setForm] = useState({
    category: entry?.category ?? 'rent', description: entry?.description ?? '', amount_cents: entry?.amount_cents ?? null as number | null,
    due_day: entry?.due_day ?? 10, starts_on: entry?.starts_on ?? meta.current_month, ends_on: entry?.ends_on ?? '', membership_id: '', active: entry?.active ?? true,
  })
  const save = useMutation({
    mutationFn: () => entry
      ? api.patch(`/organizations/${orgId}/finance/recurring/${entry.id}`, { description: form.description, amount_cents: form.amount_cents, due_day: form.due_day, ends_on: form.ends_on || null, active: form.active })
      : api.post(`/organizations/${orgId}/finance/recurring`, { ...form, unit_id: unitId, ends_on: form.ends_on || null, membership_id: form.membership_id || null, active: undefined }),
    onSuccess: () => { refresh(); toast.success(entry ? 'Gasto fixo alterado.' : 'Gasto fixo cadastrado.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const category = meta.categories.find((c) => c.key === form.category)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={entry ? 'Editar gasto fixo' : 'Novo gasto fixo'}
      description={entry ? 'Valor e dia novos valem para as próximas contas. As já geradas e em aberto podem ser ajustadas uma a uma.' : 'Gera a conta de cada mês, desde o primeiro mês escolhido.'} size="md"
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="recurring-form" loading={save.isPending}>Salvar</Button>
      </>}>
      <form id="recurring-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {!entry && (
          <SelectField label="Categoria" value={form.category} onChange={(e) => set('category', e.target.value)} error={errs.category} hint={category?.hint ?? undefined}>
            {meta.categories.map((c) => <option key={c.key} value={c.key}>{c.label}</option>)}
          </SelectField>
        )}
        {!entry && form.category === 'staff' && (
          <SelectField label="Pessoa (salário)" value={form.membership_id} onChange={(e) => set('membership_id', e.target.value)} error={errs.membership_id}
            hint="Ligar à pessoa permite descontar vales e consumo no pagamento.">
            <option value="">Nenhuma (encargo, 13º…)</option>
            {meta.members.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
          </SelectField>
        )}
        <TextField label="Descrição" value={form.description} required maxLength={80} onChange={(e) => set('description', e.target.value)} error={errs.description} />
        <div className="grid gap-4 sm:grid-cols-2">
          <MoneyField label="Valor por mês" cents={form.amount_cents} onChange={(v) => set('amount_cents', v)} error={errs.amount_cents} />
          <TextField label="Dia do vencimento" type="number" min={1} max={28} value={form.due_day} required onChange={(e) => set('due_day', Number(e.target.value))} error={errs.due_day} />
        </div>
        <div className="grid gap-4 sm:grid-cols-2">
          {!entry && <TextField label="Primeiro mês" type="month" value={form.starts_on} required onChange={(e) => set('starts_on', e.target.value)} error={errs.starts_on}
            hint={`Até ${meta.max_months_back} meses atrás.`} />}
          <TextField label="Último mês (opcional)" type="month" value={form.ends_on} onChange={(e) => set('ends_on', e.target.value)} error={errs.ends_on} />
        </div>
        {entry && <Switch label="Ativo" description={form.active ? 'Gera a conta de cada mês.' : 'Não gera mais contas. As já geradas continuam.'} checked={form.active} onChange={(v) => set('active', v)} />}
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
      </form>
    </Modal>
  )
}
