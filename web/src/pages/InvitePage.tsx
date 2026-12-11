import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, MailX, UserPlus } from 'lucide-react'
import { type FormEvent, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { api } from '../api/client'
import type { PublicInvitation } from '../api/types'
import { useMe, useRefreshMe } from '../auth/session'
import { useConfirm } from '../components/overlay'
import { Credit } from '../components/shell/Credit'
import { BrandMark, Button, ErrorAlert, Loading, TextField } from '../components/ui'
import { applyPalette } from '../lib/appearance'
import { fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

const closedText: Record<string, { title: string; body: string }> = {
  expired: { title: 'Este convite venceu', body: 'Peça à barbearia para reenviar o convite.' },
  accepted: { title: 'Este convite já foi aceito', body: 'Entre no BarberVix com a sua conta.' },
  declined: { title: 'Você recusou este convite', body: 'Se mudou de ideia, peça um novo convite à barbearia.' },
  revoked: { title: 'Este convite foi cancelado', body: 'Fale com a barbearia se achar que é um engano.' },
}

/**
 * Convite de equipe aberto pelo link do e-mail (1.1c). A tela só mostra o que o
 * servidor responde: quem aceita, se a conta existe e se o convite vale são regras dele.
 */
export function InvitePage() {
  const { token = '' } = useParams()
  const me = useMe()
  const refreshMe = useRefreshMe()
  const client = useQueryClient()
  const navigate = useNavigate()
  const key = ['public-invite', token, me.data?.user.id ?? null]
  const info = useQuery({
    queryKey: key,
    queryFn: () => api.get<{ data: PublicInvitation }>(`/public/invitations/${encodeURIComponent(token)}`),
    retry: false,
    enabled: !me.isPending,
  })
  const data = info.data?.data
  useDocumentTitle(data ? `Convite · ${data.organization.name}` : 'Convite')
  useEffect(() => { if (data) applyPalette(data.organization.branding.palette) }, [data])

  const [form, setForm] = useState({ password: '', password_confirmation: '' })
  const [name, setName] = useState<string | null>(null) // null = ainda não mexeu: usa o nome do convite
  const enter = async (orgId: string) => {
    await refreshMe()
    navigate(`/o/${orgId}`, { replace: true })
  }

  const accept = useMutation({
    mutationFn: () => api.post<{ data: { organization_id: string } }>(`/invitations/${encodeURIComponent(token)}/accept`),
    onSuccess: (res) => enter(res.data.organization_id),
  })
  const register = useMutation({
    mutationFn: () => api.post<{ data: { organization_id: string } }>(`/public/invitations/${encodeURIComponent(token)}/register`, {
      ...form, name: (name ?? data?.name ?? '').trim(),
    }),
    onSuccess: (res) => enter(res.data.organization_id),
  })
  const decline = useMutation({
    mutationFn: () => api.post(`/public/invitations/${encodeURIComponent(token)}/decline`),
    onSuccess: () => client.invalidateQueries({ queryKey: key }),
  })
  const logout = useMutation({
    mutationFn: () => api.post('/auth/logout'),
    onSettled: async () => {
      client.removeQueries({ queryKey: ['me'] })
      await refreshMe()
    },
  })

  const errors = fieldErrors(register.error)
  const submit = (e: FormEvent) => {
    e.preventDefault()
    register.mutate()
  }

  const closed = data && data.status !== 'pending' ? closedText[data.status] : null
  const busy = accept.isPending || register.isPending || decline.isPending
  const [confirm, confirmElement] = useConfirm()
  const askDecline = async () => {
    if (await confirm({ title: 'Recusar o convite?', confirmLabel: 'Recusar convite',
      description: `Este link deixa de valer. Para entrar na equipe da ${data?.organization.name ?? 'barbearia'} depois, você vai precisar pedir um novo convite.` })) decline.mutate()
  }

  return (
    <div className="flex min-h-dvh flex-col bg-bg">
      {confirmElement}
      <header className="barber-stripes h-2" aria-hidden />
      <main className="mx-auto flex w-full max-w-md flex-1 flex-col gap-6 px-5 py-10">
        {me.isPending || info.isPending ? <Loading /> : info.error ? (
          <div className="flex flex-col items-center gap-3 text-center">
            <MailX className="size-12 text-muted" aria-hidden />
            <h1 className="text-2xl font-semibold text-ink">Convite não encontrado</h1>
            <p className="text-muted">Confira se o link está completo ou peça um novo convite à barbearia.</p>
          </div>
        ) : data && (
          <>
            <div className="flex items-center gap-4">
              <BrandMark name={data.organization.branding.display_name} logoUrl={null} size="lg" />
              <div className="min-w-0">
                <p className="text-sm font-semibold uppercase tracking-wide text-brand-text">{data.organization.name}</p>
                <h1 className="text-2xl font-semibold text-ink">Convite para a equipe</h1>
              </div>
            </div>

            {closed ? (
              <div role="status" className="rounded-3xl bg-surface-2 p-6 text-center">
                <p className="text-xl font-semibold text-ink">{closed.title}</p>
                <p className="mt-2 text-muted">{closed.body}</p>
                <Link to="/entrar" className="mt-4 inline-block font-semibold text-brand-text underline">Ir para o BarberVix</Link>
              </div>
            ) : (
              <>
                <p className="text-lg text-ink">
                  Olá, <strong>{data.name.split(' ')[0]}</strong>! A <strong>{data.organization.name}</strong> convidou você para a
                  equipe como <strong>{data.role.name}</strong>.
                </p>
                <p className="-mt-3 flex items-center gap-2 text-sm text-muted">
                  <CalendarClock className="size-4" aria-hidden />
                  Para {data.email_masked} · vale até {new Date(data.expires_at).toLocaleDateString('pt-BR')}
                </p>

                <ErrorAlert error={accept.error ?? decline.error} />

                {data.signed_in_as_invitee ? (
                  <div className="flex flex-col gap-3">
                    <Button icon={<UserPlus className="size-5" aria-hidden />} loading={accept.isPending} disabled={busy} onClick={() => accept.mutate()}>
                      Aceitar convite
                    </Button>
                    <Button variant="ghost" disabled={busy} onClick={() => void askDecline()}>Recusar</Button>
                  </div>
                ) : me.data ? (
                  <div className="rounded-2xl border border-line bg-surface p-5">
                    <p className="text-ink">Você está conectado(a) como <strong>{me.data.user.name}</strong>, mas este convite é para outro e-mail.</p>
                    <Button className="mt-4 w-full" variant="secondary" loading={logout.isPending} onClick={() => logout.mutate()}>
                      Sair e entrar com a conta certa
                    </Button>
                  </div>
                ) : data.account_exists ? (
                  <div className="flex flex-col gap-3">
                    <p className="text-muted">Você já tem conta no BarberVix. Entre com ela para aceitar.</p>
                    <Button onClick={() => navigate('/entrar', { state: { from: `/convite/${token}` } })}>Entrar para aceitar</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => void askDecline()}>Recusar</Button>
                  </div>
                ) : (
                  <form onSubmit={submit} className="flex flex-col gap-[var(--gap)] rounded-2xl border border-line bg-surface p-5">
                    <p className="font-semibold text-ink">Crie seu acesso</p>
                    <ErrorAlert error={register.error} />
                    <TextField label="Seu nome" required autoComplete="name" value={name ?? data.name}
                      onChange={(e) => setName(e.target.value)} error={errors.name} />
                    <TextField label="Senha" type="password" required autoComplete="new-password" value={form.password}
                      onChange={(e) => setForm({ ...form, password: e.target.value })} error={errors.password}
                      hint="Pelo menos 10 caracteres, com letras e números." />
                    <TextField label="Repita a senha" type="password" required autoComplete="new-password" value={form.password_confirmation}
                      onChange={(e) => setForm({ ...form, password_confirmation: e.target.value })} />
                    <Button type="submit" loading={register.isPending} disabled={busy}>Criar conta e entrar</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => void askDecline()}>Recusar convite</Button>
                  </form>
                )}
              </>
            )}
          </>
        )}
        <Credit className="mt-auto text-center" />
      </main>
    </div>
  )
}
