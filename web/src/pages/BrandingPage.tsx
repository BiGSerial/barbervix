import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, ExternalLink, Globe, ImageUp, RotateCcw, Trash2 } from 'lucide-react'
import { type DragEvent, type FormEvent, useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { BrandingDetails, Palette } from '../api/types'
import { useCurrentOrg, useMe } from '../auth/session'
import { applyAppearance, cachedAppearance } from '../lib/appearance'
import { useConfirm } from '../components/overlay'
import { BrandMark, Button, Card, ErrorAlert, PageHeader, Segmented, Skeleton, Switch, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'

/** Sugestões de cor (a paleta final, com contraste garantido, vem do servidor). */
// Começa pelas cores da identidade BarberVix (bordô, preto, cobre).
const PRESETS = ['#8B1E2D', '#1A1512', '#9A5A22', '#1F4D3D', '#1E3A8A', '#5B2A86', '#B4232C', '#0F5F5C']

export function BrandingPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Marca da barbearia')
  const branding = useQuery({
    queryKey: ['branding', org.id],
    queryFn: () => api.get<{ data: BrandingDetails }>(`/organizations/${org.id}/branding`),
  })

  const done = () => {
    void client.invalidateQueries({ queryKey: ['me'] })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  if (branding.error) return <ErrorAlert error={branding.error} />
  if (branding.isPending) return <div className="flex flex-col gap-4"><Skeleton className="h-10 w-80" /><Skeleton className="h-96" /></div>

  return (
    <>
      <PageHeader
        title="Marca da barbearia"
        description="O jeito que sua barbearia aparece para a equipe, para os clientes na página dela e no painel da TV."
      />
      <SiteCard orgId={org.id} data={branding.data.data} onSaved={(d) => client.setQueryData(['branding', org.id], { data: d })} />
      <BrandingForm key={branding.dataUpdatedAt} orgId={org.id} data={branding.data.data} onSaved={(d) => {
        client.setQueryData(['branding', org.id], { data: d })
        done()
      }} />
    </>
  )
}

function BrandingForm({ orgId, data, onSaved }: { orgId: string; data: BrandingDetails; onSaved: (d: BrandingDetails) => void }) {
  const [name, setName] = useState(data.display_name === data.legal_name ? '' : data.display_name)
  const [color, setColor] = useState(data.color)
  const hex = /^#[0-9a-fA-F]{6}$/.test(color) ? color.toUpperCase() : null
  const debouncedHex = useDebounced(hex, 200)
  const [theme, setTheme] = useState(data.palette.theme)
  const [tvTheme, setTvTheme] = useState(data.tv_theme)
  const dirty = (name.trim() || null) !== (data.display_name === data.legal_name ? null : data.display_name) || hex !== data.color
    || theme !== data.palette.theme || tvTheme !== data.tv_theme

  // Prévia calculada no servidor: a mesma paleta que será usada depois de salvar.
  const preview = useQuery({
    queryKey: ['branding-preview', orgId, debouncedHex, theme],
    queryFn: () => api.post<{ data: { palette: Palette } }>(`/organizations/${orgId}/branding/preview`, { brand_color: debouncedHex, theme }),
    enabled: !!debouncedHex,
    staleTime: Infinity,
    placeholderData: (prev) => prev,
  })
  const palette = preview.data?.data.palette ?? data.palette

  // Aplica a prévia no app inteiro enquanto edita; ao sair sem salvar, volta a marca atual.
  const prefs = useMe().data?.user.preferences
  useEffect(() => {
    if (prefs) applyAppearance({ ...prefs, palette })
  }, [prefs, palette])
  const savedPaletteRef = useRef(data.palette)
  useEffect(() => {
    savedPaletteRef.current = data.palette
  }, [data.palette])
  useEffect(() => () => {
    const current = cachedAppearance()
    if (current) applyAppearance({ ...current, palette: savedPaletteRef.current })
  }, [])

  const save = useMutation({
    mutationFn: () => api.patch<{ data: BrandingDetails }>(`/organizations/${orgId}/branding`, {
      display_name: name.trim() || null, brand_color: hex ?? color,
      ...(data.customization ? { theme, tv_theme: tvTheme } : {}),
    }),
    onSuccess: (res) => {
      toast.success('Marca atualizada.')
      onSaved(res.data)
    },
  })
  const errors = fieldErrors(save.error)

  const submit = (e: FormEvent) => {
    e.preventDefault()
    save.mutate()
  }

  const shownName = name.trim() || data.legal_name

  return (
    <div className="grid gap-6 lg:grid-cols-[1fr_22rem]">
      <form onSubmit={submit} className="flex flex-col gap-6">
        <Card as="section" className="flex flex-col gap-5 p-5 sm:p-6">
          <h2 className="text-lg font-semibold text-ink">Logo</h2>
          <LogoUploader orgId={orgId} data={data} onChanged={onSaved} />
        </Card>

        <Card as="section" className="flex flex-col gap-5 p-5 sm:p-6">
          <h2 className="text-lg font-semibold text-ink">Nome e cor</h2>
          <ErrorAlert error={save.error} />
          <TextField
            label="Nome que aparece"
            placeholder={data.legal_name}
            maxLength={60}
            value={name}
            onChange={(e) => setName(e.target.value)}
            error={errors.display_name}
            hint={`Deixe vazio para usar "${data.legal_name}".`}
          />
          <fieldset className="flex flex-col gap-3">
            <legend className="mb-3 text-sm font-medium text-ink">Cor principal</legend>
            <div className="flex flex-wrap gap-2">
              {PRESETS.map((p) => (
                <button
                  key={p}
                  type="button"
                  aria-label={`Usar a cor ${p}`}
                  aria-pressed={hex === p}
                  onClick={() => setColor(p)}
                  className={cx('grid size-11 place-items-center rounded-full ring-offset-2 ring-offset-surface transition', hex === p && 'ring-2 ring-ink')}
                  style={{ background: p }}
                >
                  {hex === p && <Check className="size-5 text-white mix-blend-difference" aria-hidden />}
                </button>
              ))}
              <label className="relative grid size-11 cursor-pointer place-items-center overflow-hidden rounded-full border border-dashed border-line text-xs font-semibold text-muted" title="Escolher outra cor">
                <span aria-hidden>+</span>
                <input type="color" aria-label="Escolher outra cor" value={hex ?? '#000000'} onChange={(e) => setColor(e.target.value.toUpperCase())} className="absolute inset-0 cursor-pointer opacity-0" />
              </label>
            </div>
            <TextField label="Código da cor" value={color} onChange={(e) => setColor(e.target.value)} maxLength={7} className="max-w-40" error={errors.brand_color} />
            {preview.data && palette.base !== hex && hex && (
              <p className="text-sm text-muted">
                Ajustamos levemente o tom dos botões para o texto ficar legível ({palette.base}).
              </p>
            )}
          </fieldset>
        </Card>

        <Card as="section" className="flex flex-col gap-5 p-5 sm:p-6">
          <div>
            <h2 className="text-lg font-semibold text-ink">Tema</h2>
            <p className="text-sm text-muted">Os tons de fundo da barbearia. Cada pessoa continua escolhendo claro ou escuro nas preferências.</p>
          </div>
          {!data.customization ? (
            <p className="rounded-xl bg-surface-2 p-3 text-sm text-muted">Temas não estão disponíveis para esta barbearia. Usamos o Clássico.</p>
          ) : (
            <>
              <div role="radiogroup" aria-label="Tema" className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                {data.theme_options.map((o) => (
                  <button key={o.value} type="button" role="radio" aria-checked={theme === o.value} onClick={() => setTheme(o.value)}
                    className={cx('flex flex-col gap-2 rounded-2xl border p-2 text-left transition', theme === o.value ? 'border-brand ring-2 ring-brand' : 'border-line hover:bg-surface-2')}>
                    <span className="grid h-14 grid-cols-4 overflow-hidden rounded-xl border border-line" aria-hidden>
                      {o.swatch.map((c, i) => <span key={i} style={{ background: c }} />)}
                    </span>
                    <span className="flex items-center justify-between gap-1 px-1 text-sm font-medium text-ink">{o.label}{theme === o.value && <Check className="size-4 text-brand-text" aria-hidden />}</span>
                  </button>
                ))}
              </div>
              <Segmented label="Painel da TV" value={tvTheme} onChange={setTvTheme}
                options={[{ value: 'dark', label: 'Escuro' }, { value: 'light', label: 'Claro' }]} />
            </>
          )}
          <div className="flex flex-wrap gap-2">
            <Button type="submit" loading={save.isPending} disabled={!dirty}>Salvar marca</Button>
            {hex !== data.default_color && (
              <Button type="button" variant="ghost" icon={<RotateCcw className="size-4" aria-hidden />} onClick={() => setColor(data.default_color)}>
                Cor padrão
              </Button>
            )}
          </div>
        </Card>
      </form>

      <aside aria-label="Prévia" className="flex flex-col gap-4 lg:sticky lg:top-10 lg:self-start">
        <p className="text-sm font-semibold uppercase tracking-wide text-muted">Prévia</p>
        <PreviewCard name={shownName} logoUrl={data.logo_url} palette={palette} dark={false} />
        <PreviewCard name={shownName} logoUrl={data.logo_url} palette={palette} dark />
      </aside>
    </div>
  )
}

function PreviewCard({ name, logoUrl, palette, dark }: { name: string; logoUrl: string | null; palette: Palette; dark: boolean }) {
  // Tons do tema calculados pelo servidor (1.21).
  const t = dark ? palette.tones.dark : palette.tones.light
  const bg = t.surface
  const text = t.ink
  const muted = t.muted
  return (
    <div className="overflow-hidden rounded-2xl border border-line shadow-card" style={{ background: bg, color: text }}>
      <div className="flex items-center gap-3 p-4">
        <BrandMark name={name} logoUrl={logoUrl} />
        <div className="min-w-0">
          <p className="truncate font-semibold">{name}</p>
          <p className="text-xs" style={{ color: muted }}>{dark ? 'Tema escuro' : 'Tema claro'}</p>
        </div>
      </div>
      <div className="flex flex-col gap-3 px-4 pb-4">
        <span className="self-start rounded-full px-3 py-1 text-xs font-semibold" style={{ background: dark ? palette.soft_dark : palette.soft_light, color: dark ? palette.text_dark : palette.text_light }}>
          Item selecionado
        </span>
        <p className="text-sm" style={{ color: muted }}>
          Texto com <span className="font-semibold" style={{ color: dark ? palette.text_dark : palette.text_light }}>destaque da marca</span>.
        </p>
        <span className="rounded-xl px-4 py-2.5 text-center text-sm font-semibold" style={{ background: palette.base, color: palette.on_base }}>
          Botão principal
        </span>
      </div>
    </div>
  )
}

function LogoUploader({ orgId, data, onChanged }: { orgId: string; data: BrandingDetails; onChanged: (d: BrandingDetails) => void }) {
  const input = useRef<HTMLInputElement>(null)
  const [dragging, setDragging] = useState(false)
  const [localPreview, setLocalPreview] = useState<string | null>(null)

  useEffect(() => () => { if (localPreview) URL.revokeObjectURL(localPreview) }, [localPreview])

  const upload = useMutation({
    mutationFn: (file: File) => {
      const form = new FormData()
      form.append('logo', file)
      return api.upload<{ data: BrandingDetails }>(`/organizations/${orgId}/branding/logo`, form)
    },
    onSuccess: (res) => {
      setLocalPreview(null)
      toast.success('Logo atualizado.')
      onChanged(res.data)
    },
    onError: (e) => {
      setLocalPreview(null)
      toast.error(errorMessage(e))
    },
  })
  const remove = useMutation({
    mutationFn: () => api.delete<{ data: BrandingDetails }>(`/organizations/${orgId}/branding/logo`),
    onSuccess: (res) => {
      toast.success('Logo removido.')
      onChanged(res.data)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  const pick = (file: File | undefined) => {
    if (!file) return
    setLocalPreview(URL.createObjectURL(file))
    upload.mutate(file)
  }
  const onDrop = (e: DragEvent) => {
    e.preventDefault()
    setDragging(false)
    pick(e.dataTransfer.files[0])
  }

  const shown = localPreview ?? data.logo_url
  const [confirm, confirmElement] = useConfirm()
  const askRemove = async () => {
    if (await confirm({ title: 'Tirar o logo?', confirmLabel: 'Tirar logo',
      description: 'O arquivo é apagado. O app, o painel da TV e os recibos passam a mostrar as iniciais da barbearia até você enviar outro logo.' })) remove.mutate()
  }

  return (
    <div className="flex flex-wrap items-center gap-5">
      {confirmElement}
      <button
        type="button"
        onClick={() => input.current?.click()}
        onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
        onDragLeave={() => setDragging(false)}
        onDrop={onDrop}
        aria-label={data.logo_url ? 'Trocar logo' : 'Enviar logo'}
        className={cx(
          'grid size-28 place-items-center overflow-hidden rounded-2xl border-2 border-dashed transition',
          dragging ? 'border-brand-text bg-brand-soft' : 'border-line hover:border-brand-text',
          upload.isPending && 'animate-pulse',
        )}
      >
        {shown ? <img src={shown} alt="Logo atual" className="size-full bg-white object-contain p-2" /> : <ImageUp className="size-8 text-muted" aria-hidden />}
      </button>
      <div className="flex flex-col gap-2">
        <p className="text-sm text-muted">PNG, JPG ou WebP até 2 MB. Arraste aqui ou clique.<br />Fotos têm a localização e outros dados ocultos removidos.</p>
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="secondary" size="sm" icon={<ImageUp className="size-4" aria-hidden />} loading={upload.isPending} onClick={() => input.current?.click()}>
            {data.logo_url ? 'Trocar' : 'Enviar logo'}
          </Button>
          {data.logo_url && (
            <Button type="button" variant="ghost" size="sm" icon={<Trash2 className="size-4" aria-hidden />} loading={remove.isPending} onClick={() => void askRemove()}>
              Remover
            </Button>
          )}
        </div>
      </div>
      <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} onChange={(e) => { pick(e.target.files?.[0]); e.target.value = '' }} />
    </div>
  )
}

type SiteKey = 'site_enabled' | 'site_show_prices' | 'site_client_signup'

/** Página pública da barbearia (1.37): o modelo é o mesmo para todas; muda só cor, logo e tema. */
function SiteCard({ orgId, data, onSaved }: { orgId: string; data: BrandingDetails; onSaved: (d: BrandingDetails) => void }) {
  const canEdit = data.allowed_actions.includes('update')
  const site = data.site
  const save = useMutation({
    mutationFn: (change: Partial<Record<SiteKey, boolean>>) => api.patch<{ data: BrandingDetails }>(`/organizations/${orgId}/branding`, change),
    onSuccess: (res) => {
      onSaved(res.data)
      toast.success('Página atualizada.')
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const sameOrigin = !site.url || new URL(site.url).origin === window.location.origin
  const href = sameOrigin ? site.path : site.url
  const set = (key: SiteKey) => (checked: boolean) => canEdit && save.mutate({ [key]: checked })

  return (
    <Card as="section" className="mb-6 flex flex-col gap-5 p-5 sm:p-6">
      <div className="flex flex-wrap items-start gap-4">
        <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Globe className="size-5" aria-hidden /></span>
        <div className="min-w-0 flex-1">
          <h2 className="font-display text-xl font-semibold text-ink">Página da barbearia</h2>
          <p className="mt-1 text-sm text-muted">
            Uma página para os clientes conhecerem a barbearia: endereço, horários, serviços e equipe. O modelo é o mesmo para todas;
            o que muda é a cor, o logo e o tema que você escolhe aqui embaixo.
          </p>
          {site.url && <p className="mt-2 truncate text-sm font-medium text-ink">{site.url}</p>}
        </div>
        {href && site.enabled && (
          <a href={href} target="_blank" rel="noopener noreferrer"
            className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-line px-4 font-medium text-ink hover:bg-surface-2">
            <ExternalLink className="size-4" aria-hidden /> Abrir página
          </a>
        )}
      </div>
      {!site.subdomain && <p className="rounded-xl bg-surface-2 p-3 text-sm text-muted">A barbearia ainda não tem endereço. Peça à Vixforge para definir.</p>}
      <div className="grid gap-3 md:grid-cols-3">
        <Switch label="Página no ar" description="Desligada, o endereço mostra que a página não está disponível." checked={site.enabled} onChange={set('site_enabled')} />
        <Switch label="Mostrar preços" description="Os serviços aparecem com o valor. Desligado, só nome e tempo." checked={site.show_prices} onChange={set('site_show_prices')} />
        <Switch label="Cadastro de clientes" description="O cliente se cadastra pela página e confirma pelo e-mail." checked={site.client_signup} onChange={set('site_client_signup')} />
      </div>
      {!canEdit && <p className="text-sm text-muted">Só quem cuida da barbearia muda estas opções.</p>}
    </Card>
  )
}
