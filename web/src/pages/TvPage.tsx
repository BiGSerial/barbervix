import { Maximize, Volume2, Wifi, WifiOff } from 'lucide-react'
import type Pusher from 'pusher-js'
import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'
import type { TvState } from '../api/types'
import { BarberVixIcon } from '../components/shell/BarberVixLogo'
import { ProfessionalsBoard, Showcase } from '../components/tv/ProfessionalsBoard'
import { applyPalette } from '../lib/appearance'
import { cx } from '../lib/cx'
import { forgetBlobImages } from '../lib/blobImage'
import { connectRealtime } from '../lib/realtime'
import { TvTokenContext } from '../lib/tvToken'

/**
 * Painel da TV (regras T3–T7 da 1.5). Só exibe o que o servidor manda; o token do aparelho fica
 * guardado na TV e dá acesso apenas a este painel.
 */
const TOKEN_KEY = 'bvx.tv.token'

class TvError extends Error {
  readonly status: number
  constructor(status: number, message: string) {
    super(message)
    this.status = status
  }
}

async function tvFetch<T>(path: string, init: RequestInit & { token?: string } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' }
  if (init.token) headers.Authorization = `Bearer ${init.token}`
  let res: Response
  try {
    res = await fetch(`/api/v1${path}`, { ...init, headers, credentials: 'omit' })
  } catch {
    throw new TvError(0, 'Sem conexão. Tentando de novo…')
  }
  const body = await res.json().catch(() => null)
  if (!res.ok) throw new TvError(res.status, body?.error?.message ?? 'Erro inesperado.')
  return body as T
}

function readToken(): string | null {
  try { return localStorage.getItem(TOKEN_KEY) } catch { return null }
}

export function TvPage() {
  const [token, setToken] = useState<string | null>(readToken)
  useEffect(() => {
    document.title = 'Painel · BarberVix'
    document.documentElement.dataset.theme = 'dark' // até o servidor dizer o tema da TV (1.21)
  }, [])

  const unpair = useCallback(() => {
    try { localStorage.removeItem(TOKEN_KEY) } catch { /* sem armazenamento */ }
    forgetBlobImages()
    setToken(null)
  }, [])

  if (!token) return <Pairing onPaired={(t) => { try { localStorage.setItem(TOKEN_KEY, t) } catch { /* idem */ } setToken(t) }} />
  return <TvTokenContext.Provider value={token}><Board token={token} onUnpaired={unpair} /></TvTokenContext.Provider>
}

function Pairing({ onPaired }: { onPaired: (token: string) => void }) {
  const [code, setCode] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true); setError(null)
    try {
      const res = await tvFetch<{ data: { token: string } }>('/tv/pair', { method: 'POST', body: JSON.stringify({ code }) })
      onPaired(res.data.token)
    } catch (err) {
      setError((err as Error).message)
    } finally { setBusy(false) }
  }
  return (
    <div className="flex min-h-dvh flex-col items-center justify-center gap-8 bg-bg px-6 text-center">
      <BarberVixIcon className="size-14 rounded-xl" />
      <div>
        <h1 className="text-3xl font-semibold text-ink">Conectar esta TV ao painel</h1>
        <p className="mt-2 text-lg text-muted">No sistema, abra <strong>Configurações › Painel da TV</strong>, toque em “Conectar TV” e digite o código aqui.</p>
      </div>
      <form onSubmit={submit} className="flex w-full max-w-sm flex-col gap-4">
        <label htmlFor="tv-code" className="sr-only">Código de 6 dígitos</label>
        <input id="tv-code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} autoFocus value={code}
          onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
          className="rounded-2xl border-2 border-line bg-surface px-4 py-4 text-center font-mono text-5xl tracking-[0.4em] text-ink focus:border-brand focus:outline-none" />
        {error && <p role="alert" className="text-danger">{error}</p>}
        <button type="submit" disabled={code.length !== 6 || busy}
          className="min-h-14 rounded-2xl bg-brand text-xl font-semibold text-on-brand disabled:opacity-50">{busy ? 'Conectando…' : 'Conectar'}</button>
      </form>
      <p className="text-sm text-muted">BarberVix · por Vixforge Softwares</p>
    </div>
  )
}

/** "Ding-dong" gerado no navegador (sem arquivo de áudio). */
function chime(ctx: AudioContext) {
  const now = ctx.currentTime
  ;[[880, 0], [660, 0.35]].forEach(([freq, at]) => {
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()
    osc.type = 'sine'
    osc.frequency.value = freq
    gain.gain.setValueAtTime(0.0001, now + at)
    gain.gain.exponentialRampToValueAtTime(0.5, now + at + 0.02)
    gain.gain.exponentialRampToValueAtTime(0.0001, now + at + 0.9)
    osc.connect(gain).connect(ctx.destination)
    osc.start(now + at)
    osc.stop(now + at + 1)
  })
}

