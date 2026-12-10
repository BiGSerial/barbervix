import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeftRight, BookOpen, Landmark, Plus, Undo2 } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { MoneyField } from '../forms'
import { Modal } from '../overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { fieldErrors } from '../../lib/errors'
import { cx } from '../../lib/cx'
import { Notice, ReasonModal, Stat } from './common'

type Option = { key: string; label: string }
type ManualNature = Option & { result: string; cash: string }
type Entry = {
  id: string; unit: { id: string; name: string }; nature: string; nature_label: string; chart_account: { id: string; code: string; name: string }
  financial_account: string | null; counterparty: string | null; description: string; occurred_label: string; competence_label: string | null
  settled_label: string | null; result_cents: number; result_label: string | null; cash_cents: number; cash_label: string | null
  origin_type: string; is_reversal: boolean; reversed: boolean; allowed_actions: 'reverse'[]
}
type LedgerResponse = {
  data: Entry[]
  meta: { from: string; to: string; basis: 'competence' | 'cash'; truncated: boolean; totals: { result_label: string; cash_label: string; count: number }; natures: Option[]; manual_natures: ManualNature[]; can_manage: boolean }
}
type ChartAccount = { id: string; parent_id: string | null; key: string | null; code: string; name: string; nature: string; nature_label: string; system: boolean; active: boolean }
type FinancialAccount = { id: string; unit_id: string | null; kind: string; kind_label: string; name: string; institution: string | null; account_hint: string | null; opening_balance_cents: number; active: boolean }
type CostCenter = { id: string; unit_id: string | null; code: string; name: string; active: boolean }
type Method = { id: string; unit_id: string; name: string; kind: string; financial_account_id: string | null }
type FinanceSetup = { chart_accounts: ChartAccount[]; cost_centers: CostCenter[]; financial_accounts: FinancialAccount[]; payment_methods: Method[]; kinds: Option[]; can_manage: boolean }
type Unit = { id: string; name: string; can_manage: boolean }

/** Só o valor inicial dos campos de data; o servidor valida a data no fuso da unidade. */
function localToday(): string {
  return new Date().toLocaleDateString('sv-SE')
}

function useFinanceSetup(orgId: string) {
  return useQuery({ queryKey: ['finance-setup', orgId], queryFn: () => api.get<{ data: FinanceSetup }>(`/organizations/${orgId}/finance/setup`).then((r) => r.data) })
}

function useRefreshLedger(orgId: string) {
  const qc = useQueryClient()
  return () => {
    void qc.invalidateQueries({ queryKey: ['finance-ledger', orgId] })
    void qc.invalidateQueries({ queryKey: ['finance-setup', orgId] })
  }
}

