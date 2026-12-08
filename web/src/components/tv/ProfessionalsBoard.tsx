import { Armchair, Users } from 'lucide-react'
import type { CSSProperties } from 'react'
import type { TvCard, TvState } from '../../api/types'
import { cx } from '../../lib/cx'

/**
 * Modelo "Profissionais" do painel (1.11): um card por profissional com a situação e a fila dele.
 * Situação, contagem e destaque vêm prontos do servidor; aqui só há desenho e animação.
 * Ao chamar, o card do profissional "voa" para o centro (View Transitions, ver TvPage) e mostra o cliente.
 */
const TONE: Record<TvCard['status'], string> = {
  available: 'tv-available', calling: 'tv-calling', in_service: 'tv-serving', break: 'tv-break', away: 'tv-away',
}

function columns(n: number): number {
  if (n <= 3) return Math.max(n, 1)
  if (n <= 4) return 4
  if (n <= 6) return 3
  if (n <= 8) return 4
  return 5
}

export function ProfessionalsBoard({ state }: { state: TvState }) {
  const cards = state.cards ?? []
  const current = state.current
  const highlighted = current?.professional_id ? cards.find((c) => c.id === current.professional_id) ?? null : null
  const total = cards.length + 1 // + fila geral
  const cols = columns(total)
  const rows = Math.ceil(total / cols)
  // Tamanho base do texto do card (vh): menor com mais linhas ou colunas.
  const size = (rows <= 1 ? 3 : rows === 2 ? 2.3 : 1.7) * (cols >= 5 ? 0.75 : cols === 4 ? 0.85 : 1)

  return (
    <>
      <main className="grid flex-1 gap-[2vh] px-[3vw] py-[2.5vh]" style={{ gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))`, gridAutoRows: '1fr' }}>
        {cards.map((c) => (
          <ProCard key={c.id} card={c} size={size} hidden={highlighted?.id === c.id} />
        ))}
        <div className="tv-card tv-general flex flex-col items-center justify-center gap-[0.6em] rounded-[3vh] p-[1em] text-center" style={{ fontSize: `${size}vh` }}>
          <span className="tv-avatar grid size-[3.6em] place-items-center rounded-full"><Users className="size-[1.8em]" aria-hidden /></span>
          <p className="text-[1.6em] font-bold leading-tight text-ink">Fila geral</p>
          <p className="text-[0.95em] text-muted">qualquer profissional</p>
          <div className="flex items-baseline gap-[0.4em]">
            <span key={state.general_queue} className="tv-bump text-[3em] font-bold leading-none tabular-nums text-ink">{state.general_queue ?? 0}</span>
            <span className="text-[1em] text-muted">na fila</span>
          </div>
        </div>
        {cards.length === 0 && (
          <p className="col-span-full self-center text-center text-[3vh] text-muted">Nenhum profissional em expediente agora.</p>
        )}
      </main>

      {current && highlighted && (
        <>
          <div className="tv-backdrop fixed inset-0 z-10 bg-black/60" aria-hidden />
          <section aria-live="assertive" className="tv-expanded fixed inset-[7vh_8vw] z-20 flex flex-col items-center justify-center gap-[2.5vh] overflow-hidden rounded-[4vh] p-[4vh] text-center text-on-brand"
            style={{ viewTransitionName: `pro-${highlighted.id}` } as CSSProperties}>
            <div className="tv-stripes absolute inset-x-0 top-0 h-[1.4vh]" aria-hidden />
            <div className="tv-stripes absolute inset-x-0 bottom-0 h-[1.4vh]" aria-hidden />
            <div className="relative grid place-items-center">
              <span className="tv-ring absolute size-[18vh] rounded-full" aria-hidden />
              <span className="tv-ring tv-ring-2 absolute size-[18vh] rounded-full" aria-hidden />
              <span className="relative grid size-[16vh] place-items-center rounded-full bg-white/15 text-[7vh] font-bold ring-[0.8vh] ring-white/70">{highlighted.initials}</span>
            </div>
            <p className="text-[3.6vh] font-medium uppercase tracking-[0.25em] opacity-90">{highlighted.name} está chamando</p>
            <p key={current.call_key} className="tv-call text-[14vh] font-bold leading-none">{current.name}</p>
            {current.station && (
              <p className="inline-flex items-center gap-[1vw] rounded-full bg-white/15 px-[2.5vw] py-[1.2vh] text-[5vh] font-semibold">
                <Armchair className="size-[5vh]" aria-hidden /> {current.station}
              </p>
            )}
          </section>
        </>
      )}

      {state.history.length > 0 && (
        <div className="flex items-center gap-[1.5vw] overflow-hidden px-[3vw] pb-[1.5vh]">
          <span className="shrink-0 text-[2vh] font-semibold uppercase tracking-wider text-muted">Últimas chamadas</span>
          <ul className="flex min-w-0 gap-[1vw]">
            {state.history.map((h) => (
              <li key={h.call_key} className="tv-pop flex shrink-0 items-center gap-[0.8vw] rounded-full bg-surface px-[1.4vw] py-[0.8vh] text-[2.2vh]">
                <span className="font-semibold">{h.name}</span>
                {h.professional && <span className="text-muted">· {h.professional}</span>}
                <span className="tabular-nums text-muted">{h.time}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  )
}

function ProCard({ card: c, size, hidden }: { card: TvCard; size: number; hidden: boolean }) {
  return (
    <article className={cx('tv-card relative flex min-h-0 flex-col items-center justify-between gap-[0.6em] overflow-hidden rounded-[3vh] px-[1em] pb-[1em] pt-[1.4em] text-center', TONE[c.status], hidden && 'invisible')}
      style={{ fontSize: `${size}vh`, viewTransitionName: hidden ? undefined : `pro-${c.id}` } as CSSProperties}
      aria-label={`${c.name}: ${c.status_label}${c.queue ? `, ${c.queue} na fila` : ''}`}>
      <div className="tv-card-bar absolute inset-x-0 top-0 h-[0.35em]" aria-hidden />
      <span className="tv-avatar relative grid size-[3.6em] shrink-0 place-items-center rounded-full text-[1.35em] font-bold">
        {c.status === 'calling' && <span className="tv-ring absolute inset-0 rounded-full" aria-hidden />}
        {c.initials}
      </span>
      <div className="flex w-full min-w-0 flex-col items-center gap-[0.35em]">
        <p className="w-full truncate text-[1.6em] font-bold leading-tight text-ink">{c.name}</p>
        <p className="tv-pill inline-flex items-center gap-[0.4em] whitespace-nowrap rounded-full px-[0.8em] py-[0.2em] text-[0.9em] font-semibold">
          <span className="tv-dot size-[0.6em] rounded-full" aria-hidden />{c.status_label}
        </p>
        <p className={cx('h-[1.3em] w-full truncate text-[0.95em]', c.status === 'calling' ? 'font-semibold text-ink' : 'text-muted')}>{c.detail ?? ''}</p>
      </div>
      <div className="flex items-baseline gap-[0.4em]">
        <span key={c.queue} className="tv-bump text-[3em] font-bold leading-none tabular-nums text-ink">{c.queue}</span>
        <span className="text-[1em] text-muted">na fila</span>
      </div>
    </article>
  )
}
