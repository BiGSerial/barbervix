import { useMutation, useQuery } from '@tanstack/react-query'
import { ArrowRight, CalendarCheck, Clock, MapPin, MessageCircle, Navigation, Phone, UserRound } from 'lucide-react'
import { type FormEvent, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router'
import { api } from '../../api/client'
import type { PublicSite } from '../../api/types'
import { Modal } from '../../components/overlay'
import { Avatar, Button, ErrorAlert, Loading, TextField } from '../../components/ui'
import { applyPalette, applySystemTheme, useSiteManifest } from '../../lib/appearance'
import { useDocumentTitle } from '../../lib/hooks'

/** /b/:subdomain — a mesma página, pelo caminho (útil para compartilhar e para testar sem o endereço próprio). */
export function BarbershopSiteRoute() {
  const { subdomain = '' } = useParams()
  return <BarbershopSite subdomain={subdomain} byPath />
}

/**
 * Página padrão de cada barbearia (1.37). O modelo é o mesmo para todas: mudam a cor, o logo e o
 * tema escolhidos pela barbearia. O conteúdo vem do servidor (só o que é público).
 */
export function BarbershopSite({ subdomain, byPath = false }: { subdomain: string; byPath?: boolean }) {
  const site = useQuery({ queryKey: ['public-site', subdomain], queryFn: () => api.get<{ data: PublicSite }>(`/public/sites/${encodeURIComponent(subdomain)}`), retry: false })
  const data = site.data?.data
  useDocumentTitle(data?.name)
  useEffect(() => {
    if (!data) return
    applySystemTheme()
    applyPalette(data.palette)
  }, [data])
  useSiteManifest(data ? `/api/v1/public/sites/${encodeURIComponent(data.subdomain)}/manifest.webmanifest${byPath ? '?caminho=1' : ''}` : null)
  const [modal, setModal] = useState<'signup' | 'login' | null>(null)
  const areaPath = byPath ? `/minha-area?b=${encodeURIComponent(subdomain)}` : '/minha-area'
  // Aberta por /b/<endereco> fora do endereço dela: vai para o endereço próprio (H1).
  const elsewhere = byPath && data ? new URL(data.url).host !== window.location.host : false
  useEffect(() => {
    if (elsewhere && data) window.location.replace(data.url)
  }, [elsewhere, data])

  if (site.isPending || elsewhere) return <div className="grid min-h-dvh place-items-center bg-[#0d0b0a]"><Loading /></div>
  if (!data) {
    return (
      <main className="grid min-h-dvh place-items-center bg-bg p-6 text-center">
        <div className="max-w-sm">
          <h1 className="font-display text-2xl font-semibold text-ink">Página não encontrada</h1>
          <p className="mt-2 text-muted">Confira o endereço com a barbearia.</p>
          <Link to="/" className="mt-4 inline-block font-semibold text-brand-text hover:underline">Ir para o início</Link>
        </div>
      </main>
    )
  }

  const main = data.units[0]
  const openSignup = () => setModal('signup')
  const openLogin = () => setModal('login')

  return (
    <div className="min-h-dvh bg-bg pb-24 text-ink sm:pb-0">
      <SiteNav site={data} areaPath={areaPath} />

      {/* Hero: sempre escuro, com a cor da barbearia como luz */}
      <header className="relative isolate overflow-hidden bg-[#0d0b0a] text-[#f5efe6]">
        <div aria-hidden className="absolute inset-0 -z-10" style={{ background: 'radial-gradient(60% 70% at 85% 10%, color-mix(in oklab, var(--brand) 55%, transparent), transparent 70%), radial-gradient(50% 60% at 0% 100%, color-mix(in oklab, var(--brand) 30%, transparent), transparent 70%)' }} />
        <div aria-hidden className="pointer-events-none absolute -right-[8vw] top-1/2 -z-10 -translate-y-1/2 select-none font-display text-[52vw] font-bold leading-none text-white/[0.04] lg:text-[34vw]">
          {data.name.charAt(0)}
        </div>
        <div aria-hidden className="absolute -left-24 bottom-24 -z-10 h-10 w-[140%] -rotate-6 opacity-20" style={{ background: 'repeating-linear-gradient(-45deg, var(--brand) 0 18px, transparent 18px 36px)' }} />

        <div className="mx-auto grid min-h-[88svh] max-w-6xl items-center gap-12 px-5 pb-20 pt-32 lg:grid-cols-[1.2fr_0.8fr]">
          <div>
            {main && (
              <p className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3 py-1.5 text-sm backdrop-blur">
                <span className={`size-2 rounded-full ${main.status.open ? 'bg-emerald-400 shadow-[0_0_0_4px_rgb(52_211_153/0.2)]' : 'bg-white/40'}`} aria-hidden />
                {main.status.label}
              </p>
            )}
            <h1 className="mt-6 font-display text-5xl font-semibold leading-[0.95] tracking-tight sm:text-7xl lg:text-8xl">{data.name}</h1>
            {main?.address && <p className="mt-5 flex items-center gap-2 text-lg text-white/70"><MapPin className="size-5 shrink-0" aria-hidden />{data.units.length > 1 ? `${data.units.length} unidades` : main.address}</p>}
            <p className="mt-4 max-w-xl text-lg text-white/70">Cadastre-se e acompanhe seus horários e a sua vez na fila pelo celular.</p>
            <div className="mt-9 flex flex-col gap-3 sm:flex-row">
              {data.client_signup && (
                <button type="button" onClick={openSignup} className="inline-flex min-h-14 items-center justify-center gap-2 rounded-2xl bg-brand px-7 text-lg font-semibold text-on-brand shadow-[0_12px_40px_-12px_var(--brand)] transition hover:-translate-y-0.5 hover:bg-brand-hover">
                  Quero me cadastrar <ArrowRight className="size-5" aria-hidden />
                </button>
              )}
              <button type="button" onClick={openLogin} className="inline-flex min-h-14 items-center justify-center gap-2 rounded-2xl border border-white/20 px-7 text-lg font-semibold transition hover:bg-white/10">
                <CalendarCheck className="size-5" aria-hidden /> Ver meus horários
              </button>
            </div>
            <dl className="mt-12 grid max-w-lg grid-cols-3 gap-4 sm:gap-10">
              {[
                [String(data.services.length), data.services.length === 1 ? 'serviço' : 'serviços'],
                ...(data.price_from_label ? [[data.price_from_label, 'a partir de']] : []),
                ...(data.team.length ? [[String(data.team.length), data.team.length === 1 ? 'profissional' : 'profissionais']] : []),
              ].map(([value, label]) => (
                <div key={label} className="flex flex-col-reverse">
                  <dt className="text-[11px] uppercase tracking-[0.16em] text-white/50 sm:text-sm">{label}</dt>
                  <dd className="whitespace-nowrap font-display text-2xl font-semibold sm:text-3xl">{value}</dd>
                </div>
              ))}
            </dl>
          </div>

          <aside aria-label="Resumo" className="hidden rounded-[2rem] border border-white/10 bg-white/[0.06] p-7 backdrop-blur-md lg:block">
            <div className="flex items-center gap-4">
              {data.logo_url
                ? <img src={data.logo_url} alt="" className="size-20 rounded-2xl bg-white object-contain p-2" />
                : <span className="grid size-20 place-items-center rounded-2xl bg-brand font-display text-4xl font-semibold text-on-brand" aria-hidden>{data.name.charAt(0)}</span>}
              <div className="min-w-0">
                <p className="truncate font-display text-xl font-semibold">{data.name}</p>
                {main && <p className="text-sm text-white/60">{main.name}</p>}
              </div>
            </div>
            {data.team.length > 0 && (
              <div className="mt-7">
                <p className="text-sm uppercase tracking-[0.18em] text-white/50">Quem atende</p>
                <div className="mt-3 flex -space-x-3">
                  {data.team.slice(0, 6).map((p) => (
                    <span key={p.name} className="rounded-full ring-4 ring-[#1b1715]"><Avatar name={p.name} src={p.photo_url} size="lg" /></span>
                  ))}
                </div>
              </div>
            )}
            {main && (
              <div className="mt-7 space-y-3 border-t border-white/10 pt-6 text-sm">
                <p className="flex items-center justify-between gap-3"><span className="text-white/60">Hoje</span><span className="font-semibold tabular-nums">{main.hours[main.today]?.text}</span></p>
                {main.maps_url && <a href={main.maps_url} target="_blank" rel="noopener noreferrer" className="flex items-center justify-between gap-3 font-semibold hover:underline">Como chegar <Navigation className="size-4" aria-hidden /></a>}
                {main.whatsapp && <a href={`https://wa.me/${main.whatsapp}`} target="_blank" rel="noopener noreferrer" className="flex items-center justify-between gap-3 font-semibold hover:underline">WhatsApp <MessageCircle className="size-4" aria-hidden /></a>}
              </div>
            )}
          </aside>
        </div>
        <div aria-hidden className="h-2.5" style={{ background: 'repeating-linear-gradient(-45deg, var(--brand) 0 12px, #f5efe6 12px 24px)' }} />
      </header>

      <main>
        {data.services.length > 0 && (
          <section id="servicos" aria-labelledby="servicos-titulo" className="scroll-mt-20">
            <div className="mx-auto grid max-w-6xl gap-12 px-5 py-24 lg:grid-cols-[0.8fr_2fr]">
              <SectionTitle id="servicos-titulo" eyebrow="Serviços" title="O que fazemos" text={data.price_from_label ? 'Valores de tabela; o total sai na comanda.' : 'Pergunte os valores na barbearia.'} />
              <ul className="grid gap-x-14 gap-y-2 sm:grid-cols-2">
                {data.services.map((s) => (
                  <li key={s.name} className="group border-b border-line py-5">
                    <div className="flex items-baseline gap-3">
                      <span className="text-lg font-semibold">{s.name}</span>
                      <span aria-hidden className="mb-1 flex-1 border-b-2 border-dotted border-line" />
                      {s.price_label && <span className="font-display text-xl font-semibold tabular-nums text-brand-text">{s.price_label}</span>}
                    </div>
                    <p className="mt-1 flex items-center gap-1.5 text-sm text-muted"><Clock className="size-3.5" aria-hidden />{s.duration_min} min{s.description ? ` · ${s.description}` : ''}</p>
                  </li>
                ))}
              </ul>
            </div>
          </section>
        )}

        {data.team.length > 0 && (
          <section id="equipe" aria-labelledby="equipe-titulo" className="scroll-mt-20 bg-surface-2">
            <div className="mx-auto max-w-6xl px-5 py-24">
              <SectionTitle id="equipe-titulo" eyebrow="Equipe" title="Quem atende" />
              <ul className={`mt-12 grid grid-cols-2 gap-4 sm:gap-6 ${data.team.length >= 4 ? 'lg:grid-cols-4' : data.team.length === 3 ? 'lg:grid-cols-3' : 'lg:max-w-2xl'}`}>
                {data.team.map((p) => (
                  <li key={p.name} className="group relative aspect-[3/4] overflow-hidden rounded-3xl bg-[#1b1715] shadow-card">
                    {p.photo_url
                      ? <img src={p.photo_url} alt="" className="absolute inset-0 size-full object-cover transition duration-500 group-hover:scale-105" />
                      : (
                        <div aria-hidden className="absolute inset-0 grid place-items-center" style={{ background: 'linear-gradient(160deg, color-mix(in oklab, var(--brand) 85%, black), #120f0e 80%)' }}>
                          <span className="font-display text-7xl font-semibold text-white/85">{initials(p.name)}</span>
                        </div>
                      )}
                    <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/85 via-black/40 to-transparent p-5 pt-16">
                      <p className="font-display text-xl font-semibold text-white">{p.name}</p>
                    </div>
                  </li>
                ))}
              </ul>
            </div>
          </section>
        )}

        <section id="onde" aria-labelledby="onde-titulo" className="scroll-mt-20">
          <div className="mx-auto max-w-6xl px-5 py-24">
            <SectionTitle id="onde-titulo" eyebrow={data.units.length > 1 ? 'Unidades' : 'Endereço'} title="Onde estamos" />
            <ul className="mt-12 flex flex-col gap-6">
              {data.units.map((u) => (
                <li key={u.id} className="grid overflow-hidden rounded-[2rem] border border-line bg-surface shadow-card lg:grid-cols-[1.1fr_1fr]">
                  <div className="flex flex-col p-7 sm:p-9">
                    <span className={`inline-flex w-fit items-center gap-2 rounded-full px-3 py-1 text-sm font-semibold ${u.status.open ? 'bg-success-soft text-success' : 'bg-surface-2 text-muted'}`}>
                      <span className={`size-2 rounded-full ${u.status.open ? 'bg-success' : 'bg-muted'}`} aria-hidden />{u.status.label}
                    </span>
                    <h3 className="mt-5 font-display text-3xl font-semibold">{u.name}</h3>
                    {u.address && <p className="mt-2 flex items-start gap-2 text-lg text-muted"><MapPin className="mt-1 size-5 shrink-0" aria-hidden />{u.address}</p>}
                    <div className="mt-auto flex flex-wrap gap-3 pt-8">
                      {u.maps_url && <a href={u.maps_url} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-12 items-center gap-2 rounded-xl bg-brand px-5 font-semibold text-on-brand hover:bg-brand-hover"><Navigation className="size-4" aria-hidden />Como chegar</a>}
                      {u.whatsapp && <a href={`https://wa.me/${u.whatsapp}`} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-12 items-center gap-2 rounded-xl border border-line px-5 font-semibold hover:border-brand-text"><MessageCircle className="size-4" aria-hidden />WhatsApp</a>}
                      {u.phone && <a href={`tel:${u.phone.replace(/\D/g, '')}`} className="inline-flex min-h-12 items-center gap-2 rounded-xl border border-line px-5 font-semibold hover:border-brand-text"><Phone className="size-4" aria-hidden />{u.phone}</a>}
                    </div>
                  </div>
                  <dl className="border-t border-line bg-surface-2/60 p-7 sm:p-9 lg:border-l lg:border-t-0">
                    {u.hours.map((h, i) => {
                      const today = i === u.today
                      return (
                        <div key={h.label} className={`flex items-center justify-between gap-4 rounded-xl px-4 py-2.5 ${today ? 'bg-brand-soft font-semibold text-brand-text' : ''}`}>
                          <dt className={today ? '' : 'text-muted'}>{h.label}{today && <span className="ml-2 text-xs uppercase tracking-wider">hoje</span>}</dt>
                          <dd className={`tabular-nums ${h.text === 'Fechado' && !today ? 'text-muted' : ''}`}>{h.text}</dd>
                        </div>
                      )
                    })}
                  </dl>
                </li>
              ))}
            </ul>
          </div>
        </section>

        <section aria-labelledby="cta-titulo" className="relative isolate overflow-hidden bg-brand text-on-brand">
          <div aria-hidden className="absolute inset-y-0 right-0 -z-10 w-1/3 opacity-15" style={{ background: 'repeating-linear-gradient(-45deg, currentColor 0 14px, transparent 14px 28px)' }} />
          <div className="mx-auto flex max-w-6xl flex-col items-start gap-6 px-5 py-20 lg:flex-row lg:items-center lg:justify-between">
            <div>
              <h2 id="cta-titulo" className="font-display text-4xl font-semibold leading-tight sm:text-5xl">Seus horários na palma da mão.</h2>
              <p className="mt-3 max-w-xl text-lg opacity-85">Veja o próximo horário, avise que chegou e saiba quando é a sua vez. Sem senha: o acesso chega no seu e-mail.</p>
            </div>
            <button type="button" onClick={data.client_signup ? openSignup : openLogin} className="inline-flex min-h-14 shrink-0 items-center gap-2 rounded-2xl bg-on-brand px-8 text-lg font-semibold text-brand transition hover:-translate-y-0.5">
              {data.client_signup ? 'Quero me cadastrar' : 'Ver meus horários'} <ArrowRight className="size-5" aria-hidden />
            </button>
          </div>
        </section>
      </main>

      <footer className="bg-[#0d0b0a] text-[#f5efe6]">
        <div className="mx-auto grid max-w-6xl gap-10 px-5 py-14 sm:grid-cols-[1.4fr_1fr]">
          <div>
            <p className="font-display text-2xl font-semibold">{data.name}</p>
            {main?.address && <p className="mt-2 text-white/60">{main.address}</p>}
          </div>
          <ul className="flex flex-col gap-2 text-sm">
            <li><Link to={areaPath} className="font-semibold hover:underline">Minha área</Link></li>
            <li><Link to={`/cadastro?barbearia=${encodeURIComponent(data.subdomain)}`} className="text-white/70 hover:text-white hover:underline">Trabalha aqui? Peça para entrar na equipe</Link></li>
          </ul>
        </div>
        <div className="border-t border-white/10 py-6"><p className="text-center text-xs text-white/50">Página feita com BarberVix · por Vixforge Softwares</p></div>
      </footer>

      {/* Celular: ações sempre à mão */}
      <div className="fixed inset-x-0 bottom-0 z-30 flex gap-2 border-t border-line bg-surface/95 p-3 backdrop-blur sm:hidden">
        {data.client_signup && <button type="button" onClick={openSignup} className="min-h-12 flex-1 rounded-xl bg-brand font-semibold text-on-brand">Cadastrar</button>}
        <button type="button" onClick={openLogin} className="min-h-12 flex-1 rounded-xl border border-line font-semibold">Meus horários</button>
      </div>

      <SignupModal open={modal === 'signup'} onClose={() => setModal(null)} site={data} />
      <LoginModal open={modal === 'login'} onClose={() => setModal(null)} site={data} onSignup={data.client_signup ? openSignup : undefined} />
    </div>
  )
}

function initials(name: string) {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w.charAt(0).toUpperCase()).join('')
}

function SectionTitle({ id, eyebrow, title, text }: { id: string; eyebrow: string; title: string; text?: string }) {
  return (
    <div>
      <p className="text-sm font-semibold uppercase tracking-[0.2em] text-brand-text">{eyebrow}</p>
      <h2 id={id} className="mt-3 font-display text-4xl font-semibold leading-tight sm:text-5xl">{title}</h2>
      {text && <p className="mt-3 text-muted">{text}</p>}
    </div>
  )
}

/** Barra do topo: transparente sobre a capa, sólida ao rolar. */
function SiteNav({ site, areaPath }: { site: PublicSite; areaPath: string }) {
  const [solid, setSolid] = useState(false)
  useEffect(() => {
    const onScroll = () => setSolid(window.scrollY > 40)
    onScroll()
    window.addEventListener('scroll', onScroll, { passive: true })
    return () => window.removeEventListener('scroll', onScroll)
  }, [])
  return (
    <nav aria-label="Principal" className={`fixed inset-x-0 top-0 z-30 transition-colors duration-300 ${solid ? 'border-b border-line bg-surface/90 text-ink backdrop-blur' : 'text-[#f5efe6]'}`}>
      <div className="mx-auto flex max-w-6xl items-center justify-between gap-4 px-5 py-4">
        <a href="#" className="flex min-w-0 items-center gap-3">
          {site.logo_url
            ? <img src={site.logo_url} alt="" className="size-10 rounded-xl bg-white object-contain p-1" />
            : <span className="grid size-10 place-items-center rounded-xl bg-brand font-display text-lg font-semibold text-on-brand" aria-hidden>{site.name.charAt(0)}</span>}
          <span className="truncate font-display text-lg font-semibold">{site.name}</span>
        </a>
        <div className="flex items-center gap-1">
          {site.services.length > 0 && <a href="#servicos" className="hidden rounded-xl px-3 py-2 text-sm font-semibold hover:bg-black/5 md:inline-block">Serviços</a>}
          {site.team.length > 0 && <a href="#equipe" className="hidden rounded-xl px-3 py-2 text-sm font-semibold hover:bg-black/5 md:inline-block">Equipe</a>}
          <a href="#onde" className="hidden rounded-xl px-3 py-2 text-sm font-semibold hover:bg-black/5 md:inline-block">Onde estamos</a>
          <Link to={areaPath} className={`ml-2 inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold ${solid ? 'bg-brand text-on-brand' : 'bg-white/10 hover:bg-white/20'}`}>
            <UserRound className="size-4" aria-hidden /> Minha área
          </Link>
        </div>
      </div>
    </nav>
  )
}

function SignupModal({ open, onClose, site }: { open: boolean; onClose: () => void; site: PublicSite }) {
  const [form, setForm] = useState({ name: '', email: '', phone: '', consent: false })
  const send = useMutation({ mutationFn: () => api.post<{ data: { message: string } }>(`/public/sites/${encodeURIComponent(site.subdomain)}/clients`, form) })
  const close = () => { onClose(); send.reset() }
  const submit = (e: FormEvent) => { e.preventDefault(); send.mutate() }
  return (
    <Modal open={open} onOpenChange={(o) => !o && close()} title={`Cadastro na ${site.name}`} description="Seus dados ficam só com a barbearia.">
      {send.isSuccess ? (
        <div role="status" className="flex flex-col gap-4">
          <p className="text-ink">{send.data.data.message}</p>
          <p className="text-sm text-muted">Não chegou? Veja a caixa de spam. O link vale por 48 horas.</p>
          <Button onClick={close}>Entendi</Button>
        </div>
      ) : (
        <form onSubmit={submit} className="flex flex-col gap-4">
          <ErrorAlert error={send.error} />
          <TextField label="Nome" autoComplete="name" required minLength={2} maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
          <TextField label="E-mail" type="email" autoComplete="email" required maxLength={254} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} hint="Enviamos um link para confirmar." />
          <TextField label="Celular (opcional)" type="tel" autoComplete="tel" inputMode="tel" maxLength={30} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} placeholder="(27) 99999-8888" />
          <label className="flex items-start gap-3 rounded-xl bg-surface-2 p-3 text-sm text-ink">
            <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" checked={form.consent} onChange={(e) => setForm({ ...form, consent: e.target.checked })} required />
            <span>Autorizo a {site.name} a usar meu nome, e-mail e celular para o meu cadastro e para avisos dos meus atendimentos. Posso pedir a exclusão pela minha área quando quiser. Não pedimos CPF.</span>
          </label>
          <Button type="submit" loading={send.isPending}>Cadastrar</Button>
        </form>
      )}
    </Modal>
  )
}

