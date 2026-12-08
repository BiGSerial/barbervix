import { useMutation } from '@tanstack/react-query'
import { ArrowLeft, ShieldCheck } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useNavigate } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import { useAppearanceSync, useMe, useRefreshMe } from '../auth/session'
import { Credit } from '../components/shell/Credit'
import { Button, Card, ErrorAlert, TextField } from '../components/ui'
import { fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

export function ChangePasswordPage() {
  const me = useMe()
  const refresh = useRefreshMe()
  const navigate = useNavigate()
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })
  const mustChange = me.data?.user.must_change_password
  useDocumentTitle('Trocar senha')
  useAppearanceSync(me.data?.organizations[0]?.branding.palette)

  const change = useMutation({
    mutationFn: () => api.post('/auth/password', form),
    onSuccess: async () => {
      toast.success('Senha atualizada.')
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
    <main className="flex min-h-dvh flex-col items-center justify-center p-4">
      <Card className="w-full max-w-md p-6 sm:p-8">
        <form onSubmit={submit} className="flex flex-col gap-5">
          {!mustChange && (
            <button type="button" onClick={() => navigate(-1)} className="flex items-center gap-1 self-start text-sm font-medium text-muted hover:text-ink">
              <ArrowLeft className="size-4" aria-hidden /> Voltar
            </button>
          )}
          <div className="grid size-12 place-items-center rounded-2xl bg-brand-soft text-brand-text"><ShieldCheck className="size-6" aria-hidden /></div>
          <div>
            <h1 className="text-2xl font-semibold tracking-tight text-ink">{mustChange ? 'Crie sua senha' : 'Trocar senha'}</h1>
            <p className="mt-1 text-muted">
              {mustChange ? 'Você entrou com uma senha provisória. Escolha uma só sua para continuar.' : 'Use pelo menos 10 caracteres, com letras e números.'}
            </p>
          </div>
          <ErrorAlert error={change.error} />
          <TextField label={mustChange ? 'Senha provisória' : 'Senha atual'} type="password" autoComplete="current-password" required value={form.current_password} onChange={set('current_password')} error={errors.current_password} />
          <TextField label="Nova senha" type="password" autoComplete="new-password" required hint="Mínimo de 10 caracteres, com letras e números." value={form.password} onChange={set('password')} error={errors.password} />
          <TextField label="Repita a nova senha" type="password" autoComplete="new-password" required value={form.password_confirmation} onChange={set('password_confirmation')} />
          <Button type="submit" loading={change.isPending}>Salvar nova senha</Button>
        </form>
      </Card>
      <Credit className="mt-8" />
    </main>
  )
}
