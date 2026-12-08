import { useQuery, useQueryClient } from '@tanstack/react-query'
import { DayStationPrompt } from '../components/queue/DayStationPrompt'
import { CalendarDays, ChevronLeft, ChevronRight, Plus } from 'lucide-react'
import { type CSSProperties, type MouseEvent, useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { AgendaColumn, AgendaDay, Appointment, Option } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { AppointmentSheet, type NewAppointmentPreset, NewAppointmentSheet } from '../components/agenda/AppointmentSheets'
import { Avatar, Button, EmptyState, ErrorAlert, PageHeader, SelectField, Skeleton } from '../components/ui'
import { cx } from '../lib/cx'
import { useUnitRealtime } from '../lib/realtime'
import { useDocumentTitle } from '../lib/hooks'

type Response = { data: AgendaDay; meta: { units: Option[] } }

/** Pixels por minuto da grade (só desenho). */
const PPM = 2
/** Respiro no topo para o rótulo da primeira hora. */
const PAD = 12
const hhmm = (m: number) => `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`

export function AgendaPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [unitId, setUnitId] = useState('')
  const [date, setDate] = useState('')
  const [creating, setCreating] = useState<NewAppointmentPreset | null>(null)
  const [opened, setOpened] = useState<Appointment | null>(null)
  useDocumentTitle('Agenda')

  const key = ['agenda', org.id, unitId, date]
  const liveRef = useRef(false)
  const agenda = useQuery({
    queryKey: key,
    queryFn: () => api.get<Response>(`/organizations/${org.id}/agenda?${new URLSearchParams([...(unitId ? [['unit_id', unitId]] : []), ...(date ? [['date', date]] : [])])}`),
    placeholderData: (prev) => prev,
    refetchInterval: () => (liveRef.current ? 120_000 : 30_000), // ao vivo: consulta só como reserva
  })
  const day = agenda.data?.data
  const live = useUnitRealtime(org.id, day?.unit.id)
  useEffect(() => { liveRef.current = live }, [live])
  const canCreate = day?.allowed_actions.includes('create')
  const activePros = (day?.professionals ?? []).filter((p) => p.active).map((p) => ({ id: p.id, name: p.name }))
  const wantsNew = !!params.get('novo') && !!canCreate && !!day
  const newPreset = creating ?? (wantsNew ? { date: day.date } : null)
  const closeNew = () => { setCreating(null); if (params.has('novo')) setParams({}, { replace: true }) }
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['agenda', org.id] })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  return (
    <>
      {day?.scope === 'own' && <DayStationPrompt orgId={org.id} unitId={day.unit.id} />}
      <PageHeader title="Agenda" description={day?.scope === 'own' ? 'Seus horários do dia.' : undefined}
        action={canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => day && setCreating({ date: day.date })}>Agendar</Button>} />

      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="flex items-center gap-1 rounded-2xl border border-line bg-surface p-1">
          <Button variant="ghost" size="icon" aria-label="Dia anterior" disabled={!day} onClick={() => day && setDate(day.previous_date)}><ChevronLeft className="size-5" /></Button>
          <label className="relative flex min-h-10 cursor-pointer items-center gap-2 px-2 font-semibold text-ink">
            <CalendarDays className="size-4 text-brand-text" aria-hidden />
            <span>{day?.date_label ?? '…'}</span>
            <input type="date" aria-label="Escolher dia" value={day?.date ?? ''} onChange={(e) => e.target.value && setDate(e.target.value)}
              className="absolute inset-0 cursor-pointer opacity-0" />
          </label>
          <Button variant="ghost" size="icon" aria-label="Próximo dia" disabled={!day} onClick={() => day && setDate(day.next_date)}><ChevronRight className="size-5" /></Button>
        </div>
        {day && !day.is_today && <Button variant="secondary" onClick={() => setDate(day.today)}>Hoje</Button>}
        {(agenda.data?.meta.units.length ?? 0) > 1 && (
          <div className="min-w-48">
            <SelectField label="Unidade" value={day?.unit.id ?? ''} onChange={(e) => setUnitId(e.target.value)}>
              {agenda.data!.meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </SelectField>
          </div>
        )}
      </div>

      {agenda.isPending ? <Skeleton className="h-[60vh] w-full rounded-2xl" /> : agenda.error ? <ErrorAlert error={agenda.error} /> : !day ? null : (
        <>
          {day.closed_label && <p className="mb-3 rounded-xl bg-danger-soft p-3 text-sm font-medium text-danger">{day.closed_label} nesta unidade.</p>}
          {day.professionals.length === 0 ? (
            <EmptyState icon={<CalendarDays className="size-6" />} title="Nenhum profissional nesta unidade"
              description="Cadastre profissionais e o expediente deles para a agenda aparecer." />
          ) : (
            <Grid day={day} canCreate={!!canCreate} onPick={(preset) => setCreating(preset)} onOpen={setOpened} />
          )}
        </>
      )}

      {day && newPreset && (
        <NewAppointmentSheet orgId={org.id} unitId={day.unit.id} professionals={activePros} preset={newPreset} onClose={closeNew}
          onSaved={(a) => { closeNew(); refresh(); setDate(a.date); toast.success(`Agendado: ${a.client.name} com ${a.professional.name}`, { description: a.when_label }) }} />
      )}
      {opened && (
        <AppointmentSheet orgId={org.id} appointment={opened} professionals={activePros} onClose={() => setOpened(null)} onChanged={refresh} />
      )}
    </>
  )
}

