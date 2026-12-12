import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, MailCheck } from 'lucide-react'
import { type FormEvent, useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { api } from '../../api/client'
import { Button, ErrorAlert, Loading, TextField } from '../../components/ui'
import { fieldErrors } from '../../lib/errors'
import { useDocumentTitle } from '../../lib/hooks'
import { useHost } from '../../lib/host'
import { AccountShell } from './shared'

/**
 * /cadastro — conta própria do profissional, criada na página da barbearia em que ele quer trabalhar
 * (A1). Confirmado o e-mail, o pedido para entrar na equipe já vai para a gerência. No endereço do
 * BarberVix não há cadastro: o dono é criado pela BarberVix.
 */
export function SignupPage() {
  const [params] = useSearchParams()
  const host = useHost()
  const site = host.data?.kind === 'tenant' ? host.data.subdomain : params.get('barbearia')
  const name = host.data?.kind === 'tenant' ? host.data.name : site
  const [form, setForm] = useState({ name: '', email: '', password: '', accept_terms: false })
  useDocumentTitle('Criar conta')
  const send = useMutation({
    mutationFn: () => api.post<{ data: { message: string } }>('/auth/signup', { ...form, site }),
  })
  const errors = fieldErrors(send.error)
  const submit = (e: FormEvent) => { e.preventDefault(); send.mutate() }

  if (send.isSuccess) {
    return (
      <AccountShell title="Confira seu e-mail" description={send.data.data.message}>
        <div className="flex flex-col items-center gap-4 rounded-3xl border border-line bg-surface p-8 text-center shadow-card">
          <MailCheck className="size-14 text-brand-text" aria-hidden />
          <p className="text-ink">Mandamos um link para <strong>{form.email}</strong>. Ele vale por 24 horas.</p>
          <p className="text-sm text-muted">Não chegou? Veja a caixa de spam ou <button type="button" className="font-semibold text-brand-text hover:underline" onClick={() => send.reset()}>tente de novo</button>.</p>
        </div>
      </AccountShell>
    )
  }

  if (host.isPending) return <AccountShell title="Criar conta"><Loading /></AccountShell>
  if (!site) {
    return (
      <AccountShell title="Criar conta" description="A conta de profissional é criada pela página da barbearia em que você trabalha.">
        <p className="rounded-xl bg-surface-2 p-4 text-ink">Peça o endereço à barbearia (ex.: suabarbearia.barbervix.com.br), abra a página dela e use “Trabalha aqui? Peça para entrar na equipe”.</p>
        <Link to="/" className="mt-4 inline-block font-semibold text-brand-text hover:underline">Voltar</Link>
      </AccountShell>
    )
  }

  return (
    <AccountShell title="Criar conta de profissional" description="Uma conta sua. Serve nesta e em outras barbearias que usam o BarberVix.">
      <form onSubmit={submit} className="flex flex-col gap-4">
        <p className="rounded-xl bg-surface-2 p-3 text-sm text-ink">Depois de confirmar o e-mail, o pedido para entrar na equipe da <strong>{name}</strong> vai direto para a gerência.</p>
        <ErrorAlert error={send.error} />
        <TextField label="Seu nome" autoComplete="name" required minLength={2} maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
        <TextField label="E-mail" type="email" autoComplete="email" required maxLength={254} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} error={errors.email} />
        <TextField label="Senha" type="password" autoComplete="new-password" required minLength={10} maxLength={200} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} error={errors.password} hint="No mínimo 10 caracteres, com letras e números." />
        <label className="flex items-start gap-3 rounded-xl bg-surface-2 p-3 text-sm text-ink">
          <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" required checked={form.accept_terms} onChange={(e) => setForm({ ...form, accept_terms: e.target.checked })} />
          <span>Autorizo o BarberVix a usar meu nome e e-mail para criar e manter a minha conta e para os avisos dela. As barbearias em que eu entrar veem meu nome e e-mail.</span>
        </label>
        <Button type="submit" loading={send.isPending}>Criar conta</Button>
        <p className="text-center text-sm text-muted">Já tem conta? <Link to="/entrar" className="font-semibold text-brand-text hover:underline">Entrar</Link></p>
      </form>
    </AccountShell>
  )
}

/** Executa uma ação de link uma vez só (o StrictMode monta duas vezes; o link é de uso único). */
function useOnce(run: () => void) {
  const done = useRef(false)
  useEffect(() => {
    if (done.current) return
    done.current = true
    run()
  }, [run])
}

