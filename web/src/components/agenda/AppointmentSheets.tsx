import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, Clock, Link2, LogIn, Phone, Scissors, UserX, XCircle } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api, ApiError } from '../../api/client'
import type { Appointment, Availability, Option, Service } from '../../api/types'
import { cx } from '../../lib/cx'
import { errorMessage } from '../../lib/errors'
import { Modal, Sheet, useConfirm } from '../overlay'
import { Badge, Button, ErrorAlert, Loading, Segmented, SelectField, TextField } from '../ui'
import { ClientPicker } from './ClientPicker'
import { copyCheckInLink } from './presence'

export type NewAppointmentPreset = { professionalId?: string; date: string; time?: string }

/** Horários livres vindos do servidor, como botões. */
function SlotPicker({ data, professionalId, value, onChange, loading }: {
  data?: Availability; professionalId: string; value: string | null; onChange: (t: string) => void; loading: boolean
}) {
  if (loading) return <Loading />
  if (!data) return null
  const times = professionalId ? data.professionals.find((p) => p.id === professionalId)?.slots ?? [] : data.times.map((t) => t.time)
  const why = professionalId ? data.professionals.find((p) => p.id === professionalId)?.reason_label : null
  if (times.length === 0) {
    return <p className="rounded-xl bg-surface-2 p-3 text-sm text-muted">{data.message ?? why ?? 'Nenhum horário livre neste dia.'}</p>
  }
  // Agrupa por período só para leitura.
  const groups: [string, string[]][] = [
    ['Manhã', times.filter((t) => t < '12:00')],
    ['Tarde', times.filter((t) => t >= '12:00' && t < '18:00')],
    ['Noite', times.filter((t) => t >= '18:00')],
  ]
  return (
    <div className="flex flex-col gap-3">
      {groups.filter(([, l]) => l.length).map(([label, list]) => (
        <div key={label}>
          <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted">{label}</p>
          <div role="radiogroup" aria-label={`Horários da ${label.toLowerCase()}`} className="grid grid-cols-4 gap-2 sm:grid-cols-5">
            {list.map((t) => (
              <button key={t} type="button" role="radio" aria-checked={value === t} onClick={() => onChange(t)}
                className={cx('min-h-10 rounded-xl border text-sm font-semibold tabular-nums transition',
                  value === t ? 'border-transparent bg-brand text-on-brand' : 'border-line bg-surface text-ink hover:border-brand-text')}>
                {t}
              </button>
            ))}
          </div>
        </div>
      ))}
    </div>
  )
}