function Grid({ day, canCreate, onPick, onOpen }: { day: AgendaDay; canCreate: boolean; onPick: (p: NewAppointmentPreset) => void; onOpen: (a: Appointment) => void }) {
  const { start_min: from, end_min: to } = day.range
  const height = (to - from) * PPM + PAD * 2
  const hours: number[] = []
  for (let m = Math.ceil(from / 60) * 60; m < to; m += 60) hours.push(m)
  const y = (m: number) => (Math.max(from, Math.min(to, m)) - from) * PPM + PAD
  const box = (s: number, e: number): CSSProperties => ({ top: y(s), height: Math.max(2, y(e) - y(s)) })

  // O clique acontece no bloco do expediente: o topo dele é o minuto de início.
  const pick = (col: AgendaColumn, startMin: number, ev: MouseEvent<HTMLDivElement>) => {
    if (!canCreate) return
    const rect = ev.currentTarget.getBoundingClientRect()
    const minute = Math.max(from, startMin) + (ev.clientY - rect.top) / PPM
    const step = day.slot_interval_min
    const rounded = Math.floor(minute / step) * step
    // Só sugere o horário clicado; o servidor confirma se está livre.
    onPick({ professionalId: col.active ? col.id : undefined, date: day.date, time: hhmm(rounded) })
  }

  return (
    <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
      <div className="overflow-x-auto">
        <div className="min-w-max">
          <div className="sticky top-0 z-10 flex border-b border-line bg-surface">
            <div className="w-14 shrink-0" />
            {day.professionals.map((p) => (
              <div key={p.id} className="flex w-44 shrink-0 items-center gap-2 border-l border-line px-3 py-2 sm:w-52">
                <Avatar name={p.name} size="sm" />
                <span className={cx('truncate font-semibold', p.active ? 'text-ink' : 'text-muted')}>{p.name}</span>
              </div>
            ))}
          </div>
          <div className="relative flex" style={{ height }}>
            <div className="relative w-14 shrink-0">
              {hours.map((m) => (
                <span key={m} className="absolute right-2 -translate-y-1/2 text-xs tabular-nums text-muted" style={{ top: y(m) }}>{hhmm(m)}</span>
              ))}
            </div>
            {hours.map((m) => <div key={m} aria-hidden className="pointer-events-none absolute left-14 right-0 border-t border-line/70" style={{ top: y(m) }} />)}
            {day.professionals.map((col) => (
              <div key={col.id} className="relative w-44 shrink-0 border-l border-line bg-[repeating-linear-gradient(135deg,var(--surface-2)_0_6px,transparent_6px_12px)] sm:w-52">
                {col.work.map((w) => (
                  <div key={`w${w.start_min}`} role={canCreate ? 'button' : undefined} tabIndex={-1} aria-label={canCreate ? `Agendar com ${col.name}` : undefined}
                    onClick={(e) => pick(col, w.start_min, e)}
                    className={cx('absolute inset-x-0 bg-surface', canCreate && 'cursor-copy hover:bg-[color-mix(in_oklab,var(--brand-soft)_45%,var(--surface))]')} style={box(w.start_min, w.end_min)} />
                ))}
                {col.breaks.map((b) => (
                  <div key={`b${b.start_min}`} className="pointer-events-none absolute inset-x-0 flex items-start justify-center bg-surface-2/90 pt-1 text-xs font-medium text-muted" style={box(b.start_min, b.end_min)}>Pausa</div>
                ))}
                {col.blocks.map((b, i) => (
                  <div key={`k${i}`} className="pointer-events-none absolute inset-x-1 flex items-start justify-center rounded-lg bg-warn-soft pt-1 text-xs font-semibold text-warn" style={box(b.start_min, b.end_min)}>{b.label}</div>
                ))}
                {col.appointments.map((a, i) => a.appointment ? (
                  <div key={a.appointment.id}>
                    {a.blocked_until_min > a.end_min && (
                      <div aria-hidden className="pointer-events-none absolute inset-x-1 rounded-b-lg bg-[repeating-linear-gradient(135deg,var(--brand-soft)_0_4px,transparent_4px_8px)]" style={box(a.end_min, a.blocked_until_min)} />
                    )}
                    <button type="button" onClick={() => onOpen(a.appointment!)}
                      title={a.appointment.presence.label ?? undefined}
                      className={cx('absolute inset-x-1 overflow-hidden rounded-lg border-l-4 bg-brand-soft px-2 py-1 text-left shadow-sm transition hover:shadow-card focus-visible:outline-3 focus-visible:outline-brand-text',
                        a.appointment.presence.status ? 'border-success' : 'border-brand')}
                      style={box(a.start_min, a.end_min)}>
                      {(a.end_min - a.start_min) * PPM < 52 ? (
                        <span className="block truncate text-sm"><span className="font-semibold tabular-nums text-brand-text">{hhmm(a.start_min)}</span> <span className="font-semibold text-ink">{a.appointment.client.name}</span></span>
                      ) : (
                        <>
                          <span className="block truncate text-xs font-semibold tabular-nums text-brand-text">{hhmm(a.start_min)}–{hhmm(a.end_min)}</span>
                          <span className="block truncate text-sm font-semibold text-ink">{a.appointment.client.name}</span>
                          <span className="block truncate text-xs text-muted">{a.appointment.services.map((s) => s.name).join(' + ')}</span>
                        </>
                      )}
                    </button>
                  </div>
                ) : (
                  <div key={`o${i}`} className="pointer-events-none absolute inset-x-1 flex items-center justify-center rounded-lg bg-surface-2 text-xs text-muted" style={box(a.start_min, a.blocked_until_min)}>
                    Em {a.other_unit}
                  </div>
                ))}
              </div>
            ))}
            {day.now_min !== null && day.now_min >= from && day.now_min <= to && (
              <div aria-hidden className="pointer-events-none absolute left-12 right-0 z-[5] flex items-center" style={{ top: y(day.now_min) }}>
                <span className="size-2.5 rounded-full bg-danger" />
                <span className="h-0.5 flex-1 bg-danger" />
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
