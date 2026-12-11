import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowRightLeft, BellRing, Check, Clock, DoorClosed, DoorOpen, Link2, LogIn, Megaphone, Play, Plus, ReceiptText, RotateCcw, Sparkles, Star, UserX, X } from 'lucide-react'
import { type ReactNode, useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { Appointment, Option, QueueBoard, QueuePlan, Service, Visit } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ClientPicker } from '../components/agenda/ClientPicker'
import { TabSheet } from '../components/tabs/TabSheet'
import { ConfirmDialog, Sheet, useConfirm } from '../components/overlay'
import { VISIT_CONFIRM } from '../components/queue/confirmations'
import { DayStationPrompt } from '../components/queue/DayStationPrompt'
import { Avatar, Badge, Button, Card, ErrorAlert, PageHeader, SelectField, Skeleton, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { useUnitRealtime } from '../lib/realtime'
import { copyCheckInLink } from '../components/agenda/presence'

type Response = { data: QueueBoard; meta: { units: Option[] } }

const ACTION_LABEL: Record<string, { label: string; icon: ReactNode; tone?: 'primary' | 'secondary' | 'ghost' }> = {
  start: { label: 'Iniciar', icon: <Play className="size-4" aria-hidden />, tone: 'primary' },
  finish: { label: 'Finalizar', icon: <Check className="size-4" aria-hidden />, tone: 'primary' },
  recall: { label: 'Chamar de novo', icon: <BellRing className="size-4" aria-hidden />, tone: 'secondary' },
  missed: { label: 'Ausente', icon: <UserX className="size-4" aria-hidden />, tone: 'ghost' },
  requeue: { label: 'Voltar para a fila', icon: <RotateCcw className="size-4" aria-hidden />, tone: 'secondary' },
  left: { label: 'Desistiu', icon: <X className="size-4" aria-hidden />, tone: 'ghost' },
}

export function QueuePage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [unitId, setUnitId] = useState('')
  const [walkIn, setWalkIn] = useState(false)
  const [tabId, setTabId] = useState<string | null>(null)
  const [moving, setMoving] = useState<Visit | null>(null)
  // Encerrar fila (1.18): da unidade (professional null) ou de um barbeiro.
  const [closing, setClosing] = useState<{ professional: QueueBoard['professionals'][number] | null } | null>(null)
  const [confirm, confirmElement] = useConfirm()
  useDocumentTitle('Fila')

  const key = ['queue', org.id, unitId]
  const liveRef = useRef(false)
  const board = useQuery({
    queryKey: key,
    queryFn: () => api.get<Response>(`/organizations/${org.id}/queue${unitId ? `?unit_id=${unitId}` : ''}`),
    placeholderData: (prev) => prev,
    refetchInterval: () => (liveRef.current ? 60_000 : 10_000), // ao vivo: consulta só como reserva
  })
  const data = board.data?.data
  const live = useUnitRealtime(org.id, data?.unit.id)
  useEffect(() => { liveRef.current = live }, [live])
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['queue', org.id] })
    void client.invalidateQueries({ queryKey: ['agenda', org.id] })
  }

  const act = useMutation({
    mutationFn: ({ visit, action }: { visit: Visit; action: string }) => api.post<{ data: Visit }>(`/organizations/${org.id}/visits/${visit.id}/transition`, { action }),
    onSuccess: (res) => { refresh(); toast.success(`${res.data.name}: ${res.data.status_label.toLowerCase()}.`) },
    onError: (e) => { toast.error(errorMessage(e)); refresh() },
  })
  const checkIn = useMutation({
    mutationFn: (a: Appointment) => api.post<{ data: Visit }>(`/organizations/${org.id}/appointments/${a.id}/check-in`),
    onSuccess: (res) => { refresh(); toast.success(`${res.data.name} está presente.`) },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const noShow = useMutation({
    mutationFn: (a: Appointment) => api.post(`/organizations/${org.id}/appointments/${a.id}/no-show`),
    onSuccess: () => { refresh(); toast.success('Marcado como não compareceu. O horário ficou livre.') },
    onError: (e) => toast.error(errorMessage(e)),
  })

  const closure = useMutation({
    mutationFn: ({ action, professionalId }: { action: 'close' | 'reopen'; professionalId: string | null }) =>
      api.post(`/organizations/${org.id}/queue/${action}`, { unit_id: data!.unit.id, professional_id: professionalId }),
    onSuccess: (_r, { action, professionalId }) => {
      setClosing(null)
      refresh()
      const who = professionalId ? 'do barbeiro' : 'da unidade'
      toast.success(action === 'close' ? `Fila ${who} encerrada. Quem já está nela continua.` : `Fila ${who} reaberta.`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  const openTab = useMutation({
    mutationFn: (v: Visit) => api.post<{ data: { id: string } }>(`/organizations/${org.id}/tabs`, { visit_id: v.id }),
    onSuccess: (res) => { refresh(); setTabId(res.data.id) },
    onError: (e) => toast.error(errorMessage(e)),
  })

  // Ações sem volta pedem confirmação (1.36).
  const run = async (visit: Visit, action: string) => {
    const ask = VISIT_CONFIRM[action]?.(visit)
    if (ask && !(await confirm(ask))) return
    act.mutate({ visit, action })
  }

  const VisitActions = ({ visit }: { visit: Visit }) => (
    <div className="flex flex-wrap gap-1.5">
      {visit.tab && <Button size="sm" variant="secondary" icon={<ReceiptText className="size-4" aria-hidden />} onClick={() => setTabId(visit.tab!.id)}>Comanda {visit.tab.label}</Button>}
      {visit.can_open_tab && <Button size="sm" variant="ghost" icon={<ReceiptText className="size-4" aria-hidden />}
        loading={openTab.isPending && openTab.variables?.id === visit.id} onClick={() => openTab.mutate(visit)}>Abrir comanda</Button>}
      {visit.allowed_actions.includes('reassign') && (
        <Button size="sm" variant="ghost" icon={<ArrowRightLeft className="size-4" aria-hidden />} onClick={() => setMoving(visit)}>Remanejar</Button>
      )}
      {visit.allowed_actions.map((a) => ACTION_LABEL[a] && (
        <Button key={a} size="sm" variant={ACTION_LABEL[a].tone ?? 'ghost'} icon={ACTION_LABEL[a].icon}
          loading={act.isPending && act.variables?.visit.id === visit.id && act.variables.action === a}
          onClick={() => void run(visit, a)}>{ACTION_LABEL[a].label}</Button>
      ))}
    </div>
  )

  return (
    <>
      {data && <DayStationPrompt orgId={org.id} unitId={data.unit.id} />}
      <PageHeader title="Fila" description={<>Só quem está presente entra na fila. Quem não chegou não trava ninguém. <LiveBadge live={live} /></>}
        action={data && (
          <div className="flex flex-wrap gap-2">
            {data.allowed_actions.includes('close_queue') && (
              <Button variant="secondary" icon={<DoorClosed className="size-4" aria-hidden />} onClick={() => setClosing({ professional: null })}>Encerrar fila</Button>
            )}
            {data.allowed_actions.includes('walk_in') && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setWalkIn(true)}>Encaixe</Button>}
          </div>
        )} />
      {data?.queue_closed && (
        <div role="status" className="mb-5 flex flex-wrap items-center gap-3 rounded-2xl border border-warn/40 bg-warn-soft p-4">
          <DoorClosed className="size-6 shrink-0 text-warn" aria-hidden />
          <div className="min-w-0 flex-1">
            <p className="font-semibold text-ink">Fila da unidade {data.queue_closed.label.charAt(0).toLowerCase() + data.queue_closed.label.slice(1)}</p>
            <p className="text-sm text-muted">Não entra mais encaixe nem agendamento para hoje. Quem já está na fila e os agendados de hoje continuam.</p>
          </div>
          {data.allowed_actions.includes('reopen_queue') && (
            <Button variant="secondary" icon={<DoorOpen className="size-4" aria-hidden />} loading={closure.isPending}
              onClick={() => closure.mutate({ action: 'reopen', professionalId: null })}>Reabrir fila</Button>
          )}
        </div>
      )}
      {(board.data?.meta.units.length ?? 0) > 1 && (
        <div className="mb-4 max-w-xs">
          <SelectField label="Unidade" value={data?.unit.id ?? ''} onChange={(e) => setUnitId(e.target.value)}>
            {board.data!.meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        </div>
      )}

      {board.isPending ? <Skeleton className="h-[50vh] w-full rounded-2xl" /> : board.error ? <ErrorAlert error={board.error} /> : !data ? null : (
        <div className="flex flex-col gap-6">
          {data.professionals.some((p) => p.can_call || p.allowed_actions.length > 0) && (
            <section aria-label="Barbeiros" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
              {data.professionals.filter((p) => p.can_call || p.allowed_actions.length > 0).map((p) => (
                <CallCard key={p.id} orgId={org.id} unitId={data.unit.id} pro={p} stations={data.stations} anyWaiting={data.waiting.length > 0}
                  current={data.active.find((v) => v.professional?.id === p.id)} onDone={refresh}
                  onClose={() => setClosing({ professional: p })}
                  onReopen={() => closure.mutate({ action: 'reopen', professionalId: p.id })} />
              ))}
            </section>
          )}

          <div className="grid gap-6 lg:grid-cols-[1.2fr_1fr]">
            <Column title="Aguardando" count={data.waiting.length} empty="Ninguém aguardando.">
              {data.waiting.map((v) => (
                <li key={v.id} className="flex flex-wrap items-start gap-3 p-3 sm:px-4">
                  <span className="grid size-9 shrink-0 place-items-center rounded-full bg-brand text-sm font-bold tabular-nums text-on-brand">{v.position}</span>
                  <div className="min-w-0 flex-1 basis-56">
                    <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">{v.name}
                      <Badge tone={v.kind === 'appointment' ? 'brand' : 'neutral'}>{v.kind_label}</Badge>
                      {v.priority && <Badge tone="success"><Star className="size-3" aria-hidden /> Prioridade</Badge>}
                      {v.late && <Badge tone="warn">Atrasado</Badge>}
                      {v.second_call && <Badge tone="warn">2ª chamada</Badge>}
                    </p>
                    {v.plan && <PlanLine plan={v.plan} />}
                    {v.priority_label && !v.priority && <p className="text-sm text-warn">{v.priority_label}</p>}
                    {v.services.length > 0 && <p className="text-sm text-muted">{v.services.join(' + ')}</p>}
                    <p className="flex items-center gap-1 text-xs text-muted"><Clock className="size-3" aria-hidden /> chegou {v.checked_in_time} · {v.waiting_min} min esperando</p>
                  </div>
                  <VisitActions visit={v} />
                </li>
              ))}
            </Column>

            <div className="flex flex-col gap-6">
              <Column title="Chamados e em atendimento" count={data.active.length} empty="Ninguém sendo atendido.">
                {data.active.map((v) => (
                  <li key={v.id} className="flex flex-col gap-2 p-3 sm:px-4">
                    <div className="flex items-center gap-3">
                      <Avatar name={v.name} size="sm" />
                      <div className="min-w-0 flex-1">
                        <p className="font-semibold text-ink">{v.name}</p>
                        <p className="text-sm text-muted">{v.professional?.name}{v.station ? ` · ${v.station.name}` : ''} · {v.status === 'called' ? `chamado às ${v.called_time}${v.call_count > 1 ? ` (${v.call_count}×)` : ''}` : 'em atendimento'}</p>
                      </div>
                      {v.second_call && v.status === 'called' && <Badge tone="danger">2ª chamada</Badge>}
                      <Badge tone={v.status === 'called' ? 'warn' : 'success'}>{v.status_label}</Badge>
                    </div>
                    <VisitActions visit={v} />
                  </li>
                ))}
              </Column>

              <Column title="Chegam hoje" count={data.expected.length} empty="Nenhum agendado para chegar.">
                {data.expected.map((a) => (
                  <li key={a.id} className="flex flex-wrap items-center gap-3 p-3 sm:px-4">
                    <span className="w-12 font-semibold tabular-nums text-brand-text">{a.time}</span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-medium text-ink">{a.client.name}</p>
                      <p className="truncate text-sm text-muted">{a.professional.name} · {a.services.map((s) => s.name).join(' + ')}</p>
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                      {a.allowed_actions.includes('check_in') && <Button size="sm" variant="secondary" icon={<LogIn className="size-4" aria-hidden />} onClick={() => checkIn.mutate(a)}>Chegou</Button>}
                      {a.allowed_actions.includes('check_in_link') && <Button size="sm" variant="ghost" aria-label={`Copiar link de check-in de ${a.client.name}`} icon={<Link2 className="size-4" aria-hidden />} onClick={() => void copyCheckInLink(org.id, a)} />}
                      {a.allowed_actions.includes('no_show') && <Button size="sm" variant="ghost" icon={<UserX className="size-4" aria-hidden />} onClick={async () => {
                        if (await confirm({ title: `${a.client.name} não veio?`, confirmLabel: 'Marcar que não veio',
                          description: `O agendamento das ${a.time} fica como "não compareceu" e o horário é liberado na agenda. Isso não pode ser desfeito.` })) noShow.mutate(a)
                      }}>Não veio</Button>}
                    </div>
                  </li>
                ))}
              </Column>

              {data.finished.length > 0 && (
                <Column title="Finalizados hoje" count={data.finished.length} empty="">
                  {data.finished.map((v) => (
                    <li key={v.id} className="flex items-center gap-3 p-3 sm:px-4">
                      <span className="min-w-0 flex-1 truncate text-ink">{v.name}</span>
                      <Badge tone={v.status === 'done' ? 'success' : 'neutral'}>{v.status_label}</Badge>
                      <VisitActions visit={v} />
                    </li>
                  ))}
                </Column>
              )}
            </div>
          </div>
        </div>
      )}

      {tabId && <TabSheet orgId={org.id} tabId={tabId} onClose={() => setTabId(null)} />}
      {confirmElement}
      <ConfirmDialog
        open={!!closing}
        onOpenChange={(o) => !o && setClosing(null)}
        title={closing?.professional ? (closing.professional.is_me ? 'Encerrar a sua fila por hoje?' : `Encerrar a fila de ${closing.professional.name} por hoje?`) : 'Encerrar a fila da unidade por hoje?'}
        description={closing?.professional
          ? 'Não entram mais clientes para este barbeiro hoje, nem por agendamento. Quem já está na fila dele e os agendados de hoje continuam. Clientes sem preferência vão para os outros.'
          : 'Não entra mais encaixe nem agendamento para hoje. Quem já está na fila e os agendados de hoje continuam sendo atendidos. Dá para reabrir depois.'}
        confirmLabel="Encerrar fila"
        tone="primary"
        loading={closure.isPending}
        onConfirm={() => closing && closure.mutate({ action: 'close', professionalId: closing.professional?.id ?? null })}
      />
      {moving && data && <ReassignSheet orgId={org.id} visit={moving} professionals={data.professionals}
        onClose={() => setMoving(null)} onSaved={(v) => { setMoving(null); refresh(); toast.success(`${v.name} remanejado.`) }} />}
      {walkIn && data && <WalkInSheet orgId={org.id} unitId={data.unit.id} professionals={data.professionals.filter((p) => !p.queue_closed)}
        onClose={() => setWalkIn(false)} onSaved={() => { setWalkIn(false); refresh(); toast.success('Encaixe na fila.') }} />}
    </>
  )
}

function Column({ title, count, empty, children }: { title: string; count: number; empty: string; children: ReactNode }) {
  return (
    <section>
      <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold text-muted">{title} <Badge>{count}</Badge></h2>
      <Card>
        {count === 0 ? <p className="p-4 text-sm text-muted">{empty}</p> : <ul className="divide-y divide-line">{children}</ul>}
      </Card>
    </section>
  )
}

/** Com quem e quando, calculado no servidor (1.18). */
function PlanLine({ plan }: { plan: QueuePlan }) {
  return (
    <p className={cx('flex items-center gap-1.5 text-sm', plan.kind === 'unassigned' ? 'text-warn' : plan.kind === 'suggested' ? 'font-medium text-brand-text' : 'text-muted')}>
      {plan.kind === 'suggested' && <Sparkles className="size-3.5" aria-hidden />}
      {plan.label}
    </p>
  )
}

function CallCard({ orgId, unitId, pro, stations, current, anyWaiting, onDone, onClose, onReopen }: {
  orgId: string; unitId: string; pro: QueueBoard['professionals'][number]; stations: Option[]; current?: Visit; anyWaiting: boolean
  onDone: () => void; onClose: () => void; onReopen: () => void
}) {
  const [picked, setStationId] = useState<string | null>(null)
  const stationId = picked ?? pro.day_station_id ?? '' // cadeira do dia já marcada (1.13)
  const call = useMutation({
    // request_id novo por clique: repetir por falha de rede não chama duas pessoas.
    mutationFn: (requestId: string) => api.post<{ data: Visit }>(`/organizations/${orgId}/queue/call-next`, {
      unit_id: unitId, professional_id: pro.id, station_id: stationId || null, request_id: requestId,
    }),
    onSuccess: (res) => { onDone(); toast.success(`Chamando ${res.data.name}${res.data.station ? ` na ${res.data.station.name}` : ''}.`) },
    onError: (e) => { toast.error(errorMessage(e)); onDone() },
  })
  return (
    <Card className={cx('flex flex-col gap-3 p-4', pro.is_me && 'ring-2 ring-brand')}>
      <div className="flex items-center gap-3">
        <Avatar name={pro.name} src={pro.photo_url} />
        <div className="min-w-0 flex-1">
          <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">
            {pro.is_me ? `${pro.name} (você)` : pro.name}
            {pro.queue_closed && <Badge tone="warn">Fila encerrada</Badge>}
          </p>
          <p className="text-sm text-muted">
            {current ? `${current.status_label}: ${current.name}` : `${pro.waiting_for} na fila para ${pro.is_me ? 'você' : 'ele(a)'}`}
            {!current && pro.free_label && ` · ${pro.free_label}`}
          </p>
        </div>
        {pro.allowed_actions.includes('close_queue') && (
          <Button size="sm" variant="ghost" icon={<DoorClosed className="size-4" aria-hidden />}
            aria-label={pro.is_me ? 'Encerrar minha fila' : `Encerrar a fila de ${pro.name}`} onClick={onClose}>Encerrar</Button>
        )}
        {pro.allowed_actions.includes('reopen_queue') && (
          <Button size="sm" variant="secondary" icon={<DoorOpen className="size-4" aria-hidden />} onClick={onReopen}>Reabrir</Button>
        )}
      </div>
      {!current && pro.can_call && (
        <div className="flex gap-2">
          {stations.length > 0 && (
            <select aria-label="Cadeira" value={stationId} onChange={(e) => setStationId(e.target.value)}
              className="min-h-[var(--control-h)] rounded-xl border border-line bg-surface px-2 text-sm text-ink">
              <option value="">Cadeira…</option>
              {stations.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          )}
          <Button className="flex-1" icon={<Megaphone className="size-4" aria-hidden />} disabled={!anyWaiting}
            loading={call.isPending} onClick={() => call.mutate(crypto.randomUUID())}>Chamar próximo</Button>
        </div>
      )}
    </Card>
  )
}

function WalkInSheet({ orgId, unitId, professionals, onClose, onSaved }: {
  orgId: string; unitId: string; professionals: QueueBoard['professionals']; onClose: () => void; onSaved: () => void
}) {
  const [client, setClient] = useState<{ id: string; name: string; phone_label: string | null } | null>(null)
  const [name, setName] = useState('')
  const [professionalId, setProfessionalId] = useState('')
  const [displayName, setDisplayName] = useState('')
  const [serviceIds, setServiceIds] = useState<string[]>([])
  const services = useQuery({
    queryKey: ['services', orgId],
    queryFn: () => api.get<{ data: Service[] }>(`/organizations/${orgId}/services`),
    select: (r) => r.data.filter((s) => s.status === 'active' && s.units.some((u) => u.id === unitId)),
  })
  // Previsão calculada no servidor a cada escolha (1.18, F16).
  const previewKey = ['queue-preview', orgId, unitId, professionalId, serviceIds.join(',')]
  const preview = useQuery({
    queryKey: previewKey,
    queryFn: () => api.get<{ data: QueuePlan | null }>(`/organizations/${orgId}/queue/preview?${new URLSearchParams([
      ['unit_id', unitId], ...(professionalId ? [['professional_id', professionalId]] : []), ...serviceIds.map((id) => ['service_ids[]', id]),
    ]).toString()}`),
    placeholderData: (prev) => prev,
  })
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/visits`, {
      unit_id: unitId, client_id: client?.id ?? null, name: client ? null : name, display_name: displayName.trim() || null,
      professional_id: professionalId || null, service_ids: serviceIds,
    }),
    onSuccess: onSaved,
  })
  const toggle = (id: string) => setServiceIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id].slice(0, 5)))
  const sentence = preview.data?.data?.sentence
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Encaixe" description="Cliente sem horário marcado que já está aqui."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} disabled={!client && name.trim().length < 2} onClick={() => save.mutate()}>Colocar na fila</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error} />
        <section className="flex flex-col gap-2">
          <h3 className="font-semibold text-ink">Cliente cadastrado</h3>
          <ClientPicker orgId={orgId} value={client} onChange={setClient} />
        </section>
        {!client && <TextField label="Ou só o nome" maxLength={40} placeholder="Ex.: Marcos" value={name} onChange={(e) => setName(e.target.value)} />}
        <TextField label="Nome de exibição (opcional)" maxLength={20} placeholder="Como quer ser chamado na TV?" value={displayName} onChange={(e) => setDisplayName(e.target.value)}
          hint={client ? 'Vazio: usa o do cadastro ou o primeiro nome + inicial.' : 'Vazio: aparece como primeiro nome + inicial.'} />
        {(services.data?.length ?? 0) > 0 && (
          <fieldset className="flex flex-col gap-2">
            <legend className="mb-1 text-sm font-medium text-ink">Serviços (opcional)</legend>
            <div className="flex flex-wrap gap-2">
              {services.data!.map((sv) => (
                <button key={sv.id} type="button" aria-pressed={serviceIds.includes(sv.id)} onClick={() => toggle(sv.id)}
                  className={cx('min-h-10 rounded-full border px-4 text-sm font-medium transition',
                    serviceIds.includes(sv.id) ? 'border-brand-text bg-brand-soft text-brand-text' : 'border-line text-ink hover:bg-surface-2')}>
                  {sv.name}
                </button>
              ))}
            </div>
            <p className="text-xs text-muted">Ajuda a escolher o barbeiro certo e a prever o tempo.</p>
          </fieldset>
        )}
        <SelectField label="Barbeiro" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)}>
          <option value="">Sem preferência (o sistema escolhe a melhor fila)</option>
          {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        {sentence && (
          <div role="status" aria-live="polite" className={cx('flex items-start gap-3 rounded-2xl p-4',
            preview.data?.data?.kind === 'unassigned' || preview.data?.data?.time === null ? 'bg-warn-soft' : 'bg-brand-soft')}>
            <Clock className="mt-0.5 size-5 shrink-0 text-brand-text" aria-hidden />
            <p className="font-medium text-ink">{sentence}</p>
          </div>
        )}
      </div>
    </Sheet>
  )
}

/** Remanejar quem aguarda (1.18b): outro barbeiro ou sem preferência; dar ou tirar a prioridade. */
function ReassignSheet({ orgId, visit, professionals, onClose, onSaved }: {
  orgId: string; visit: Visit; professionals: QueueBoard['professionals']; onClose: () => void; onSaved: (v: Visit) => void
}) {
  const [professionalId, setProfessionalId] = useState(visit.preferred_professional?.id ?? '')
  const [priority, setPriority] = useState(visit.priority)
  const save = useMutation({
    mutationFn: () => api.post<{ data: Visit }>(`/organizations/${orgId}/visits/${visit.id}/reassign`, { professional_id: professionalId || null, priority }),
    onSuccess: (res) => onSaved(res.data),
  })
  const options = professionals.filter((p) => !p.queue_closed || p.id === visit.preferred_professional?.id)
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Remanejar ${visit.name}`} description="Mude o barbeiro ou a prioridade de quem está aguardando."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error} />
        <SelectField label="Barbeiro" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)}>
          <option value="">Sem preferência (o sistema escolhe a melhor fila)</option>
          {options.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <fieldset className="flex flex-col gap-2">
          <legend className="mb-1 text-sm font-medium text-ink">Prioridade</legend>
          {[
            { value: true, title: 'Com prioridade', text: visit.kind === 'appointment' ? 'Volta para a ordem do horário marcado, à frente dos encaixes.' : 'Passa à frente de quem não tem prioridade, a partir de agora.' },
            { value: false, title: 'Ordem de chegada', text: 'Entra na ordem de chegada, depois de quem tem prioridade.' },
          ].map((o) => (
            <label key={String(o.value)} className={cx('flex cursor-pointer items-start gap-3 rounded-2xl border p-4 transition',
              priority === o.value ? 'border-brand-text bg-brand-soft' : 'border-line hover:bg-surface-2')}>
              <input type="radio" name="priority" className="mt-1 accent-[var(--brand)]" checked={priority === o.value} onChange={() => setPriority(o.value)} />
              <span><span className="block font-medium text-ink">{o.title}</span><span className="text-sm text-muted">{o.text}</span></span>
            </label>
          ))}
        </fieldset>
        <p className="text-xs text-muted">Fica registrado no histórico da unidade.</p>
      </div>
    </Sheet>
  )
}

function LiveBadge({ live }: { live: boolean }) {
  return (
    <span className="ml-1 inline-flex items-center gap-1.5 align-middle text-xs font-medium text-muted" title={live ? 'Atualiza sozinho' : 'Atualiza a cada 10 s'}>
      <span aria-hidden className={cx('size-2 rounded-full', live ? 'bg-success' : 'bg-line')} />{live ? 'Ao vivo' : 'Atualização automática'}
    </span>
  )
}
