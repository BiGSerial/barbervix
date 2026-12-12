import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { LogOut, MailCheck, Plus, Search, Store } from 'lucide-react'
import { useState } from 'react'
import { Navigate } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import { useLogout, useMe } from '../auth/session'
import { Tabs } from '../components/forms'
import { Modal, useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, Segmented, Switch, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'
import { brl } from '../lib/money'
import { AccountLoading, BillingTab, DemoTab, UsageTab } from './platform/ClientAccount'
import { useAccount } from './platform/useAccount'
import { MonitoringPanel } from './platform/MonitoringPanel'
import { PlansPanel } from './platform/PlansPanel'
import type { Summary, Tone } from './platform/types'

/** Registro central de uma barbearia como o painel Vixforge vê (S3). Nada da operação dela. */
type PlatformOrg = {
  id: string
  name: string
  subdomain: string | null
  address: string | null
  situation: 'active' | 'suspended' | 'provisioning' | 'failed' | 'deleting' | 'closed'
  situation_label: string
  situation_tone: 'success' | 'warn' | 'danger'
  suspension_reason: string | null
  suspended_at: string | null
  database: string
  provisioned_at: string | null
  created_at: string | null
  members: number
  demo: boolean
  demo_restored_at: string | null
  unit_limit: number | null
  unit_limit_warning: string | null
  features: { key: string; label: string; enabled: boolean }[]
  /** 1.38: plano e situação de pagamento, calculados no servidor */
  plan: { name: string; monthly_cents: number } | null
  billing: { state: string; label: string; tone: Tone }
  /** 1.39: exclusão definitiva */
  deletion: { scheduled_for: string | null; closed_at: string | null; confirmation_word: string | null; grace_days: number }
  allowed_actions: string[]
}
type ListResponse = { data: PlatformOrg[]; meta: { total: number; domain: string; databases: boolean; summary: Summary } }
type Created = PlatformOrg & { owner_account: 'new' | 'existing' }
type Filter = 'all' | PlatformOrg['situation'] | 'overdue'

const FILTERS: { value: Filter; label: string }[] = [
  { value: 'all', label: 'Todas' }, { value: 'active', label: 'Ativas' }, { value: 'overdue', label: 'Em atraso' }, { value: 'suspended', label: 'Suspensas' },
  { value: 'provisioning', label: 'Criando' }, { value: 'failed', label: 'Com falha' }, { value: 'closed', label: 'Excluídas' },
]

export function PlatformPage() {
  const me = useMe()
  const client = useQueryClient()
  const logout = useLogout()
  useDocumentTitle('Painel BarberVix')
  const [q, setQ] = useState('')
  const [filter, setFilter] = useState<Filter>('all')
  const [creating, setCreating] = useState(false)
  const [created, setCreated] = useState<Created | null>(null)
  const [openId, setOpenId] = useState<string | null>(null)
  const [view, setView] = useState<'clients' | 'plans' | 'system'>('clients')
  const search = useDebounced(q.trim(), 300)

  const params = new URLSearchParams()
  if (search) params.set('q', search)
  if (filter !== 'all') params.set('situation', filter)
  const list = useQuery({
    queryKey: ['platform', 'organizations', search, filter],
    queryFn: () => api.get<ListResponse>(`/platform/organizations?${params}`),
    enabled: me.data?.user.platform_admin === true,
    // Enquanto alguma está criando o banco, acompanha sozinho.
    refetchInterval: (query) => (query.state.data?.data.some((o) => o.situation === 'provisioning') ? 3000 : false),
  })
  const refresh = () => void client.invalidateQueries({ queryKey: ['platform', 'organizations'] })

  if (me.data && !me.data.user.platform_admin) return <Navigate to="/" replace />
  const open = list.data?.data.find((o) => o.id === openId) ?? null

  return (
    <main className="mx-auto min-h-dvh max-w-5xl p-6 sm:p-10">
      <div className="mb-6 flex items-center justify-between gap-3 text-sm">
        <span className="text-muted">{me.data?.user.name}</span>
        <button type="button" onClick={() => logout.mutate()} className="inline-flex items-center gap-1.5 font-medium text-muted hover:text-ink">
          <LogOut className="size-4" aria-hidden /> Sair
        </button>
      </div>
      <PageHeader
        title="Painel BarberVix"
        description="Seus clientes: plano, mensalidades e consumo de cada barbearia. A equipe e os dados de cada barbearia são do próprio cliente e não aparecem aqui."
        action={view === 'clients' && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Novo cliente</Button>}
      />
      <Tabs value={view} onChange={setView} tabs={[{ value: 'clients', label: 'Clientes' }, { value: 'plans', label: 'Planos' }, { value: 'system', label: 'Sistema' }]} />
      {view === 'plans' ? <PlansPanel /> : view === 'system' ? <MonitoringPanel /> : <>
      {list.data && <SummaryTiles summary={list.data.meta.summary} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <label className="relative min-w-60 flex-1">
          <span className="sr-only">Buscar por nome ou endereço</span>
          <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Buscar por nome ou endereço"
            className="h-11 w-full rounded-xl border border-line bg-surface pl-9 pr-3 text-ink outline-none focus:border-brand-text" />
        </label>
        <Segmented label="Situação" value={filter} options={FILTERS} onChange={setFilter} />
      </div>
      {list.data && !list.data.meta.databases && (
        <p className="mb-4 rounded-xl border border-line bg-surface-2 p-3 text-sm text-muted">
          Modo de desenvolvimento: todas as barbearias estão no mesmo banco. Em produção, cada uma ganha o próprio banco ao ser cadastrada.
        </p>
      )}

      {list.isLoading ? <ListSkeleton rows={4} /> : list.error ? <ErrorAlert error={list.error} /> : list.data!.data.length === 0 ? (
        <EmptyState icon={<Store className="size-6" />} title="Nenhuma barbearia encontrada" description={search || filter !== 'all' ? 'Tente outra busca ou situação.' : 'Cadastre a primeira em "Nova barbearia".'} />
      ) : (
        <ul className="flex flex-col gap-2">
          {list.data!.data.map((o) => (
            <li key={o.id}>
              <button type="button" onClick={() => setOpenId(o.id)} className="block w-full text-left">
                <Card className="flex flex-wrap items-center gap-x-4 gap-y-1 p-4 transition hover:border-brand-text">
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-semibold text-ink">{o.name}</span>
                    <span className="block truncate text-sm text-muted">{o.address ?? 'sem endereço'}</span>
                  </span>
                  {o.plan && <span className="text-sm text-muted">{o.plan.name} · {brl(o.plan.monthly_cents)}/mês</span>}
                  <Badge tone={o.billing.tone}>{o.billing.label}</Badge>
                  {o.situation !== 'active' && <Badge tone={o.situation_tone}>{o.situation_label}</Badge>}
                </Card>
              </button>
            </li>
          ))}
        </ul>
      )}
      {list.data && <p className="mt-3 text-sm text-muted">{list.data.meta.total} {list.data.meta.total === 1 ? 'barbearia' : 'barbearias'}</p>}
      </>}

      {creating && <CreateDialog open onOpenChange={setCreating} domain={list.data?.meta.domain ?? 'barbervix.com.br'}
        onCreated={(c) => { setCreating(false); setCreated(c); refresh() }} />}
      <CreatedDialog created={created} onClose={() => setCreated(null)} />
      {open && <ClientDialog org={open} domain={list.data!.meta.domain} onClose={() => setOpenId(null)} onChanged={refresh} />}
      <Credit className="mt-12 text-center" />
    </main>
  )
}

/** Avisa enquanto digita se o endereço está livre; quem decide é o servidor no cadastro. */
function useSubdomainCheck(value: string, organizationId?: string) {
  const debounced = useDebounced(value.trim(), 350)
  return useQuery({
    queryKey: ['platform', 'subdomain', debounced, organizationId],
    queryFn: () => api.get<{ data: { available: boolean; message: string | null; address: string } }>(
      `/platform/subdomain-check?${new URLSearchParams({ subdomain: debounced, ...(organizationId ? { organization_id: organizationId } : {}) })}`),
    enabled: debounced.length > 0,
  })
}

function CreateDialog({ open, onOpenChange, domain, onCreated }: {
  open: boolean; onOpenChange: (o: boolean) => void; domain: string; onCreated: (c: Created) => void
}) {
  const [form, setForm] = useState({ name: '', owner_name: '', owner_email: '', subdomain: '', demo: false })
  const [touchedSub, setTouchedSub] = useState(false)
  const check = useSubdomainCheck(form.subdomain)
  const save = useMutation({
    mutationFn: () => api.post<{ data: Created }>('/platform/organizations', form),
    onSuccess: (res) => onCreated(res.data),
  })
  const errs = fieldErrors(save.error)
  // Sugestão de endereço a partir do nome (só conforto: o servidor valida).
  const suggest = (name: string) => name.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40)

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Novo cliente" description="Cadastra a barbearia (ou a rede) e manda o acesso ao responsável. A equipe, ele mesmo convida depois.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <TextField label="Nome da barbearia" value={form.name} required autoFocus error={errs.name}
          onChange={(e) => setForm((f) => ({ ...f, name: e.target.value, subdomain: touchedSub ? f.subdomain : suggest(e.target.value) }))} />
        <TextField label="Endereço" value={form.subdomain} required error={errs.subdomain}
            hint={check.data ? (check.data.data.available ? `${check.data.data.address} está livre` : check.data.data.message ?? '') : `<endereço>.${domain}`}
          onChange={(e) => { setTouchedSub(true); setForm((f) => ({ ...f, subdomain: e.target.value.toLowerCase() })) }} />
        <TextField label="Nome do responsável" value={form.owner_name} required error={errs.owner_name}
          onChange={(e) => setForm((f) => ({ ...f, owner_name: e.target.value }))} />
        <TextField label="E-mail do responsável" type="email" value={form.owner_email} required error={errs.owner_email}
          onChange={(e) => setForm((f) => ({ ...f, owner_email: e.target.value }))} />
        <Switch label="Barbearia de demonstração" checked={form.demo} onChange={(demo) => setForm((f) => ({ ...f, demo }))}
          description={form.demo ? 'Nasce com dados fictícios de hoje e pode ser restaurada a qualquer momento. Não dá para desfazer depois.' : 'Para apresentar o BarberVix a clientes. Só pode ser escolhida agora.'} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>Cancelar</Button>
          <Button type="submit" loading={save.isPending}>Cadastrar</Button>
        </div>
      </form>
    </Modal>
  )
}

