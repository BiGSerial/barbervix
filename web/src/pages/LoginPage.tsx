import { useMutation } from '@tanstack/react-query'
import { type FormEvent, useState } from 'react'
import { Navigate, useNavigate } from 'react-router'
import { api } from '../api/client'
import { useMe, useRefreshMe } from '../auth/session'
import { Button, ErrorAlert, TextField } from '../components/ui'

export function LoginPage() {
  const me = useMe()
  const refresh = useRefreshMe()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')

  const login = useMutation({
    mutationFn: () => api.post<{ data: { must_change_password: boolean } }>('/auth/login', { email, password }),
    onSuccess: async (res) => {
      await refresh()
      navigate(res.data.must_change_password ? '/trocar-senha' : '/', { replace: true })
    },
  })

  if (me.data) return <Navigate to="/" replace />

  const submit = (e: FormEvent) => {
    e.preventDefault()
    login.mutate()
  }

  return (
    <main className="flex min-h-screen items-center justify-center bg-brand-50 p-4">
      <form onSubmit={submit} className="flex w-full max-w-sm flex-col gap-4 rounded-2xl bg-white p-6 shadow">
        <h1 className="text-2xl font-semibold">BarberVix</h1>
        <p className="text-gray-700">Acesso da equipe</p>
        <ErrorAlert error={login.error} />
        <TextField label="E-mail" type="email" autoComplete="username" required value={email} onChange={(e) => setEmail(e.target.value)} />
        <TextField label="Senha" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
        <Button type="submit" disabled={login.isPending}>{login.isPending ? 'Entrando…' : 'Entrar'}</Button>
      </form>
    </main>
  )
}
