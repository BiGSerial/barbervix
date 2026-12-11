import { Armchair, Megaphone, Scissors, Users } from 'lucide-react'
import { type CSSProperties, type ReactNode, useEffect, useRef, useState } from 'react'
import type { TvCall, TvCard, TvPromotion, TvState } from '../../api/types'
import { useBlobImage } from '../../lib/blobImage'
import { cx } from '../../lib/cx'
import { useTvToken } from '../../lib/tvToken'

/**
 * Modelo "Profissionais" do painel (1.11/1.12, animado na 1.35):
 * - faixa de cards no alto, um por profissional, que vira carrossel lento quando não cabe;
 * - na chamada, o palco ocupa todo o espaço abaixo dos cards, com a foto grande do profissional,
 *   e depois volta ao normal (View Transitions, ver TvPage);
 * - fora da chamada, as promoções se alternam no lugar do "Aguarde" (ou o "Aguarde", se não houver);
 * - lista de chamados com os avatares do profissional e do cliente sobrepostos.
 * Situação, contagens, nomes, fotos permitidas e ordem vêm prontos do servidor: aqui só há desenho.
 */
const TONE: Record<TvCard['status'], string> = {
  available: 'tv-available', calling: 'tv-calling', in_service: 'tv-serving', break: 'tv-break', away: 'tv-away',
}

