import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { KeyRound, Receipt } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { ColumnChart } from '../../components/charts'
import { MoneyField } from '../../components/forms'
import { Modal } from '../../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, SelectField, TextField } from '../../components/ui'
import { errorMessage, fieldErrors } from '../../lib/errors'
import { brl } from '../../lib/money'
import { count, date, type Account, type Limit, type Plan } from './types'

/** Plano, situação de pagamento e cobranças (A, F, S). Pagamento registrado à mão; nada é cobrado daqui. */
export function BillingTab({ account }: { account: Account }) {
  const client = useQueryClient()
  const [editing, setEditing] = useState(false)
  const [acting, setActing] = useState<{ id: string; kind: 'pay' | 'void' | 'reopen'; label: string } | null>(null)
  const refresh = () => void client.invalidateQueries({ queryKey: ['platform'] })
  const generate = useMutation({
    mutationFn: () => api.post(`/platform/organizations/${account.organization_id}/invoices`),
    onSuccess: () => { toast.success('Cobrança do mês pronta.'); refresh() }, onError: (e) => toast.error(errorMessage(e)),
  })
  const sub = account.subscription
  if (!account.billable) return <p className="rounded-xl bg-surface-2 p-4 text-sm text-muted">Barbearia de demonstração: não tem plano nem cobrança.</p>

  return (
    <div className="flex flex-col gap-5">
      <Card className="flex flex-col gap-3 p-5">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone={account.billing.tone}>{account.billing.label}</Badge>
          {account.billing.overdue_cents > 0 && <span className="text-sm text-ink">{brl(account.billing.overdue_cents)} vencido desde {date(account.billing.oldest_due)}</span>}
        </div>
        {account.billing.read_only_on && account.billing.state !== 'read_only' && (
          <p className="text-sm text-muted">Se não for paga, a barbearia fica só para consulta em {date(account.billing.read_only_on)}.</p>
        )}
        <p className="text-xs text-muted">{account.billing.rules}</p>
      </Card>

      <section className="flex flex-col gap-3">
        <div className="flex items-center justify-between gap-2">
          <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Plano</h3>
          {account.allowed_actions.includes('save_subscription') && <Button size="sm" variant="secondary" onClick={() => setEditing(true)}>{sub ? 'Alterar plano' : 'Escolher plano'}</Button>}
        </div>
        {sub ? (
          <Card className="grid gap-x-6 gap-y-2 p-5 text-sm sm:grid-cols-2">
            <p><span className="text-muted">Plano:</span> <strong className="text-ink">{sub.plan.name}</strong></p>
            <p><span className="text-muted">Mensalidade:</span> <strong className="text-ink">{brl(sub.monthly_cents)}</strong>{sub.price_cents !== null && <span className="text-muted"> (preço próprio; plano {brl(sub.plan.monthly_price_cents)})</span>}</p>
            <p><span className="text-muted">Vence todo dia</span> <strong className="text-ink">{sub.billing_day}</strong></p>
            <p><span className="text-muted">Cobrança desde</span> <strong className="text-ink">{sub.starts_on.split('-').reverse().join('/')}</strong></p>
            {sub.grace_until && <p className="sm:col-span-2"><span className="text-muted">Prazo extra até</span> <strong className="text-ink">{date(sub.grace_until)}</strong></p>}
            {sub.notes && <p className="sm:col-span-2 text-muted">{sub.notes}</p>}
          </Card>
        ) : <p className="rounded-xl bg-surface-2 p-4 text-sm text-muted">Sem plano: nada é cobrado e nada é limitado além do que está no cadastro.</p>}
      </section>

      <section className="flex flex-col gap-3">
        <div className="flex items-center justify-between gap-2">
          <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Cobranças</h3>
          {account.allowed_actions.includes('generate_invoice') && <Button size="sm" variant="secondary" loading={generate.isPending} onClick={() => generate.mutate()}>Gerar cobrança do mês</Button>}
        </div>
        {account.invoices.length === 0 ? (
          <EmptyState icon={<Receipt className="size-6" />} title="Nenhuma cobrança" description={sub ? 'A cobrança do mês é gerada sozinha todo dia às 5h, ou pelo botão acima.' : 'Escolha um plano primeiro.'} />
        ) : (
          <ul className="flex flex-col gap-2">
            {account.invoices.map((i) => (
              <li key={i.id}>
                <Card className="flex flex-wrap items-center gap-x-4 gap-y-2 p-4">
                  <span className="min-w-0 flex-1">
                    <span className="block font-semibold text-ink">{i.period_label} · {brl(i.amount_cents)}</span>
                    <span className="block text-sm text-muted">
                      {i.status === 'paid' ? `Paga em ${date(i.paid_on)} · ${i.method_label}${i.reference ? ` · ${i.reference}` : ''}`
                        : i.status === 'void' ? `Cancelada: ${i.void_reason}` : `Vence em ${date(i.due_on)} · ${i.plan_name}`}
                    </span>
                  </span>
                  <Badge tone={i.status_tone}>{i.status_label}</Badge>
                  {i.allowed_actions.includes('pay') && <Button size="sm" onClick={() => setActing({ id: i.id, kind: 'pay', label: `${i.period_label} · ${brl(i.amount_cents)}` })}>Registrar pagamento</Button>}
                  {i.allowed_actions.includes('void') && <Button size="sm" variant="ghost" onClick={() => setActing({ id: i.id, kind: 'void', label: i.period_label })}>Cancelar</Button>}
                  {i.allowed_actions.includes('reopen') && <Button size="sm" variant="ghost" onClick={() => setActing({ id: i.id, kind: 'reopen', label: i.period_label })}>Desfazer pagamento</Button>}
                </Card>
              </li>
            ))}
          </ul>
        )}
      </section>
      {editing && <SubscriptionDialog account={account} onClose={() => setEditing(false)} />}
      {acting && <InvoiceDialog account={account} acting={acting} onClose={() => setActing(null)} />}
    </div>
  )
}