function CreatedDialog({ created, onClose }: { created: Created | null; onClose: () => void }) {
  if (!created) return null
  return (
    <Modal open onOpenChange={(o) => { if (!o) onClose() }} title={`${created.name} cadastrada`}
      description={created.situation === 'provisioning' ? 'O banco está sendo criado. O endereço passa a funcionar em instantes.' : created.situation === 'failed' ? 'A criação do banco falhou. Abra a barbearia na lista para tentar de novo.' : `Endereço: ${created.address}`}>
      <div className="flex items-start gap-3 rounded-xl border border-line bg-surface-2 p-4">
        <MailCheck className="mt-0.5 size-6 shrink-0 text-brand-text" aria-hidden />
        <p className="text-ink">
          {created.owner_account === 'new'
            ? 'Mandamos um e-mail ao proprietário com o link para criar a senha (vale por 72 horas). Nenhuma senha passa por aqui.'
            : 'O e-mail do proprietário já tem conta no BarberVix. Avisamos por e-mail; ele entra pelo endereço da barbearia com a senha que já usa.'}
        </p>
      </div>
      <div className="mt-5 flex justify-end"><Button onClick={onClose}>Pronto</Button></div>
    </Modal>
  )
}

/** Resumo do mês, calculado no servidor (só clientes reais; demonstração fora). */
function SummaryTiles({ summary }: { summary: Summary }) {
  const tiles = [
    { label: 'Clientes', value: String(summary.clients), detail: `${summary.with_plan} com plano` },
    { label: 'Mensalidades por mês', value: brl(summary.monthly_recurring_cents), detail: 'soma dos planos ativos' },
    { label: summary.month_label, value: brl(summary.month_received_cents), detail: `recebido de ${brl(summary.month_billed_cents)} cobrados` },
    { label: 'Em atraso', value: brl(summary.overdue_cents), detail: `${summary.overdue_clients} ${summary.overdue_clients === 1 ? 'cliente' : 'clientes'}`, alert: summary.overdue_cents > 0 },
  ]
  return (
    <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
      {tiles.map((t) => (
        <Card key={t.label} className="p-4">
          <p className="text-xs text-muted">{t.label}</p>
          <p className={`mt-1 text-xl font-semibold tabular-nums ${t.alert ? 'text-danger' : 'text-ink'}`}>{t.value}</p>
          <p className="text-xs text-muted">{t.detail}</p>
        </Card>
      ))}
    </div>
  )
}

