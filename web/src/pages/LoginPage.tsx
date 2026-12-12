import { useMutation } from '@tanstack/react-query'
import { Eye, EyeOff } from 'lucide-react'
import { type FormEvent, useEffect, useState } from 'react'
import { Link, Navigate, useLocation, useNavigate } from 'react-router'
import { api } from '../api/client'
import { useMe, useRefreshMe } from '../auth/session'
import { BarberVixLogo } from '../components/shell/BarberVixLogo'
import { Credit } from '../components/shell/Credit'
import { Button, ErrorAlert, TextField } from '../components/ui'
import { applyAppearance, cachedAppearance } from '../lib/appearance'
import { useDocumentTitle } from '../lib/hooks'
import { useHost } from '../lib/host'

export function LoginPage() {
  const me = useMe()
  const refresh = useRefreshMe()
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: string } | null)?.from
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const host = useHost().data
  const atPlatform = host?.kind === 'platform'
  const atBarbershop = host?.kind === 'tenant'
  useDocumentTitle(atBarbershop && host.name ? `Entrar · ${host.name}` : 'Entrar')

  // Mantém a aparência do último acesso neste aparelho (tema e cor da barbearia).
  useEffect(() => {
    const cached = cachedAppearance()
    if (cached) applyAppearance(cached)
  }, [])

  const login = useMutation({
    mutationFn: () => api.post<{ data: { must_change_password: boolean } }>('/auth/login', { email, password }),
    onSuccess: async (res) => {
      await refresh()
      navigate(res.data.must_change_password ? '/trocar-senha' : from ?? '/', { replace: true })
    },
  })

  if (me.data) return <Navigate to="/" replace />

  const submit = (e: FormEvent) => {
    e.preventDefault()
    login.mutate()
  }

  return (
    <main className="grid min-h-dvh lg:grid-cols-[1.1fr_1fr]">
      <section className="relative hidden flex-col overflow-hidden bg-bvx-black text-bvx-cream lg:flex">
        <div aria-hidden className="absolute inset-0 bg-[radial-gradient(ellipse_at_50%_38%,rgb(245_233_211/0.14),transparent_62%)]" />
        <div className="relative flex flex-1 flex-col items-center justify-center gap-10 p-12 text-center">
          <BarberVixLogo className="w-full max-w-md drop-shadow-[0_0_40px_rgb(245_233_211/0.15)]" wordmarkClassName="text-6xl" />
          <div className="max-w-md">
            <p className="font-display text-3xl font-semibold leading-tight">Sua barbearia organizada, do agendamento ao caixa.</p>
            <p className="mt-3 text-bvx-cream/70">Agenda, fila de chegada e equipe no mesmo lugar, no celular ou no computador.</p>
          </div>
        </div>
        <div className="relative flex items-center justify-between px-12 pb-8 text-sm text-bvx-cream/60">
          <span>por <span className="font-medium text-bvx-copper">Vixforge Softwares</span></span>
        </div>
        <div aria-hidden className="barber-stripes relative h-2.5" />
      </section>

      <section className="flex flex-col">
        <div className="flex flex-col items-center bg-bvx-black pt-8 lg:hidden">
          <BarberVixLogo className="w-52" wordmarkClassName="text-4xl" />
          <div aria-hidden className="barber-stripes mt-6 h-2 w-full" />
        </div>
        <div className="flex flex-1 flex-col items-center justify-center p-6">
        <form onSubmit={submit} className="flex w-full max-w-sm flex-col gap-5">
          <div>
            {atBarbershop && host.name && <p className="text-sm font-semibold uppercase tracking-[0.18em] text-brand-text">{host.name}</p>}
            <h1 className="text-3xl font-semibold tracking-tight text-ink">{atPlatform ? 'Equipe BarberVix' : 'Bem-vindo de volta'}</h1>
            <p className="mt-1 text-muted">{atPlatform ? 'Entrada do painel de clientes.' : 'Entre com seu e-mail e senha.'}</p>
          </div>
          <ErrorAlert error={login.error} />
          <TextField label="E-mail" type="email" autoComplete="username" required autoFocus value={email} onChange={(e) => setEmail(e.target.value)} />
          <div className="relative">
            <TextField
              label="Senha"
              type={showPassword ? 'text' : 'password'}
              autoComplete="current-password"
              required
              value={password}
              onChange={(e) => setPassword(e.target.value)}
            />
            <button
              type="button"
              onClick={() => setShowPassword((s) => !s)}
              aria-label={showPassword ? 'Esconder senha' : 'Mostrar senha'}
              aria-pressed={showPassword}
              className="absolute bottom-0 right-0 grid size-[var(--control-h)] place-items-center text-muted hover:text-ink"
            >
              {showPassword ? <EyeOff className="size-5" /> : <Eye className="size-5" />}
            </button>
          </div>
          <Button type="submit" loading={login.isPending} className="mt-1">Entrar</Button>
          <Link to="/esqueci-senha" className="text-sm font-medium text-brand-text hover:underline">Esqueci minha senha</Link>
          {atPlatform ? (
            <p className="border-t border-line pt-4 text-sm text-muted">
              Dono ou equipe de barbearia? Entre pelo endereço da sua barbearia (ex.: suabarbearia.barbervix.com.br).
            </p>
          ) : (
            <p className="border-t border-line pt-4 text-sm text-muted">
              Trabalha aqui e ainda não tem conta? <Link to="/cadastro" className="font-medium text-brand-text hover:underline">Criar conta</Link>
            </p>
          )}
        </form>
        <Credit className="mt-12 lg:hidden" />
        </div>
      </section>
    </main>
  )
}