const initialsOf = (name: string | null | undefined) => (name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('')

export function ProfessionalsBoard({ state }: { state: TvState }) {
  const cards = state.cards ?? []
  const current = state.current
  const waiting = cards.reduce((n, c) => n + c.queue, state.general_queue ?? 0)

  return (
    <div className="flex min-h-0 flex-1 flex-col gap-[2.2vh] px-[3vw] py-[2.2vh]">
      <CardsStrip>
        {cards.map((c) => <Kpi key={c.id} card={c} />)}
        <div className="tv-card tv-general flex h-full items-center gap-[0.8vw] rounded-[2vh] px-[1vw] py-[1.4vh]">
          <span className="tv-avatar grid size-[5.4vh] shrink-0 place-items-center rounded-full"><Users className="size-[2.6vh]" aria-hidden /></span>
          <div className="min-w-0 flex-1">
            <p className="truncate text-[2.1vh] font-bold leading-tight text-ink">Fila geral</p>
            <p className="truncate text-[1.6vh] text-muted">qualquer profissional</p>
          </div>
          <Count value={state.general_queue ?? 0} />
        </div>
      </CardsStrip>

      {current ? (
        <Spotlight call={current} card={cards.find((c) => c.id === current.professional_id) ?? null} />
      ) : (
        <div className="grid min-h-0 flex-1 gap-[2vw]" style={{ gridTemplateColumns: 'minmax(0, 1.55fr) minmax(0, 1fr)' }}>
          <Showcase promotions={state.promotions ?? []} seconds={state.promotion_seconds ?? 10} waiting={waiting} />
          <Called history={state.history} />
        </div>
      )}
    </div>
  )
}

/**
 * Cards lado a lado. Se não couberem (cada um precisa de ~18% da largura), passam devagar como um
 * carrossel contínuo: a lista é desenhada duas vezes e desliza metade do trilho em loop.
 */
function CardsStrip({ children }: { children: ReactNode[] }) {
  const box = useRef<HTMLElement>(null)
  const [fit, setFit] = useState<{ cap: number; width: number } | null>(null)
  const items = children.flat()

  useEffect(() => {
    const el = box.current
    if (!el) return
    const ro = new ResizeObserver(() => {
      const w = el.clientWidth
      const gap = window.innerWidth * 0.01
      const min = window.innerWidth * 0.18
      const cap = Math.max(1, Math.floor((w + gap) / (min + gap)))
      setFit({ cap, width: (w - gap * (cap - 1)) / cap })
    })
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  const rolling = fit !== null && items.length > fit.cap
  if (!rolling) {
    const perRow = Math.min(Math.max(items.length, 4), 7)
    return (
      <section ref={box} aria-label="Profissionais" className="grid gap-[1vw]" style={{ gridTemplateColumns: `repeat(${perRow}, minmax(0, 1fr))` }}>
        {items}
      </section>
    )
  }
  const cell = (child: ReactNode, i: number, copy: boolean) => (
    <div key={`${copy ? 'b' : 'a'}-${i}`} aria-hidden={copy || undefined} className="shrink-0 pr-[1vw]" style={{ width: fit.width + window.innerWidth * 0.01 }}>{child}</div>
  )
  return (
    <section ref={box} aria-label="Profissionais" className="tv-strip-mask overflow-hidden">
      <div className="tv-marquee flex w-max" style={{ '--tv-marquee': `${items.length * 6}s` } as CSSProperties}>
        {items.map((c, i) => cell(c, i, false))}
        {items.map((c, i) => cell(c, i, true))}
      </div>
    </section>
  )
}

function Kpi({ card: c }: { card: TvCard }) {
  return (
    <article className={cx('tv-card relative flex h-full items-center gap-[0.8vw] overflow-hidden rounded-[2vh] px-[1vw] py-[1.4vh]', TONE[c.status])}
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

/** Avatar do cliente: foto só se ele autorizou (o servidor só manda o caminho nesse caso). */
function ClientAvatar({ call, className }: { call: TvCall; className?: string }) {
  const token = useTvToken()
  const photo = useBlobImage(call.client_photo, token)
  return (
    <span className={cx('grid shrink-0 place-items-center overflow-hidden rounded-full bg-[#3f3f46] font-bold text-white', className)}>
      {photo ? <img src={photo} alt="" className="size-full object-cover" /> : (call.client_initials || initialsOf(call.name))}
    </span>
  )
}

function ProAvatar({ photo, initials, className }: { photo: string | null | undefined; initials: string; className?: string }) {
  return (
    <span className={cx('grid shrink-0 place-items-center overflow-hidden rounded-full bg-brand font-bold text-on-brand', className)}>
      {photo ? <img src={photo} alt="" className="size-full object-cover" /> : initials}
    </span>
  )
}

/** A chamada: ocupa todo o espaço abaixo dos cards, com a foto do profissional em destaque. */
function Spotlight({ call, card }: { call: TvCall; card: TvCard | null }) {
  const photo = card?.photo_url ?? call.professional_photo_url ?? null
  const proInitials = card?.initials ?? call.professional_initials ?? initialsOf(call.professional)
  return (
    <section aria-live="assertive" key={call.call_key}
      className="tv-expanded tv-spotlight relative grid min-h-0 flex-1 items-center gap-[4vw] overflow-hidden rounded-[3.5vh] px-[4vw] py-[4vh] text-on-brand"
      style={{ viewTransitionName: `call-${call.call_key}`, gridTemplateColumns: 'auto minmax(0, 1fr)' } as CSSProperties}>
      <div className="tv-stripes absolute inset-x-0 top-0 h-[1.2vh]" aria-hidden />
      <div className="tv-stripes absolute inset-x-0 bottom-0 h-[1.2vh]" aria-hidden />
      <div className="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden>
        <span className="tv-sweep absolute -top-1/4 left-0 h-[150%] w-[14vw] bg-white/10 blur-2xl" />
      </div>

      <div className="tv-portrait relative grid place-items-center">
        <span className="tv-halo absolute inset-[-3vh] rounded-[6vh] bg-white/20 blur-3xl" aria-hidden />
        {photo ? (
          <div className="relative h-[52vh] w-[41.6vh] overflow-hidden rounded-[5vh] shadow-2xl ring-[0.8vh] ring-white/80">
            <img src={photo} alt="" className="tv-kenburns size-full object-cover" style={{ '--tv-slide': '20s' } as CSSProperties} />
          </div>
        ) : (
          <span className="relative grid size-[40vh] place-items-center rounded-full bg-white/15 text-[15vh] font-bold ring-[0.8vh] ring-white/70">
            <span className="tv-ring absolute inset-0 rounded-full" aria-hidden />
            {proInitials}
          </span>
        )}
      </div>

      <div className="relative flex min-w-0 flex-col items-start gap-[2.6vh]">
        <p className="tv-rise inline-flex items-center gap-[0.8vw] rounded-full bg-white px-[1.6vw] py-[0.8vh] text-[2.6vh] font-bold uppercase tracking-[0.25em] text-brand">
          <span className="tv-blink size-[1.4vh] rounded-full bg-brand" aria-hidden /> {call.second_call ? '2ª chamada' : 'Chamando'}
        </p>
        <div className="tv-rise flex min-w-0 max-w-full items-center gap-[1.6vw]" style={{ animationDelay: '120ms' }}>
          <ClientAvatar call={call} className="size-[13vh] text-[5vh] ring-[0.6vh] ring-white/80" />
          <p className="min-w-0 break-words text-[13vh] font-bold leading-[1]">{call.name}</p>
        </div>
        {call.professional && (
          <p className="tv-rise inline-flex items-center gap-[1vw] text-[4.4vh] font-medium opacity-95" style={{ animationDelay: '240ms' }}>
            <Scissors className="size-[4.2vh]" aria-hidden /> com <strong className="font-bold">{call.professional}</strong>
          </p>
        )}
        {(call.location ?? call.station) && (
          <p className="tv-rise inline-flex items-center gap-[1vw] rounded-full bg-white/15 px-[2.4vw] py-[1.4vh] text-[5.2vh] font-semibold" style={{ animationDelay: '360ms' }}>
            <Armchair className="size-[5vh]" aria-hidden /> {call.location ?? call.station}
          </p>
        )}
      </div>
    </section>
  )
}

/**
 * Vitrine: promoções que se alternam no lugar do "Aguarde". Sem promoção, fica o "Aguarde".
 * Exportada para o modelo "Chamadas" também usar.
 */
export function Showcase({ promotions, seconds, waiting }: { promotions: TvPromotion[]; seconds: number; waiting: number | null }) {
  const [tick, setTick] = useState(0)
  useEffect(() => {
    if (promotions.length < 2) return
    const id = window.setInterval(() => setTick((t) => t + 1), seconds * 1000)
    return () => window.clearInterval(id)
  }, [promotions.length, seconds])

  if (promotions.length === 0) return <Idle waiting={waiting} />
  const index = tick % promotions.length
  const promo = promotions[index]
  const waitingLabel = waiting === null ? null : waiting === 0 ? 'Ninguém aguardando agora' : waiting === 1 ? '1 pessoa aguardando' : `${waiting} pessoas aguardando`

  return (
    <section aria-label="Promoções" className="relative flex min-h-0 flex-col overflow-hidden rounded-[3.5vh] bg-surface">
      <Slide key={`${promo.id}-${tick}`} promo={promo} seconds={seconds} />
      <div className="absolute inset-x-0 top-0 flex items-center gap-[1vw] px-[2vw] pt-[2vh]">
        <span className="inline-flex items-center gap-[0.6vw] rounded-full bg-black/45 px-[1.2vw] py-[0.6vh] text-[1.9vh] font-semibold text-white backdrop-blur">
          <Scissors className="size-[2vh]" aria-hidden /> Aguarde, você será chamado
        </span>
        <span className="flex-1" />
        {waitingLabel && <span className="rounded-full bg-black/45 px-[1.2vw] py-[0.6vh] text-[1.8vh] text-white/90 backdrop-blur">{waitingLabel}</span>}
      </div>
      {promotions.length > 1 && (
        <div className="absolute inset-x-[2vw] bottom-[2vh] flex gap-[0.6vw]" aria-hidden>
          {promotions.map((p, i) => (
            <span key={p.id} className="h-[0.6vh] flex-1 overflow-hidden rounded-full bg-white/25">
              {i === index && <span key={tick} className="tv-progress block h-full rounded-full bg-white" style={{ '--tv-slide': `${seconds}s` } as CSSProperties} />}
              {i < index && <span className="block h-full rounded-full bg-white/70" />}
            </span>
          ))}
        </div>
      )}
    </section>
  )
}

function Slide({ promo, seconds }: { promo: TvPromotion; seconds: number }) {
  const token = useTvToken()
  const image = useBlobImage(promo.image, token)
  const vars = { '--tv-slide': `${seconds + 2}s` } as CSSProperties
  return (
    <div className="tv-slide absolute inset-0">
      {promo.image ? (
        <>
          {image && <img src={image} alt="" className="tv-kenburns absolute inset-0 size-full object-cover" style={vars} />}
          <div className="absolute inset-0 bg-gradient-to-t from-black/85 via-black/35 to-black/10" aria-hidden />
        </>
      ) : (
        <div className="tv-promo-bg absolute inset-0" aria-hidden>
          <span className="tv-float absolute -right-[8vw] -top-[10vh] size-[46vh] rounded-full bg-white/10" />
          <span className="tv-float absolute -bottom-[16vh] left-[8vw] size-[38vh] rounded-full bg-white/10" style={{ animationDelay: '-4s' }} />
          <Megaphone className="tv-float absolute right-[6vw] top-[18vh] size-[18vh] -rotate-12 text-white/15" style={{ animationDelay: '-2s' }} />
        </div>
      )}
      <div className="absolute inset-x-0 bottom-0 flex flex-col items-start gap-[1.6vh] px-[3vw] pb-[6vh] text-white">
        {promo.highlight && (
          <span className="tv-rise tv-pop-badge rounded-[1.6vh] bg-white px-[1.4vw] py-[0.8vh] text-[5vh] font-black leading-none text-brand shadow-xl" style={{ animationDelay: '150ms' }}>
            {promo.highlight}
          </span>
        )}
        <p className="tv-rise max-w-full break-words text-[8.5vh] font-bold leading-[1.02] drop-shadow-lg" style={{ animationDelay: '250ms' }}>{promo.title}</p>
        {promo.body && <p className="tv-rise max-w-[90%] text-[3.2vh] leading-snug text-white/90" style={{ animationDelay: '380ms' }}>{promo.body}</p>}
      </div>
    </div>
  )
}

function Idle({ waiting }: { waiting: number | null }) {
  return (
    <section className="flex min-h-0 flex-col items-center justify-center gap-[2vh] rounded-[3.5vh] bg-surface p-[4vh] text-center">
      <span className="tv-idle grid size-[12vh] place-items-center rounded-full bg-brand/15 text-brand"><Scissors className="size-[6vh]" aria-hidden /></span>
      <p className="text-[5vh] font-bold leading-tight text-ink">Aguarde, você será chamado</p>
      {waiting !== null && <p className="text-[2.8vh] text-muted">{waiting === 0 ? 'Ninguém aguardando agora.' : waiting === 1 ? '1 pessoa aguardando' : `${waiting} pessoas aguardando`}</p>}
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
            className={cx('tv-rise flex items-center gap-[1vw] rounded-[2vh] bg-surface px-[1.2vw] py-[1.3vh]', i === 0 && 'ring-1 ring-brand/40')}>
            <AvatarPair call={h} />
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

/** Profissional atrás, cliente na frente: círculos sobrepostos, ambos reconhecíveis. */
function AvatarPair({ call }: { call: TvCall }) {
  return (
    <span className="relative h-[5.4vh] w-[9.8vh] shrink-0" aria-hidden>
      <ProAvatar photo={call.professional_photo_url} initials={call.professional_initials ?? initialsOf(call.professional)}
        className="absolute left-0 top-0 size-[5.4vh] text-[1.9vh]" />
      <ClientAvatar call={call} className="absolute left-[4.4vh] top-0 size-[5.4vh] text-[1.9vh] ring-[0.4vh] ring-surface" />
    </span>
  )
}
