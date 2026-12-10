import { Check } from 'lucide-react'
import type { ReactNode } from 'react'
import { cx } from '../lib/cx'

import type { StepState } from '../lib/steps'

/** Indicador de passos (1 → 2 → 3) dos fluxos guiados. No celular vira uma linha compacta. */
export function Steps({ steps, label = 'Passos' }: { steps: { title: string; state: StepState }[]; label?: string }) {
  const current = steps.findIndex((s) => s.state === 'current')
  return (
    <nav aria-label={label}>
      <p className="mb-2 text-sm text-muted sm:hidden">Passo {current + 1} de {steps.length}: <strong className="text-ink">{steps[current]?.title}</strong></p>
      <ol className="flex items-center gap-2 max-sm:gap-1">
        {steps.map((s, i) => (
          <li key={s.title} className="flex min-w-0 flex-1 items-center gap-2" aria-current={s.state === 'current' ? 'step' : undefined}>
            <span className={cx('grid size-7 shrink-0 place-items-center rounded-full text-xs font-bold',
              s.state === 'done' ? 'bg-success text-surface' : s.state === 'current' ? 'bg-brand text-on-brand' : 'bg-surface-2 text-muted')}>
              {s.state === 'done' ? <Check className="size-4" aria-label="concluído" /> : i + 1}
            </span>
            <span className={cx('truncate text-sm max-sm:sr-only', s.state === 'current' ? 'font-semibold text-ink' : 'text-muted')}>{s.title}</span>
            {i < steps.length - 1 && <span aria-hidden className={cx('h-px min-w-3 flex-1', s.state === 'done' ? 'bg-success' : 'bg-line')} />}
          </li>
        ))}
      </ol>
    </nav>
  )
}

/** Bloco grande de resultado no fim de um fluxo ("Pronto!"). */
export function Done({ icon, title, children, actions }: { icon: ReactNode; title: string; children?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="flex flex-col items-center gap-3 py-4 text-center">
      <span className="grid size-14 place-items-center rounded-full bg-success-soft text-success">{icon}</span>
      <h3 className="font-display text-xl font-semibold text-ink">{title}</h3>
      {children && <div className="max-w-md text-muted">{children}</div>}
      {actions && <div className="mt-2 flex flex-wrap justify-center gap-2">{actions}</div>}
    </div>
  )
}