/** Extrato do registro financeiro (1.24b): competência ou caixa; totais e ações vêm do servidor. */
export function LedgerTab({ orgId, unitId, units }: { orgId: string; unitId: string; units: Unit[] }) {
  const [from, setFrom] = useState(() => localToday().slice(0, 8) + '01')
  const [to, setTo] = useState(localToday)
  const [basis, setBasis] = useState<'competence' | 'cash'>('competence')
  const [nature, setNature] = useState('')
  const [modal, setModal] = useState<'manual' | 'transfer' | null>(null)
  const [reversing, setReversing] = useState<Entry | null>(null)
  const refresh = useRefreshLedger(orgId)
  const params = new URLSearchParams({ from, to, basis, ...(unitId ? { unit_id: unitId } : {}), ...(nature ? { nature } : {}) })
  const q = useQuery({ queryKey: ['finance-ledger', orgId, params.toString()], queryFn: () => api.get<LedgerResponse>(`/organizations/${orgId}/finance/ledger?${params}`) })
  const meta = q.data?.meta
  const manageable = units.filter((u) => u.can_manage)

  return (
    <div className="flex flex-col gap-4">
      <Notice tone="info">Registro dos fatos financeiros da barbearia. Receita e despesa contam na competência; entradas e saídas, no dia em que o dinheiro mudou de lugar. Aporte, empréstimo e transferência não são receita. Nada aqui movimenta dinheiro.</Notice>
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-40"><TextField label="De" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div className="w-40"><TextField label="Até" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div className="w-44">
          <SelectField label="Visão" value={basis} onChange={(e) => setBasis(e.target.value as 'competence' | 'cash')}>
            <option value="competence">Competência</option><option value="cash">Caixa (liquidação)</option>
          </SelectField>
        </div>
        <div className="w-56">
          <SelectField label="Natureza" value={nature} onChange={(e) => setNature(e.target.value)}>
            <option value="">Todas</option>
            {meta?.natures.map((n) => <option key={n.key} value={n.key}>{n.label}</option>)}
          </SelectField>
        </div>
        {meta?.can_manage && manageable.length > 0 && (
          <div className="ml-auto flex gap-2">
            <Button variant="secondary" icon={<ArrowLeftRight className="size-4" aria-hidden />} onClick={() => setModal('transfer')}>Transferência</Button>
            <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setModal('manual')}>Lançamento</Button>
          </div>
        )}
      </div>
      {meta && (
        <div className="grid gap-3 grid-cols-[repeat(auto-fit,minmax(12rem,1fr))]">
          <Stat label="Efeito no resultado" value={meta.totals.result_label} hint="Receitas menos custos e despesas" />
          <Stat label="Efeito no caixa" value={meta.totals.cash_label} hint="Entradas menos saídas" />
          <Stat label="Lançamentos" value={String(meta.totals.count)} hint={meta.truncated ? 'Mostrando os 500 mais recentes' : undefined} />
        </div>
      )}
      {q.error && <ErrorAlert error={q.error} />}
      {q.isPending ? <ListSkeleton /> : q.data && q.data.data.length === 0 ? (
        <EmptyState icon={<BookOpen className="size-6" aria-hidden />} title="Nenhum lançamento no período" description="Comandas pagas, contas, vales e acertos aparecem aqui sozinhos." />
      ) : (
        <Card className="divide-y divide-line p-0">
          {q.data?.data.map((e) => (
            <div key={e.id} className={cx('flex flex-wrap items-center gap-3 px-4 py-3', (e.is_reversal || e.reversed) && 'opacity-70')}>
              <div className="min-w-0 flex-1">
                <p className="truncate font-medium text-ink">{e.description}</p>
                <p className="text-sm text-muted">
                  {e.occurred_label} · {e.chart_account.code} {e.chart_account.name}
                  {e.financial_account && ` · ${e.financial_account}`}{e.counterparty && ` · ${e.counterparty}`}{units.length > 1 && ` · ${e.unit.name}`}
                </p>
              </div>
              {e.is_reversal && <Badge tone="warn">Estorno</Badge>}
              {e.reversed && <Badge>Estornado</Badge>}
              <div className="w-32 text-right text-sm">
                {e.result_label && <p className={cx('font-semibold tabular-nums', e.result_cents < 0 ? 'text-danger' : 'text-ink')}>{e.result_label}</p>}
                {e.result_label && <p className="text-xs text-muted">resultado</p>}
              </div>
              <div className="w-32 text-right text-sm">
                {e.cash_label && <p className={cx('font-semibold tabular-nums', e.cash_cents < 0 ? 'text-danger' : 'text-ink')}>{e.cash_label}</p>}
                {e.cash_label && <p className="text-xs text-muted">caixa{e.settled_label ? ` · ${e.settled_label}` : ''}</p>}
              </div>
              {e.allowed_actions.includes('reverse') && (
                <Button size="sm" variant="ghost" icon={<Undo2 className="size-4" aria-hidden />} onClick={() => setReversing(e)}>Estornar</Button>
              )}
            </div>
          ))}
        </Card>
      )}
      {modal === 'manual' && meta && <ManualEntryModal orgId={orgId} units={manageable} natures={meta.manual_natures} onClose={() => setModal(null)} />}
      {modal === 'transfer' && <TransferModal orgId={orgId} units={manageable} onClose={() => setModal(null)} />}
      {reversing && (
        <ReasonModal title="Estornar lançamento" description={`${reversing.description}. O estorno fica registrado ao lado do original.`} confirmLabel="Estornar"
          onConfirm={(reason) => api.post(`/organizations/${orgId}/finance/ledger/${reversing.id}/reverse`, { reason }).then(() => { refresh(); toast.success('Lançamento estornado.') })}
          onClose={() => setReversing(null)} />
      )}
    </div>
  )
}