function SubscriptionDialog({ account, onClose }: { account: Account; onClose: () => void }) {
  const client = useQueryClient()
  const plans = useQuery({ queryKey: ['platform', 'plans'], queryFn: () => api.get<{ data: Plan[] }>('/platform/plans') })
  const sub = account.subscription
  const [thisMonth] = useState(() => new Date().toLocaleDateString('sv-SE').slice(0, 7))
  const [form, setForm] = useState({
    plan_id: sub?.plan.id ?? '', price_cents: sub?.price_cents ?? null as number | null, billing_day: String(sub?.billing_day ?? 10),
    starts_on: sub?.starts_on ?? thisMonth, grace_until: sub?.grace_until ?? '', notes: sub?.notes ?? '',
  })
  const save = useMutation({
    mutationFn: () => api.put(`/platform/organizations/${account.organization_id}/subscription`, {
      ...form, billing_day: Number(form.billing_day), grace_until: form.grace_until || null, notes: form.notes || null }),
    onSuccess: () => { toast.success('Plano salvo. Os limites já valem para a barbearia.'); void client.invalidateQueries({ queryKey: ['platform'] }); onClose() },
  })
  const errs = fieldErrors(save.error)
  const options = (plans.data?.data ?? []).filter((p) => p.active || p.id === sub?.plan.id)

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="md" title={sub ? 'Alterar plano' : 'Escolher plano'}
      description="Limites mudam na hora; o valor novo vale a partir da próxima cobrança."
      footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="sub-form" loading={save.isPending}>Salvar</Button></div>}>
      <form id="sub-form" className="grid gap-4 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <SelectField label="Plano" value={form.plan_id} required error={errs.plan_id} onChange={(e) => setForm((f) => ({ ...f, plan_id: e.target.value }))}>
          <option value="" disabled>{plans.isLoading ? 'Carregando…' : options.length === 0 ? 'Crie um plano na aba Planos' : 'Escolha'}</option>
          {options.map((p) => <option key={p.id} value={p.id}>{p.name} · {brl(p.monthly_price_cents)}</option>)}
        </SelectField>
        <MoneyField label="Preço próprio (opcional)" cents={form.price_cents} error={errs.price_cents} hint="Vazio = preço do plano."
          onChange={(c) => setForm((f) => ({ ...f, price_cents: c }))} />
        <TextField label="Dia do vencimento" type="number" min={1} max={28} required value={form.billing_day} error={errs.billing_day}
          onChange={(e) => setForm((f) => ({ ...f, billing_day: e.target.value }))} />
        <TextField label="Cobrar a partir de" type="month" required value={form.starts_on} error={errs.starts_on}
          onChange={(e) => setForm((f) => ({ ...f, starts_on: e.target.value }))} />
        <TextField label="Prazo extra até (opcional)" type="date" value={form.grace_until} error={errs.grace_until}
          hint="Enquanto valer, a barbearia não recebe aviso nem fica só para consulta." onChange={(e) => setForm((f) => ({ ...f, grace_until: e.target.value }))} />
        <TextField label="Observação interna" value={form.notes} maxLength={500} error={errs.notes} hint="Não coloque dados pessoais."
          onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} className="sm:col-span-2" />}
      </form>
    </Modal>
  )
}

