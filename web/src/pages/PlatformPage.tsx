import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, Check, Copy, Inbox, Plus, Search, Store, X } from 'lucide-react'
import { useState } from 'react'
import { Link, Navigate } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { OrganizationRequestRow } from '../api/types'
import { useMe } from '../auth/session'
import { Modal, Sheet, useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, Segmented, Switch, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'

/** Registro central de uma barbearia como o painel Vixforge vê (S3). Nada da operação dela. */
type PlatformOrg = {
  id: string
  name: string
  subdomain: string | null
  address: string | null
  situation: 'active' | 'suspended' | 'provisioning' | 'failed'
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
  allowed_actions: string[]
}
type ListResponse = { data: PlatformOrg[]; meta: { total: number; domain: string; databases: boolean } }
type Created = PlatformOrg & { temporary_password: string | null; owner_account: 'new' | 'existing' }
type Filter = 'all' | PlatformOrg['situation']

const FILTERS: { value: Filter; label: string }[] = [
  { value: 'all', label: 'Todas' }, { value: 'active', label: 'Ativas' }, { value: 'suspended', label: 'Suspensas' },
  { value: 'provisioning', label: 'Criando' }, { value: 'failed', label: 'Com falha' },
]

export function PlatformPage() {
  const me = useMe()
  const client = useQueryClient()
  useDocumentTitle('Painel Vixforge')
  const [q, setQ] = useState('')
  const [filter, setFilter] = useState<Filter>('all')
  const [creating, setCreating] = useState(false)
  const [created, setCreated] = useState<Created | null>(null)
  const [openId, setOpenId] = useState<string | null>(null)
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
      <Link to="/" className="mb-6 inline-flex items-center gap-1.5 text-sm font-medium text-muted hover:text-ink">
        <ArrowLeft className="size-4" aria-hidden /> Voltar
      </Link>
      <PageHeader
        title="Painel Vixforge"
        description="Barbearias que usam o BarberVix. Aqui aparece só o cadastro de cada uma, nunca os dados de clientes, agenda ou caixa."
        action={<Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Nova barbearia</Button>}
      />

      {me.data?.user.platform_admin && <OrganizationRequests onApproved={refresh} />}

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
                  {o.demo && <Badge tone="brand">Demonstração</Badge>}
                  <span className="text-sm text-muted">{o.members} {o.members === 1 ? 'pessoa' : 'pessoas'}</span>
                  <Badge tone={o.situation_tone}>{o.situation_label}</Badge>
                </Card>
              </button>
            </li>
          ))}
        </ul>
      )}
      {list.data && <p className="mt-3 text-sm text-muted">{list.data.meta.total} {list.data.meta.total === 1 ? 'barbearia' : 'barbearias'}</p>}

      {creating && <CreateDialog open onOpenChange={setCreating} domain={list.data?.meta.domain ?? 'vixforge.com.br'}
        onCreated={(c) => { setCreating(false); setCreated(c); refresh() }} />}
      <CreatedDialog created={created} onClose={() => setCreated(null)} />
      {open && <OrgSheet org={open} domain={list.data!.meta.domain} onClose={() => setOpenId(null)} onChanged={refresh} />}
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
    <Modal open={open} onOpenChange={onOpenChange} title="Nova barbearia" description="O proprietário recebe acesso e pode convidar a equipe depois.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <TextField label="Nome da barbearia" value={form.name} required autoFocus error={errs.name}
          onChange={(e) => setForm((f) => ({ ...f, name: e.target.value, subdomain: touchedSub ? f.subdomain : suggest(e.target.value) }))} />
        <TextField label="Endereço" value={form.subdomain} required error={errs.subdomain}
            hint={check.data ? (check.data.data.available ? `${check.data.data.address} está livre` : check.data.data.message ?? '') : `<endereço>.${domain}`}
          onChange={(e) => { setTouchedSub(true); setForm((f) => ({ ...f, subdomain: e.target.value.toLowerCase() })) }} />
        <TextField label="Nome do proprietário" value={form.owner_name} required error={errs.owner_name}
          onChange={(e) => setForm((f) => ({ ...f, owner_name: e.target.value }))} />
        <TextField label="E-mail do proprietário" type="email" value={form.owner_email} required error={errs.owner_email}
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
  const [copied, setCopied] = useState(false)
  if (!created) return null
  return (
    <Modal open onOpenChange={(o) => { if (!o) { setCopied(false); onClose() } }} title={`${created.name} cadastrada`}
      description={created.situation === 'provisioning' ? 'O banco está sendo criado. O endereço passa a funcionar em instantes.' : created.situation === 'failed' ? 'A criação do banco falhou. Abra a barbearia na lista para tentar de novo.' : `Endereço: ${created.address}`}>
      {created.temporary_password ? (
        <div className="flex flex-col gap-3">
          <p className="text-ink">Entregue a senha provisória ao proprietário. Ela aparece <strong>só agora</strong>, e ele terá de trocá-la no primeiro acesso.</p>
          <div className="flex items-center gap-2 rounded-xl border border-line bg-surface-2 p-3">
            <code className="flex-1 font-mono text-lg tracking-wider text-ink">{created.temporary_password}</code>
            <Button variant="secondary" size="sm" icon={<Copy className="size-4" />}
              onClick={() => void navigator.clipboard.writeText(created.temporary_password!).then(() => setCopied(true))}>
              {copied ? 'Copiada' : 'Copiar'}
            </Button>
          </div>
        </div>
      ) : (
        <p className="text-ink">O e-mail do proprietário já tem conta no BarberVix. Ele entra com a senha que já usa e verá a barbearia nova.</p>
      )}
      <div className="mt-5 flex justify-end"><Button onClick={onClose}>Pronto</Button></div>
    </Modal>
  )
}

