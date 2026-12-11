import { TrendingDown, TrendingUp } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { cx } from '../lib/cx'

/**
 * Gráficos leves, sem biblioteca: uma série por gráfico, na cor da marca, com rótulos em tinta
 * de texto (nunca na cor da série), dica ao passar o mouse/foco e tabela para leitores de tela.
 * Os números chegam prontos do servidor; aqui só se desenha.
 */

export type ColumnDatum = { key: string; label: string; value: number; valueLabel: string; detail?: string }

export function ColumnChart({ data, title, height = 160, highlightKey, emptyText = 'Sem dados no período.' }: {
  data: ColumnDatum[]
  title: string
  height?: number
  highlightKey?: string
  emptyText?: string
}) {
  const [active, setActive] = useState<string | null>(null)
  const max = Math.max(0, ...data.map((d) => d.value))
  // Rótulos do eixo sem amontoar: no máximo ~10 visíveis.
  const every = Math.max(1, Math.ceil(data.length / 10))
  const current = data.find((d) => d.key === active)

  if (max === 0) return <p className="grid place-items-center rounded-xl bg-surface-2 text-sm text-muted" style={{ height }}>{emptyText}</p>

  return (
    <figure className="m-0">
      <div className="relative" style={{ height }} onMouseLeave={() => setActive(null)}>
        {/* Linhas de grade discretas */}
        <div aria-hidden className="pointer-events-none absolute inset-0 flex flex-col justify-between">
          {[0, 1, 2].map((i) => <span key={i} className="border-t border-dashed border-line/70" />)}
        </div>
        <div className="absolute inset-0 flex items-end gap-[2px]" role="list" aria-label={title}>
          {data.map((d) => {
            const pct = max === 0 ? 0 : (d.value / max) * 100
            const on = active === d.key
            return (
              <button
                key={d.key}
                type="button"
                role="listitem"
                aria-label={`${d.label}: ${d.valueLabel}${d.detail ? `, ${d.detail}` : ''}`}
                onMouseEnter={() => setActive(d.key)}
                onFocus={() => setActive(d.key)}
                onBlur={() => setActive(null)}
                className="group relative flex h-full min-w-0 flex-1 items-end justify-center rounded-t-[4px] outline-none focus-visible:ring-2 focus-visible:ring-brand"
              >
                <span
                  className={cx(
                    'w-full max-w-10 rounded-t-[4px] transition-[height,opacity] duration-500',
                    d.key === highlightKey ? 'bg-brand' : 'bg-brand/60',
                    active && !on && 'opacity-50',
                    d.value > 0 && 'min-h-[3px]',
                  )}
                  style={{ height: `${pct}%` }}
                />
              </button>
            )
          })}
        </div>
        {current && (
          <div role="status" style={{ left: `${Math.min(85, Math.max(15, ((data.indexOf(current) + 0.5) / data.length) * 100))}%` }}
            className="pointer-events-none absolute top-0 z-10 -translate-x-1/2 whitespace-nowrap rounded-xl border border-line bg-surface px-3 py-2 text-sm shadow-float">
            <span className="block text-xs text-muted">{current.label}</span>
            <span className="block font-semibold tabular-nums text-ink">{current.valueLabel}</span>
            {current.detail && <span className="block text-xs text-muted">{current.detail}</span>}
          </div>
        )}
      </div>
      <div aria-hidden className="mt-2 flex gap-[2px] text-[11px] text-muted">
        {data.map((d, i) => (
          <span key={d.key} className={cx('w-0 min-w-0 flex-1 whitespace-nowrap text-center', d.key === highlightKey && 'font-semibold text-ink')}>
            {i % every === 0 || d.key === highlightKey ? d.label : ''}
          </span>
        ))}
      </div>
      <figcaption className="sr-only">{title}</figcaption>
      <DataTable title={title} rows={data.map((d) => [d.label, d.valueLabel, d.detail ?? ''])} />
    </figure>
  )
}

export type BarDatum = { key: string; label: ReactNode; text: string; value: number; valueLabel: string; detail?: string }

/** Barras horizontais com o nome à esquerda e o valor à direita (ranking). */
export function BarList({ items, title, emptyText = 'Sem dados no período.' }: { items: BarDatum[]; title: string; emptyText?: string }) {
  const max = Math.max(0, ...items.map((i) => i.value))
  if (items.length === 0 || max === 0) return <p className="rounded-xl bg-surface-2 p-4 text-sm text-muted">{emptyText}</p>
  return (
    <>
      <ul aria-label={title} className="flex flex-col gap-3">
        {items.map((i) => (
          <li key={i.key} className="flex flex-col gap-1.5">
            <div className="flex items-baseline justify-between gap-3 text-sm">
              <span className="min-w-0 truncate font-medium text-ink">{i.label}</span>
              <span className="shrink-0 tabular-nums text-ink">{i.valueLabel}{i.detail && <span className="ml-1.5 text-muted">{i.detail}</span>}</span>
            </div>
            <div className="h-2 overflow-hidden rounded-full bg-surface-2" aria-hidden>
              <div className="h-full rounded-full bg-brand transition-[width] duration-700" style={{ width: `${Math.max(2, (i.value / max) * 100)}%` }} />
            </div>
          </li>
        ))}
      </ul>
      <DataTable title={title} rows={items.map((i) => [i.text, i.valueLabel, i.detail ?? ''])} />
    </>
  )
}

/** Variação contra o período anterior, com ícone e texto (não só cor). */
export function Change({ pct }: { pct: number | null }) {
  if (pct === null) return <span className="text-xs text-muted">sem base anterior</span>
  const up = pct >= 0
  const Icon = up ? TrendingUp : TrendingDown
  return (
    <span className={cx('inline-flex items-center gap-1 text-xs font-semibold', up ? 'text-success' : 'text-danger')}>
      <Icon className="size-3.5" aria-hidden />{up ? '+' : ''}{pct}% <span className="font-normal text-muted">vs. período anterior</span>
    </span>
  )
}

function DataTable({ title, rows }: { title: string; rows: string[][] }) {
  return (
    <table className="sr-only">
      <caption>{title}</caption>
      <tbody>{rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j}>{c}</td>)}</tr>)}</tbody>
    </table>
  )
}
