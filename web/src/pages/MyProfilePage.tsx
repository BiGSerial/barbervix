import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Award, CalendarHeart, Camera, Clock, Eye, MapPin, Pencil, Repeat, Scissors, Sparkles, Users } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { ProfessionalProfile } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { BarList } from '../components/charts'
import { brl } from '../lib/money'
import { Modal } from '../components/overlay'
import { Avatar, Badge, Button, Card, ErrorAlert, Skeleton, TextField } from '../components/ui'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { PhotoCard } from './PreferencesPage'

/** Meu perfil (1.36): a vitrine pessoal do profissional, com o que ele faz e a própria história na casa. */
export function MyProfilePage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [editing, setEditing] = useState(false)
  const [photo, setPhoto] = useState(false)
  useDocumentTitle('Meu perfil')
  const key = ['my-profile', org.id]
  const profile = useQuery({ queryKey: key, queryFn: () => api.get<{ data: ProfessionalProfile }>(`/organizations/${org.id}/me/professional`) })

  if (profile.error) return <ErrorAlert error={profile.error} />
  if (profile.isPending) return <div className="flex flex-col gap-4"><Skeleton className="h-64" /><Skeleton className="h-40" /></div>
  const p = profile.data.data

  return (
    <div className="flex flex-col gap-6">
      {/* Capa */}
      <section className="relative overflow-hidden rounded-3xl border border-line bg-surface shadow-card">
        <div aria-hidden className="h-28 bg-[linear-gradient(120deg,var(--brand),color-mix(in_oklab,var(--brand)_45%,transparent))] sm:h-36">
          <div className="h-full w-full bg-[radial-gradient(circle_at_80%_20%,rgba(255,255,255,.25),transparent_45%)]" />
        </div>
        <div className="flex flex-col gap-4 px-5 pb-6 sm:flex-row sm:items-end sm:px-8">
          <div className="relative -mt-14 shrink-0 sm:-mt-16">
            <div className="rounded-full bg-surface p-1.5 shadow-float">
              <Avatar name={p.display_name} src={p.photo_url} size="xl" />
            </div>
            <button type="button" onClick={() => setPhoto(true)} aria-label="Trocar foto"
              className="absolute bottom-1 right-1 grid size-9 place-items-center rounded-full border border-line bg-surface text-ink shadow-card hover:bg-surface-2">
              <Camera className="size-4" aria-hidden />
            </button>
          </div>
          <div className="min-w-0 flex-1">
            <h1 className="font-display text-3xl font-semibold text-ink">{p.display_name}</h1>
            {p.headline ? <p className="text-lg font-medium text-brand-text">{p.headline}</p>
              : <button type="button" onClick={() => setEditing(true)} className="text-left text-muted underline decoration-dashed underline-offset-4 hover:text-ink">Escreva uma frase que mostre o seu estilo</button>}
            <p className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted">
              <span className="inline-flex items-center gap-1.5"><CalendarHeart className="size-4" aria-hidden />{p.since_label}</span>
              {p.units.length > 0 && <span className="inline-flex items-center gap-1.5"><MapPin className="size-4" aria-hidden />{p.units.map((u) => u.name).join(', ')}</span>}
              <span className="inline-flex items-center gap-1.5"><Eye className="size-4" aria-hidden />Foto {p.photo_visibility === 'team_and_tv' ? 'na equipe e na TV' : 'só para a equipe'}</span>
            </p>
          </div>
          <Button variant="secondary" icon={<Pencil className="size-4" aria-hidden />} onClick={() => setEditing(true)}>Editar apresentação</Button>
        </div>
        {p.bio && <p className="border-t border-line px-5 py-4 text-ink sm:px-8">{p.bio}</p>}
      </section>

      {/* Minha trajetória */}
      <section aria-label="Meus números" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Number icon={<Award className="size-5" aria-hidden />} value={p.numbers.total_done} label="atendimentos na casa" />
        <Number icon={<Sparkles className="size-5" aria-hidden />} value={p.numbers.month_done} label="neste mês" />
        <Number icon={<Users className="size-5" aria-hidden />} value={p.numbers.clients} label="clientes cadastrados atendidos" />
        <Number icon={<Repeat className="size-5" aria-hidden />} value={p.numbers.returning_clients} label="voltaram com você" />
      </section>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card as="section" className="p-5">
          <h2 className="mb-4 flex items-center gap-2 font-semibold text-ink"><Scissors className="size-4 text-brand-text" aria-hidden /> O que eu faço</h2>
          {p.services.length === 0 ? <p className="text-sm text-muted">A gerência ainda não ligou serviços ao seu cadastro.</p> : (
            <ul className="divide-y divide-line">
              {p.services.map((s) => (
                <li key={s.id} className="flex items-center gap-3 py-2.5">
                  <span className="min-w-0 flex-1 truncate font-medium text-ink">{s.name}</span>
                  <Badge><Clock className="size-3" aria-hidden /> {s.duration_min} min</Badge>
                  <span className="w-24 text-right tabular-nums text-ink">{brl(s.price_cents)}</span>
                </li>
              ))}
            </ul>
          )}
          <p className="mt-3 text-xs text-muted">Serviços, preços e tempos são definidos pela gerência.</p>
        </Card>

        <Card as="section" className="p-5">
          <h2 className="mb-4 flex items-center gap-2 font-semibold text-ink"><Sparkles className="size-4 text-brand-text" aria-hidden /> Minha especialidade na prática <span className="text-sm font-normal text-muted">· 90 dias</span></h2>
          <BarList title="Serviços mais feitos nos últimos 90 dias" emptyText="Quando você fechar comandas, seus serviços mais feitos aparecem aqui."
            items={p.top_services.map((s) => ({ key: s.name, label: s.name, text: s.name, value: s.count, valueLabel: `${s.count}×` }))} />
          <p className="mt-4 text-sm text-muted">Quer ver o que você ganhou? <Link className="font-semibold text-brand-text underline" to={`/o/${org.id}/meus-ganhos`}>Meus ganhos</Link></p>
        </Card>
      </div>

      {editing && <AboutModal orgId={org.id} profile={p} onClose={() => setEditing(false)} onSaved={(d) => { client.setQueryData(key, { data: d }); setEditing(false); toast.success('Apresentação salva.') }} />}
      <Modal open={photo} onOpenChange={(o) => { setPhoto(o); if (!o) void client.invalidateQueries({ queryKey: key }) }} title="Sua foto" size="md">
        <PhotoCard />
      </Modal>
    </div>
  )
}

