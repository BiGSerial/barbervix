import { useMutation } from '@tanstack/react-query'
import { type FormEvent, useState } from 'react'
import { useNavigate } from 'react-router'
import { api } from '../api/client'
import { useMe, useRefreshMe } from '../auth/session'
import { Button, ErrorAlert, fieldErrors, TextField } from '../components/ui'

export function ChangePasswordPage() {
  const me = useMe()
  const refresh = useRefreshMe()
  const navigate = useNavigate()
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })

  const change = useMutation({
    mutationFn: () => api.post('/auth/password', form),
    onSuccess: async () => {
      await refresh()
      navigate('/', { replace: true })
    },
  })
  const errors = fieldErrors(change.error)
  const set = (key: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, [key]: e.target.value })

  const submit = (e: FormEvent) => {
    e.preventDefault()
    change.mutate()
  }

  return (
    <main className="flex min-h-screen items-center justify-center bg-brand-50 p-4">
      <form onSubmit={submit} className="flex w-full max-w-sm flex-col gap-4 rounded-2xl bg-white p-6 shadow">
        <h1 className="text-2xl font-semibold">Trocar senha</h1>
        {me.data?.user.must_change_password && (
          <p className="rounded-lg bg-amber-50 p-3 text-amber-900">Sua senha é provisória. Defina uma nova para continuar.</p>
        )}
        <ErrorAlert error={change.error} />
        <TextField label="Senha atual" type="password" autoComplete="current-password" required value={form.current_password} onChange={set('current_password')} error={errors.current_password} />
        <TextField label="Nova senha" type="password" autoComplete="new-password" required hint="Mínimo de 10 caracteres, com letras e números." value={form.password} onChange={set('password')} error={errors.password} />
        <TextField label="Confirme a nova senha" type="password" autoComplete="new-password" required value={form.password_confirmation} onChange={set('password_confirmation')} />
        <Button type="submit" disabled={change.isPending}>Salvar nova senha</Button>
      </form>
    </main>
  )
}
