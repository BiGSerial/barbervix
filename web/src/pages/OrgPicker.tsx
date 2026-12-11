import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Building2, ChevronRight, Hand, LogOut, Mail } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { MyInvitation, MyRequests } from '../api/types'
import { useAppearanceSync, useLogout, useMe, useRefreshMe } from '../auth/session'
import { useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { Badge, BrandMark, Button, Card, ErrorAlert, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { useHost } from '../lib/host'

const startOf = (o: { id: string; start_path: string | null }) => `/o/${o.id}/${o.start_path ?? 'preferencias'}`

export function OrgPicker() {
  const me = useMe()
  const refreshMe = useRefreshMe()
  const navigate = useNavigate()
  const orgs = me.data?.organizations ?? []
  const invitations = me.data?.invitations ?? []
  const host = useHost()
  const logout = useLogout()
  const atBarbershop = host.data?.kind === 'tenant'
  useDocumentTitle(atBarbershop ? (host.data?.name ?? 'Barbearia') : 'Escolha a barbearia')
  useAppearanceSync()
  // Pedidos da própria pessoa para entrar numa equipe (1.37); no endereço da barbearia, só os dela.
  const requests = useQuery({ queryKey: ['me', 'requests'], queryFn: () => api.get<{ data: MyRequests }>('/me/requests') })
  const pending = requests.data?.data.join_requests.filter((r) => r.status === 'pending').length ?? 0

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

  // No endereço da barbearia (ou com uma barbearia só), vai direto para ela.
  const platformAdmin = me.data?.user.platform_admin === true
  if (orgs.length === 1 && invitations.length === 0 && (atBarbershop || !platformAdmin)) return <Navigate to={startOf(orgs[0])} replace />
  // Endereço do BarberVix: a equipe BarberVix vai ao painel de clientes.
  if (platformAdmin && orgs.length === 0 && invitations.length === 0) return <Navigate to="/vixforge" replace />
  const canRequest = requests.data?.data.can_request === true && pending === 0 && invitations.length === 0

  return (
    <main className="mx-auto flex min-h-dvh max-w-lg flex-col justify-center p-6">
      {confirmElement}
      <h1 className="text-2xl font-semibold tracking-tight text-ink">Olá, {me.data?.user.name.split(' ')[0]}!</h1>
      <p className="mb-6 mt-1 text-muted">
        {orgs.length > 0 ? 'Em qual barbearia você vai trabalhar agora?'
          : invitations.length > 0 ? 'Veja seus convites abaixo.'
            : pending > 0 ? 'Seu pedido foi enviado. Você recebe um e-mail quando a gerência responder.'
              : atBarbershop ? `Você ainda não faz parte da equipe da ${host.data?.name}.`
                : 'Esta conta não tem barbearia neste endereço. Entre pelo endereço da barbearia em que você trabalha.'}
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
        canRequest && (
          <Card className="p-5">
            <div className="flex items-center gap-4">
              <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Hand className="size-5" aria-hidden /></span>
              <span className="min-w-0 flex-1">
                <span className="block font-semibold text-ink">Pedir para entrar na equipe</span>
                <span className="block text-sm text-muted">A gerência aceita e escolhe o que você vê.</span>
              </span>
            </div>
            <div className="mt-4 border-t border-line pt-4"><JoinForm askAddress={!atBarbershop} /></div>
          </Card>
        )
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
        </>
      )}
      {platformAdmin && (
        <Link to="/vixforge" className="mt-6 block">
          <Card className="flex items-center gap-4 border-dashed p-4 transition hover:border-brand-text">
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-surface-2 text-ink"><Building2 className="size-5" aria-hidden /></span>
            <span className="min-w-0 flex-1">
              <span className="block font-semibold text-ink">Painel BarberVix</span>
              <span className="block text-sm text-muted">Clientes e barbearias</span>
            </span>
            <ChevronRight className="size-5 text-muted" aria-hidden />
          </Card>
        </Link>
      )}
      <button type="button" onClick={() => logout.mutate()} className="mx-auto mt-8 inline-flex items-center gap-2 text-sm font-medium text-muted hover:text-ink">
        <LogOut className="size-4" aria-hidden /> Sair desta conta
      </button>
      <Credit className="mt-10 text-center" />
    </main>
  )
}

/** Pedidos em andamento ou recusados há pouco, com o motivo. */
function RequestList({ data }: { data: MyRequests }) {
  const client = useQueryClient()
  const [confirm, confirmElement] = useConfirm()
  const cancel = useMutation({
    mutationFn: (id: string) => api.post<{ data: MyRequests }>(`/me/join-requests/${id}/cancel`),
    onSuccess: (res) => {
      client.setQueryData(['me', 'requests'], res)
      toast.success('Pedido cancelado.')
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const ask = async (id: string, name: string) => {
    if (await confirm({ title: `Cancelar o pedido para a ${name}?`, confirmLabel: 'Cancelar pedido',
      description: 'O pedido some da lista de quem ia responder. Se mudar de ideia, faça um novo.' })) cancel.mutate(id)
  }
  if (data.join_requests.length === 0) return null

  return (
    <section aria-labelledby="meus-pedidos" className="mb-6">
      {confirmElement}
      <h2 id="meus-pedidos" className="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">Seus pedidos</h2>
      <ul className="flex flex-col gap-3">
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
                <Button className="mt-3" size="sm" variant="ghost" disabled={cancel.isPending} onClick={() => void ask(r.id, r.organization.name)}>Cancelar pedido</Button>
              )}
            </Card>
          </li>
        ))}
      </ul>
    </section>
  )
}

/** No endereço da barbearia o pedido vai para ela; o endereço digitado só vale fora dele (desenvolvimento). */
function JoinForm({ askAddress }: { askAddress: boolean }) {
  const client = useQueryClient()
  const [address, setAddress] = useState('')
  const [message, setMessage] = useState('')
  const send = useMutation({
    mutationFn: () => api.post<{ data: MyRequests }>('/me/join-requests', { ...(askAddress ? { address: address.trim() } : {}), message: message.trim() || null }),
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
      {askAddress && (
        <TextField label="Endereço da barbearia" required value={address} onChange={(e) => setAddress(e.target.value)} error={errors.address}
          hint="Peça o endereço à barbearia. Pode digitar só o nome, antes do ponto." />
      )}
      <TextField label="Recado (opcional)" maxLength={200} value={message} onChange={(e) => setMessage(e.target.value)} error={errors.message}
        placeholder="Ex.: Sou o Bruno, começo na segunda." />
      <Button type="submit" loading={send.isPending}>Enviar pedido</Button>
    </form>
  )
}