function OrgSheet({ org, domain, onClose, onChanged }: { org: PlatformOrg; domain: string; onClose: () => void; onChanged: () => void }) {
  const [subdomain, setSubdomain] = useState(org.subdomain ?? '')
  const [limit, setLimit] = useState(org.unit_limit === null ? '' : String(org.unit_limit))
  const [reason, setReason] = useState('')
  const [suspending, setSuspending] = useState(false)
  const check = useSubdomainCheck(subdomain !== (org.subdomain ?? '') ? subdomain : '', org.id)
  const can = (a: string) => org.allowed_actions.includes(a)

  const done = (msg: string) => { toast.success(msg); onChanged() }
  const fail = (e: unknown) => toast.error(errorMessage(e))
  const update = useMutation({
    mutationFn: (body: Record<string, unknown>) => api.patch(`/platform/organizations/${org.id}`, body),
    onSuccess: () => done('Alterações salvas.'), onError: fail,
  })
  const action = useMutation({
    mutationFn: ({ path, body }: { path: 'suspend' | 'reactivate' | 'retry' | 'restore-demo'; body?: unknown }) => api.post(`/platform/organizations/${org.id}/${path}`, body),
    onSuccess: (_r, v) => {
      setSuspending(false); setReason('')
      done({ suspend: 'Barbearia suspensa.', reactivate: 'Barbearia reativada.', retry: 'Criação do banco reiniciada.', 'restore-demo': 'Demonstração restaurada com os dados de hoje.' }[v.path])
    },
    onError: fail,
  })
  const [confirm, confirmElement] = useConfirm()
  const askRestore = async () => {
    if (await confirm({ title: `Restaurar a demonstração de ${org.name}?`, confirmLabel: 'Restaurar',
      description: 'Tudo o que foi feito nela (agendamentos, comandas, caixa, cadastros, fotos e promoções) é apagado e volta ao cenário fictício de exemplo. Não dá para desfazer.' })) action.mutate({ path: 'restore-demo' })
  }
  const limitValue = limit.trim() === '' ? null : Number(limit)
  const dirty = subdomain !== (org.subdomain ?? '') || limitValue !== org.unit_limit

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={org.name} description={org.address ?? undefined}
      footer={can('edit') && (
        <Button className="w-full" disabled={!dirty} loading={update.isPending}
          onClick={() => update.mutate({ ...(subdomain !== (org.subdomain ?? '') ? { subdomain } : {}), ...(limitValue !== org.unit_limit ? { unit_limit: limitValue } : {}) })}>
          Salvar alterações
        </Button>
      )}>
      {confirmElement}
      <div className="flex flex-col gap-6">
        <section className="flex flex-col gap-1">
          <div className="flex items-center gap-2"><Badge tone={org.situation_tone}>{org.situation_label}</Badge></div>
          <p className="text-sm text-muted">{org.database}</p>
          {org.suspension_reason && <p className="text-sm text-ink">Motivo da suspensão: {org.suspension_reason}</p>}
          {org.demo && <p className="text-sm text-muted">Demonstração{org.demo_restored_at ? ` · restaurada em ${new Date(org.demo_restored_at).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })}` : ''}</p>}
          <p className="text-sm text-muted">{org.members} {org.members === 1 ? 'pessoa' : 'pessoas'} na equipe · cadastrada em {org.created_at ? new Date(org.created_at).toLocaleDateString('pt-BR') : '—'}</p>
          <div className="mt-2 flex flex-wrap gap-2">
            {can('retry_provision') && <Button size="sm" loading={action.isPending} onClick={() => action.mutate({ path: 'retry' })}>Tentar de novo</Button>}
            {can('reactivate') && <Button size="sm" loading={action.isPending} onClick={() => action.mutate({ path: 'reactivate' })}>Reativar</Button>}
            {can('restore_demo') && <Button size="sm" variant="secondary" loading={action.isPending && action.variables?.path === 'restore-demo'}
              onClick={() => void askRestore()}>Restaurar demonstração</Button>}
            {can('suspend') && !suspending && <Button size="sm" variant="secondary" onClick={() => setSuspending(true)}>Suspender</Button>}
          </div>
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
          <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Endereço e limites</h3>
          <TextField label="Endereço" value={subdomain} onChange={(e) => setSubdomain(e.target.value.toLowerCase())}
            hint={check.data ? (check.data.data.available ? `${check.data.data.address} está livre. O atual continua redirecionando por 90 dias.` : check.data.data.message ?? '') : `<endereço>.${domain}`} />
          <TextField label="Limite de unidades" type="number" min={1} max={500} inputMode="numeric" value={limit}
            onChange={(e) => setLimit(e.target.value)} hint="Vazio = sem limite." />
          {org.unit_limit_warning && <p className="text-sm text-warn">{org.unit_limit_warning}</p>}
        </section>

        <section className="flex flex-col gap-3">
          <h3 className="text-sm font-semibold uppercase tracking-wide text-muted">Recursos</h3>
          {org.features.map((f) => (
            <Switch key={f.key} label={f.label} checked={f.enabled}
              description={f.enabled ? 'Ligado.' : 'Desligado: a barbearia usa o padrão, e a escolha dela volta se religar.'}
              onChange={(on) => update.mutate({ features: { [f.key]: on } })} />
          ))}
        </section>
      </div>
    </Sheet>
  )
}

