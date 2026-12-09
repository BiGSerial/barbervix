import { Armchair, Scissors, Users } from 'lucide-react'
import type { CSSProperties } from 'react'
import type { TvCall, TvCard, TvState } from '../../api/types'
import { cx } from '../../lib/cx'

/**
 * Modelo "Profissionais" do painel (1.11/1.12). Três áreas:
 * - indicadores pequenos no alto, um por profissional (situação em cor e fila) e a fila geral;
 * - palco da chamada: cliente, profissional e cadeira, com entrada animada;
 * - lista de chamados em linhas: ao fim do destaque, a chamada "desce" do palco para a lista
 *   (View Transitions, ver TvPage).
 * Situação, contagens, nomes e ordem vêm prontos do servidor; aqui só há desenho e animação.
 */
const TONE: Record<TvCard['status'], string> = {
  available: 'tv-available', calling: 'tv-calling', in_service: 'tv-serving', break: 'tv-break', away: 'tv-away',
}

const initials = (name: string | null) => (name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('')

export function ProfessionalsBoard({ state }: { state: TvState }) {
  const cards = state.cards ?? []
  const current = state.current
  const perRow = Math.min(Math.max(cards.length + 1, 4), 7)

  return (
    <div className="flex min-h-0 flex-1 flex-col gap-[2.2vh] px-[3vw] py-[2.2vh]">
      <section aria-label="Profissionais" className="grid gap-[1vw]" style={{ gridTemplateColumns: `repeat(${perRow}, minmax(0, 1fr))` }}>
        {cards.map((c) => <Kpi key={c.id} card={c} />)}
        <div className="tv-card tv-general flex items-center gap-[0.8vw] rounded-[2vh] px-[1vw] py-[1.4vh]">
          <span className="tv-avatar grid size-[5.4vh] shrink-0 place-items-center rounded-full"><Users className="size-[2.6vh]" aria-hidden /></span>
          <div className="min-w-0 flex-1">
            <p className="truncate text-[2.1vh] font-bold leading-tight text-ink">Fila geral</p>
            <p className="truncate text-[1.6vh] text-muted">qualquer profissional</p>
          </div>
          <Count value={state.general_queue ?? 0} />
        </div>
      </section>

      <div className="grid min-h-0 flex-1 gap-[2vw]" style={{ gridTemplateColumns: 'minmax(0, 1.55fr) minmax(0, 1fr)' }}>
        {current ? <Stage call={current} card={cards.find((c) => c.id === current.professional_id) ?? null} /> : <Idle waiting={cards.reduce((n, c) => n + c.queue, state.general_queue ?? 0)} />}
        <Called history={state.history} />
      </div>
    </div>
  )
}

function Kpi({ card: c }: { card: TvCard }) {
  return (
    <article className={cx('tv-card relative flex items-center gap-[0.8vw] overflow-hidden rounded-[2vh] px-[1vw] py-[1.4vh]', TONE[c.status])}
      aria-label={`${c.name}: ${c.status_label}${c.queue ? `, ${c.queue} na fila` : ''}`}>
      <div className="tv-card-bar absolute inset-x-0 top-0 h-[0.5vh]" aria-hidden />
      <span className="tv-avatar relative grid size-[5.4vh] shrink-0 place-items-center rounded-full text-[2.2vh] font-bold">
        {c.status === 'calling' && <span className="tv-ring absolute inset-0 rounded-full" aria-hidden />}
        {c.photo_url ? <img src={c.photo_url} alt="" className="size-full rounded-full object-cover" /> : c.initials}
      </span>
      <div className="min-w-0 flex-1">
        <p className="truncate text-[2.1vh] font-bold leading-tight text-ink">{c.name}</p>
        <p className="tv-pill mt-[0.4vh] inline-flex max-w-full items-center gap-[0.4vw] whitespace-nowrap rounded-full px-[0.6vw] py-[0.2vh] text-[1.5vh] font-semibold">
          <span className="tv-dot size-[0.9vh] shrink-0 rounded-full" aria-hidden /><span className="truncate">{c.status_label}</span>
        </p>
      </div>
      <Count value={c.queue} />
    </article>
  )
}

function Count({ value }: { value: number }) {
  return (
    <div className="flex shrink-0 flex-col items-center leading-none">
      <span key={value} className="tv-bump text-[4.2vh] font-bold tabular-nums text-ink">{value}</span>
      <span className="mt-[0.3vh] text-[1.3vh] uppercase tracking-wider text-muted">na fila</span>
    </div>
  )
}

function Stage({ call, card }: { call: TvCall; card: TvCard | null }) {
  return (
    <section aria-live="assertive" key={call.call_key}
      className="tv-expanded tv-call relative flex min-h-0 flex-col items-center justify-center gap-[2.4vh] overflow-hidden rounded-[3.5vh] p-[4vh] text-center text-on-brand"
      style={{ viewTransitionName: `call-${call.call_key}` } as CSSProperties}>
      <div className="tv-stripes absolute inset-x-0 top-0 h-[1.2vh]" aria-hidden />
      <div className="tv-stripes absolute inset-x-0 bottom-0 h-[1.2vh]" aria-hidden />
      {call.second_call && <p className="tv-blink mb-[2vh] rounded-full bg-white px-[1.6vw] py-[0.6vh] text-[2.4vh] font-bold uppercase tracking-wider text-brand">2ª chamada</p>}
      <div className="relative grid place-items-center">
        <span className="tv-ring absolute size-[14vh] rounded-full" aria-hidden />
        <span className="tv-ring tv-ring-2 absolute size-[14vh] rounded-full" aria-hidden />
        <span className="relative grid size-[12vh] place-items-center rounded-full bg-white/15 text-[5vh] font-bold ring-[0.6vh] ring-white/70">
          {card?.initials ?? initials(call.professional)}
        </span>
      </div>
      <p className="max-w-full break-words text-[12vh] font-bold leading-[1.05]">{call.name}</p>
      {call.professional && (
        <p className="inline-flex items-center gap-[0.8vw] text-[3.6vh] font-medium opacity-95">
          <Scissors className="size-[3.4vh]" aria-hidden /> com <strong className="font-bold">{call.professional}</strong>
        </p>
      )}
      {(call.location ?? call.station) && (
        <p className="inline-flex items-center gap-[1vw] rounded-full bg-white/15 px-[2.4vw] py-[1.2vh] text-[4.6vh] font-semibold">
          <Armchair className="size-[4.6vh]" aria-hidden /> {call.location ?? call.station}
        </p>
      )}
    </section>
  )
}

function Idle({ waiting }: { waiting: number }) {
  return (
    <section className="flex min-h-0 flex-col items-center justify-center gap-[2vh] rounded-[3.5vh] bg-surface p-[4vh] text-center">
      <span className="tv-idle grid size-[12vh] place-items-center rounded-full bg-brand/15 text-brand"><Scissors className="size-[6vh]" aria-hidden /></span>
      <p className="text-[5vh] font-bold leading-tight text-ink">Aguarde, você será chamado</p>
      <p className="text-[2.8vh] text-muted">{waiting === 0 ? 'Ninguém aguardando agora.' : waiting === 1 ? '1 pessoa aguardando' : `${waiting} pessoas aguardando`}</p>
    </section>
  )
}

function Called({ history }: { history: TvCall[] }) {
  return (
    <section aria-label="Chamados" className="flex min-h-0 flex-col gap-[1.2vh] overflow-hidden">
      <h2 className="text-[2vh] font-semibold uppercase tracking-[0.2em] text-muted">Chamados</h2>
      {history.length === 0 && <p className="rounded-[2vh] bg-surface p-[2.5vh] text-[2.2vh] text-muted">As chamadas aparecem aqui.</p>}
      <ul className="flex min-h-0 flex-col gap-[1vh]">
        {history.map((h, i) => (
          <li key={h.call_key} style={{ viewTransitionName: `call-${h.call_key}` } as CSSProperties}
            className={cx('flex items-center gap-[1vw] rounded-[2vh] bg-surface px-[1.2vw] py-[1.3vh]', i === 0 && 'ring-1 ring-brand/40')}>
            <span className="grid size-[5vh] shrink-0 place-items-center rounded-full bg-white/10 text-[1.9vh] font-bold text-ink">{initials(h.professional)}</span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-[2.8vh] font-bold leading-tight text-ink">{h.name}</p>
              <p className="truncate text-[1.8vh] text-muted">
                {h.professional ?? 'Profissional'}{(h.location ?? h.station) ? ` · ${h.location ?? h.station}` : ''}
              </p>
            </div>
            <div className="flex shrink-0 flex-col items-end gap-[0.4vh]">
              <span className="text-[2vh] font-semibold tabular-nums text-ink">{h.time}</span>
              <span className={cx('rounded-full px-[0.6vw] py-[0.1vh] text-[1.4vh] font-semibold',
                h.second_call && h.status === 'called' ? 'bg-amber-500/20 text-amber-300' : h.status === 'in_service' ? 'bg-sky-500/20 text-sky-300' : 'bg-white/10 text-muted')}>
                {h.second_call && h.status === 'called' ? '2ª chamada' : h.status_label}
              </span>
            </div>
          </li>
        ))}
      </ul>
    </section>
  )
}