function InvoiceDialog({ account, acting, onClose }: { account: Account; acting: { id: string; kind: 'pay' | 'void' | 'reopen'; label: string }; onClose: () => void }) {
  const client = useQueryClient()
  const [today] = useState(() => new Date().toLocaleDateString('sv-SE'))
  const [form, setForm] = useState({ paid_on: today, method: 'pix', reference: '', reason: '' })
  const save = useMutation({
    mutationFn: () => api.post(`/platform/invoices/${acting.id}/${acting.kind}`,
      acting.kind === 'pay' ? { paid_on: form.paid_on, method: form.method, reference: form.reference || null } : { reason: form.reason }),
    onSuccess: () => {
      toast.success({ pay: 'Pagamento registrado.', void: 'Cobrança cancelada.', reopen: 'Pagamento desfeito: a cobrança voltou a ficar em aberto.' }[acting.kind])
      void client.invalidateQueries({ queryKey: ['platform'] }); onClose()
    },
  })
  const errs = fieldErrors(save.error)
  const title = { pay: 'Registrar pagamento', void: 'Cancelar cobrança', reopen: 'Desfazer pagamento' }[acting.kind]

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title} description={acting.label}
      footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="inv-form" variant={acting.kind === 'pay' ? 'primary' : 'danger'} loading={save.isPending}>{title}</Button></div>}>
      <form id="inv-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {acting.kind === 'pay' ? (
          <>
            <p className="text-sm text-muted">Só registra o que já foi recebido. Nenhum pagamento é feito por aqui.</p>
            <TextField label="Pago em" type="date" max={today} required value={form.paid_on} error={errs.paid_on} onChange={(e) => setForm((f) => ({ ...f, paid_on: e.target.value }))} />
            <SelectField label="Forma" value={form.method} error={errs.method} onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}>
              {account.methods.map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
            </SelectField>
            <TextField label="Referência (opcional)" value={form.reference} maxLength={120} error={errs.reference} hint="Ex.: id do Pix ou número do boleto."
              onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))} />
          </>
        ) : (
          <TextField label="Motivo" value={form.reason} required minLength={3} maxLength={200} autoFocus error={errs.reason}
            hint={acting.kind === 'reopen' ? 'Ex.: registrado na cobrança errada.' : 'Ex.: cortesia combinada.'} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
        )}
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
      </form>
    </Modal>
  )
}

function LimitRow({ label, limit }: { label: string; limit: Limit }) {
  const pct = limit.used !== null && limit.max ? Math.min(100, (limit.used / limit.max) * 100) : null
  return (
    <li className="flex flex-col gap-1.5">
      <div className="flex items-baseline justify-between gap-3 text-sm">
        <span className="font-medium text-ink">{label}</span>
        <span className="tabular-nums text-ink">
          {limit.used === null ? 'ainda não medido' : `${count(limit.used)}${limit.max !== null ? ` de ${count(limit.max)}` : ''} ${limit.unit}`}
          {limit.over && <Badge tone="danger">acima do plano</Badge>}
        </span>
      </div>
      {pct !== null && (
        <div className="h-2 overflow-hidden rounded-full bg-surface-2" aria-hidden>
          <div className={`h-full rounded-full ${limit.over ? 'bg-danger' : 'bg-brand'}`} style={{ width: `${Math.max(2, pct)}%` }} />
        </div>
      )}
    </li>
  )
}