/** Pedidos de cadastro feitos pela página do BarberVix (1.37): aprovar cria a barbearia com a conta de quem pediu como dona. */
function OrganizationRequests({ onApproved }: { onApproved: () => void }) {
  const client = useQueryClient()
  const list = useQuery({
    queryKey: ['platform', 'organization-requests'],
    queryFn: () => api.get<{ data: OrganizationRequestRow[] }>('/platform/organization-requests'),
  })
  const [approving, setApproving] = useState<OrganizationRequestRow | null>(null)
  const [rejecting, setRejecting] = useState<OrganizationRequestRow | null>(null)
  const refresh = () => void client.invalidateQueries({ queryKey: ['platform', 'organization-requests'] })

  if (!list.data || list.data.data.length === 0) return null
  return (
    <section aria-labelledby="pedidos-cadastro" className="mb-8">
      <h2 id="pedidos-cadastro" className="mb-2 flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-muted">
        <Inbox className="size-4" aria-hidden /> Pedidos de cadastro ({list.data.data.length})
      </h2>
      <ul className="flex flex-col gap-2">
        {list.data.data.map((r) => (
          <li key={r.id}>
            <Card className="flex flex-col gap-3 border-brand-text/40 p-4 sm:flex-row sm:items-center">
              <span className="min-w-0 flex-1">
                <span className="block truncate font-semibold text-ink">{r.name}</span>
                <span className="block truncate text-sm text-muted">{r.address}{r.city ? ` · ${r.city}` : ''}</span>
                <span className="block truncate text-sm text-muted">
                  {r.owner_name} · {r.owner_email} · pedido em {new Date(r.created_at).toLocaleDateString('pt-BR')}
                </span>
              </span>
              <div className="flex gap-2">
                <Button size="sm" icon={<Check className="size-4" aria-hidden />} onClick={() => setApproving(r)}>Aprovar</Button>
                <Button size="sm" variant="secondary" icon={<X className="size-4" aria-hidden />} onClick={() => setRejecting(r)}>Recusar</Button>
              </div>
            </Card>
          </li>
        ))}
      </ul>
      {approving && <ApproveDialog request={approving} onClose={() => setApproving(null)} onDone={() => { setApproving(null); refresh(); onApproved() }} />}
      {rejecting && <RejectDialog request={rejecting} onClose={() => setRejecting(null)} onDone={() => { setRejecting(null); refresh() }} />}
    </section>
  )
}