type ClientTab = 'summary' | 'billing' | 'usage' | 'demo'

function ClientDialog({ org, domain, onClose, onChanged }: { org: PlatformOrg; domain: string; onClose: () => void; onChanged: () => void }) {
  const [tab, setTab] = useState<ClientTab>('summary')
  const account = useAccount(org.id)
  const tabs: { value: ClientTab; label: string }[] = [
    { value: 'summary', label: 'Resumo' },
    ...(org.demo ? [] : [{ value: 'billing' as const, label: 'Plano e cobrança' }]),
    { value: 'usage', label: 'Consumo' },
    ...(org.demo ? [{ value: 'demo' as const, label: 'Acessos da demonstração' }] : []),
  ]
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="xl" title={org.name} description={org.address ?? undefined}>
      <Tabs value={tab} onChange={setTab} tabs={tabs} />
      {tab === 'summary' ? <SummaryTab org={org} domain={domain} onChanged={onChanged} />
        : account.isLoading ? <AccountLoading /> : account.error ? <ErrorAlert error={account.error} />
          : tab === 'billing' ? <BillingTab account={account.data!.data} />
            : tab === 'usage' ? <UsageTab account={account.data!.data} />
              : <DemoTab account={account.data!.data} />}
    </Modal>
  )
}

function SummaryTab({ org, domain, onChanged }: { org: PlatformOrg; domain: string; onChanged: () => void }) {
  const [subdomain, setSubdomain] = useState(org.subdomain ?? '')
  const [reason, setReason] = useState('')
  const [suspending, setSuspending] = useState(false)
  const check = useSubdomainCheck(subdomain !== (org.subdomain ?? '') ? subdomain : '', org.id)
  const can = (a: string) => org.allowed_actions.includes(a)

  const done = (msg: string) => { toast.success(msg); onChanged() }
  const fail = (e: unknown) => toast.error(errorMessage(e))
  const update = useMutation({
    mutationFn: (body: Record<string, unknown>) => api.patch(`/platform/organizations/${org.id}`, body),
    onSuccess: () => done('Endereço salvo.'), onError: fail,
  })
  const action = useMutation({
    mutationFn: ({ path, body }: { path: 'suspend' | 'reactivate' | 'retry' | 'restore-demo' | 'resend-welcome'; body?: unknown }) => api.post(`/platform/organizations/${org.id}/${path}`, body),
    onSuccess: (_r, v) => {
      setSuspending(false); setReason('')
      done({ suspend: 'Barbearia suspensa.', reactivate: 'Barbearia reativada.', retry: 'Criação do banco reiniciada.', 'restore-demo': 'Demonstração restaurada com os dados de hoje.', 'resend-welcome': 'Enviamos um novo link ao responsável.' }[v.path])
    },
    onError: fail,
  })
  const [confirm, confirmElement] = useConfirm()
  const askRestore = async () => {
    if (await confirm({ title: `Restaurar a demonstração de ${org.name}?`, confirmLabel: 'Restaurar',
      description: 'Tudo o que foi feito nela (agendamentos, comandas, caixa, cadastros, fotos e promoções) é apagado e volta ao cenário fictício de exemplo. Não dá para desfazer.' })) action.mutate({ path: 'restore-demo' })
  }
  const dirty = subdomain !== (org.subdomain ?? '')

  return (
    <div className="grid gap-6 lg:grid-cols-2">
      {confirmElement}
      <section className="flex flex-col gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone={org.situation_tone}>{org.situation_label}</Badge>
          <Badge tone={org.billing.tone}>{org.billing.label}</Badge>
        </div>
        <p className="text-sm text-muted">{org.database}</p>
        {org.suspension_reason && <p className="text-sm text-ink">Motivo da suspensão: {org.suspension_reason}</p>}
        {org.demo && <p className="text-sm text-muted">Demonstração{org.demo_restored_at ? ` · restaurada em ${new Date(org.demo_restored_at).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })}` : ''}</p>}
        <p className="text-sm text-muted">Cliente desde {org.created_at ? new Date(org.created_at).toLocaleDateString('pt-BR') : '—'}</p>
        {org.plan && <p className="text-sm text-ink">Plano {org.plan.name} · {brl(org.plan.monthly_cents)}/mês</p>}
        <div className="mt-2 flex flex-wrap gap-2">
          {can('retry_provision') && <Button size="sm" loading={action.isPending} onClick={() => action.mutate({ path: 'retry' })}>Tentar de novo</Button>}
          {can('reactivate') && <Button size="sm" loading={action.isPending} onClick={() => action.mutate({ path: 'reactivate' })}>Reativar</Button>}
          {can('restore_demo') && <Button size="sm" variant="secondary" loading={action.isPending && action.variables?.path === 'restore-demo'}
            onClick={() => void askRestore()}>Restaurar demonstração</Button>}
          {org.situation === 'active' && !org.demo && <Button size="sm" variant="secondary" loading={action.isPending && action.variables?.path === 'resend-welcome'}
            onClick={() => action.mutate({ path: 'resend-welcome' })}>Reenviar acesso ao responsável</Button>}
          {can('suspend') && !suspending && <Button size="sm" variant="secondary" onClick={() => setSuspending(true)}>Suspender</Button>}
        </div>
        <DeletionBox org={org} onChanged={onChanged} />
        {suspending && (
          <form className="mt-2 flex flex-col gap-2 rounded-xl border border-line p-3" onSubmit={(e) => { e.preventDefault(); action.mutate({ path: 'suspend', body: { reason } }) }}>
            <TextField label="Motivo" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={200} required autoFocus
              hint="Ninguém entra enquanto estiver suspensa. Os dados ficam intactos." />
            <div className="flex justify-end gap-2">
              <Button type="button" size="sm" variant="secondary" onClick={() => setSuspending(false)}>Cancelar</Button>
              <Button type="submit" size="sm" variant="danger" loading={action.isPending}>Suspender</Button>
            </div>
          </form>
        )}
      </section>

      <section className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Endereço</h3>
        <TextField label="Endereço" value={subdomain} onChange={(e) => setSubdomain(e.target.value.toLowerCase())}
          hint={check.data ? (check.data.data.available ? `${check.data.data.address} está livre. O atual continua redirecionando por 90 dias.` : check.data.data.message ?? '') : `<endereço>.${domain}`} />
        <div><Button size="sm" disabled={!dirty} loading={update.isPending} onClick={() => update.mutate({ subdomain })}>Salvar endereço</Button></div>
        <p className="text-sm text-muted">Limites de unidades, profissionais e personalização vêm do plano.</p>
      </section>
    </div>
  )
}

