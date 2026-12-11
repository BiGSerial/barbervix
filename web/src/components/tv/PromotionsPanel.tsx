import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ImagePlus, Megaphone, MoreHorizontal, Pencil, Plus, Trash2, X } from 'lucide-react'
import { type ChangeEvent, type FormEvent, useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { DisplayPromotionItem, Option } from '../../api/types'
import { useBlobImage } from '../../lib/blobImage'
import { cx } from '../../lib/cx'
import { ConfirmDialog, Menu, MenuItem, Modal } from '../overlay'
import { Badge, Button, Card, ErrorAlert, ListSkeleton, SelectField, Switch, TextField } from '../ui'

type ListResponse = { data: DisplayPromotionItem[]; meta: { all_units: boolean; max_active: number; slide_seconds: number } }

const TONE: Record<DisplayPromotionItem['situation'], 'success' | 'warn' | 'neutral'> = {
  showing: 'success', scheduled: 'warn', ended: 'neutral', paused: 'neutral',
}

/**
 * Promoções que a TV alterna quando ninguém está sendo chamado (1.35). Quais aparecem, em que período
 * e em que unidade é decidido no servidor; aqui só se cadastra e acompanha.
 */
export function PromotionsPanel({ orgId, units }: { orgId: string; units: Option[] }) {
  const qc = useQueryClient()
  const [editing, setEditing] = useState<DisplayPromotionItem | 'new' | null>(null)
  const [removing, setRemoving] = useState<DisplayPromotionItem | null>(null)
  const list = useQuery({ queryKey: ['display-promotions', orgId], queryFn: () => api.get<ListResponse>(`/organizations/${orgId}/display-promotions`) })
  const refresh = () => void qc.invalidateQueries({ queryKey: ['display-promotions', orgId] })

  const toggle = useMutation({
    mutationFn: (p: DisplayPromotionItem) => api.patch(`/organizations/${orgId}/display-promotions/${p.id}`, { status: p.status === 'active' ? 'inactive' : 'active' }),
    onSuccess: refresh,
    onError: (e) => toast.error(e instanceof ApiError ? e.message : 'Não foi possível mudar a promoção.'),
  })
  const remove = useMutation({
    mutationFn: (p: DisplayPromotionItem) => api.delete(`/organizations/${orgId}/display-promotions/${p.id}`),
    onSuccess: () => { setRemoving(null); refresh(); toast.success('Promoção excluída.') },
  })

  return (
    <section className="mt-10 flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-0 flex-1">
          <h2 className="text-lg font-semibold text-ink">Promoções na TV</h2>
          <p className="text-sm text-muted">
            Quando ninguém está sendo chamado, a TV passa as promoções, uma de cada vez
            {list.data ? ` (${list.data.meta.slide_seconds} segundos cada)` : ''}. Sem promoção, aparece o “Aguarde”.
          </p>
        </div>
        <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Nova promoção</Button>
      </div>

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <Card className="flex flex-col items-center gap-2 p-8 text-center">
          <Megaphone className="size-8 text-brand-text" aria-hidden />
          <p className="font-semibold text-ink">Nenhuma promoção ainda</p>
          <p className="max-w-md text-sm text-muted">Divulgue combos, produtos e novidades enquanto o cliente espera. Dá para colocar uma imagem e um período.</p>
        </Card>
      ) : (
        <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {list.data.data.map((p) => (
            <li key={p.id}>
              <Card className={cx('flex h-full flex-col overflow-hidden', p.situation !== 'showing' && 'opacity-80')}>
                <PromoThumb orgId={orgId} promo={p} />
                <div className="flex flex-1 flex-col gap-2 p-4">
                  <div className="flex items-start gap-2">
                    <p className="min-w-0 flex-1 font-semibold text-ink">{p.title}</p>
                    <Badge tone={TONE[p.situation]}>{p.situation_label}</Badge>
                  </div>
                  <p className="text-sm text-muted">{p.unit?.name ?? 'Todas as unidades'} · {p.period_label}</p>
                  <div className="mt-auto flex items-center gap-2 pt-2">
                    <div className="flex-1">
                      <Switch label="Ativa" checked={p.status === 'active'} onChange={() => toggle.mutate(p)} />
                    </div>
                    <Menu label={`Opções de ${p.title}`} trigger={(t) => <Button {...t} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                      {(close) => (
                        <>
                          <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); setEditing(p) }}>Editar</MenuItem>
                          <MenuItem tone="danger" icon={<Trash2 className="size-4" />} onSelect={() => { close(); setRemoving(p) }}>Excluir</MenuItem>
                        </>
                      )}
                    </Menu>
                  </div>
                </div>
              </Card>
            </li>
          ))}
        </ul>
      )}

      {editing && list.data && (
        <PromotionModal orgId={orgId} promo={editing === 'new' ? null : editing} units={units} allUnits={list.data.meta.all_units}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); refresh(); toast.success('Promoção salva. A TV atualiza sozinha.') }} />
      )}
      <ConfirmDialog open={!!removing} onOpenChange={(o) => !o && setRemoving(null)} title="Excluir a promoção?"
        description="Ela sai da TV na hora. Para só tirar do ar por um tempo, desligue “Ativa”." confirmLabel="Excluir"
        loading={remove.isPending} onConfirm={() => removing && remove.mutate(removing)} />
    </section>
  )
}

