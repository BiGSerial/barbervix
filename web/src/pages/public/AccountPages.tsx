import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, MailCheck, Scissors, Store } from 'lucide-react'
import { type FormEvent, useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { api } from '../../api/client'
import { Button, ErrorAlert, Loading, TextField } from '../../components/ui'
import { fieldErrors } from '../../lib/errors'
import { useDocumentTitle } from '../../lib/hooks'
import { AccountShell } from './shared'

type Intent = 'professional' | 'barbershop'

/** /cadastro — conta própria (profissional ou dono de barbearia). A conta só nasce ao confirmar o e-mail. */
export function SignupPage() {
  const [params] = useSearchParams()
  const [intent, setIntent] = useState<Intent>(params.get('perfil') === 'barbearia' ? 'barbershop' : 'professional')
  const site = params.get('barbearia')
  const [form, setForm] = useState({ name: '', email: '', password: '', accept_terms: false })
  useDocumentTitle('Criar conta')
  const send = useMutation({
    mutationFn: () => api.post<{ data: { message: string } }>('/auth/signup', { ...form, intent, site }),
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

  return (
    <AccountShell title="Criar conta" description="Uma conta sua, para usar em uma ou várias barbearias.">
      <form onSubmit={submit} className="flex flex-col gap-4">
        <fieldset className="grid grid-cols-2 gap-2">
          <legend className="mb-2 text-sm font-medium text-ink">Você é</legend>
          {([['professional', 'Profissional', Scissors], ['barbershop', 'Dono de barbearia', Store]] as const).map(([value, label, Icon]) => (
            <label key={value} className={`flex cursor-pointer flex-col items-center gap-2 rounded-2xl border p-4 text-center font-semibold transition ${intent === value ? 'border-brand bg-brand-soft text-brand-text' : 'border-line bg-surface text-ink hover:border-brand-text'}`}>
              <input type="radio" name="intent" value={value} checked={intent === value} onChange={() => setIntent(value)} className="sr-only" />
              <Icon className="size-6" aria-hidden />{label}
            </label>
          ))}
        </fieldset>
        {site && intent === 'professional' && <p className="rounded-xl bg-surface-2 p-3 text-sm text-ink">Depois de confirmar, você já pede para entrar na equipe de <strong>{site}</strong>.</p>}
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
    mutationFn: () => api.post<{ data: { intent: Intent; site: string | null } }>('/auth/signup/confirm', { token }),
    onSuccess: async (res) => {
      await client.invalidateQueries({ queryKey: ['me'] })
      const { intent, site } = res.data
      navigate(intent === 'barbershop' ? '/?pedido=barbearia' : site ? `/?barbearia=${encodeURIComponent(site)}` : '/', { replace: true })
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
  const navigate = useNavigate()
  const client = useQueryClient()
  const [password, setPassword] = useState('')
  const [repeat, setRepeat] = useState('')
  useDocumentTitle('Nova senha')
  const reset = useMutation({
    mutationFn: () => api.post('/auth/reset-password', { token, password }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ['me'] })
      navigate('/', { replace: true })
    },
  })
  const mismatch = repeat !== '' && repeat !== password
  const errors = fieldErrors(reset.error)
  return (
    <AccountShell title="Criar nova senha">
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
