import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, History, LogOut, MapPin, Pencil, Scissors, Trash2, UserRound } from 'lucide-react'
import { type FormEvent, useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { api, ApiError } from '../../api/client'
import type { ClientAreaData } from '../../api/types'
import { Modal, useConfirm } from '../../components/overlay'
import { Credit } from '../../components/shell/Credit'
import { Button, ErrorAlert, Loading, TextField } from '../../components/ui'
import { applyPalette, applySystemTheme, useSiteManifest } from '../../lib/appearance'
import { fieldErrors } from '../../lib/errors'
import { useDocumentTitle } from '../../lib/hooks'

function useOnce(run: () => void) {
  const done = useRef(false)
  useEffect(() => {
    if (done.current) return
    done.current = true
    run()
  }, [run])
}

function Centered({ children }: { children: React.ReactNode }) {
  return <main className="grid min-h-dvh place-items-center bg-bg p-6"><div className="flex w-full max-w-sm flex-col gap-4 text-center">{children}</div></main>
}

/** /cliente/confirmar/:token — conclui o cadastro feito na página da barbearia e já entra na área. */
export function ClientConfirmPage() {
  const { token = '' } = useParams()
  const navigate = useNavigate()
  useDocumentTitle('Confirmar cadastro')
  const confirm = useMutation({
    mutationFn: () => api.post<{ data: { first_name: string; organization: { subdomain: string } } }>('/public/client/confirm', { token }),
    onSuccess: (res) => navigate(`/minha-area?b=${encodeURIComponent(res.data.organization.subdomain)}&bemvindo=1`, { replace: true }),
  })
  useOnce(confirm.mutate)
  return <Centered>{confirm.isError ? <><ErrorAlert error={confirm.error} /><Link to="/" className="font-semibold text-brand-text hover:underline">Voltar</Link></> : <Loading />}</Centered>
}

/** /cliente/entrar/:token — link de entrada enviado por e-mail. */
export function ClientLoginLinkPage() {
  const { token = '' } = useParams()
  const navigate = useNavigate()
  useDocumentTitle('Entrar')
  const open = useMutation({
    mutationFn: () => api.post<{ data: { organization: { subdomain: string } } }>('/public/client/session', { token }),
    onSuccess: (res) => navigate(`/minha-area?b=${encodeURIComponent(res.data.organization.subdomain)}`, { replace: true }),
  })
  useOnce(open.mutate)
  return <Centered>{open.isError ? <><ErrorAlert error={open.error} /><Link to="/" className="font-semibold text-brand-text hover:underline">Voltar</Link></> : <Loading />}</Centered>
}

/** /minha-area — área do cliente: próximos horários, histórico e dados. */
export function ClientAreaPage() {
  const [params] = useSearchParams()
  const welcome = params.get('bemvindo') === '1'
  const queryClient = useQueryClient()
  const area = useQuery({ queryKey: ['client-area'], queryFn: () => api.get<{ data: ClientAreaData }>('/client/me'), retry: false })
  const data = area.data?.data
  useDocumentTitle(data ? `Minha área · ${data.site.name}` : 'Minha área')
  useEffect(() => {
    if (!data) return
    applySystemTheme()
    applyPalette(data.site.palette)
  }, [data])
  useSiteManifest(data ? `/api/v1/public/sites/${encodeURIComponent(data.site.subdomain)}/manifest.webmanifest${params.get('b') ? '?caminho=1' : ''}` : null)
  const [editing, setEditing] = useState(false)
  const [confirm, confirmElement] = useConfirm()
  const sitePath = (sub: string) => (params.get('b') ? `/b/${sub}` : '/')

  const logout = useMutation({
    mutationFn: () => api.post('/client/logout'),
    onSuccess: () => queryClient.removeQueries({ queryKey: ['client-area'] }),
  })
  const deletion = useMutation({
    mutationFn: () => api.post('/client/deletion'),
    onSuccess: () => queryClient.removeQueries({ queryKey: ['client-area'] }),
  })

  if (area.isPending) return <Centered><Loading /></Centered>
  if (logout.isSuccess || deletion.isSuccess || (area.error instanceof ApiError && area.error.status === 401)) {
    const sub = params.get('b')
    return (
      <Centered>
        <UserRound className="mx-auto size-12 text-muted" aria-hidden />
        <h1 className="font-display text-2xl font-semibold text-ink">{deletion.isSuccess ? 'Pedido de exclusão enviado' : 'Entre pela página da barbearia'}</h1>
        <p className="text-muted">{deletion.isSuccess
          ? 'A barbearia vai tratar o seu pedido. Alguns dados de atendimentos pagos podem precisar ser guardados pelo prazo da lei fiscal.'
          : 'Toque em “Ver meus horários” e informe o e-mail do cadastro: mandamos um link para entrar, sem senha.'}</p>
        {sub && <Link to={`/b/${sub}`} className="font-semibold text-brand-text hover:underline">Abrir a página da barbearia</Link>}
      </Centered>
    )
  }
  if (!data) return <Centered><ErrorAlert error={area.error} /></Centered>

  const askDeletion = async () => {
    if (await confirm({
      title: 'Pedir a exclusão do seu cadastro?',
      description: `A ${data.site.name} recebe o pedido e apaga seus dados. Seu acesso a esta área termina agora e os avisos param. Dados de atendimentos pagos podem ser guardados pelo prazo da lei fiscal.`,
      confirmLabel: 'Pedir exclusão',
    })) deletion.mutate()
  }

  return (
    <div className="min-h-dvh bg-bg">
      {confirmElement}
      <header className="relative isolate overflow-hidden bg-[#0d0b0a] text-[#f5efe6]">
        <div aria-hidden className="absolute inset-0 -z-10" style={{ background: 'radial-gradient(70% 90% at 90% 0%, color-mix(in oklab, var(--brand) 55%, transparent), transparent 70%)' }} />
        <div className="mx-auto flex max-w-3xl items-center justify-between gap-3 px-5 py-4">
          <Link to={sitePath(data.site.subdomain)} className="flex min-w-0 items-center gap-3">
            {data.site.logo_url
              ? <img src={data.site.logo_url} alt="" className="size-10 rounded-xl bg-white/90 object-contain p-1" />
              : <span className="grid size-10 place-items-center rounded-xl bg-brand font-display text-lg font-semibold text-on-brand" aria-hidden>{data.site.name.charAt(0)}</span>}
            <span className="truncate font-display font-semibold">{data.site.name}</span>
          </Link>
          <button type="button" onClick={() => logout.mutate()} className="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-semibold hover:bg-white/15">
            <LogOut className="size-4" aria-hidden /> Sair
          </button>
        </div>
        <div className="mx-auto max-w-3xl px-5 pb-8 pt-2">
          <h1 className="font-display text-3xl font-semibold">Olá, {data.client.first_name}!</h1>
          {welcome && <p className="mt-1 opacity-90">Cadastro confirmado. Bem-vindo(a)!</p>}
          {data.client.since && !welcome && <p className="mt-1 opacity-90">Cliente desde {data.client.since}</p>}
        </div>
        <div aria-hidden className="h-2" style={{ background: 'repeating-linear-gradient(-45deg, var(--brand) 0 10px, #f5efe6 10px 20px)' }} />
      </header>

      <main className="mx-auto flex max-w-3xl flex-col gap-8 px-5 py-8">
        <section aria-labelledby="proximos">
          <h2 id="proximos" className="flex items-center gap-2 text-lg font-semibold text-ink"><CalendarClock className="size-5 text-brand-text" aria-hidden />Próximos horários</h2>
          {data.upcoming.length === 0 ? (
            <p className="mt-3 rounded-2xl border border-dashed border-line p-5 text-muted">Nenhum horário marcado. Para agendar, fale com a barbearia{data.site.units[0]?.phone ? ` pelo ${data.site.units[0].phone}` : ''}.</p>
          ) : (
            <ul className="mt-3 flex flex-col gap-3">
              {data.upcoming.map((a) => (
                <li key={a.id} className="rounded-2xl border border-line bg-surface p-5 shadow-card">
                  <div className="flex items-start justify-between gap-3">
                    <div>
                      <p className="font-semibold text-ink">{a.date_label}</p>
                      <p className="text-3xl font-semibold tabular-nums text-brand-text">{a.time}</p>
                    </div>
                    <p className="text-right text-sm text-muted">estimado<br /><span className="font-semibold tabular-nums text-ink">{a.estimated_total_label}</span></p>
                  </div>
                  <p className="mt-2 flex items-center gap-1.5 text-sm text-muted"><Scissors className="size-4" aria-hidden />{a.services.join(' + ')} · com {a.professional}</p>
                  <p className="flex items-center gap-1.5 text-sm text-muted"><MapPin className="size-4" aria-hidden />{a.unit}</p>
                  <Link to={a.check_in_path} className="mt-4 inline-flex min-h-11 items-center rounded-xl bg-brand px-5 font-semibold text-on-brand hover:bg-brand-hover">Cheguei / acompanhar fila</Link>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section aria-labelledby="historico">
          <h2 id="historico" className="flex items-center gap-2 text-lg font-semibold text-ink"><History className="size-5 text-brand-text" aria-hidden />Atendimentos anteriores</h2>
          {data.history.length === 0 ? <p className="mt-3 text-muted">Ainda não há atendimentos.</p> : (
            <ul className="mt-3 divide-y divide-line rounded-2xl border border-line bg-surface">
              {data.history.map((h, i) => (
                <li key={i} className="flex items-center justify-between gap-3 px-5 py-3">
                  <span className="min-w-0">
                    <span className="block truncate font-medium text-ink">{h.services.join(' + ') || 'Atendimento'}</span>
                    <span className="block text-sm text-muted">{h.professional ? `com ${h.professional} · ` : ''}{h.unit}</span>
                  </span>
                  <span className="shrink-0 text-sm tabular-nums text-muted">{h.date_label}</span>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section aria-labelledby="dados" className="rounded-2xl border border-line bg-surface p-5">
          <div className="flex items-center justify-between gap-3">
            <h2 id="dados" className="text-lg font-semibold text-ink">Meus dados</h2>
            <Button variant="secondary" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(true)}>Corrigir</Button>
          </div>
          <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            <dt className="text-muted">Nome</dt><dd className="text-ink">{data.client.name}</dd>
            <dt className="text-muted">E-mail</dt><dd className="break-all text-ink">{data.client.email ?? '—'}</dd>
            <dt className="text-muted">Celular</dt><dd className="text-ink">{data.client.phone ?? '—'}</dd>
          </dl>
          <p className="mt-3 text-xs text-muted">O e-mail é a sua forma de entrar; para trocar, fale com a barbearia. Não guardamos CPF por aqui.</p>
          <button type="button" onClick={() => void askDeletion()} className="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-danger hover:underline">
            <Trash2 className="size-4" aria-hidden /> Pedir exclusão do meu cadastro
          </button>
          <ErrorAlert error={deletion.error} className="mt-2" />
        </section>
      </main>
      <footer className="pb-8"><Credit className="justify-center" /></footer>
      <EditModal open={editing} onClose={() => setEditing(false)} data={data} />
    </div>
  )
}

function EditModal({ open, onClose, data }: { open: boolean; onClose: () => void; data: ClientAreaData }) {
  const queryClient = useQueryClient()
  const [name, setName] = useState(data.client.name)
  const [phone, setPhone] = useState(data.client.phone ?? '')
  const save = useMutation({
    mutationFn: () => api.patch<{ data: ClientAreaData }>('/client/me', { name, phone }),
    onSuccess: (res) => { queryClient.setQueryData(['client-area'], res); onClose() },
  })
  const errors = fieldErrors(save.error)
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  return (
    <Modal open={open} onOpenChange={(o) => !o && onClose()} title="Corrigir meus dados">
      <form onSubmit={submit} className="flex flex-col gap-4">
        <ErrorAlert error={save.error} />
        <TextField label="Nome" required minLength={2} maxLength={120} value={name} onChange={(e) => setName(e.target.value)} error={errors.name} />
        <TextField label="Celular" type="tel" inputMode="tel" maxLength={30} value={phone} onChange={(e) => setPhone(e.target.value)} error={errors.phone} />
        <Button type="submit" loading={save.isPending}>Salvar</Button>
      </form>
    </Modal>
  )
}