/**
 * 1.39: exclusão definitiva. Só de barbearia suspensa, confirmando o endereço; os dados somem depois
 * do prazo (o servidor apaga), e dá para cancelar até lá. Ficam só as cobranças e a auditoria.
 */
function DeletionBox({ org, onChanged }: { org: PlatformOrg; onChanged: () => void }) {
  const [open, setOpen] = useState(false)
  const [word, setWord] = useState('')
  const schedule = useMutation({
    mutationFn: () => api.post(`/platform/organizations/${org.id}/deletion`, { confirmation: word }),
    onSuccess: () => { toast.success(`Exclusão agendada. Os dados somem em ${org.deletion.grace_days} dias.`); setOpen(false); setWord(''); onChanged() },
  })
  const cancel = useMutation({
    mutationFn: () => api.delete(`/platform/organizations/${org.id}/deletion`),
    onSuccess: () => { toast.success('Exclusão cancelada. A barbearia continua suspensa.'); onChanged() },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const errs = fieldErrors(schedule.error)
  const when = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })

  if (org.deletion.closed_at) {
    return <p className="mt-3 rounded-xl border border-line bg-surface-2 p-3 text-sm text-muted">Dados apagados em {when(org.deletion.closed_at)}. Ficaram só as cobranças e o registro da auditoria.</p>
  }
  if (org.deletion.scheduled_for) {
    return (
      <div className="mt-3 flex flex-col gap-2 rounded-xl border border-danger/40 bg-danger/10 p-3 text-sm text-ink">
        <p><strong>Exclusão agendada para {when(org.deletion.scheduled_for)}.</strong> Depois disso, a operação, os arquivos e as contas só desta barbearia são apagados de vez.</p>
        <div><Button size="sm" variant="secondary" loading={cancel.isPending} onClick={() => cancel.mutate()}>Cancelar exclusão</Button></div>
      </div>
    )
  }
  if (!org.allowed_actions.includes('schedule_deletion')) {
    return org.situation === 'active' ? <p className="mt-3 text-xs text-muted">Para excluir de vez, suspenda a barbearia primeiro.</p> : null
  }
  return (
    <div className="mt-3">
      {!open ? <Button size="sm" variant="danger" onClick={() => setOpen(true)}>Excluir de vez…</Button> : (
        <form className="flex flex-col gap-3 rounded-xl border border-danger/40 p-3" onSubmit={(e) => { e.preventDefault(); schedule.mutate() }}>
          <p className="text-sm text-ink">
            Apaga <strong>de vez</strong> agendamentos, clientes, caixa, financeiro, fotos, documentos e as contas de quem só trabalha aqui.
            Ficam só as cobranças da BarberVix e a auditoria. Os dados somem em {org.deletion.grace_days} dias. Até lá, dá para cancelar.
          </p>
          <TextField label={`Digite ${org.deletion.confirmation_word} para confirmar`} value={word} required autoFocus autoComplete="off" error={errs.confirmation}
            onChange={(e) => setWord(e.target.value)} />
          {schedule.error && Object.keys(errs).length === 0 && <ErrorAlert error={schedule.error} />}
          <div className="flex justify-end gap-2">
            <Button type="button" size="sm" variant="secondary" onClick={() => { setOpen(false); setWord('') }}>Voltar</Button>
            <Button type="submit" size="sm" variant="danger" loading={schedule.isPending}
              disabled={word.trim().toLowerCase() !== (org.deletion.confirmation_word ?? '').toLowerCase()}>Agendar exclusão</Button>
          </div>
        </form>
      )}
    </div>
  )
}
