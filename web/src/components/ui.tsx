import { AlertCircle, Loader2 } from 'lucide-react'
import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode, SelectHTMLAttributes } from 'react'
import { useId } from 'react'
import { cx } from '../lib/cx'
import { errorMessage } from '../lib/errors'
import { initials } from '../lib/format'

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger'
  size?: 'md' | 'sm' | 'icon'
  loading?: boolean
  icon?: ReactNode
}

export function Button({ variant = 'primary', size = 'md', loading, icon, className, children, disabled, ...props }: ButtonProps) {
  const styles = {
    primary: 'bg-brand text-on-brand hover:bg-brand-hover shadow-sm',
    secondary: 'bg-surface text-ink border border-line hover:bg-surface-2',
    ghost: 'text-ink hover:bg-surface-2',
    danger: 'bg-surface text-danger border border-line hover:bg-danger-soft',
  }[variant]
  const sizes = {
    md: 'min-h-[var(--control-h)] px-4 gap-2',
    sm: 'min-h-9 px-3 gap-1.5 text-sm',
    icon: 'size-[var(--control-h)] justify-center',
  }[size]
  return (
    <button
      className={cx(
        'inline-flex shrink-0 items-center justify-center rounded-xl font-medium transition active:scale-[0.98]',
        'disabled:pointer-events-none disabled:opacity-50',
        styles,
        sizes,
        className,
      )}
      disabled={disabled || loading}
      aria-busy={loading || undefined}
      {...props}
    >
      {loading ? <Loader2 className="size-4 animate-spin" aria-hidden /> : icon}
      {children}
    </button>
  )
}

type FieldProps = { label: string; error?: string[]; hint?: ReactNode; className?: string }

const controlClass =
  'min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface px-3 text-base text-ink placeholder:text-muted ' +
  'transition focus:border-brand-text aria-invalid:border-danger'

export function TextField({ label, error, hint, className, ...props }: FieldProps & InputHTMLAttributes<HTMLInputElement>) {
  const id = useId()
  return (
    <div className={cx('flex flex-col gap-1.5', className)}>
      <label htmlFor={id} className="text-sm font-medium text-ink">{label}</label>
      <input
        id={id}
        aria-invalid={!!error || undefined}
        aria-describedby={error ? `${id}-err` : hint ? `${id}-hint` : undefined}
        className={controlClass}
        {...props}
      />
      {hint && !error && <p id={`${id}-hint`} className="text-sm text-muted">{hint}</p>}
      {error && <p id={`${id}-err`} className="text-sm text-danger">{error.join(' ')}</p>}
    </div>
  )
}

export function SelectField({ label, error, hint, className, children, ...props }: FieldProps & SelectHTMLAttributes<HTMLSelectElement>) {
  const id = useId()
  return (
    <div className={cx('flex flex-col gap-1.5', className)}>
      <label htmlFor={id} className="text-sm font-medium text-ink">{label}</label>
      <select id={id} aria-invalid={!!error || undefined} aria-describedby={error ? `${id}-err` : undefined} className={controlClass} {...props}>
        {children}
      </select>
      {hint && !error && <p className="text-sm text-muted">{hint}</p>}
      {error && <p id={`${id}-err`} className="text-sm text-danger">{error.join(' ')}</p>}
    </div>
  )
}

/** Escolha entre poucas opções, como botões lado a lado. */
export function Segmented<T extends string>({ label, value, options, onChange }: {
  label: string
  value: T
  options: { value: T; label: string; icon?: ReactNode }[]
  onChange: (value: T) => void
}) {
  return (
    <fieldset className="flex flex-col gap-1.5">
      <legend className="mb-1.5 text-sm font-medium text-ink">{label}</legend>
      <div className="inline-flex flex-wrap gap-1 rounded-2xl bg-surface-2 p-1">
        {options.map((o) => (
          <label
            key={o.value}
            className={cx(
              'flex min-h-[var(--control-h)] cursor-pointer items-center gap-2 rounded-xl px-4 text-sm font-medium transition',
              'has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-brand-text',
              value === o.value ? 'bg-surface text-ink shadow-card' : 'text-muted hover:text-ink',
            )}
          >
            <input type="radio" className="sr-only" checked={value === o.value} onChange={() => onChange(o.value)} />
            {o.icon}
            {o.label}
          </label>
        ))}
      </div>
    </fieldset>
  )
}

export function Switch({ label, description, checked, onChange }: {
  label: string
  description?: string
  checked: boolean
  onChange: (checked: boolean) => void
}) {
  const id = useId()
  return (
    <div className="flex items-center justify-between gap-4">
      <div>
        <label htmlFor={id} className="font-medium text-ink">{label}</label>
        {description && <p className="text-sm text-muted">{description}</p>}
      </div>
      <button
        id={id}
        type="button"
        role="switch"
        aria-checked={checked}
        onClick={() => onChange(!checked)}
        className={cx('relative h-7 w-12 shrink-0 rounded-full transition', checked ? 'bg-brand' : 'bg-line')}
      >
        <span className={cx('absolute top-1 size-5 rounded-full bg-white shadow transition-all', checked ? 'left-6' : 'left-1')} />
      </button>
    </div>
  )
}