function PromoThumb({ orgId, promo }: { orgId: string; promo: DisplayPromotionItem }) {
  const image = useBlobImage(promo.has_image ? `/organizations/${orgId}/display-promotions/${promo.id}/image?v=${promo.image_version ?? 0}` : null)
  return <PromoArt image={image} title={promo.title} highlight={promo.highlight} body={null} className="aspect-[16/9]" />
}

/** Miniatura no mesmo desenho da TV, para a pessoa ver como vai ficar. */
function PromoArt({ image, title, highlight, body, className }: { image: string | null; title: string; highlight: string | null; body: string | null; className?: string }) {
  return (
    <div className={cx('relative overflow-hidden bg-brand', className)}>
      {image ? (
        <>
          <img src={image} alt="" className="absolute inset-0 size-full object-cover" />
          <div className="absolute inset-0 bg-gradient-to-t from-black/85 via-black/30 to-transparent" aria-hidden />
        </>
      ) : (
        <div className="tv-promo-bg absolute inset-0" aria-hidden>
          <span className="absolute -right-8 -top-10 size-40 rounded-full bg-white/10" />
          <span className="absolute -bottom-16 left-6 size-32 rounded-full bg-white/10" />
        </div>
      )}
      <div className="absolute inset-x-0 bottom-0 flex flex-col items-start gap-1.5 p-4 text-white">
        {highlight && <span className="-rotate-2 rounded-md bg-white px-2 py-0.5 text-base font-black text-brand">{highlight}</span>}
        <p className="line-clamp-2 text-xl font-bold leading-tight drop-shadow">{title || 'Título da promoção'}</p>
        {body && <p className="line-clamp-2 text-sm text-white/90">{body}</p>}
      </div>
    </div>
  )
}