function Board({ token, onUnpaired }: { token: string; onUnpaired: () => void }) {
  const [state, setState] = useState<TvState | null>(null)
  const [offline, setOffline] = useState(false)
  const [live, setLive] = useState(false)
  const [logo, setLogo] = useState<string | null>(null)
  const [audio, setAudio] = useState<AudioContext | null>(null)
  const lastKey = useRef<string | null | undefined>(undefined)
  const pusherRef = useRef<Pusher | null>(null)
  const shownKey = useRef<string | null>(null)

  const load = useCallback(async () => {
    try {
      const res = await tvFetch<{ data: TvState }>('/tv/state', { token })
      // Nova chamada ou fim do destaque: o card do profissional se expande (ou volta) com animação.
      const nextKey = res.data.current?.call_key ?? null
      const morph = nextKey !== shownKey.current && res.data.display.layout === 'professionals'
        && typeof document.startViewTransition === 'function' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches
      shownKey.current = nextKey
      if (morph) document.startViewTransition(() => flushSync(() => setState(res.data)))
      else setState(res.data)
      setOffline(false)
    } catch (e) {
      if (e instanceof TvError && e.status === 401) onUnpaired()
      else setOffline(true)
    }
  }, [token, onUnpaired])

  // Consulta periódica: reserva quando o tempo real cai (T7).
  useEffect(() => {
    const first = window.setTimeout(() => void load(), 0)
    const id = window.setInterval(() => void load(), live ? 30_000 : 5_000)
    return () => { window.clearTimeout(first); window.clearInterval(id) }
  }, [load, live])

  // Fim do destaque: busca de novo quando o tempo acabar.
  const currentKey = state?.current?.call_key
  const highlightSec = state?.display.highlight_sec ?? 20
  useEffect(() => {
    if (!currentKey) return
    const id = window.setTimeout(() => void load(), highlightSec * 1000 + 500)
    return () => window.clearTimeout(id)
  }, [currentKey, highlightSec, load])

  const palette = state?.organization.palette
  useEffect(() => { if (palette) applyPalette(palette) }, [palette])
  const tvTheme = state?.organization.tv_theme
  useEffect(() => { if (tvTheme) document.documentElement.dataset.theme = tvTheme }, [tvTheme])

  useEffect(() => {
    if (!state?.organization.has_logo) return
    let url: string | null = null
    fetch('/api/v1/tv/logo', { headers: { Authorization: `Bearer ${token}` } })
      .then((r) => (r.ok ? r.blob() : null))
      .then((b) => { if (b) { url = URL.createObjectURL(b); setLogo(url) } })
      .catch(() => undefined)
    return () => { if (url) URL.revokeObjectURL(url) }
  }, [state?.organization.has_logo, token])

  // Tempo real: o evento só avisa; o estado vem da API.
  const rt = state?.realtime
  useEffect(() => {
    if (!rt) return
    const pusher = connectRealtime(rt, (socket_id, channel_name) =>
      tvFetch('/tv/realtime/auth', { method: 'POST', token, body: JSON.stringify({ socket_id, channel_name }) }))
    pusherRef.current = pusher
    const channel = pusher.subscribe(rt.channel)
    const onState = () => setLive(pusher.connection.state === 'connected' && channel.subscribed)
    channel.bind('pusher:subscription_succeeded', () => { onState(); void load() })
    channel.bind('queue.changed', () => void load())
    pusher.connection.bind('state_change', onState)
    return () => { pusher.disconnect(); pusherRef.current = null; setLive(false) }
  }, [rt?.key, rt?.host, rt?.port, rt?.channel, token, load]) // eslint-disable-line react-hooks/exhaustive-deps

  // Som a cada nova chamada ou rechamada (call_key muda).
  const key = state?.current?.call_key ?? null
  useEffect(() => {
    if (lastKey.current !== undefined && key && key !== lastKey.current && audio && state?.display.sound) chime(audio)
    if (state) lastKey.current = key
  }, [key, audio, state])

  const [now, setNow] = useState(() => new Date())
  useEffect(() => { const id = window.setInterval(() => setNow(new Date()), 10_000); return () => window.clearInterval(id) }, [])

  if (!state) {
    return <div className="grid min-h-dvh place-items-center bg-bg text-2xl text-muted">{offline ? 'Sem conexão. Tentando de novo…' : 'Carregando painel…'}</div>
  }
  const tz = state.unit.timezone
  const clock = new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit', timeZone: tz }).format(now)
  const date = new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: '2-digit', month: 'long', timeZone: tz }).format(now)
  const needsTap = state.display.sound && !audio

  return (
    <div className="flex min-h-dvh flex-col bg-bg text-ink" onClick={() => { if (!audio) setAudio(new AudioContext()) }}>
      <header className="flex items-center gap-6 px-[3vw] py-[2.5vh]">
        {logo ? <img src={logo} alt="" className="h-[7vh] w-auto rounded-xl" /> : null}
        <div className="min-w-0 flex-1">
          <p className="truncate text-[3.2vh] font-semibold">{state.organization.name}</p>
          <p className="truncate text-[2.2vh] text-muted">{state.unit.name}</p>
        </div>
        {state.queue_closed && (
          <p className="rounded-full bg-warn-soft px-[1.6vw] py-[1vh] text-[2.4vh] font-semibold text-warn">Fila encerrada por hoje</p>
        )}
        <div className="text-right">
          <p className="text-[5vh] font-semibold tabular-nums leading-none">{clock}</p>
          <p className="text-[2vh] text-muted first-letter:uppercase">{date}</p>
        </div>
      </header>
      <div className="barber-stripes h-[0.8vh]" aria-hidden />

      {state.display.layout === 'professionals' ? <ProfessionalsBoard state={state} /> : (
      <main className="grid flex-1 gap-[3vw] p-[3vw] lg:grid-cols-[1.6fr_1fr]">
          {!state.current && (state.promotions ?? []).length > 0 ? <Showcase promotions={state.promotions} seconds={state.promotion_seconds} waiting={null} /> : (
          <section aria-live="assertive" className={cx('flex flex-col items-center justify-center rounded-[3vh] p-[4vh] text-center transition-colors',
            state.current ? 'bg-brand text-on-brand' : 'bg-surface')}>
            {state.current ? (
              <div key={state.current.call_key} className="tv-call flex flex-col items-center gap-[2vh]">
                <p className="text-[3vh] font-medium uppercase tracking-[0.2em] opacity-80">Chamando</p>
                <p className="text-[12vh] font-bold leading-none">{state.current.name}</p>
                {state.current.station && <p className="text-[6vh] font-semibold">{state.current.station}</p>}
                {state.current.professional && <p className="text-[3.5vh] opacity-90">com {state.current.professional}</p>}
              </div>
            ) : (
              <div className="flex flex-col items-center gap-[2vh] text-muted">
                <BarberVixIcon className="size-[8vh] rounded-2xl opacity-60" />
                <p className="text-[3.5vh]">Aguarde ser chamado</p>
              </div>
            )}
          </section>
          )}
  
          <section className="flex flex-col gap-[1.5vh]">
            <h2 className="text-[2.6vh] font-semibold uppercase tracking-wider text-muted">Últimas chamadas</h2>
            {state.history.length === 0 ? <p className="text-[2.4vh] text-muted">Nenhuma chamada ainda hoje.</p> : (
              <ul className="flex flex-col gap-[1.2vh]">
                {state.history.map((c) => (
                  <li key={c.call_key} className="flex items-center gap-[1.5vw] rounded-[2vh] bg-surface px-[1.5vw] py-[1.6vh]">
                    <span className="min-w-0 flex-1 truncate text-[3.6vh] font-semibold">{c.name}</span>
                    {c.station && <span className="text-[2.8vh] text-brand-text">{c.station}</span>}
                    <span className="text-[2.2vh] tabular-nums text-muted">{c.time}</span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </main>
      )}

      <footer className="flex items-center gap-4 px-[3vw] pb-[2vh] text-[1.8vh] text-muted">
        <span className="inline-flex items-center gap-2">
          {offline ? <WifiOff className="size-[2vh] text-danger" aria-hidden /> : <Wifi className={cx('size-[2vh]', live ? 'text-success' : '')} aria-hidden />}
          {offline ? 'Sem conexão' : live ? 'Ao vivo' : 'Atualizando a cada 5 s'}
        </span>
        <span className="flex-1" />
        <button type="button" className="inline-flex items-center gap-2 rounded-lg px-2 py-1 hover:bg-surface"
          onClick={(e) => { e.stopPropagation(); void document.documentElement.requestFullscreen?.() }}>
          <Maximize className="size-[2vh]" aria-hidden /> Tela cheia
        </button>
        <span>BarberVix · por Vixforge Softwares</span>
      </footer>

      {needsTap && (
        <div className="fixed inset-x-0 bottom-[8vh] flex justify-center">
          <p className="inline-flex items-center gap-3 rounded-full bg-ink px-6 py-3 text-[2.4vh] text-bg shadow-lg">
            <Volume2 className="size-[3vh]" aria-hidden /> Toque na tela para ativar o som das chamadas
          </p>
        </div>
      )}
    </div>
  )
}
