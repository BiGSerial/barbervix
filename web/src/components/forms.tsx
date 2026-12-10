import { Copy, Minus, Plus } from 'lucide-react'
import { useId, useState } from 'react'
import type { Interval } from '../api/types'
import { cx } from '../lib/cx'
import { Button } from './ui'

/**
 * Valor em reais digitado como no caixa: os dígitos entram pela direita
 * ("4500" → 45,00). Só converte a digitação; quem valida é o servidor.
 */
export function MoneyField({ label, cents, onChange, error, hint, placeholder }: {
  label: string
  cents: number | null
  onChange: (cents: number | null) => void
  error?: string[]
  hint?: string
  placeholder?: string
}) {
  const id = useId()
  const text = cents === null ? '' : (cents / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  return (
    <div className="flex flex-col gap-1.5">
      <label htmlFor={id} className="text-sm font-medium text-ink">{label}</label>
      <div className="relative">
        <span className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted">R$</span>
        <input
          id={id}
          inputMode="numeric"
          placeholder={placeholder ?? '0,00'}
          value={text}
          aria-invalid={!!error || undefined}
          onChange={(e) => {
            const digits = e.target.value.replace(/\D/g, '').slice(0, 9)
            onChange(digits === '' ? null : Number(digits))
          }}
          className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-right tabular-nums text-ink aria-invalid:border-danger"
        />
      </div>
      {hint && !error && <p className="text-sm text-muted">{hint}</p>}
      {error && <p className="text-sm text-danger">{error.join(' ')}</p>}
    </div>
  )
}

/** Seleção múltipla em "chips" (unidades, serviços). */
export function ChipSelect({ legend, options, selected, onToggle, error }: {
  legend: string
  options: { id: string; name: string }[]
  selected: string[]
  onToggle: (id: string) => void
  error?: string[]
}) {
  return (
    <fieldset className="flex flex-col gap-2">
      <legend className="mb-2 text-sm font-medium text-ink">{legend}</legend>
      <div className="flex flex-wrap gap-2">
        {options.map((o) => {
          const on = selected.includes(o.id)
          return (
            <label
              key={o.id}
              className={cx(
                'flex min-h-10 cursor-pointer items-center rounded-full border px-4 text-sm font-medium transition has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-brand-text',
                on ? 'border-transparent bg-brand text-on-brand' : 'border-line bg-surface text-ink hover:bg-surface-2',
              )}
            >
              <input type="checkbox" className="sr-only" checked={on} onChange={() => onToggle(o.id)} />
              {o.name}
            </label>
          )
        })}
      </div>
      {error && <p className="text-sm text-danger">{error.join(' ')}</p>}
    </fieldset>
  )
}

function IntervalRow({ value, onChange, onRemove, tone }: { value: Interval; onChange: (v: Interval) => void; onRemove: () => void; tone?: 'break' }) {
  return (
    <div className={cx('flex items-center gap-1.5 sm:gap-2', tone === 'break' && 'border-l-2 border-bvx-copper pl-2')}>
      {tone === 'break' && <span className="hidden text-xs font-medium text-muted sm:inline">Pausa</span>}
      <input type="time" aria-label={tone === 'break' ? 'Início da pausa' : 'Início'} value={value.start} onChange={(e) => onChange({ ...value, start: e.target.value })}
        className="min-h-10 min-w-0 rounded-lg border border-line bg-surface px-2 tabular-nums text-ink" />
      <span className="text-sm text-muted">às</span>
      <input type="time" aria-label={tone === 'break' ? 'Fim da pausa' : 'Fim'} value={value.end === '24:00' ? '23:59' : value.end} onChange={(e) => onChange({ ...value, end: e.target.value })}
        className="min-h-10 min-w-0 rounded-lg border border-line bg-surface px-2 tabular-nums text-ink" />
      <Button type="button" variant="ghost" size="sm" aria-label={tone === 'break' ? 'Remover pausa' : 'Remover intervalo'} onClick={onRemove}><Minus className="size-4" /></Button>
    </div>
  )
}

export type WeekDayValue = { weekday: number; label: string; work: Interval[]; breaks: Interval[] }

/**
 * Editor da semana (funcionamento ou expediente). Só edita; a validação
 * (sobreposição, dentro do horário da unidade, pausas) é do servidor.
 */
export function WeekEditor({ days, onChange, withBreaks, emptyLabel, defaultInterval }: {
  days: WeekDayValue[]
  onChange: (days: WeekDayValue[]) => void
  withBreaks?: boolean
  emptyLabel: string
  defaultInterval: Interval
}) {
  const [copiedFrom, setCopiedFrom] = useState<number | null>(null)
  const set = (weekday: number, patch: Partial<WeekDayValue>) =>
    onChange(days.map((d) => (d.weekday === weekday ? { ...d, ...patch } : d)))
  // Segunda a domingo (como no calendário brasileiro de trabalho).
  const ordered = [...days].sort((a, b) => ((a.weekday + 6) % 7) - ((b.weekday + 6) % 7))

  const copyToWeekdays = (from: WeekDayValue) => {
    onChange(days.map((d) => (d.weekday >= 1 && d.weekday <= 5 && d.weekday !== from.weekday ? { ...d, work: from.work, breaks: from.breaks } : d)))
    setCopiedFrom(from.weekday)
    setTimeout(() => setCopiedFrom(null), 1500)
  }

  return (
    <ol className="flex flex-col divide-y divide-line rounded-2xl border border-line">
      {ordered.map((d) => {
        const open = d.work.length > 0
        return (
          <li key={d.weekday} className="flex min-w-0 flex-col gap-2 p-3 sm:p-4">
            <label className="flex min-h-10 cursor-pointer items-center gap-3">
              <input
                type="checkbox"
                className="size-5 accent-[var(--brand)]"
                checked={open}
                onChange={() => set(d.weekday, open ? { work: [], breaks: [] } : { work: [defaultInterval] })}
              />
              <span className="font-medium capitalize text-ink">{d.label}</span>
            </label>
            {open ? (
              <div className="flex min-w-0 flex-col gap-2 sm:pl-8">
                {d.work.map((w, i) => (
                  <IntervalRow key={`w${i}`} value={w}
                    onChange={(v) => set(d.weekday, { work: d.work.map((x, j) => (j === i ? v : x)) })}
                    onRemove={() => set(d.weekday, { work: d.work.filter((_, j) => j !== i) })} />
                ))}
                {withBreaks && d.breaks.map((b, i) => (
                  <IntervalRow key={`b${i}`} tone="break" value={b}
                    onChange={(v) => set(d.weekday, { breaks: d.breaks.map((x, j) => (j === i ? v : x)) })}
                    onRemove={() => set(d.weekday, { breaks: d.breaks.filter((_, j) => j !== i) })} />
                ))}
                <div className="flex flex-wrap gap-1">
                  <Button type="button" variant="ghost" size="sm" icon={<Plus className="size-4" />}
                    onClick={() => set(d.weekday, { work: [...d.work, { start: d.work.at(-1)?.end ?? defaultInterval.start, end: defaultInterval.end }] })}>
                    Intervalo
                  </Button>
                  {withBreaks && (
                    <Button type="button" variant="ghost" size="sm" icon={<Plus className="size-4" />}
                      onClick={() => set(d.weekday, { breaks: [...d.breaks, { start: '12:00', end: '13:00' }] })}>
                      Pausa
                    </Button>
                  )}
                  {d.weekday >= 1 && d.weekday <= 5 && (
                    <Button type="button" variant="ghost" size="sm" icon={<Copy className="size-4" />} onClick={() => copyToWeekdays(d)}>
                      {copiedFrom === d.weekday ? 'Copiado!' : 'Copiar para seg–sex'}
                    </Button>
                  )}
                </div>
              </div>
            ) : (
              <p className="text-sm text-muted sm:pl-8">{emptyLabel}</p>
            )}
          </li>
        )
      })}
    </ol>
  )
}

/** Tabs simples e acessíveis para painéis com várias seções. */
export function Tabs<T extends string>({ value, onChange, tabs }: { value: T; onChange: (v: T) => void; tabs: { value: T; label: string }[] }) {
  return (
    <div role="tablist" className="mb-5 flex max-w-full gap-1 overflow-x-auto rounded-2xl bg-surface-2 p-1">
      {tabs.map((t) => (
        <button
          key={t.value}
          role="tab"
          type="button"
          aria-selected={value === t.value}
          onClick={() => onChange(t.value)}
          className={cx('min-h-10 flex-1 shrink-0 whitespace-nowrap rounded-xl px-3 text-sm font-medium transition', value === t.value ? 'bg-surface text-ink shadow-card' : 'text-muted hover:text-ink')}
        >
          {t.label}
        </button>
      ))}
    </div>
  )
}