function PromotionModal({ orgId, promo, units, allUnits, onClose, onSaved }: {
  orgId: string; promo: DisplayPromotionItem | null; units: Option[]; allUnits: boolean; onClose: () => void; onSaved: () => void
}) {
  const [form, setForm] = useState({
    title: promo?.title ?? '', highlight: promo?.highlight ?? '', body: promo?.body ?? '',
    unit_id: promo ? (promo.unit?.id ?? '') : (allUnits ? '' : (units[0]?.id ?? '')),
    starts_on: promo?.starts_on ?? '', ends_on: promo?.ends_on ?? '', active: promo ? promo.status === 'active' : true,
  })
  const [file, setFile] = useState<File | null>(null)
  const [dropImage, setDropImage] = useState(false)
  const localUrl = useMemo(() => (file ? URL.createObjectURL(file) : null), [file])
  useEffect(() => () => { if (localUrl) URL.revokeObjectURL(localUrl) }, [localUrl])
  const saved = useBlobImage(promo?.has_image && !dropImage ? `/organizations/${orgId}/display-promotions/${promo.id}/image?v=${promo.image_version ?? 0}` : null)
  const preview = localUrl ?? saved

  const save = useMutation({
    mutationFn: async () => {
      const body = {
        title: form.title.trim(), highlight: form.highlight.trim() || null, body: form.body.trim() || null,
        unit_id: form.unit_id || null, starts_on: form.starts_on || null, ends_on: form.ends_on || null,
        status: form.active ? 'active' : 'inactive',
      }
      const res = promo
        ? await api.patch<{ data: DisplayPromotionItem }>(`/organizations/${orgId}/display-promotions/${promo.id}`, body)
        : await api.post<{ data: DisplayPromotionItem }>(`/organizations/${orgId}/display-promotions`, body)
      const id = res.data.id
      if (file) {
        const data = new FormData()
        data.append('image', file)
        await api.upload(`/organizations/${orgId}/display-promotions/${id}/image`, data)
      } else if (dropImage && promo?.has_image) {
        await api.delete(`/organizations/${orgId}/display-promotions/${id}/image`)
      }
    },
    onSuccess: onSaved,
  })
  const errors = save.error instanceof ApiError ? save.error.fields : {}
  const pick = (e: ChangeEvent<HTMLInputElement>) => { const f = e.target.files?.[0]; if (f) { setFile(f); setDropImage(false) } e.target.value = '' }
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="xl" title={promo ? 'Editar promoção' : 'Nova promoção'}
      description="Texto curto e direto: a TV fica longe e o cliente lê de relance."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="promo-form" loading={save.isPending}>Salvar</Button></>}>
      <form id="promo-form" onSubmit={submit} className="grid gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div className="flex flex-col gap-4">
          <ErrorAlert error={save.error && Object.keys(errors).length === 0 ? save.error : null} />
          <TextField label="Título" required maxLength={60} placeholder="Ex.: Corte + barba" value={form.title} error={errors.title}
            onChange={(e) => setForm({ ...form, title: e.target.value })} />
          <div className="grid gap-4 sm:grid-cols-[minmax(0,10rem)_minmax(0,1fr)]">
            <TextField label="Destaque (opcional)" maxLength={30} placeholder="R$ 70,00 ou 10% off" value={form.highlight} error={errors.highlight}
              onChange={(e) => setForm({ ...form, highlight: e.target.value })} />
            <TextField label="Texto (opcional)" maxLength={160} placeholder="De segunda a quinta." value={form.body} error={errors.body}
              onChange={(e) => setForm({ ...form, body: e.target.value })} />
          </div>
          {(units.length > 1 || allUnits) && (
            <SelectField label="Onde aparece" value={form.unit_id} error={errors.unit_id} onChange={(e) => setForm({ ...form, unit_id: e.target.value })}>
              {allUnits && <option value="">Todas as unidades</option>}
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </SelectField>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="Começa em (opcional)" type="date" value={form.starts_on} error={errors.starts_on} onChange={(e) => setForm({ ...form, starts_on: e.target.value })} />
            <TextField label="Termina em (opcional)" type="date" value={form.ends_on} error={errors.ends_on} onChange={(e) => setForm({ ...form, ends_on: e.target.value })} />
          </div>
          <Switch label="Ativa" description="Desligada, a promoção fica guardada mas não passa na TV." checked={form.active} onChange={(v) => setForm({ ...form, active: v })} />
        </div>
        <div className="flex flex-col gap-3">
          <p className="text-sm font-medium text-ink">Como fica na TV</p>
          <PromoArt image={preview} title={form.title} highlight={form.highlight || null} body={form.body || null} className="aspect-[16/10] rounded-2xl" />
          <div className="flex flex-wrap items-center gap-2">
            <label className="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-xl border border-line bg-surface px-3 text-sm font-medium text-ink hover:bg-surface-2">
              <ImagePlus className="size-4" aria-hidden /> {preview ? 'Trocar imagem' : 'Colocar imagem'}
              <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" onChange={pick} />
            </label>
            {preview && (
              <Button type="button" variant="ghost" size="sm" icon={<X className="size-4" aria-hidden />} onClick={() => { setFile(null); setDropImage(true) }}>Tirar imagem</Button>
            )}
          </div>
          <p className="text-xs text-muted">PNG, JPG ou WebP, deitada (paisagem), até 8 MB. A imagem é regravada sem os dados escondidos do arquivo. Evite fotos de clientes.</p>
        </div>
      </form>
    </Modal>
  )
}
