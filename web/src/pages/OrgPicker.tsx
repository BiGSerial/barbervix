import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Building2, ChevronRight, Clock, Hand, Mail, Store } from 'lucide-react'
import { type FormEvent, type ReactNode, useState } from 'react'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { MyInvitation, MyRequests } from '../api/types'
import { useAppearanceSync, useMe, useRefreshMe } from '../auth/session'
import { useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { Badge, BrandMark, Button, Card, ErrorAlert, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'

const startOf = (o: { id: string; start_path: string | null }) => `/o/${o.id}/${o.start_path ?? 'preferencias'}`

export function OrgPicker() {
  const me = useMe()
  const refreshMe = useRefreshMe()
  const navigate = useNavigate()
  const orgs = me.data?.organizations ?? []
  const invitations = me.data?.invitations ?? []
  const [params] = useSearchParams()
  const wanted = params.get('pedido') === 'barbearia' ? 'barbershop' : params.get('barbearia') ? 'join' : null
  useDocumentTitle('Escolha a barbearia')
  useAppearanceSync()
  // Pedidos da própria pessoa (1.37): entrar numa equipe e cadastrar barbearia.
  const requests = useQuery({ queryKey: ['me', 'requests'], queryFn: () => api.get<{ data: MyRequests }>('/me/requests') })
  const pending = (requests.data?.data.join_requests.length ?? 0) + (requests.data?.data.organization_requests.length ?? 0)

  const respond = useMutation({
    mutationFn: ({ invitation, action }: { invitation: MyInvitation; action: 'accept' | 'decline' }) =>
      api.post<{ data: { organization_id?: string } }>(`/me/invitations/${invitation.id}/${action}`),
    onSuccess: async (res, { invitation, action }) => {
      await refreshMe()
      if (action === 'accept' && res.data.organization_id) {
        toast.success(`Bem-vindo(a) à equipe da ${invitation.organization.name}!`)
        navigate(`/o/${res.data.organization_id}`)
      } else {
        toast.success('Convite recusado.')
      }
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  const [confirm, confirmElement] = useConfirm()
  const askDecline = async (i: MyInvitation) => {
    if (await confirm({ title: `Recusar o convite da ${i.organization.name}?`, confirmLabel: 'Recusar convite',
      description: 'O convite deixa de valer. Para entrar na equipe depois, você vai precisar pedir um novo convite à barbearia.' })) respond.mutate({ invitation: i, action: 'decline' })
  }

  // Com uma barbearia só e nenhum convite, vai direto para ela.
  const platformAdmin = me.data?.user.platform_admin === true
  if (orgs.length === 1 && invitations.length === 0 && !platformAdmin && !wanted && requests.isSuccess && pending === 0) return <Navigate to={startOf(orgs[0])} replace />
  // Conta só da Vixforge (sem barbearia nem convite): vai direto ao painel.
  if (platformAdmin && orgs.length === 0 && invitations.length === 0 && !wanted && requests.isSuccess && pending === 0) return <Navigate to="/vixforge" replace />

  return (
    <main className="mx-auto flex min-h-dvh max-w-lg flex-col justify-center p-6">
      {confirmElement}
      <h1 className="text-2xl font-semibold tracking-tight text-ink">Olá, {me.data?.user.name.split(' ')[0]}!</h1>
      <p className="mb-6 mt-1 text-muted">
        {orgs.length > 0 ? 'Em qual barbearia você vai trabalhar agora?'
          : invitations.length > 0 ? 'Veja seus convites abaixo.' : 'Sua conta está pronta. Escolha o que quer fazer.'}
      </p>

      {invitations.length > 0 && (
        <section aria-labelledby="meus-convites" className="mb-6">
          <h2 id="meus-convites" className="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">Convites para você</h2>
          <ul className="flex flex-col gap-3">
            {invitations.map((i) => (
              <li key={i.id}>
                <Card className="p-4">
                  <div className="flex items-center gap-4">
                    <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Mail className="size-5" aria-hidden /></span>
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-semibold text-ink">{i.organization.name}</span>
                      <span className="block text-sm text-muted">
                        {i.role.name} · vale até {new Date(i.expires_at).toLocaleDateString('pt-BR')}
                      </span>
                    </span>
                  </div>
                  <div className="mt-3 flex gap-2">
                    <Button className="flex-1" loading={respond.isPending && respond.variables?.invitation.id === i.id && respond.variables.action === 'accept'}
                      disabled={respond.isPending} onClick={() => respond.mutate({ invitation: i, action: 'accept' })}>
                      Aceitar
                    </Button>
                    <Button className="flex-1" variant="secondary" disabled={respond.isPending} onClick={() => void askDecline(i)}>
                      Recusar
                    </Button>
                  </div>
                </Card>
              </li>
            ))}
          </ul>
        </section>
      )}

      {requests.data && <RequestList data={requests.data.data} />}

      {orgs.length === 0 ? (
        invitations.length === 0 && <Paths domain={requests.data?.data.domain ?? 'vixforge.com.br'} initial={wanted} />
      ) : (
        <>
          <ul className="flex flex-col gap-3">
            {orgs.map((o) => (
              <li key={o.id}>
                <Link to={startOf(o)} className="block">
                  <Card className="flex items-center gap-4 p-4 transition hover:border-brand-text">
                    <BrandMark name={o.branding.display_name} logoUrl={o.branding.logo_url} />
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-semibold text-ink">{o.branding.display_name}</span>
                      <span className="block text-sm text-muted">{o.role.name}</span>
                    </span>
                    <ChevronRight className="size-5 text-muted" aria-hidden />
                  </Card>
                </Link>
              </li>
            ))}
          </ul>
          <div className="mt-6">
            <Paths domain={requests.data?.data.domain ?? 'vixforge.com.br'} initial={wanted} compact />
          </div>
        </>
      )}
      {platformAdmin && (
        <Link to="/vixforge" className="mt-6 block">
          <Card className="flex items-center gap-4 border-dashed p-4 transition hover:border-brand-text">
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-surface-2 text-ink"><Building2 className="size-5" aria-hidden /></span>
            <span className="min-w-0 flex-1">
              <span className="block font-semibold text-ink">Painel Vixforge</span>
              <span className="block text-sm text-muted">Cadastrar e gerenciar barbearias</span>
            </span>
            <ChevronRight className="size-5 text-muted" aria-hidden />
          </Card>
        </Link>
      )}
      <Credit className="mt-10 text-center" />
    </main>
  )
}

type Path = 'join' | 'barbershop'

/** Pedidos em andamento ou recusados há pouco, com o motivo. */
function RequestList({ data }: { data: MyRequests }) {
  const client = useQueryClient()
  const [confirm, confirmElement] = useConfirm()
  const cancel = useMutation({
    mutationFn: ({ kind, id }: { kind: 'join' | 'organization'; id: string }) =>
      api.post<{ data: MyRequests }>(`/me/${kind === 'join' ? 'join-requests' : 'organization-requests'}/${id}/cancel`),
    onSuccess: (res) => {
      client.setQueryData(['me', 'requests'], res)
      toast.success('Pedido cancelado.')
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const ask = async (kind: 'join' | 'organization', id: string, name: string) => {
    if (await confirm({ title: `Cancelar o pedido${kind === 'join' ? ` para a ${name}` : ` da ${name}`}?`, confirmLabel: 'Cancelar pedido',
      description: 'O pedido some da lista de quem ia responder. Se mudar de ideia, faça um novo.' })) cancel.mutate({ kind, id })
  }
  if (data.join_requests.length === 0 && data.organization_requests.length === 0) return null

  return (
    <section aria-labelledby="meus-pedidos" className="mb-6">
      {confirmElement}
      <h2 id="meus-pedidos" className="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">Seus pedidos</h2>
      <ul className="flex flex-col gap-3">
        {data.organization_requests.map((r) => (
          <li key={r.id}>
            <Card className="p-4">
              <div className="flex items-center gap-4">
                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-surface-2 text-ink"><Building2 className="size-5" aria-hidden /></span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-semibold text-ink">{r.name}</span>
                  <span className="block truncate text-sm text-muted">Cadastro da barbearia · {r.address}</span>
                </span>
                <Badge tone={r.status === 'pending' ? 'warn' : 'danger'}>{r.status_label}</Badge>
              </div>
              {r.status === 'pending' && <p className="mt-3 flex items-start gap-2 text-sm text-muted"><Clock className="mt-0.5 size-4 shrink-0" aria-hidden />A Vixforge confere os dados e avisa você por e-mail.</p>}
              {r.reason && <p className="mt-3 text-sm text-ink">Motivo: {r.reason}</p>}
              {r.allowed_actions.includes('cancel') && (
                <Button className="mt-3" size="sm" variant="ghost" disabled={cancel.isPending} onClick={() => void ask('organization', r.id, r.name)}>Cancelar pedido</Button>
              )}
            </Card>
          </li>
        ))}
        {data.join_requests.map((r) => (
          <li key={r.id}>
            <Card className="p-4">
              <div className="flex items-center gap-4">
                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-surface-2 text-ink"><Hand className="size-5" aria-hidden /></span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-semibold text-ink">{r.organization.name}</span>
                  <span className="block truncate text-sm text-muted">Pedido para entrar na equipe · {new Date(r.created_at).toLocaleDateString('pt-BR')}</span>
                </span>
                <Badge tone={r.status === 'pending' ? 'warn' : 'danger'}>{r.status_label}</Badge>
              </div>
              {r.allowed_actions.includes('cancel') && (
                <Button className="mt-3" size="sm" variant="ghost" disabled={cancel.isPending} onClick={() => void ask('join', r.id, r.organization.name)}>Cancelar pedido</Button>
              )}
            </Card>
          </li>
        ))}
      </ul>
    </section>
  )
}

/** Os dois caminhos de quem tem conta própria: entrar numa equipe ou cadastrar a barbearia. */
function Paths({ domain, initial, compact }: { domain: string; initial: Path | null; compact?: boolean }) {
  const [open, setOpen] = useState<Path | null>(initial)
  if (compact && open === null) {
    return (
      <div className="flex flex-wrap justify-center gap-x-6 gap-y-2 text-sm">
        <button type="button" className="font-medium text-brand-text hover:underline" onClick={() => setOpen('join')}>Entrar em outra barbearia</button>
        <button type="button" className="font-medium text-brand-text hover:underline" onClick={() => setOpen('barbershop')}>Cadastrar outra barbearia</button>
      </div>
    )
  }
  return (
    <div className="flex flex-col gap-3">
      <PathCard icon={<Hand className="size-5" aria-hidden />} title="Pedir para entrar numa barbearia"
        description="Para quem trabalha numa barbearia que usa o BarberVix. A gerência aceita e escolhe o que você vê."
        open={open === 'join'} onOpen={() => setOpen('join')}>
        <JoinForm domain={domain} />
      </PathCard>
      <PathCard icon={<Store className="size-5" aria-hidden />} title="Cadastrar minha barbearia"
        description="Para quem é dono. A Vixforge confere e libera; sua conta vira a dona da barbearia."
        open={open === 'barbershop'} onOpen={() => setOpen('barbershop')}>
        <BarbershopForm domain={domain} />
      </PathCard>
      <p className="text-center text-sm text-muted">Recebeu um convite por e-mail? Ele aparece aqui quando for para este e-mail.</p>
    </div>
  )
}

function PathCard({ icon, title, description, open, onOpen, children }: {
  icon: ReactNode; title: string; description: string; open: boolean; onOpen: () => void; children: ReactNode
}) {
  return (
    <Card className="p-4">
      <button type="button" className="flex w-full items-center gap-4 text-left" aria-expanded={open} onClick={onOpen}>
        <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text">{icon}</span>
        <span className="min-w-0 flex-1">
          <span className="block font-semibold text-ink">{title}</span>
          <span className="block text-sm text-muted">{description}</span>
        </span>
        {!open && <ChevronRight className="size-5 text-muted" aria-hidden />}
      </button>
      {open && <div className="mt-4 border-t border-line pt-4">{children}</div>}
    </Card>
  )
}

function JoinForm({ domain }: { domain: string }) {
  const client = useQueryClient()
  const [params] = useSearchParams()
  const [address, setAddress] = useState(params.get('barbearia') ?? '')
  const [message, setMessage] = useState('')
  const send = useMutation({
    mutationFn: () => api.post<{ data: MyRequests }>('/me/join-requests', { address: address.trim(), message: message.trim() || null }),
    onSuccess: (res) => {
      client.setQueryData(['me', 'requests'], res)
      setAddress('')
      setMessage('')
      toast.success('Pedido enviado. A barbearia recebe um aviso por e-mail.')
    },
  })
  const errors = fieldErrors(send.error)
  const submit = (e: FormEvent) => {
    e.preventDefault()
    send.mutate()
  }
  return (
    <form onSubmit={submit} className="flex flex-col gap-4">
      <ErrorAlert error={send.error} />
      <TextField label="Endereço da barbearia" required value={address} onChange={(e) => setAddress(e.target.value)} error={errors.address}
        placeholder={`nome.${domain}`} hint="Peça o endereço à barbearia. Pode digitar só o nome, antes do ponto." />
      <TextField label="Recado (opcional)" maxLength={200} value={message} onChange={(e) => setMessage(e.target.value)} error={errors.message}
        placeholder="Ex.: Sou o Bruno, começo na segunda." />
      <Button type="submit" loading={send.isPending}>Enviar pedido</Button>
    </form>
  )
}

function BarbershopForm({ domain }: { domain: string }) {
  const client = useQueryClient()
  const [form, setForm] = useState({ name: '', subdomain: '', city: '' })
  const [touched, setTouched] = useState(false)
  const suggested = form.name.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40)
  const subdomain = touched ? form.subdomain : suggested
  const debounced = useDebounced(subdomain.trim(), 350)
  const check = useQuery({
    queryKey: ['me', 'subdomain-check', debounced],
    queryFn: () => api.get<{ data: { available: boolean; message: string | null; address: string } }>(`/me/subdomain-check?subdomain=${encodeURIComponent(debounced)}`),
    enabled: debounced.length >= 3,
  })
  const send = useMutation({
    mutationFn: () => api.post<{ data: MyRequests }>('/me/organization-requests', { name: form.name.trim(), subdomain: subdomain.trim(), city: form.city.trim() || null }),
    onSuccess: (res) => {
      client.setQueryData(['me', 'requests'], res)
      toast.success('Pedido enviado. Você recebe a resposta por e-mail.')
    },
  })
  const errors = fieldErrors(send.error)
  const hint = check.data ? (check.data.data.available ? `Livre: ${check.data.data.address}` : check.data.data.message ?? undefined) : `Fica assim: endereco.${domain}`
  const submit = (e: FormEvent) => {
    e.preventDefault()
    send.mutate()
  }
  return (
    <form onSubmit={submit} className="flex flex-col gap-4">
      <ErrorAlert error={send.error} />
      <TextField label="Nome da barbearia" required minLength={2} maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
      <TextField label="Endereço na internet" required maxLength={40} value={subdomain}
        onChange={(e) => { setTouched(true); setForm({ ...form, subdomain: e.target.value.toLowerCase() }) }}
        error={errors.subdomain ?? (check.data && !check.data.data.available ? [check.data.data.message ?? 'Indisponível'] : undefined)}
        hint={check.data && !check.data.data.available ? undefined : hint} />
      <TextField label="Cidade (opcional)" maxLength={80} value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} error={errors.city} />
      <p className="text-sm text-muted">Sem cobrança nesta fase. Depois de aprovada, você cadastra unidades, serviços e convida a equipe.</p>
      <Button type="submit" loading={send.isPending} disabled={check.data?.data.available === false}>Enviar pedido de cadastro</Button>
    </form>
  )
}
