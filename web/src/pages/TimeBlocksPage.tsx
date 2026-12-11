import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarOff, Check, Palmtree, Plus, Trash2, X } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { TimeBlock, TimeBlockMeta, TimeOffRequest } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Sheet, useConfirm } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, Segmented, SelectField, Switch, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

type Response = { data: TimeBlock[]; meta: TimeBlockMeta }

const tone = (kind: string) => (kind === 'holiday' ? 'danger' : kind === 'block' ? 'warn' : 'brand') as 'danger' | 'warn' | 'brand'

export function TimeBlocksPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [creating, setCreating] = useState(false)
  const [deleting, setDeleting] = useState<TimeBlock | null>(null)
  const [unitFilter, setUnitFilter] = useState('')
  useDocumentTitle('Folgas e bloqueios')

  const key = ['time-blocks', org.id, unitFilter]
  const blocks = useQuery({
    queryKey: key,
    queryFn: () => api.get<Response>(`/organizations/${org.id}/time-blocks${unitFilter ? `?unit_id=${unitFilter}` : ''}`),
    placeholderData: (prev) => prev,
  })
  const meta = blocks.data?.meta
  const canCreate = meta?.allowed_actions.includes('create')
  const open = creating || (!!params.get('novo') && !!canCreate)
  const close = () => { setCreating(false); if (params.has('novo')) setParams({}, { replace: true }) }

  const remove = useMutation({
    mutationFn: (b: TimeBlock) => api.delete(`/organizations/${org.id}/time-blocks/${b.id}`),
    onSuccess: () => { setDeleting(null); void client.invalidateQueries({ queryKey: ['time-blocks', org.id] }); toast.success('Removido.') },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <>
      <PageHeader title="Folgas e bloqueios" description="Dias e horários em que não dá para agendar: folgas, férias, feriados e horários bloqueados."
        action={canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating(true)}>Lançar</Button>} />

      {meta?.allowed_actions.includes('decide_time_off') && <TimeOffPanel orgId={org.id} />}

      {meta && meta.units.length > 1 && (
        <div className="mb-5 max-w-xs">
          <SelectField label="Unidade" value={unitFilter} onChange={(e) => setUnitFilter(e.target.value)}>
            <option value="">Todas</option>
            {meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        </div>
      )}

      {blocks.isPending ? <ListSkeleton /> : blocks.error ? <ErrorAlert error={blocks.error} /> : blocks.data.data.length === 0 ? (
        <EmptyState icon={<CalendarOff className="size-6" />} title="Nada marcado para os próximos 90 dias"
          description="Lance folgas e férias da equipe, feriados ou bloqueie horários específicos."
          action={canCreate && <Button onClick={() => setCreating(true)}>Lançar agora</Button>} />
      ) : (
        <Card>
          <ul className="divide-y divide-line">
            {blocks.data.data.map((b) => (
              <li key={b.id} className="flex items-center gap-4 p-4 sm:px-5">
                <div className="min-w-0 flex-1">
                  <p className="flex flex-wrap items-center gap-2">
                    <Badge tone={tone(b.kind)}>{b.kind_label}</Badge>
                    <span className="font-semibold text-ink">{b.professional?.name ?? b.unit?.name}</span>
                    {b.station && <span className="text-sm text-muted">· {b.station.name}</span>}
                  </p>
                  <p className="mt-1 text-sm text-muted">{b.period_label}{b.professional && b.unit ? ` · ${b.unit.name}` : ''}</p>
                  {b.note && <p className="mt-1 text-sm text-ink">{b.note}</p>}
                </div>
                {b.allowed_actions.includes('delete') && (
                  <Button variant="ghost" size="icon" aria-label="Remover" onClick={() => setDeleting(b)}><Trash2 className="size-5" /></Button>
                )}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {meta && open && (
        <BlockSheet orgId={org.id} meta={meta} presetProfessional={params.get('profissional')} onClose={close}
          onSaved={() => { close(); void client.invalidateQueries({ queryKey: ['time-blocks', org.id] }); toast.success('Lançado.') }} />
      )}
      <ConfirmDialog open={!!deleting} onOpenChange={(o) => !o && setDeleting(null)}
        title={`Remover ${deleting?.kind_label.toLowerCase() ?? ''}?`} description={deleting?.period_label}
        confirmLabel="Remover" loading={remove.isPending} onConfirm={() => deleting && remove.mutate(deleting)} />
    </>
  )
}

function BlockSheet({ orgId, meta, presetProfessional, onClose, onSaved }: {
  orgId: string; meta: TimeBlockMeta; presetProfessional: string | null; onClose: () => void; onSaved: () => void
}) {
  const [form, setForm] = useState(() => {
    const today = new Date().toLocaleDateString('sv-SE') // AAAA-MM-DD no fuso do aparelho (só valor inicial)
    return {
    kind: presetProfessional && meta.kinds.some((k) => k.key === 'day_off') ? 'day_off' : meta.kinds[0]?.key ?? 'block',
    unit_id: meta.units.length === 1 ? meta.units[0].id : '',
    professional_id: presetProfessional ?? '',
    all_day: true,
    start_date: today, end_date: today,
    start_time: '12:00', end_time: '13:00',
    note: '',
    }
  })
  const kind = meta.kinds.find((k) => k.key === form.kind)
  const professionals = form.unit_id ? meta.professionals.filter((p) => p.unit_ids.includes(form.unit_id)) : meta.professionals

  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/time-blocks`, {
      kind: form.kind,
      unit_id: form.unit_id || null,
      professional_id: kind?.unit_only ? null : form.professional_id || null,
      all_day: form.all_day,
      start_date: form.all_day ? form.start_date : null,
      end_date: form.all_day ? form.end_date : null,
      starts_at: form.all_day ? null : `${form.start_date}T${form.start_time}`,
      ends_at: form.all_day ? null : `${form.start_date}T${form.end_time}`,
      note: form.note || null,
    }),
    onSuccess: onSaved,
  })
  const errors = fieldErrors(save.error)
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Lançar folga ou bloqueio"
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="block-form" loading={save.isPending}>Lançar</Button></>}>
      <form id="block-form" onSubmit={submit} className="flex flex-col gap-[calc(var(--gap)*1.5)]">
        <ErrorAlert error={save.error} />
        <Segmented label="O que é" value={form.kind} onChange={(k) => setForm({ ...form, kind: k })}
          options={meta.kinds.map((k) => ({ value: k.key, label: k.label }))} />
        <SelectField label={kind?.unit_only ? 'Unidade' : 'Unidade (opcional)'} value={form.unit_id} onChange={(e) => setForm({ ...form, unit_id: e.target.value })} error={errors.unit_id}>
          <option value="">{kind?.needs_professional ? 'Todas onde atende' : 'Escolha…'}</option>
          {meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </SelectField>
        {!kind?.unit_only && (
          <SelectField label={kind?.needs_professional ? 'Profissional' : 'Profissional (opcional)'} value={form.professional_id}
            onChange={(e) => setForm({ ...form, professional_id: e.target.value })} error={errors.professional_id}>
            <option value="">{kind?.needs_professional ? 'Escolha…' : 'Unidade inteira'}</option>
            {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
        )}
        <Switch label="Dia inteiro" checked={form.all_day} onChange={(all_day) => setForm({ ...form, all_day })} />
        {form.all_day ? (
          <div className="grid grid-cols-2 gap-3">
            <TextField label="De" type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value, end_date: e.target.value > form.end_date ? e.target.value : form.end_date })} error={errors.start_date} />
            <TextField label="Até" type="date" min={form.start_date} value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} error={errors.end_date} />
          </div>
        ) : (
          <div className="grid grid-cols-3 gap-3">
            <TextField label="Dia" type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} error={errors.starts_at} />
            <TextField label="Das" type="time" value={form.start_time} onChange={(e) => setForm({ ...form, start_time: e.target.value })} />
            <TextField label="Às" type="time" value={form.end_time} onChange={(e) => setForm({ ...form, end_time: e.target.value })} error={errors.ends_at} />
          </div>
        )}
        <TextField label="Observação (opcional)" maxLength={200} value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })}
          hint="Não escreva motivo de saúde ou outros dados pessoais aqui." error={errors.note} />
      </form>
    </Sheet>
  )
}

/** Pedidos de folga e férias dos barbeiros (1.19, H13). A decisão e as regras são do servidor. */
function TimeOffPanel({ orgId }: { orgId: string }) {
  const client = useQueryClient()
  const [rejecting, setRejecting] = useState<TimeOffRequest | null>(null)
  const [note, setNote] = useState('')
  const list = useQuery({
    queryKey: ['time-off-requests', orgId],
    queryFn: () => api.get<{ data: TimeOffRequest[] }>(`/organizations/${orgId}/time-off-requests`),
  })
  const decide = useMutation({
    mutationFn: ({ r, action, note }: { r: TimeOffRequest; action: 'approve' | 'reject'; note?: string }) =>
      api.post(`/organizations/${orgId}/time-off-requests/${r.id}/${action}`, { note: note || null }),
    onSuccess: (_res, v) => {
      setRejecting(null); setNote('')
      for (const key of ['time-off-requests', 'time-blocks', 'home', 'agenda']) void client.invalidateQueries({ queryKey: [key, orgId] })
      toast.success(v.action === 'approve' ? `${v.r.kind_label} de ${v.r.professional?.name} aprovada.` : 'Pedido recusado.')
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const [confirm, confirmElement] = useConfirm()
  const approve = async (r: TimeOffRequest) => {
    if (await confirm({ title: `Aprovar ${r.kind_label.toLowerCase()} de ${r.professional?.name ?? 'quem pediu'}?`, tone: 'primary', confirmLabel: 'Aprovar',
      description: `${r.period_label}. A agenda fica bloqueada no período e ninguém consegue marcar. A pessoa vê a decisão em Meus horários.` })) decide.mutate({ r, action: 'approve' })
  }
  const rows = list.data?.data ?? []
  if (rows.length === 0) return null
  return (
    <section id="pedidos" className="mb-6">
      <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold text-muted"><Palmtree className="size-4" aria-hidden /> Pedidos de folga para decidir <Badge tone="warn">{rows.length}</Badge></h2>
      <Card>
        <ul className="divide-y divide-line">
          {rows.map((r) => (
            <li key={r.id} className="flex flex-wrap items-center gap-3 p-3 sm:px-4">
              <div className="min-w-0 flex-1 basis-56">
                <p className="font-semibold text-ink">{r.professional?.name} · {r.kind_label}</p>
                <p className="text-sm text-muted">{r.period_label}</p>
                {r.note && <p className="text-sm text-muted">“{r.note}”</p>}
                {(r.appointments_in_period ?? 0) > 0 && (
                  <p className="text-sm text-warn">{r.appointments_in_period} cliente(s) agendado(s) no período: remarque antes de aprovar.</p>
                )}
              </div>
              <div className="flex gap-2">
                <Button size="sm" variant="ghost" icon={<X className="size-4" aria-hidden />} onClick={() => setRejecting(r)}>Recusar</Button>
                <Button size="sm" icon={<Check className="size-4" aria-hidden />} loading={decide.isPending && decide.variables?.r.id === r.id && decide.variables.action === 'approve'}
                  onClick={() => void approve(r)}>Aprovar</Button>
              </div>
            </li>
          ))}
        </ul>
      </Card>
      {confirmElement}
      <Sheet open={!!rejecting} onOpenChange={(o) => !o && setRejecting(null)} title="Recusar o pedido" description={rejecting ? `${rejecting.professional?.name} · ${rejecting.period_label}` : undefined}
        footer={<><Button variant="secondary" onClick={() => setRejecting(null)}>Voltar</Button><Button loading={decide.isPending} onClick={() => rejecting && decide.mutate({ r: rejecting, action: 'reject', note })}>Recusar</Button></>}>
        <TextField label="Motivo (opcional)" maxLength={300} hint="A pessoa vê este motivo." value={note} onChange={(e) => setNote(e.target.value)} />
      </Sheet>
    </section>
  )
}