export function Card({ className, children, as: As = 'div' }: { className?: string; children: ReactNode; as?: 'div' | 'section' | 'li' | 'article' }) {
  return <As className={cx('rounded-2xl border border-line bg-surface shadow-card', className)}>{children}</As>
}

export function ErrorAlert({ error, className }: { error: unknown; className?: string }) {
  if (!error) return null
  return (
    <div role="alert" className={cx('flex items-start gap-2 rounded-xl bg-danger-soft p-3 text-danger', className)}>
      <AlertCircle className="mt-0.5 size-5 shrink-0" aria-hidden />
      <span>{errorMessage(error)}</span>
    </div>
  )
}

export function PageHeader({ title, description, action }: { title: string; description?: ReactNode; action?: ReactNode }) {
  return (
    <header className="mb-6 flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="text-2xl font-semibold tracking-tight text-ink sm:text-3xl">{title}</h1>
        {description && <p className="mt-1 max-w-2xl text-muted">{description}</p>}
      </div>
      {action}
    </header>
  )
}

export function Skeleton({ className }: { className?: string }) {
  return <div aria-hidden className={cx('animate-pulse rounded-xl bg-surface-2', className)} />
}

export function ListSkeleton({ rows = 3 }: { rows?: number }) {
  return (
    <div role="status" aria-label="Carregando" className="flex flex-col gap-3">
      {Array.from({ length: rows }, (_, i) => <Skeleton key={i} className="h-20" />)}
    </div>
  )
}

export function Loading() {
  return (
    <div role="status" className="flex min-h-40 items-center justify-center gap-2 text-muted">
      <Loader2 className="size-5 animate-spin" aria-hidden /> Carregando…
    </div>
  )
}

export function EmptyState({ icon, title, description, action }: { icon: ReactNode; title: string; description?: string; action?: ReactNode }) {
  return (
    <div className="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-line px-6 py-12 text-center">
      <div className="grid size-12 place-items-center rounded-2xl bg-brand-soft text-brand-text">{icon}</div>
      <div>
        <p className="font-semibold text-ink">{title}</p>
        {description && <p className="mt-1 max-w-sm text-muted">{description}</p>}
      </div>
      {action}
    </div>
  )
}

export function Badge({ tone = 'neutral', children }: { tone?: 'neutral' | 'success' | 'warn' | 'danger' | 'brand'; children: ReactNode }) {
  const tones = {
    neutral: 'bg-surface-2 text-muted',
    success: 'bg-success-soft text-success',
    warn: 'bg-warn-soft text-warn',
    danger: 'bg-danger-soft text-danger',
    brand: 'bg-brand-soft text-brand-text',
  }[tone]
  return <span className={cx('inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold', tones)}>{children}</span>
}

export function Avatar({ name, size = 'md', src }: { name: string; size?: 'sm' | 'md' | 'lg' | 'xl'; src?: string | null }) {
  const sizes = { sm: 'size-8 text-xs', md: 'size-10 text-sm', lg: 'size-14 text-lg', xl: 'size-24 text-3xl' }[size]
  // Foto de perfil (1.19b): link assinado vindo do servidor; sem foto, as iniciais.
  if (src) return <img src={src} alt="" aria-hidden className={cx('shrink-0 rounded-full object-cover', sizes)} />
  return (
    <span aria-hidden className={cx('grid shrink-0 place-items-center rounded-full bg-brand-soft font-semibold text-brand-text', sizes)}>
      {initials(name)}
    </span>
  )
}

/** Marca da barbearia: logo enviado ou monograma na cor da marca. */
export function BrandMark({ name, logoUrl, size = 'md' }: { name: string; logoUrl: string | null; size?: 'sm' | 'md' | 'lg' }) {
  const sizes = { sm: 'size-8 text-xs rounded-lg', md: 'size-10 text-sm rounded-xl', lg: 'size-16 text-xl rounded-2xl' }[size]
  if (logoUrl) return <img src={logoUrl} alt="" className={cx('shrink-0 bg-white object-contain p-0.5', sizes)} />
  return <span aria-hidden className={cx('grid shrink-0 place-items-center bg-brand font-bold text-on-brand', sizes)}>{initials(name)}</span>
}

export function Kbd({ children }: { children: ReactNode }) {
  return <kbd className="rounded-md border border-line bg-surface px-1.5 py-0.5 font-sans text-xs text-muted">{children}</kbd>
}