function ManualEntryModal({ orgId, units, natures, onClose }: { orgId: string; units: Unit[]; natures: ManualNature[]; onClose: () => void }) {
  const setup = useFinanceSetup(orgId)
  const refresh = useRefreshLedger(orgId)
  const [form, setForm] = useState(() => ({
    unit_id: units[0]?.id ?? '', nature: natures[0]?.key ?? '', amount_cents: null as number | null, occurred_on: localToday(), settled_on: '',
    direction: 'in', effect: 'cash', description: '', financial_account_id: '', cost_center_id: '',
  }))
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const nature = natures.find((n) => n.key === form.nature)
  const accrual = nature && nature.result !== '0' && nature.cash === '0'
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/ledger`, {
      ...form, settled_on: form.settled_on || null, financial_account_id: form.financial_account_id || null, cost_center_id: form.cost_center_id || null,
    }),
    onSuccess: () => { refresh(); toast.success('Lançamento registrado.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const accounts = (setup.data?.financial_accounts ?? []).filter((a) => a.active && (a.unit_id === null || a.unit_id === form.unit_id))
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Novo lançamento" description="Aporte, empréstimo, pró-labore, distribuição de lucros, outras receitas e despesas, ajustes." size="md"
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="ledger-entry-form" loading={save.isPending}>Registrar</Button>
      </>}>
      <form id="ledger-entry-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <div className={cx('grid gap-4', units.length > 1 && 'sm:grid-cols-2')}>
          {units.length > 1 && (
            <SelectField label="Unidade" value={form.unit_id} onChange={(e) => set('unit_id', e.target.value)}>{units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</SelectField>
          )}
          <SelectField label="Natureza" value={form.nature} onChange={(e) => set('nature', e.target.value)} error={errs.nature}>
            {natures.map((n) => <option key={n.key} value={n.key}>{n.label}</option>)}
          </SelectField>
        </div>
        {(form.nature === 'adjustment') && (
          <div className="grid gap-4 sm:grid-cols-2">
            <SelectField label="Sentido" value={form.direction} onChange={(e) => set('direction', e.target.value)}><option value="in">Entrada / a favor</option><option value="out">Saída / contra</option></SelectField>
            <SelectField label="Ajusta" value={form.effect} onChange={(e) => set('effect', e.target.value)}><option value="cash">Saldo de caixa</option><option value="result">Resultado</option></SelectField>
          </div>
        )}
        <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
          <TextField label="Descrição" value={form.description} required maxLength={120} onChange={(e) => set('description', e.target.value)} error={errs.description} />
          <MoneyField label="Valor" cents={form.amount_cents} onChange={(v) => set('amount_cents', v)} error={errs.amount_cents} />
        </div>
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label={accrual ? 'Data (competência)' : 'Data'} type="date" value={form.occurred_on} required onChange={(e) => set('occurred_on', e.target.value)} error={errs.occurred_on} />
          {accrual && <TextField label="Recebido/pago em (opcional)" type="date" value={form.settled_on} onChange={(e) => set('settled_on', e.target.value)} error={errs.settled_on} />}
        </div>
        <div className={cx('grid gap-4', (setup.data?.cost_centers.length ?? 0) > 0 && 'sm:grid-cols-2')}>
          <SelectField label="Conta financeira (opcional)" value={form.financial_account_id} onChange={(e) => set('financial_account_id', e.target.value)} error={errs.financial_account_id}>
            <option value="">Não informada</option>
            {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </SelectField>
          {(setup.data?.cost_centers.length ?? 0) > 0 && (
            <SelectField label="Centro de custo (opcional)" value={form.cost_center_id} onChange={(e) => set('cost_center_id', e.target.value)}>
              <option value="">Nenhum</option>
              {setup.data?.cost_centers.filter((c) => c.active).map((c) => <option key={c.id} value={c.id}>{c.code} · {c.name}</option>)}
            </SelectField>
          )}
        </div>
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
      </form>
    </Modal>
  )
}

function TransferModal({ orgId, units, onClose }: { orgId: string; units: Unit[]; onClose: () => void }) {
  const setup = useFinanceSetup(orgId)
  const refresh = useRefreshLedger(orgId)
  const [form, setForm] = useState(() => ({ unit_id: units[0]?.id ?? '', from_account_id: '', to_account_id: '', amount_cents: null as number | null, occurred_on: localToday(), description: '' }))
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/finance/ledger/transfer`, form),
    onSuccess: () => { refresh(); toast.success('Transferência registrada.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const accounts = (setup.data?.financial_accounts ?? []).filter((a) => a.active && (a.unit_id === null || a.unit_id === form.unit_id))
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Transferência entre contas" description="Registra que o dinheiro mudou de conta (ex.: depósito do caixa no banco). Não é receita nem despesa.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {units.length > 1 && (
          <SelectField label="Unidade" value={form.unit_id} onChange={(e) => set('unit_id', e.target.value)}>{units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</SelectField>
        )}
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="De" value={form.from_account_id} required onChange={(e) => set('from_account_id', e.target.value)} error={errs.from_account_id}>
            <option value="">Escolha</option>{accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </SelectField>
          <SelectField label="Para" value={form.to_account_id} required onChange={(e) => set('to_account_id', e.target.value)} error={errs.to_account_id}>
            <option value="">Escolha</option>{accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </SelectField>
        </div>
        <MoneyField label="Valor" cents={form.amount_cents} onChange={(v) => set('amount_cents', v)} error={errs.amount_cents} />
        <TextField label="Data" type="date" value={form.occurred_on} required onChange={(e) => set('occurred_on', e.target.value)} error={errs.occurred_on} />
        <TextField label="Descrição" value={form.description} required maxLength={100} onChange={(e) => set('description', e.target.value)} error={errs.description} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" loading={save.isPending}>Registrar</Button>
        </div>
      </form>
    </Modal>
  )
}

/** Cadastros do financeiro: contas financeiras, forma → conta, plano gerencial e centros de custo. */
export function FinanceSetupTab({ orgId }: { orgId: string }) {
  const q = useFinanceSetup(orgId)
  const refresh = useRefreshLedger(orgId)
  const [editing, setEditing] = useState<FinancialAccount | 'new' | null>(null)
  const [sub, setSub] = useState<ChartAccount | null>(null)
  const [center, setCenter] = useState(false)
  const map = useMutation({
    mutationFn: ({ id, account }: { id: string; account: string }) => api.put(`/organizations/${orgId}/finance/payment-methods/${id}/account`, { financial_account_id: account || null }),
    onSuccess: () => { refresh(); toast.success('Forma de pagamento atualizada.') },
    onError: (e) => toast.error(e instanceof Error ? e.message : 'Não foi possível salvar.'),
  })
  if (q.isPending) return <ListSkeleton />
  if (q.error) return <ErrorAlert error={q.error} />
  const d = q.data!
  const roots = d.chart_accounts.filter((a) => a.parent_id === null)
  return (
    <div className="flex flex-col gap-6">
      <section className="flex flex-col gap-3">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-semibold text-ink">Contas financeiras</h2>
          {d.can_manage && <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Nova conta</Button>}
        </div>
        <p className="text-sm text-muted">Representam contas da própria barbearia (banco, maquininha, provedor). Guarde só o final do número da conta.</p>
        <Card className="divide-y divide-line p-0">
          {d.financial_accounts.map((a) => (
            <div key={a.id} className="flex items-center gap-3 px-4 py-3">
              <Landmark className="size-4 text-muted" aria-hidden />
              <div className="min-w-0 flex-1">
                <p className="font-medium text-ink">{a.name}</p>
                <p className="text-sm text-muted">{a.kind_label}{a.institution && ` · ${a.institution}`}{a.account_hint && ` · final ${a.account_hint}`}</p>
              </div>
              {!a.active && <Badge>Inativa</Badge>}
              {d.can_manage && a.kind !== 'cash_drawer' && <Button size="sm" variant="ghost" onClick={() => setEditing(a)}>Editar</Button>}
            </div>
          ))}
        </Card>
      </section>

      <section className="flex flex-col gap-3">
        <h2 className="text-lg font-semibold text-ink">Onde cai cada forma de pagamento</h2>
        <Card className="divide-y divide-line p-0">
          {d.payment_methods.map((m) => (
            <div key={m.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
              <p className="min-w-0 flex-1 font-medium text-ink">{m.name}</p>
              {m.kind === 'cash' ? <span className="text-sm text-muted">Gaveta do caixa</span> : (
                <div className="w-64">
                  <SelectField label={`Conta de ${m.name}`} value={m.financial_account_id ?? ''} disabled={!d.can_manage || map.isPending}
                    onChange={(e) => map.mutate({ id: m.id, account: e.target.value })}>
                    <option value="">Não informada</option>
                    {d.financial_accounts.filter((a) => a.active && a.kind !== 'cash_drawer').map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                  </SelectField>
                </div>
              )}
            </div>
          ))}
        </Card>
      </section>

      <section className="flex flex-col gap-3">
        <h2 className="text-lg font-semibold text-ink">Plano de contas gerencial</h2>
        <p className="text-sm text-muted">Contas do sistema alimentam o DRE e não podem ser removidas. Crie subcontas para detalhar. Não substitui o plano contábil oficial do contador.</p>
        <Card className="divide-y divide-line p-0">
          {roots.map((r) => (
            <div key={r.id} className="px-4 py-2">
              <div className="flex items-center gap-3">
                <span className="w-12 text-sm tabular-nums text-muted">{r.code}</span>
                <span className="flex-1 text-ink">{r.name}</span>
                <span className="text-xs text-muted">{r.nature_label}</span>
                {d.can_manage && <Button size="sm" variant="ghost" onClick={() => setSub(r)} aria-label={`Nova subconta de ${r.name}`}>Subconta</Button>}
              </div>
              {d.chart_accounts.filter((c) => c.parent_id === r.id).map((c) => (
                <div key={c.id} className="flex items-center gap-3 pl-6 text-sm">
                  <span className="w-14 tabular-nums text-muted">{c.code}</span><span className="flex-1 text-ink">{c.name}</span>
                </div>
              ))}
            </div>
          ))}
        </Card>
      </section>

      <section className="flex flex-col gap-3">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-semibold text-ink">Centros de custo</h2>
          {d.can_manage && <Button size="sm" variant="secondary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCenter(true)}>Novo centro</Button>}
        </div>
        {d.cost_centers.length === 0 ? <p className="text-sm text-muted">Opcional. Use para separar gastos (ex.: loja, bar, curso).</p> : (
          <Card className="divide-y divide-line p-0">
            {d.cost_centers.map((c) => <div key={c.id} className="flex gap-3 px-4 py-2"><span className="w-16 text-muted">{c.code}</span><span className="text-ink">{c.name}</span></div>)}
          </Card>
        )}
      </section>

      {editing && <FinancialAccountModal orgId={orgId} account={editing === 'new' ? null : editing} kinds={d.kinds} onClose={() => setEditing(null)} />}
      {sub && <SimpleNameModal title={`Subconta de ${sub.code} ${sub.name}`} onClose={() => setSub(null)}
        save={(name) => api.post(`/organizations/${orgId}/finance/chart-accounts`, { parent_id: sub.id, name }).then(refresh)} />}
      {center && <SimpleNameModal title="Novo centro de custo" withCode onClose={() => setCenter(false)}
        save={(name, code) => api.post(`/organizations/${orgId}/finance/cost-centers`, { name, code }).then(refresh)} />}
    </div>
  )
}

function FinancialAccountModal({ orgId, account, kinds, onClose }: { orgId: string; account: FinancialAccount | null; kinds: Option[]; onClose: () => void }) {
  const refresh = useRefreshLedger(orgId)
  const [form, setForm] = useState({ kind: account?.kind ?? 'bank', name: account?.name ?? '', institution: account?.institution ?? '', account_hint: account?.account_hint ?? '', active: account?.active ?? true })
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({
    mutationFn: () => {
      const body = { ...form, institution: form.institution || null, account_hint: form.account_hint || null }
      return account ? api.patch(`/organizations/${orgId}/finance/financial-accounts/${account.id}`, body) : api.post(`/organizations/${orgId}/finance/financial-accounts`, body)
    },
    onSuccess: () => { refresh(); toast.success('Conta salva.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={account ? 'Editar conta financeira' : 'Nova conta financeira'}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <SelectField label="Tipo" value={form.kind} onChange={(e) => set('kind', e.target.value)} error={errs.kind}>{kinds.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}</SelectField>
        <TextField label="Nome" value={form.name} required maxLength={60} onChange={(e) => set('name', e.target.value)} error={errs.name} />
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Instituição (opcional)" value={form.institution} maxLength={60} onChange={(e) => set('institution', e.target.value)} error={errs.institution} />
          <TextField label="Final da conta (opcional)" value={form.account_hint} maxLength={6} inputMode="numeric" hint="Só os últimos dígitos." onChange={(e) => set('account_hint', e.target.value)} error={errs.account_hint} />
        </div>
        {account && (
          <SelectField label="Situação" value={form.active ? '1' : '0'} onChange={(e) => set('active', e.target.value === '1')}><option value="1">Ativa</option><option value="0">Inativa</option></SelectField>
        )}
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" loading={save.isPending}>Salvar</Button>
        </div>
      </form>
    </Modal>
  )
}

function SimpleNameModal({ title, withCode, save, onClose }: { title: string; withCode?: boolean; save: (name: string, code: string) => Promise<unknown>; onClose: () => void }) {
  const [name, setName] = useState('')
  const [code, setCode] = useState('')
  const m = useMutation({ mutationFn: () => save(name, code), onSuccess: () => { toast.success('Salvo.'); onClose() } })
  const errs = fieldErrors(m.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); m.mutate() }}>
        {withCode && <TextField label="Código" value={code} required maxLength={12} onChange={(e) => setCode(e.target.value)} error={errs.code} />}
        <TextField label="Nome" value={name} required maxLength={80} onChange={(e) => setName(e.target.value)} error={errs.name} />
        {m.error && Object.keys(errs).length === 0 && <ErrorAlert error={m.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" loading={m.isPending}>Salvar</Button>
        </div>
      </form>
    </Modal>
  )
}