function AboutModal({ orgId, profile, onClose, onSaved }: { orgId: string; profile: ProfessionalProfile; onClose: () => void; onSaved: (p: ProfessionalProfile) => void }) {
  const [headline, setHeadline] = useState(profile.headline ?? '')
  const [bio, setBio] = useState(profile.bio ?? '')
  const save = useMutation({
    mutationFn: () => api.patch<{ data: ProfessionalProfile }>(`/organizations/${orgId}/me/professional`, { headline: headline || null, bio: bio || null }),
    onSuccess: (res) => onSaved(res.data),
    onError: (e) => toast.error(errorMessage(e)),
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Sua apresentação" size="md"
      description="Aparece no seu perfil para a equipe. Não vai para a TV."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button form="about-form" type="submit" loading={save.isPending}>Salvar</Button></>}>
      <form id="about-form" className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <ErrorAlert error={save.error} />
        <TextField label="Frase de destaque" maxLength={40} placeholder="Ex.: Degradê e barba na navalha" value={headline} onChange={(e) => setHeadline(e.target.value)}
          hint={`${headline.length}/40`} />
        <label className="flex flex-col gap-1.5">
          <span className="text-sm font-medium text-ink">Sobre você</span>
          <textarea maxLength={240} rows={4} value={bio} onChange={(e) => setBio(e.target.value)} placeholder="Há quanto tempo corta, o que mais gosta de fazer…"
            className="rounded-xl border border-line bg-surface px-3 py-2 text-ink outline-none focus:border-brand-text focus:ring-2 focus:ring-brand/30" />
          <span className="text-xs text-muted">{bio.length}/240 · não coloque telefone, endereço nem documentos.</span>
        </label>
      </form>
    </Modal>
  )
}

function Number({ icon, value, label }: { icon: ReactNode; value: number; label: string }) {
  return (
    <Card className="flex items-center gap-3 p-4">
      <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand-soft text-brand-text">{icon}</span>
      <span className="min-w-0">
        <span className="block font-display text-2xl font-semibold tabular-nums text-ink">{value.toLocaleString('pt-BR')}</span>
        <span className="block text-xs text-muted">{label}</span>
      </span>
    </Card>
  )
}