function LoginModal({ open, onClose, site, onSignup }: { open: boolean; onClose: () => void; site: PublicSite; onSignup?: () => void }) {
  const [email, setEmail] = useState('')
  const send = useMutation({ mutationFn: () => api.post<{ data: { message: string } }>(`/public/sites/${encodeURIComponent(site.subdomain)}/client-login`, { email }) })
  const close = () => { onClose(); send.reset() }
  return (
    <Modal open={open} onOpenChange={(o) => !o && close()} title="Ver meus horários" description="Sem senha: mandamos um link de entrada para o e-mail do seu cadastro.">
      {send.isSuccess ? (
        <div role="status" className="flex flex-col gap-4">
          <p className="text-ink">{send.data.data.message}</p>
          <p className="text-sm text-muted">O link vale por 15 minutos.</p>
          <Button onClick={close}>Entendi</Button>
        </div>
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); send.mutate() }} className="flex flex-col gap-4">
          <ErrorAlert error={send.error} />
          <TextField label="E-mail do cadastro" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
          <Button type="submit" loading={send.isPending}>Receber link</Button>
          {onSignup && <button type="button" onClick={onSignup} className="text-sm font-semibold text-brand-text hover:underline">Ainda não tenho cadastro</button>}
        </form>
      )}
    </Modal>
  )
}
