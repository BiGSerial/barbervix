import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarOff, CalendarPlus, Clock, DoorClosed, DoorOpen, Lock, Palmtree, X } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { MySchedule } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Sheet, useConfirm } from '../components/overlay'
import { Badge, Button, Card, ErrorAlert, PageHeader, Segmented, SelectField, Skeleton, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

type SheetKind = 'block' | 'extra' | 'time_off' | null

/** Meus horários (1.19): o barbeiro cuida da própria agenda. Regras e textos vêm do servidor. */
export function MySchedulePage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [unitId, setUnitId] = useState('')
  const [sheet, setSheet] = useState<SheetKind>(null)
  const [confirmClose, setConfirmClose] = useState(false)
  useDocumentTitle('Meus horários')

  const key = ['my-schedule', org.id, unitId]
  const query = useQuery({
    queryKey: key,
    queryFn: () => api.get<{ data: MySchedule }>(`/organizations/${org.id}/me/schedule${unitId ? `?unit_id=${unitId}` : ''}`),
    placeholderData: (prev) => prev,
  })
  const data = query.data?.data
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['my-schedule', org.id] })
    void client.invalidateQueries({ queryKey: ['agenda', org.id] })
    void client.invalidateQueries({ queryKey: ['queue', org.id] })
  }
  const done = (msg: string) => () => { refresh(); toast.success(msg) }

  const day = useMutation({
    mutationFn: (action: 'close-day' | 'reopen-day') => api.post(`/organizations/${org.id}/me/schedule/${action}`, { unit_id: data!.unit.id }),
    onSuccess: (_r, action) => {
      setConfirmClose(false)
      done(action === 'close-day' ? 'Dia encerrado. Quem já está marcado ou na fila continua.' : 'Dia reaberto.')()
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const remove = useMutation({
    mutationFn: ({ kind, id }: { kind: 'blocks' | 'extra-hours'; id: string }) => api.delete(`/organizations/${org.id}/me/schedule/${kind}/${id}`),
    onSuccess: (_r, v) => done(v.kind === 'blocks' ? 'Bloqueio removido.' : 'Horário extra removido.')(),
    onError: (e) => toast.error(errorMessage(e)),
  })
  const cancel = useMutation({
    mutationFn: (id: string) => api.post(`/organizations/${org.id}/me/schedule/time-off/${id}/cancel`),
    onSuccess: done('Pedido cancelado.'),
    onError: (e) => toast.error(errorMessage(e)),
  })

  const [confirm, confirmElement] = useConfirm()
  const cancelRequest = async (id: string, label: string) => {
    if (await confirm({ title: 'Cancelar o pedido de folga?', description: `${label}. Para voltar a ter essa folga, você precisa fazer um novo pedido, que pode precisar de aprovação de novo.`, confirmLabel: 'Cancelar pedido' })) cancel.mutate(id)
  }
  const removeExtra = async (id: string, label: string) => {
    if (await confirm({ title: 'Remover o horário extra?', description: `${label}. Os clientes deixam de poder marcar nesse horário.`, confirmLabel: 'Remover horário' })) remove.mutate({ kind: 'extra-hours', id })
  }

  return (
    <>
      {confirmElement}
      <PageHeader title="Meus horários" description="Bloqueie horários, encerre o dia, abra horário extra e peça folga." />
      {query.isPending ? <Skeleton className="h-[60vh] w-full rounded-2xl" /> : query.error ? <ErrorAlert error={query.error} /> : !data ? null : (
        <div className="flex max-w-3xl flex-col gap-6">
          {data.units.length > 1 && (
            <SelectField label="Unidade" value={data.unit.id} onChange={(e) => setUnitId(e.target.value)}>
              {data.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </SelectField>
          )}

          {data.day_closed ? (
            <div role="status" className="flex flex-wrap items-center gap-3 rounded-2xl border border-warn/40 bg-warn-soft p-4">
              <DoorClosed className="size-6 shrink-0 text-warn" aria-hidden />
              <div className="min-w-0 flex-1">
                <p className="font-semibold text-ink">Seu dia está encerrado</p>
                <p className="text-sm text-muted">Não entram novos clientes para você hoje. Quem já está marcado ou na fila continua.</p>
              </div>
              <Button variant="secondary" icon={<DoorOpen className="size-4" aria-hidden />} loading={day.isPending} onClick={() => day.mutate('reopen-day')}>Reabrir o dia</Button>
            </div>
          ) : null}

          <section aria-label="Ações" className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <ActionTile icon={<Lock className="size-6" aria-hidden />} label="Bloquear horário" onClick={() => setSheet('block')} />
            <ActionTile icon={<CalendarPlus className="size-6" aria-hidden />} label="Horário extra" onClick={() => setSheet('extra')} />
            <ActionTile icon={<Palmtree className="size-6" aria-hidden />} label="Folga ou férias" onClick={() => setSheet('time_off')} />
            {data.allowed_actions.includes('close_day') && (
              <ActionTile icon={<DoorClosed className="size-6" aria-hidden />} label="Encerrar o dia" tone="warn" onClick={() => setConfirmClose(true)} />
            )}
          </section>

          {data.requests.length > 0 && (
            <section>
              <h2 className="mb-2 text-sm font-semibold text-muted">Meus pedidos de folga</h2>
              <Card>
                <ul className="divide-y divide-line">
                  {data.requests.map((r) => (
                    <li key={r.id} className="flex flex-wrap items-center gap-3 p-3 sm:px-4">
                      <div className="min-w-0 flex-1 basis-48">
                        <p className="font-medium text-ink">{r.kind_label} · {r.period_label}</p>
                        {r.decision_note && <p className="text-sm text-muted">Gerência: {r.decision_note}</p>}
                      </div>
                      <Badge tone={r.status === 'approved' ? 'success' : r.status === 'rejected' ? 'danger' : r.status === 'pending' ? 'warn' : 'neutral'}>{r.status_label}</Badge>
                      {r.allowed_actions.includes('cancel') && (
                        <Button size="sm" variant="ghost" loading={cancel.isPending && cancel.variables === r.id} onClick={() => void cancelRequest(r.id, `${r.kind_label} · ${r.period_label}`)}>Cancelar</Button>
                      )}
                    </li>
                  ))}
                </ul>
              </Card>
            </section>
          )}

          <section>
            <h2 className="mb-2 text-sm font-semibold text-muted">Próximos 14 dias</h2>
            <Card>
              <ul className="divide-y divide-line">
                {data.days.map((d) => (
                  <li key={d.date} className="flex flex-col gap-2 p-3 sm:px-4">
                    <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                      <p className={cx('w-24 font-semibold', d.label === 'Hoje' ? 'text-brand-text' : 'text-ink')}>{d.label}</p>
                      <p className="min-w-0 flex-1 text-sm text-muted">
                        {d.off_label ? <Badge tone="warn">{d.off_label}</Badge> : d.work.length > 0 ? d.work.join(' · ') : 'Sem expediente'}
                      </p>
                      {d.appointments > 0 && <span className="text-sm text-muted">{d.appointments} agendado{d.appointments > 1 ? 's' : ''}</span>}
                    </div>
                    {(d.blocks.length > 0 || d.extras.length > 0) && (
                      <div className="flex flex-wrap gap-2 sm:pl-27">
                        {d.extras.map((e) => (
                          <Chip key={e.id} tone="success" icon={<Clock className="size-3.5" aria-hidden />} label={`Extra ${e.label}`}
                            onRemove={() => void removeExtra(e.id, `${d.label} ${e.label}`)} removeLabel={`Remover horário extra ${e.label}`} />
                        ))}
                        {d.blocks.map((b) => (
                          <Chip key={b.id} tone="warn" icon={<CalendarOff className="size-3.5" aria-hidden />} label={`${b.kind_label} ${b.label}${b.note ? ` · ${b.note}` : ''}`}
                            onRemove={b.removable ? () => remove.mutate({ kind: 'blocks', id: b.id }) : undefined} removeLabel={`Remover bloqueio ${b.label}`} />
                        ))}
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            </Card>
          </section>

          <ConfirmDialog open={confirmClose} onOpenChange={setConfirmClose} tone="primary"
            title="Encerrar o seu dia?"
            description="Não entram mais clientes para você hoje: a agenda fecha e sua fila é encerrada. Quem já está marcado ou na fila continua. Dá para reabrir hoje mesmo."
            confirmLabel="Encerrar o dia" loading={day.isPending} onConfirm={() => day.mutate('close-day')} />
          {sheet === 'block' && <PeriodSheet orgId={org.id} data={data} kind="block" onClose={() => setSheet(null)} onSaved={() => { setSheet(null); done('Horário bloqueado.')() }} />}
          {sheet === 'extra' && <PeriodSheet orgId={org.id} data={data} kind="extra" onClose={() => setSheet(null)} onSaved={() => { setSheet(null); done('Horário extra aberto.')() }} />}
          {sheet === 'time_off' && <TimeOffSheet orgId={org.id} data={data} onClose={() => setSheet(null)}
            onSaved={(status) => { setSheet(null); done(status === 'approved' ? 'Folga marcada.' : 'Pedido enviado para a gerência.')() }} />}
        </div>
      )}
    </>
  )
}

function ActionTile({ icon, label, onClick, tone }: { icon: React.ReactNode; label: string; onClick: () => void; tone?: 'warn' }) {
  return (
    <button type="button" onClick={onClick}
      className={cx('flex min-h-24 flex-col items-center justify-center gap-2 rounded-2xl border p-3 text-center text-sm font-semibold transition active:scale-[.98]',
        tone === 'warn' ? 'border-warn/40 bg-warn-soft text-ink hover:brightness-95' : 'border-line bg-surface text-ink hover:bg-surface-2')}>
      <span className={tone === 'warn' ? 'text-warn' : 'text-brand-text'}>{icon}</span>
      {label}
    </button>
  )
}

function Chip({ label, icon, tone, onRemove, removeLabel }: { label: string; icon: React.ReactNode; tone: 'warn' | 'success'; onRemove?: () => void; removeLabel: string }) {
  return (
    <span className={cx('inline-flex min-h-8 items-center gap-1.5 rounded-full pl-3 text-sm', onRemove ? 'pr-1' : 'pr-3',
      tone === 'warn' ? 'bg-warn-soft text-ink' : 'bg-success-soft text-ink')}>
      {icon}{label}
      {onRemove && (
        <button type="button" aria-label={removeLabel} onClick={onRemove} className="grid size-7 place-items-center rounded-full hover:bg-black/10">
          <X className="size-3.5" aria-hidden />
        </button>
      )}
    </span>
  )
}

function PeriodSheet({ orgId, data, kind, onClose, onSaved }: { orgId: string; data: MySchedule; kind: 'block' | 'extra'; onClose: () => void; onSaved: () => void }) {
  const [date, setDate] = useState(data.today)
  const [start, setStart] = useState('')
  const [end, setEnd] = useState('')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/me/schedule/${kind === 'block' ? 'blocks' : 'extra-hours'}`,
      { unit_id: data.unit.id, date, start, end, ...(kind === 'block' ? { note: note || null } : {}) }),
    onSuccess: onSaved,
  })
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()}
      title={kind === 'block' ? 'Bloquear horário' : 'Abrir horário extra'}
      description={kind === 'block' ? 'Ninguém agenda com você nesse período. Clientes já marcados não são cancelados.' : 'Mais horário para agendar, só neste dia, dentro do funcionamento da unidade.'}
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} disabled={!date || !start || !end} onClick={() => save.mutate()}>{kind === 'block' ? 'Bloquear' : 'Abrir horário'}</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error} />
        <TextField label="Dia" type="date" min={data.today} max={data.max_date} value={date} onChange={(e) => setDate(e.target.value)} />
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Das" type="time" step={300} value={start} onChange={(e) => setStart(e.target.value)} />
          <TextField label="Até" type="time" step={300} value={end} onChange={(e) => setEnd(e.target.value)} />
        </div>
        {kind === 'block' && <TextField label="Anotação (opcional)" maxLength={120} placeholder="Ex.: dentista" hint="Só você vê." value={note} onChange={(e) => setNote(e.target.value)} />}
      </div>
    </Sheet>
  )
}

function TimeOffSheet({ orgId, data, onClose, onSaved }: { orgId: string; data: MySchedule; onClose: () => void; onSaved: (status: string) => void }) {
  const [kind, setKind] = useState<'day_off' | 'vacation'>('day_off')
  const [start, setStart] = useState('')
  const [end, setEnd] = useState('')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: () => api.post<{ data: { status: string } }>(`/organizations/${orgId}/me/schedule/time-off`,
      { kind, start_date: start, end_date: kind === 'day_off' && !end ? start : end, note: note || null }),
    onSuccess: (r) => onSaved(r.data.status),
  })
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Folga ou férias"
      description={data.approves_own ? 'Você pode aprovar: vale na hora.' : 'O pedido vai para a gerência aprovar. Você acompanha aqui.'}
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} disabled={!start || (kind === 'vacation' && !end)} onClick={() => save.mutate()}>{data.approves_own ? 'Marcar' : 'Pedir'}</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error} />
        <Segmented label="Tipo" value={kind} onChange={setKind} options={[{ value: 'day_off', label: 'Folga' }, { value: 'vacation', label: 'Férias' }]} />
        <div className="grid grid-cols-2 gap-3">
          <TextField label={kind === 'day_off' ? 'Dia' : 'Primeiro dia'} type="date" min={data.today} value={start} onChange={(e) => setStart(e.target.value)} />
          <TextField label={kind === 'day_off' ? 'Até (opcional)' : 'Último dia'} type="date" min={start || data.today} value={end} onChange={(e) => setEnd(e.target.value)} />
        </div>
        <TextField label="Observação (opcional)" maxLength={300} hint="Não é preciso dizer o motivo. Só você e quem aprova veem." value={note} onChange={(e) => setNote(e.target.value)} />
      </div>
    </Sheet>
  )
}