export function NewAppointmentSheet({ orgId, unitId, professionals, preset, onClose, onSaved }: {
  orgId: string; unitId: string; professionals: Option[]; preset: NewAppointmentPreset; onClose: () => void; onSaved: (a: Appointment) => void
}) {
  // Identificador gerado aqui: reenviar não duplica o agendamento (idempotência no servidor).
  const [requestId] = useState(() => crypto.randomUUID())
  const [client, setClient] = useState<{ id: string; name: string; phone_label: string | null } | null>(null)
  const [serviceIds, setServiceIds] = useState<string[]>([])
  const [professionalId, setProfessionalId] = useState(preset.professionalId ?? '')
  const [date, setDate] = useState(preset.date)
  const [time, setTime] = useState<string | null>(preset.time ?? null)
  const [note, setNote] = useState('')

  const services = useQuery({ queryKey: ['services', orgId], queryFn: () => api.get<{ data: Service[] }>(`/organizations/${orgId}/services`) })
  const offered = (services.data?.data ?? []).filter((s) => s.status === 'active' && s.units.some((u) => u.id === unitId))
  const availability = useQuery({
    queryKey: ['availability', orgId, unitId, date, serviceIds],
    queryFn: () => api.get<{ data: Availability }>(`/organizations/${orgId}/availability?${new URLSearchParams([
      ['unit_id', unitId], ['date', date], ...serviceIds.map((id) => ['service_ids[]', id]),
    ])}`),
    enabled: serviceIds.length > 0 && !!date,
  })
  const avail = availability.data?.data
  const chosenPro = avail?.professionals.find((p) => p.id === professionalId)

  const save = useMutation({
    mutationFn: () => api.post<{ data: Appointment }>(`/organizations/${orgId}/appointments`, {
      id: requestId, unit_id: unitId, client_id: client?.id, service_ids: serviceIds,
      professional_id: professionalId || null, date, time, note: note || null,
    }),
    onSuccess: (res) => onSaved(res.data),
    onError: (e) => { if (e instanceof ApiError && e.code === 'slot_unavailable') { setTime(null); void availability.refetch() } },
  })
  const toggle = (id: string) => { setServiceIds((l) => (l.includes(id) ? l.filter((x) => x !== id) : [...l, id])); setTime(preset.time ?? null) }
  const ready = client && serviceIds.length > 0 && time

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Novo agendamento"
      footer={
        <div className="flex w-full items-center gap-3">
          <div className="min-w-0 flex-1 text-sm">
            {avail && serviceIds.length > 0 && (
              <p className="text-muted">Estimado <span className="font-semibold text-ink">{avail.estimated_total_label}</span>
                {chosenPro ? ` · ${chosenPro.duration_min} min` : ''}</p>
            )}
          </div>
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button disabled={!ready} loading={save.isPending} onClick={() => save.mutate()}>Agendar</Button>
        </div>
      }>
      <div className="flex flex-col gap-6">
        <ErrorAlert error={save.error} />
        <section className="flex flex-col gap-2">
          <h3 className="font-semibold text-ink">Cliente</h3>
          <ClientPicker orgId={orgId} value={client} onChange={setClient} />
        </section>
        <section className="flex flex-col gap-2">
          <h3 className="font-semibold text-ink">Serviços</h3>
          {services.isPending ? <Loading /> : offered.length === 0 ? <p className="text-sm text-muted">Nenhum serviço oferecido nesta unidade.</p> : (
            <div className="flex flex-wrap gap-2">
              {offered.map((s) => {
                const on = serviceIds.includes(s.id)
                const price = s.units.find((u) => u.id === unitId)?.effective_price_label ?? s.price_label
                return (
                  <button key={s.id} type="button" aria-pressed={on} onClick={() => toggle(s.id)}
                    className={cx('flex min-h-11 items-center gap-2 rounded-full border px-4 text-sm font-medium transition',
                      on ? 'border-transparent bg-brand text-on-brand' : 'border-line bg-surface text-ink hover:border-brand-text')}>
                    <Scissors className="size-4" aria-hidden /> {s.name}
                    <span className={cx('tabular-nums', on ? 'opacity-90' : 'text-muted')}>{price}</span>
                  </button>
                )
              })}
            </div>
          )}
        </section>
        <section className="grid grid-cols-2 gap-3">
          <SelectField label="Profissional" value={professionalId} onChange={(e) => { setProfessionalId(e.target.value); setTime(null) }}>
            <option value="">Qualquer um</option>
            {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
          <TextField label="Dia" type="date" value={date} onChange={(e) => { setDate(e.target.value); setTime(null) }} />
        </section>
        <section className="flex flex-col gap-2">
          <h3 className="flex items-center gap-2 font-semibold text-ink"><Clock className="size-4" aria-hidden /> Horário</h3>
          {serviceIds.length === 0 ? <p className="text-sm text-muted">Escolha os serviços para ver os horários livres.</p> : (
            <>
              <ErrorAlert error={availability.error} />
              <SlotPicker data={avail} professionalId={professionalId} value={time} onChange={setTime} loading={availability.isFetching && !avail} />
              {time && !professionalId && avail && (
                <p className="text-sm text-muted">Livres às {time}: {avail.times.find((t) => t.time === time)?.professional_ids
                  .map((id) => avail.professionals.find((p) => p.id === id)?.name).join(', ')}. O sistema escolhe quem está com a agenda mais leve.</p>
              )}
            </>
          )}
        </section>
        <TextField label="Observação (opcional)" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)}
          hint="Ex.: prefere degradê baixo. Não registre informações de saúde." />
      </div>
    </Sheet>
  )
}

