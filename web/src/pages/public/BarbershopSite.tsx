import { useMutation, useQuery } from '@tanstack/react-query'
import { CalendarCheck, Clock, MapPin, MessageCircle, Phone, Scissors, UserRound } from 'lucide-react'
import { type FormEvent, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router'
import { api } from '../../api/client'
import type { PublicSite } from '../../api/types'
import { Modal } from '../../components/overlay'
import { Credit } from '../../components/shell/Credit'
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

  if (site.isPending) return <div className="grid min-h-dvh place-items-center bg-bg"><Loading /></div>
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

  return (
    <div className="min-h-dvh bg-bg">
      <header className="relative overflow-hidden bg-brand text-on-brand">
        <div aria-hidden className="absolute inset-0 bg-[radial-gradient(ellipse_at_80%_0%,rgb(255_255_255/0.18),transparent_55%)]" />
        <nav className="relative mx-auto flex max-w-5xl items-center justify-between gap-3 px-5 py-4" aria-label="Principal">
          <span className="flex min-w-0 items-center gap-3">
            {data.logo_url
              ? <img src={data.logo_url} alt="" className="size-11 rounded-xl bg-white/90 object-contain p-1" />
              : <span className="grid size-11 place-items-center rounded-xl bg-white/15 font-display text-xl font-semibold" aria-hidden>{data.name.charAt(0)}</span>}
            <span className="truncate font-display text-lg font-semibold">{data.name}</span>
          </span>
          <Link to={areaPath} className="shrink-0 rounded-xl px-3 py-2 text-sm font-semibold hover:bg-white/15">Minha área</Link>
        </nav>
        <div className="relative mx-auto max-w-5xl px-5 pb-14 pt-8">
          <h1 className="max-w-2xl font-display text-4xl font-semibold leading-tight sm:text-5xl">{data.name}</h1>
          {data.units[0]?.address && <p className="mt-3 flex items-center gap-2 opacity-90"><MapPin className="size-4" aria-hidden />{data.units.length > 1 ? `${data.units.length} unidades` : data.units[0].address}</p>}
          <div className="mt-8 flex flex-col gap-3 sm:flex-row">
            {data.client_signup && (
              <button type="button" onClick={() => setModal('signup')} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-on-brand px-6 font-semibold text-brand hover:opacity-90">
                <UserRound className="size-5" aria-hidden /> Quero me cadastrar
              </button>
            )}
            <button type="button" onClick={() => setModal('login')} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border border-current/40 px-6 font-semibold hover:bg-white/15">
              <CalendarCheck className="size-5" aria-hidden /> Ver meus horários
            </button>
          </div>
        </div>
      </header>

      <main className="mx-auto flex max-w-5xl flex-col gap-14 px-5 py-12">
        {data.services.length > 0 && (
          <section aria-labelledby="servicos">
            <h2 id="servicos" className="font-display text-2xl font-semibold text-ink">Serviços</h2>
            <ul className="mt-5 grid gap-3 sm:grid-cols-2">
              {data.services.map((s) => (
                <li key={s.name} className="flex items-start gap-4 rounded-2xl border border-line bg-surface p-4 shadow-card">
                  <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text" aria-hidden><Scissors className="size-5" /></span>
                  <span className="min-w-0 flex-1">
                    <span className="block font-semibold text-ink">{s.name}</span>
                    {s.description && <span className="block text-sm text-muted">{s.description}</span>}
                    <span className="mt-1 flex items-center gap-1 text-sm text-muted"><Clock className="size-3.5" aria-hidden />{s.duration_min} min</span>
                  </span>
                  {s.price_label && <span className="font-semibold tabular-nums text-ink">{s.price_label}</span>}
                </li>
              ))}
            </ul>
          </section>
        )}

        {data.team.length > 0 && (
          <section aria-labelledby="equipe">
            <h2 id="equipe" className="font-display text-2xl font-semibold text-ink">Quem atende</h2>
            <ul className="mt-5 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
              {data.team.map((p) => (
                <li key={p.name} className="flex flex-col items-center gap-3 rounded-2xl border border-line bg-surface p-5 text-center shadow-card">
                  <Avatar name={p.name} src={p.photo_url} size="xl" />
                  <span className="font-semibold text-ink">{p.name}</span>
                </li>
              ))}
            </ul>
          </section>
        )}

        <section aria-labelledby="onde">
          <h2 id="onde" className="font-display text-2xl font-semibold text-ink">{data.units.length > 1 ? 'Unidades' : 'Onde estamos'}</h2>
          <ul className="mt-5 grid gap-4 lg:grid-cols-2">
            {data.units.map((u) => (
              <li key={u.id} className="rounded-2xl border border-line bg-surface p-5 shadow-card">
                <p className="text-lg font-semibold text-ink">{u.name}</p>
                {u.address && <p className="mt-1 flex items-start gap-2 text-muted"><MapPin className="mt-0.5 size-4 shrink-0" aria-hidden />{u.address}</p>}
                <div className="mt-3 flex flex-wrap gap-2">
                  {u.phone && <a href={`tel:${u.phone.replace(/\D/g, '')}`} className="inline-flex items-center gap-1.5 rounded-xl border border-line px-3 py-1.5 text-sm font-medium text-ink hover:border-brand-text"><Phone className="size-4" aria-hidden />{u.phone}</a>}
                  {u.whatsapp && <a href={`https://wa.me/${u.whatsapp}`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-xl border border-line px-3 py-1.5 text-sm font-medium text-ink hover:border-brand-text"><MessageCircle className="size-4" aria-hidden />WhatsApp</a>}
                </div>
                <dl className="mt-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                  {u.hours.map((h) => (
                    <div key={h.label} className="contents">
                      <dt className="text-muted">{h.label}</dt>
                      <dd className={h.text === 'Fechado' ? 'text-muted' : 'tabular-nums text-ink'}>{h.text}</dd>
                    </div>
                  ))}
                </dl>
              </li>
            ))}
          </ul>
        </section>

        <section aria-labelledby="trabalhe" className="rounded-3xl border border-dashed border-line p-6 text-center">
          <h2 id="trabalhe" className="font-semibold text-ink">Trabalha aqui ou quer trabalhar?</h2>
          <p className="mt-1 text-sm text-muted">Crie sua conta de profissional no BarberVix e peça para entrar na equipe.</p>
          <Link to={`/cadastro?perfil=profissional&barbearia=${encodeURIComponent(data.subdomain)}`} className="mt-3 inline-block font-semibold text-brand-text hover:underline">Criar conta de profissional</Link>
        </section>
      </main>

      <footer className="border-t border-line py-8"><Credit className="justify-center" /></footer>

      <SignupModal open={modal === 'signup'} onClose={() => setModal(null)} site={data} />
      <LoginModal open={modal === 'login'} onClose={() => setModal(null)} site={data} onSignup={data.client_signup ? () => setModal('signup') : undefined} />
    </div>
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