/** Consumo (U): só contagens; números aproximados. */
export function UsageTab({ account }: { account: Account }) {
  const u = account.usage
  const series = (key: 'api_requests' | 'site_views' | 'active_users' | 'emails_sent', noun: string) =>
    u.days.map((d) => ({ key: d.day, label: d.label, value: d[key], valueLabel: `${count(d[key])} ${noun}` }))
  const tiles = [
    { label: 'Chamadas ao sistema no mês', value: count(u.month.api_requests) },
    { label: 'Visitas à página no mês', value: count(u.month.site_views) },
    { label: 'E-mails no mês', value: count(u.month.emails_sent) },
    { label: 'Banco de dados', value: u.database_mb === null ? 'sem medida' : `${u.database_mb.toLocaleString('pt-BR')} MB` },
  ]
  return (
    <div className="flex flex-col gap-6">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {tiles.map((t) => (
          <Card key={t.label} className="p-4"><p className="text-xs text-muted">{t.label}</p><p className="mt-1 text-xl font-semibold tabular-nums text-ink">{t.value}</p></Card>
        ))}
      </div>
      <section className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Limites do plano</h3>
        <ul className="flex flex-col gap-4">
          <LimitRow label="Unidades" limit={u.limits.units} />
          <LimitRow label="Profissionais ativos" limit={u.limits.professionals} />
          <LimitRow label="Arquivos" limit={u.limits.storage} />
          <LimitRow label="E-mails" limit={u.limits.emails} />
        </ul>
        <p className="text-xs text-muted">{u.measured_on ? `Unidades, profissionais e arquivos medidos em ${date(u.measured_on)}.` : 'O retrato de unidades, profissionais e arquivos sai uma vez por dia.'} Arquivos e e-mails acima do plano não são bloqueados.</p>
      </section>
      {u.product && (
        <section className="grid grid-cols-2 gap-3">
          <Card className="p-4"><p className="text-xs text-muted">Agendamentos no mês</p><p className="mt-1 text-xl font-semibold tabular-nums text-ink">{count(u.product.appointments_month)}</p></Card>
          <Card className="p-4"><p className="text-xs text-muted">Comandas fechadas no mês</p><p className="mt-1 text-xl font-semibold tabular-nums text-ink">{count(u.product.tabs_closed_month)}</p></Card>
        </section>
      )}
      <section className="grid gap-6 lg:grid-cols-2">
        <div><h3 className="mb-2 text-sm font-semibold text-ink">Chamadas ao sistema por dia</h3><ColumnChart title="Chamadas ao sistema por dia" data={series('api_requests', 'chamadas')} /></div>
        <div><h3 className="mb-2 text-sm font-semibold text-ink">Pessoas da equipe ativas por dia</h3><ColumnChart title="Pessoas ativas por dia" data={series('active_users', 'pessoas')} /></div>
        <div><h3 className="mb-2 text-sm font-semibold text-ink">Visitas à página da barbearia</h3><ColumnChart title="Visitas à página por dia" data={series('site_views', 'visitas')} /></div>
        <div><h3 className="mb-2 text-sm font-semibold text-ink">E-mails enviados por dia</h3><ColumnChart title="E-mails por dia" data={series('emails_sent', 'e-mails')} /></div>
      </section>
      <p className="text-xs text-muted">Últimos 30 dias. Só contagens, sem dados de pessoas. Números aproximados: não servem para cobrar por uso.</p>
    </div>
  )
}

/** Demonstração (D10, D11): acessos e senha do dono. */
export function DemoTab({ account }: { account: Account }) {
  const [password, setPassword] = useState('')
  const set = useMutation({
    mutationFn: () => api.post(`/platform/organizations/${account.organization_id}/demo-owner-password`, { password }),
    onSuccess: () => { toast.success('Senha do dono da demonstração definida.'); setPassword('') },
  })
  const errs = fieldErrors(set.error)
  const access = account.demo_access
  if (!access) return null
  return (
    <div className="flex flex-col gap-5">
      <section className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Dono da demonstração</h3>
        {access.owner ? (
          <Card className="flex flex-col gap-4 p-5">
            <p className="text-ink"><strong>{access.owner.name}</strong> · <span className="text-muted">{access.owner.email}</span></p>
            {access.owner.password_settable ? (
              <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); set.mutate() }}>
                <div className="min-w-60 flex-1">
                  <TextField label="Nova senha" type="text" autoComplete="off" minLength={8} maxLength={72} required value={password} error={errs.password}
                    hint="De 8 a 72 caracteres. Os acessos abertos no celular são encerrados." onChange={(e) => setPassword(e.target.value)} />
                </div>
                <Button type="submit" icon={<KeyRound className="size-4" />} loading={set.isPending}>Definir senha</Button>
              </form>
            ) : (
              <p className="text-sm text-muted">Esta conta também é usada fora da demonstração. Por segurança, a senha não é trocada pelo painel: use "Esqueci a senha" na tela de entrar.</p>
            )}
            {set.error && Object.keys(errs).length === 0 && <ErrorAlert error={set.error} />}
          </Card>
        ) : <p className="text-sm text-muted">Sem dono ativo.</p>}
      </section>
      {access.staff.length > 0 && (
        <section className="flex flex-col gap-3">
          <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Equipe fictícia</h3>
          <ul className="flex flex-col divide-y divide-line rounded-2xl border border-line">
            {access.staff.map((s) => (
              <li key={s.email} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                <span className="text-ink">{s.name} <span className="text-muted">· {s.role}</span></span>
                <span className="font-mono text-muted">{s.email}</span>
              </li>
            ))}
          </ul>
          <p className="text-xs text-muted">{access.staff_password_note}</p>
        </section>
      )}
    </div>
  )
}

export function AccountLoading() {
  return <ListSkeleton rows={4} />
}
