import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode, SelectHTMLAttributes } from 'react'
import { useId } from 'react'
import { ApiError } from '../api/client'

export function Button({
  variant = 'primary',
  className = '',
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: 'primary' | 'secondary' | 'danger' }) {
  const styles = {
    primary: 'bg-brand-600 text-white hover:bg-brand-700',
    secondary: 'bg-white text-gray-900 border border-gray-300 hover:bg-gray-50',
    danger: 'bg-white text-red-700 border border-red-300 hover:bg-red-50',
  }[variant]
  return (
    <button
      className={`inline-flex min-h-11 items-center justify-center rounded-lg px-4 font-medium disabled:opacity-50 ${styles} ${className}`}
      {...props}
    />
  )
}

type FieldProps = { label: string; error?: string[]; hint?: string }

export function TextField({ label, error, hint, ...props }: FieldProps & InputHTMLAttributes<HTMLInputElement>) {
  const id = useId()
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-sm font-medium text-gray-800">{label}</label>
      <input
        id={id}
        aria-invalid={!!error}
        aria-describedby={error ? `${id}-err` : hint ? `${id}-hint` : undefined}
        className="min-h-11 rounded-lg border border-gray-300 px-3 text-base aria-invalid:border-red-600"
        {...props}
      />
      {hint && !error && <p id={`${id}-hint`} className="text-sm text-gray-600">{hint}</p>}
      {error && <p id={`${id}-err`} className="text-sm text-red-700">{error.join(' ')}</p>}
    </div>
  )
}

export function SelectField({ label, error, children, ...props }: FieldProps & SelectHTMLAttributes<HTMLSelectElement>) {
  const id = useId()
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-sm font-medium text-gray-800">{label}</label>
      <select
        id={id}
        aria-invalid={!!error}
        className="min-h-11 rounded-lg border border-gray-300 bg-white px-3 text-base"
        {...props}
      >
        {children}
      </select>
      {error && <p className="text-sm text-red-700">{error.join(' ')}</p>}
    </div>
  )
}

/** Mensagem de erro vinda do servidor (texto já pronto para o usuário). */
export function ErrorAlert({ error }: { error: unknown }) {
  if (!error) return null
  const message = error instanceof ApiError ? error.message : 'Erro inesperado. Tente novamente.'
  return (
    <div role="alert" className="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800">
      {message}
    </div>
  )
}

export function fieldErrors(error: unknown): Record<string, string[]> {
  return error instanceof ApiError ? error.fields : {}
}

export function PageHeader({ title, action }: { title: string; action?: ReactNode }) {
  return (
    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
      <h1 className="text-2xl font-semibold text-gray-900">{title}</h1>
      {action}
    </div>
  )
}

export function Loading() {
  return <p role="status" className="p-6 text-gray-600">Carregando…</p>
}

export function StatusBadge({ active, labels }: { active: boolean; labels: [string, string] }) {
  return (
    <span className={`rounded-full px-2 py-0.5 text-sm ${active ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-700'}`}>
      {active ? labels[0] : labels[1]}
    </span>
  )
}