/** /confirmar-conta/:token — cria a conta, entra e leva ao próximo passo. */
export function ConfirmAccountPage() {
  const { token = '' } = useParams()
  const navigate = useNavigate()
  const client = useQueryClient()
  useDocumentTitle('Confirmar conta')
  const confirm = useMutation({
    mutationFn: () => api.post<{ data: { join_requested: boolean } }>('/auth/signup/confirm', { token }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ['me'] })
      navigate('/', { replace: true })
    },
  })
  useOnce(confirm.mutate)
  return (
    <AccountShell title="Confirmando seu e-mail">
      {confirm.isError ? (
        <div className="flex flex-col gap-4">
          <ErrorAlert error={confirm.error} />
          <Link to="/cadastro" className="font-semibold text-brand-text hover:underline">Fazer o cadastro de novo</Link>
        </div>
      ) : <Loading />}
    </AccountShell>
  )
}

/** /esqueci-senha */
export function ForgotPasswordPage() {
  const [email, setEmail] = useState('')
  useDocumentTitle('Esqueci minha senha')
  const send = useMutation({ mutationFn: () => api.post<{ data: { message: string } }>('/auth/forgot-password', { email }) })
  return (
    <AccountShell title="Esqueci minha senha" description="Informe o e-mail da sua conta. Mandamos um link para criar uma senha nova.">
      {send.isSuccess ? (
        <div role="status" className="flex flex-col items-center gap-4 rounded-3xl border border-line bg-surface p-8 text-center shadow-card">
          <MailCheck className="size-14 text-brand-text" aria-hidden />
          <p className="text-ink">{send.data.data.message}</p>
          <p className="text-sm text-muted">O link vale por 60 minutos. Veja também a caixa de spam.</p>
        </div>
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); send.mutate() }} className="flex flex-col gap-4">
          <ErrorAlert error={send.error} />
          <TextField label="E-mail" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
          <Button type="submit" loading={send.isPending}>Enviar link</Button>
          <Link to="/entrar" className="text-center text-sm font-semibold text-brand-text hover:underline">Voltar para entrar</Link>
        </form>
      )}
    </AccountShell>
  )
}

/** /nova-senha/:token */
export function ResetPasswordPage() {
  const { token = '' } = useParams()
  const [params] = useSearchParams()
  const first = params.get('primeira') === '1' // primeira senha do dono criado pela BarberVix (P2)
  const navigate = useNavigate()
  const client = useQueryClient()
  const [password, setPassword] = useState('')
  const [repeat, setRepeat] = useState('')
  useDocumentTitle(first ? 'Criar minha senha' : 'Nova senha')
  const reset = useMutation({
    mutationFn: () => api.post<{ data: { signed_in: boolean } }>('/auth/reset-password', { token, password }),
    onSuccess: async (res) => {
      await client.invalidateQueries({ queryKey: ['me'] })
      if (res.data.signed_in) navigate('/', { replace: true })
    },
  })
  if (reset.isSuccess && !reset.data.data.signed_in) {
    return (
      <AccountShell title="Senha criada">
        <p className="rounded-xl bg-surface-2 p-4 text-ink">Pronto. Agora entre pelo endereço da sua barbearia (ex.: suabarbearia.barbervix.com.br) com o e-mail e a senha nova.</p>
      </AccountShell>
    )
  }
  const mismatch = repeat !== '' && repeat !== password
  const errors = fieldErrors(reset.error)
  return (
    <AccountShell title={first ? 'Criar minha senha' : 'Criar nova senha'} description={first ? 'Esta é a senha que você vai usar para entrar na sua barbearia.' : undefined}>
      <form onSubmit={(e) => { e.preventDefault(); if (!mismatch) reset.mutate() }} className="flex flex-col gap-4">
        <ErrorAlert error={reset.error} />
        <TextField label="Nova senha" type="password" autoComplete="new-password" required minLength={10} value={password} onChange={(e) => setPassword(e.target.value)} error={errors.password} hint="No mínimo 10 caracteres, com letras e números." />
        <TextField label="Repita a senha" type="password" autoComplete="new-password" required value={repeat} onChange={(e) => setRepeat(e.target.value)} error={mismatch ? ['As senhas não são iguais.'] : undefined} />
        <Button type="submit" loading={reset.isPending} icon={<CheckCircle2 className="size-5" />}>Salvar e entrar</Button>
        {reset.isError && <Link to="/esqueci-senha" className="text-center text-sm font-semibold text-brand-text hover:underline">Pedir um link novo</Link>}
      </form>
    </AccountShell>
  )
}