function ApproveDialog({ request, onClose, onDone }: { request: OrganizationRequestRow; onClose: () => void; onDone: () => void }) {
  const [subdomain, setSubdomain] = useState(request.subdomain)
  const approve = useMutation({
    mutationFn: () => api.post(`/platform/organization-requests/${request.id}/approve`, subdomain.trim() === request.subdomain ? {} : { subdomain: subdomain.trim() }),
    onSuccess: () => {
      toast.success(`${request.name} aprovada. ${request.owner_name} recebeu um e-mail para entrar.`)
      onDone()
    },
  })
  const errors = fieldErrors(approve.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={`Aprovar ${request.name}?`}
      description={`A barbearia é criada agora, com ${request.owner_name} como dona, usando a conta que já existe. Sem senha provisória.`}
      footer={<>
        <Button variant="secondary" onClick={onClose}>Cancelar</Button>
        <Button type="submit" form="approve-form" loading={approve.isPending}>Aprovar e criar</Button>
      </>}>
      <form id="approve-form" onSubmit={(e) => { e.preventDefault(); approve.mutate() }} className="flex flex-col gap-4">
        <ErrorAlert error={approve.error} />
        <TextField label="Endereço" value={subdomain} onChange={(e) => setSubdomain(e.target.value)} error={errors.subdomain}
          hint="Pode ajustar antes de aprovar, se o pedido tiver algum problema." />
      </form>
    </Modal>
  )
}

function RejectDialog({ request, onClose, onDone }: { request: OrganizationRequestRow; onClose: () => void; onDone: () => void }) {
  const [reason, setReason] = useState('')
  const reject = useMutation({
    mutationFn: () => api.post(`/platform/organization-requests/${request.id}/reject`, { reason: reason.trim() }),
    onSuccess: () => {
      toast.success('Pedido recusado. A pessoa recebeu o motivo por e-mail.')
      onDone()
    },
  })
  const errors = fieldErrors(reject.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={`Recusar o pedido da ${request.name}?`}
      description="O motivo vai por e-mail para quem pediu. A pessoa pode fazer um novo pedido depois."
      footer={<>
        <Button variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="reject-form" variant="danger" loading={reject.isPending} disabled={reason.trim().length < 3}>Recusar pedido</Button>
      </>}>
      <form id="reject-form" onSubmit={(e) => { e.preventDefault(); reject.mutate() }} className="flex flex-col gap-4">
        <ErrorAlert error={reject.error} />
        <TextField label="Motivo" required minLength={3} maxLength={200} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} error={errors.reason}
          hint="Ex.: endereço inadequado, dados incompletos." />
      </form>
    </Modal>
  )
}
