import { useMutation } from '@tanstack/react-query'
import { Building2, ChevronRight, Mail, Store } from 'lucide-react'
import { Link, Navigate, useNavigate } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { MyInvitation } from '../api/types'
import { useAppearanceSync, useMe, useRefreshMe } from '../auth/session'
import { useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { BrandMark, Button, Card, EmptyState } from '../components/ui'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

const startOf = (o: { id: string; start_path: string | null }) => `/o/${o.id}/${o.start_path ?? 'preferencias'}`

export function OrgPicker() {
  const me = useMe()
  const refreshMe = useRefreshMe()
  const navigate = useNavigate()
  const orgs = me.data?.organizations ?? []
  const invitations = me.data?.invitations ?? []
  useDocumentTitle('Escolha a barbearia')
  useAppearanceSync()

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
  if (orgs.length === 1 && invitations.length === 0 && !platformAdmin) return <Navigate to={startOf(orgs[0])} replace />
  // Conta só da Vixforge (sem barbearia nem convite): vai direto ao painel.
  if (platformAdmin && orgs.length === 0 && invitations.length === 0) return <Navigate to="/vixforge" replace />

  return (
    <main className="mx-auto flex min-h-dvh max-w-lg flex-col justify-center p-6">
      {confirmElement}
      <h1 className="text-2xl font-semibold tracking-tight text-ink">Olá, {me.data?.user.name.split(' ')[0]}!</h1>
      <p className="mb-6 mt-1 text-muted">
        {orgs.length > 0 ? 'Em qual barbearia você vai trabalhar agora?' : 'Veja seus convites abaixo.'}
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

      {orgs.length === 0 ? (
        invitations.length === 0 && (
          <EmptyState
            icon={<Store className="size-6" />}
            title="Você ainda não faz parte de nenhuma equipe"
            description="Peça ao responsável pela barbearia para enviar um convite ao seu e-mail."
          />
        )
      ) : (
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