export function AppointmentSheet({ orgId, appointment: initial, professionals, onClose, onChanged }: {
  orgId: string; appointment: Appointment; professionals: Option[]; onClose: () => void; onChanged: () => void
}) {
  const client = useQueryClient()
  const [mode, setMode] = useState<'view' | 'reschedule'>('view')
  const [cancelling, setCancelling] = useState(false)
  const detail = useQuery({
    queryKey: ['appointment', orgId, initial.id],
    queryFn: () => api.get<{ data: Appointment }>(`/organizations/${orgId}/appointments/${initial.id}`),
    initialData: { data: initial },
  })
  const a = detail.data.data
  const presenceAct = useMutation({
    mutationFn: (action: 'check-in' | 'no-show') => api.post(`/organizations/${orgId}/appointments/${a.id}/${action}`),
    onSuccess: async (_r, action) => {
      const fresh = await api.get<{ data: Appointment }>(`/organizations/${orgId}/appointments/${a.id}`)
      updated(fresh.data, action === 'check-in' ? `${a.client.name} está presente e entrou na fila.` : 'Marcado como não compareceu. O horário ficou livre.')
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const [confirm, confirmElement] = useConfirm()
  const markNoShow = async () => {
    const ok = await confirm({
      title: `${a.client.name} não compareceu?`,
      description: `O agendamento de ${a.when_label} fica registrado como falta e o horário volta a ficar livre na agenda. Se ele aparecer depois, dá para colocá-lo na fila como encaixe.`,
      confirmLabel: 'Marcar falta',
    })
    if (ok) presenceAct.mutate('no-show')
  }
  const updated = (next: Appointment, message: string) => {
    client.setQueryData(['appointment', orgId, a.id], { data: next })
    onChanged()
    setMode('view')
    toast.success(message)
  }

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={a.client.name} description={a.when_label}>
      {mode === 'reschedule' ? (
        <Reschedule orgId={orgId} appointment={a} professionals={professionals} onCancel={() => setMode('view')}
          onDone={(n) => updated(n, `Remarcado para ${n.when_label}.`)} />
      ) : (
        <div className="flex flex-col gap-5">
          <div className="flex flex-wrap gap-2">
            <Badge tone={a.status === 'cancelled' || a.status === 'no_show' ? 'danger' : 'brand'}>{a.status_label}</Badge>
            {a.presence.label && <Badge tone={a.presence.status ? 'success' : 'neutral'}>{a.presence.label}</Badge>}
            {a.presence.late && <Badge tone="warn">Chegou atrasado</Badge>}
            <Badge>{a.professional.name}</Badge>
            <Badge>{a.unit.name}</Badge>
          </div>
          {a.client.phone_label && (
            <a href={`tel:${a.client.phone_label.replace(/\D/g, '')}`} className="flex items-center gap-2 font-medium text-brand-text underline-offset-4 hover:underline">
              <Phone className="size-4" aria-hidden /> {a.client.phone_label}
            </a>
          )}
          <ul className="divide-y divide-line rounded-2xl border border-line">
            {a.services.map((s) => (
              <li key={s.service_id} className="flex items-center gap-3 p-3">
                <span className="flex-1 font-medium text-ink">{s.name}</span>
                <span className="text-sm text-muted">{s.duration_min} min</span>
                <span className="w-24 text-right tabular-nums text-ink">{s.price_label}</span>
              </li>
            ))}
            <li className="flex items-center justify-between p-3">
              <span className="text-sm text-muted">Valor estimado</span>
              <span className="font-display text-lg font-semibold tabular-nums text-ink">{a.estimated_total_label}</span>
            </li>
          </ul>
          {a.note && <p className="rounded-xl bg-surface-2 p-3 text-sm text-ink">{a.note}</p>}
          {a.cancellation && (
            <p className="rounded-xl bg-danger-soft p-3 text-sm text-danger">
              Cancelado: {a.cancellation.reason_label}{a.cancellation.note ? ` — ${a.cancellation.note}` : ''}
            </p>
          )}
          <div className="flex flex-wrap gap-2">
            {a.allowed_actions.includes('check_in') && (
              <Button icon={<LogIn className="size-4" aria-hidden />} loading={presenceAct.isPending && presenceAct.variables === 'check-in'} onClick={() => presenceAct.mutate('check-in')}>Chegou</Button>
            )}
            {a.allowed_actions.includes('check_in_link') && (
              <Button variant="secondary" icon={<Link2 className="size-4" aria-hidden />} onClick={() => void copyCheckInLink(orgId, a)}>Copiar link de check-in</Button>
            )}
            {a.allowed_actions.includes('no_show') && (
              <Button variant="ghost" icon={<UserX className="size-4" aria-hidden />} loading={presenceAct.isPending && presenceAct.variables === 'no-show'} onClick={() => void markNoShow()}>Não compareceu</Button>
            )}
            {a.allowed_actions.includes('reschedule') && (
              <Button variant="secondary" icon={<CalendarClock className="size-4" aria-hidden />} onClick={() => setMode('reschedule')}>Remarcar</Button>
            )}
            {a.allowed_actions.includes('cancel') && (
              <Button variant="ghost" icon={<XCircle className="size-4" aria-hidden />} onClick={() => setCancelling(true)}>Cancelar agendamento</Button>
            )}
          </div>
        </div>
      )}
      {cancelling && <CancelDialog orgId={orgId} appointment={a} onClose={() => setCancelling(false)}
        onDone={(n) => { setCancelling(false); updated(n, 'Agendamento cancelado. O horário ficou livre.') }} />}
      {confirmElement}
    </Sheet>
  )
}

function Reschedule({ orgId, appointment, professionals, onCancel, onDone }: {
  orgId: string; appointment: Appointment; professionals: Option[]; onCancel: () => void; onDone: (a: Appointment) => void
}) {
  const [date, setDate] = useState(appointment.date)
  const [professionalId, setProfessionalId] = useState(appointment.professional.id)
  const [time, setTime] = useState<string | null>(null)
  const availability = useQuery({
    queryKey: ['availability', orgId, 'reschedule', appointment.id, date],
    queryFn: () => api.get<{ data: Availability }>(`/organizations/${orgId}/availability?appointment_id=${appointment.id}&date=${date}`),
  })
  const save = useMutation({
    mutationFn: () => api.post<{ data: Appointment }>(`/organizations/${orgId}/appointments/${appointment.id}/reschedule`, { date, time, professional_id: professionalId || null }),
    onSuccess: (res) => onDone(res.data),
    onError: (e) => { if (e instanceof ApiError && e.code === 'slot_unavailable') { setTime(null); void availability.refetch() } },
  })
  return (
    <div className="flex flex-col gap-5">
      <ErrorAlert error={save.error} />
      <div className="grid grid-cols-2 gap-3">
        <SelectField label="Profissional" value={professionalId} onChange={(e) => { setProfessionalId(e.target.value); setTime(null) }}>
          <option value="">Qualquer um</option>
          {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <TextField label="Dia" type="date" value={date} onChange={(e) => { setDate(e.target.value); setTime(null) }} />
      </div>
      <ErrorAlert error={availability.error} />
      <SlotPicker data={availability.data?.data} professionalId={professionalId} value={time} onChange={setTime} loading={availability.isFetching && !availability.data} />
      <div className="flex gap-2">
        <Button variant="secondary" onClick={onCancel}>Voltar</Button>
        <Button className="flex-1" disabled={!time} loading={save.isPending} onClick={() => save.mutate()}>Confirmar novo horário</Button>
      </div>
    </div>
  )
}

const REASONS = [
  { value: 'client_request', label: 'Cliente pediu' },
  { value: 'shop', label: 'Barbearia' },
  { value: 'other', label: 'Outro' },
]

function CancelDialog({ orgId, appointment, onClose, onDone }: { orgId: string; appointment: Appointment; onClose: () => void; onDone: (a: Appointment) => void }) {
  const [reason, setReason] = useState('client_request')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: () => api.post<{ data: Appointment }>(`/organizations/${orgId}/appointments/${appointment.id}/cancel`, { reason, note: note || null }),
    onSuccess: (res) => onDone(res.data),
    onError: (e) => toast.error(errorMessage(e)),
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Cancelar agendamento?" description={`${appointment.client.name} · ${appointment.when_label}`}>
      <div className="flex flex-col gap-4">
        <Segmented label="Motivo" value={reason} onChange={setReason} options={REASONS} />
        <TextField label="Observação (opcional)" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <Button variant="secondary" onClick={onClose}>Manter</Button>
          <Button variant="danger" loading={save.isPending} onClick={() => save.mutate()}>Cancelar agendamento</Button>
        </div>
      </div>
    </Modal>
  )
}
