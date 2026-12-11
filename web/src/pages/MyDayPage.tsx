import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing, CalendarClock, Check, Clock, DoorClosed, DoorOpen, Megaphone, Play, ReceiptText, Scissors, Sparkles, Star, Timer, UserX, Users } from 'lucide-react'
import { type ReactNode, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { MyDay, Option, QueueBoard, Visit } from '../api/types'
import { useCurrentOrg, useMe } from '../auth/session'
import { ColumnChart } from '../components/charts'
import { brl } from '../lib/money'
import { useConfirm } from '../components/overlay'
import { VISIT_CONFIRM as CONFIRM } from '../components/queue/confirmations'
import { DayStationPrompt } from '../components/queue/DayStationPrompt'
import { TabSheet } from '../components/tabs/TabSheet'
import { Avatar, Badge, Button, Card, ErrorAlert, Skeleton } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { useUnitRealtime } from '../lib/realtime'

/**
 * Meu dia (1.36): o espaço do profissional. Só o que é dele (o servidor já manda filtrado):
 * quem está na cadeira, a própria fila, os agendados de hoje e os próprios números.
 */
export function MyDayPage() {
  const org = useCurrentOrg()!
  const me = useMe()
  const client = useQueryClient()
  const [tabId, setTabId] = useState<string | null>(null)
  const [hour] = useState(() => new Date().getHours())
  const [confirm, confirmElement] = useConfirm()
  useDocumentTitle('Meu dia')

  const liveRef = useRef(false)
  const board = useQuery({
    queryKey: ['queue', org.id, ''],
    queryFn: () => api.get<{ data: QueueBoard; meta: { units: Option[] } }>(`/organizations/${org.id}/queue`),
    refetchInterval: () => (liveRef.current ? 60_000 : 10_000),
  })
  const day = useQuery({
    queryKey: ['my-day', org.id],
    queryFn: () => api.get<{ data: MyDay }>(`/organizations/${org.id}/me/day`),
    refetchInterval: 60_000,
  })
  const data = board.data?.data
  const live = useUnitRealtime(org.id, data?.unit.id)
  useEffect(() => { liveRef.current = live }, [live])
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['queue', org.id] })
    void client.invalidateQueries({ queryKey: ['my-day', org.id] })
  }

  const pro = data?.professionals.find((p) => p.is_me)
  const current = data?.active.find((v) => v.professional?.id === pro?.id)

  const act = useMutation({
    mutationFn: ({ visit, action }: { visit: Visit; action: string }) => api.post<{ data: Visit }>(`/organizations/${org.id}/visits/${visit.id}/transition`, { action }),
    onSuccess: (res) => { refresh(); toast.success(`${res.data.name}: ${res.data.status_label.toLowerCase()}.`) },
    onError: (e) => { toast.error(errorMessage(e)); refresh() },
  })
  const closure = useMutation({
    mutationFn: (action: 'close' | 'reopen') => api.post(`/organizations/${org.id}/queue/${action}`, { unit_id: data!.unit.id, professional_id: pro!.id }),
    onSuccess: (_r, action) => { refresh(); toast.success(action === 'close' ? 'Sua fila foi encerrada por hoje. Quem já está nela continua.' : 'Sua fila foi reaberta.') },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const openTab = useMutation({
    mutationFn: (v: Visit) => api.post<{ data: { id: string } }>(`/organizations/${org.id}/tabs`, { visit_id: v.id }),
    onSuccess: (res) => { refresh(); setTabId(res.data.id) },
    onError: (e) => toast.error(errorMessage(e)),
  })

  // Ações sem volta pedem confirmação, dizendo o que acontece.
  const run = async (visit: Visit, action: string) => {
    const ask = CONFIRM[action]?.(visit)
    if (ask && !(await confirm(ask))) return
    act.mutate({ visit, action })
  }

  if (board.error) return <ErrorAlert error={board.error} />
  if (board.isPending || !data) {
    return <div className="flex flex-col gap-4"><Skeleton className="h-40" /><Skeleton className="h-64" /><Skeleton className="h-48" /></div>
  }
  if (!pro) {
    return <ErrorAlert error={new Error('Seu acesso não está ligado a um profissional nesta unidade. Fale com a gerência.')} />
  }

  const greeting = hour < 12 ? 'Bom dia' : hour < 18 ? 'Boa tarde' : 'Boa noite'
  const firstName = (me.data?.user.name ?? pro.name).split(' ')[0]
  const mine = data.waiting
  const others = data.others_waiting ?? 0
  const today = day.data?.data.today

  return (
    <div className="flex flex-col gap-6">
      <DayStationPrompt orgId={org.id} unitId={data.unit.id} />

      {/* Cabeçalho pessoal */}
      <header className="relative overflow-hidden rounded-3xl border border-line bg-surface p-5 shadow-card sm:p-6">
        <div aria-hidden className="pointer-events-none absolute -right-16 -top-24 size-72 rounded-full bg-brand/15 blur-3xl" />
        <div className="relative flex flex-wrap items-center gap-4">
          <div className="relative">
            <Avatar name={pro.name} src={pro.photo_url} size="xl" />
            <span aria-hidden className={cx('absolute bottom-1 right-1 size-4 rounded-full ring-4 ring-surface', current ? 'bg-warn' : pro.queue_closed ? 'bg-line' : 'bg-success')} />
          </div>
          <div className="min-w-0 flex-1">
            <p className="text-sm font-medium text-brand-text">{data.unit.name} <LiveDot live={live} /></p>
            <h1 className="font-display text-2xl font-semibold text-ink sm:text-3xl">{greeting}, {firstName}!</h1>
            <p className="text-muted">
              {current ? `${current.status === 'called' ? 'Chamando' : 'Atendendo'} ${current.name}` : pro.queue_closed ? 'Sua fila está encerrada por hoje.' : mine.length > 0 ? `${mine.length} ${mine.length === 1 ? 'cliente' : 'clientes'} na sua fila` : 'Ninguém esperando por você agora.'}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link to={`/o/${org.id}/meu-perfil`}><Button variant="secondary" tabIndex={-1}>Meu perfil</Button></Link>
            {pro.allowed_actions.includes('close_queue') && (
              <Button variant="ghost" icon={<DoorClosed className="size-4" aria-hidden />} loading={closure.isPending}
                onClick={async () => {
                  if (await confirm({ title: 'Encerrar a sua fila por hoje?', confirmLabel: 'Encerrar minha fila', tone: 'primary',
                    description: 'Não entram mais clientes para você hoje, nem por agendamento. Quem já está na sua fila continua. Clientes sem preferência vão para os colegas. Dá para reabrir depois.' })) closure.mutate('close')
                }}>Encerrar minha fila</Button>
            )}
            {pro.allowed_actions.includes('reopen_queue') && (
              <Button variant="secondary" icon={<DoorOpen className="size-4" aria-hidden />} loading={closure.isPending} onClick={() => closure.mutate('reopen')}>Reabrir minha fila</Button>
            )}
          </div>
        </div>
      </header>

      <div className="grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <div className="flex flex-col gap-6">
          {/* Na cadeira agora */}
          <NowCard orgId={org.id} unitId={data.unit.id} pro={pro} stations={data.stations} current={current}
            waitingCount={mine.length + others} pending={act.isPending ? act.variables?.action : undefined}
            onAction={(v, a) => void run(v, a)} onCalled={refresh} onTab={(v) => (v.tab ? setTabId(v.tab.id) : openTab.mutate(v))} />

          <Section title="Minha fila" count={mine.length} icon={<Users className="size-4" aria-hidden />}
            note={others > 0 ? `+ ${others} na fila da casa sem ser com você` : undefined}>
            {mine.length === 0 ? <Empty>Ninguém esperando por você.</Empty> : (
              <ol className="divide-y divide-line">
                {mine.map((v) => (
                  <li key={v.id} className="flex items-center gap-3 p-3 sm:px-4">
                    <span className="grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft text-sm font-bold tabular-nums text-brand-text">{v.position}</span>
                    <div className="min-w-0 flex-1">
                      <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">{v.name}
                        {v.priority && <Badge tone="success"><Star className="size-3" aria-hidden /> Prioridade</Badge>}
                        {v.kind === 'appointment' && <Badge tone="brand">Agendado</Badge>}
                      </p>
                      <p className="truncate text-sm text-muted">{v.services.length > 0 ? v.services.join(' + ') : 'Serviço a combinar'}</p>
                    </div>
                    <div className="text-right text-sm">
                      {v.plan?.time && <p className="font-semibold tabular-nums text-ink">{v.plan.wait_min === 0 ? 'agora' : `~${v.plan.time}`}</p>}
                      <p className="text-xs text-muted">esperando {v.waiting_min ?? 0} min</p>
                    </div>
                  </li>
                ))}
              </ol>
            )}
          </Section>

          <Section title="Agendados para chegar" count={data.expected.length} icon={<CalendarClock className="size-4" aria-hidden />}>
            {data.expected.length === 0 ? <Empty>Nenhum agendamento seu para hoje.</Empty> : (
              <ul className="divide-y divide-line">
                {data.expected.map((a) => (
                  <li key={a.id} className="flex items-center gap-3 p-3 sm:px-4">
                    <span className="w-14 font-display text-lg font-semibold tabular-nums text-brand-text">{a.time}</span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-medium text-ink">{a.client.name}</p>
                      <p className="truncate text-sm text-muted">{a.services.map((s) => s.name).join(' + ')} · {a.duration_min} min</p>
                    </div>
                    {a.presence.late && <Badge tone="warn">Atrasado</Badge>}
                  </li>
                ))}
              </ul>
            )}
          </Section>
        </div>

        <div className="flex flex-col gap-6">
          {/* Meus números de hoje */}
          <section aria-label="Meus números de hoje" className="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <Stat icon={<Check className="size-4" aria-hidden />} label="Atendidos hoje" value={today ? String(today.done) : '–'} />
            <Stat icon={<Timer className="size-4" aria-hidden />} label="Tempo médio" value={today?.average_minutes != null ? `${today.average_minutes} min` : '–'} />
            <Stat icon={<Scissors className="size-4" aria-hidden />} label="Em serviços" value={today ? brl(today.services_cents) : '–'} />
          </section>

          <Card as="section" className="p-5">
            <div className="mb-4 flex items-baseline justify-between gap-3">
              <h2 className="font-semibold text-ink">Minha semana</h2>
              {day.data && <p className="text-sm text-muted"><span className="font-semibold text-ink">{day.data.data.week_total.done}</span> atendimentos · {brl(day.data.data.week_total.services_cents)}</p>}
            </div>
            {day.isPending ? <Skeleton className="h-40" /> : day.error ? <ErrorAlert error={day.error} /> : (
              <ColumnChart title="Atendimentos por dia nos últimos 7 dias" height={150} highlightKey={day.data.data.week.at(-1)?.date}
                emptyText="Seus atendimentos da semana aparecem aqui."
                data={day.data.data.week.map((d) => ({ key: d.date, label: d.label, value: d.done, valueLabel: `${d.done} ${d.done === 1 ? 'atendimento' : 'atendimentos'}`, detail: brl(d.services_cents) }))} />
            )}
          </Card>

          {day.data && day.data.data.top_services.length > 0 && (
            <Card as="section" className="p-5">
              <h2 className="mb-3 font-semibold text-ink">O que você mais fez <span className="text-sm font-normal text-muted">· 30 dias</span></h2>
              <ul className="flex flex-wrap gap-2">
                {day.data.data.top_services.map((s, i) => (
                  <li key={s.name} className={cx('flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm', i === 0 ? 'border-brand-text bg-brand-soft text-brand-text' : 'border-line text-ink')}>
                    {i === 0 && <Sparkles className="size-3.5" aria-hidden />}{s.name} <span className="tabular-nums text-muted">{s.count}×</span>
                  </li>
                ))}
              </ul>
            </Card>
          )}

          <Section title="Finalizados hoje" count={data.finished.length} icon={<ReceiptText className="size-4" aria-hidden />}>
            {data.finished.length === 0 ? <Empty>Os atendimentos que você terminar aparecem aqui.</Empty> : (
              <ul className="divide-y divide-line">
                {data.finished.map((v) => (
                  <li key={v.id} className="flex items-center gap-3 p-3 sm:px-4">
                    <Avatar name={v.name} size="sm" />
                    <span className="min-w-0 flex-1 truncate text-ink">{v.name}</span>
                    <Badge tone={v.status === 'done' ? 'success' : 'neutral'}>{v.status_label}</Badge>
                    {v.tab && <Button size="sm" variant="secondary" icon={<ReceiptText className="size-4" aria-hidden />} onClick={() => setTabId(v.tab!.id)}>{v.tab.label}</Button>}
                  </li>
                ))}
              </ul>
            )}
          </Section>
        </div>
      </div>

      {tabId && <TabSheet orgId={org.id} tabId={tabId} onClose={() => { setTabId(null); refresh() }} />}
      {confirmElement}
    </div>
  )
}

function NowCard({ orgId, unitId, pro, stations, current, waitingCount, pending, onAction, onCalled, onTab }: {
  orgId: string; unitId: string; pro: QueueBoard['professionals'][number]; stations: Option[]; current?: Visit; waitingCount: number
  pending?: string; onAction: (v: Visit, action: string) => void; onCalled: () => void; onTab: (v: Visit) => void
}) {
  const [picked, setPicked] = useState<string | null>(null)
  const stationId = picked ?? pro.day_station_id ?? ''
  const call = useMutation({
    mutationFn: (requestId: string) => api.post<{ data: Visit }>(`/organizations/${orgId}/queue/call-next`, {
      unit_id: unitId, professional_id: pro.id, station_id: stationId || null, request_id: requestId,
    }),
    onSuccess: (res) => { onCalled(); toast.success(`Chamando ${res.data.name}${res.data.station ? ` na ${res.data.station.name}` : ''}.`) },
    onError: (e) => { toast.error(errorMessage(e)); onCalled() },
  })

  if (current) {
    const calling = current.status === 'called'
    return (
      <section aria-label="Na cadeira agora" className={cx('relative overflow-hidden rounded-3xl p-5 text-on-brand shadow-float sm:p-7', calling ? 'bg-warn text-black' : 'bg-brand')}>
        <div aria-hidden className="pointer-events-none absolute -bottom-20 -right-10 size-64 rounded-full bg-white/10" />
        <p className="relative flex items-center gap-2 text-sm font-semibold uppercase tracking-wide opacity-90">
          {calling ? <><BellRing className="size-4 animate-pulse" aria-hidden /> Chamando{current.call_count > 1 ? ` · ${current.call_count}ª vez` : ''}</> : <><Scissors className="size-4" aria-hidden /> Em atendimento</>}
        </p>
        <div className="relative mt-3 flex items-center gap-4">
          <Avatar name={current.name} size="lg" />
          <div className="min-w-0">
            <p className="truncate font-display text-3xl font-semibold sm:text-4xl">{current.name}</p>
            <p className="truncate opacity-90">{current.services.length > 0 ? current.services.join(' + ') : 'Serviço a combinar'}{current.station ? ` · ${current.station.name}` : ''}</p>
            {current.called_time && <p className="mt-1 flex items-center gap-1 text-sm opacity-80"><Clock className="size-3.5" aria-hidden /> chamado às {current.called_time}</p>}
          </div>
        </div>
        <div className="relative mt-5 flex flex-wrap gap-2">
          {current.allowed_actions.includes('start') && <BigAction onClick={() => onAction(current, 'start')} loading={pending === 'start'} icon={<Play className="size-5" aria-hidden />}>Começar atendimento</BigAction>}
          {current.allowed_actions.includes('finish') && <BigAction onClick={() => onAction(current, 'finish')} loading={pending === 'finish'} icon={<Check className="size-5" aria-hidden />}>Encerrar atendimento</BigAction>}
          {(current.tab || current.can_open_tab) && (
            <Button variant="secondary" className="border-white/40 bg-white/15 text-inherit hover:bg-white/25" icon={<ReceiptText className="size-4" aria-hidden />} onClick={() => onTab(current)}>
              {current.tab ? `Comanda ${current.tab.label}` : 'Abrir comanda'}
            </Button>
          )}
          {current.allowed_actions.includes('recall') && (
            <Button variant="secondary" className="border-white/40 bg-white/15 text-inherit hover:bg-white/25" icon={<BellRing className="size-4" aria-hidden />} loading={pending === 'recall'} onClick={() => onAction(current, 'recall')}>Chamar de novo</Button>
          )}
          {current.allowed_actions.includes('missed') && (
            <Button variant="ghost" className="text-inherit hover:bg-white/15" icon={<UserX className="size-4" aria-hidden />} onClick={() => onAction(current, 'missed')}>Não apareceu</Button>
          )}
        </div>
      </section>
    )
  }

  return (
    <section aria-label="Próximo cliente" className="rounded-3xl border-2 border-dashed border-line bg-surface p-5 sm:p-7">
      <p className="text-sm font-semibold uppercase tracking-wide text-muted">Cadeira livre</p>
      <p className="mt-1 font-display text-2xl font-semibold text-ink">
        {pro.queue_closed ? 'Fila encerrada' : waitingCount > 0 ? 'Pronto para o próximo?' : 'Aguardando clientes'}
      </p>
      {pro.free_label && !pro.queue_closed && <p className="text-sm text-muted">{pro.free_label}</p>}
      {pro.can_call && (
        <div className="mt-5 flex flex-col gap-2 sm:flex-row">
          {stations.length > 0 && (
            <select aria-label="Cadeira" value={stationId} onChange={(e) => setPicked(e.target.value)}
              className="min-h-14 rounded-2xl border border-line bg-surface px-3 text-ink sm:w-44">
              <option value="">Cadeira…</option>
              {stations.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          )}
          <Button className="min-h-14 flex-1 text-lg" icon={<Megaphone className="size-5" aria-hidden />} disabled={waitingCount === 0}
            loading={call.isPending} onClick={() => call.mutate(crypto.randomUUID())}>Chamar próximo</Button>
        </div>
      )}
    </section>
  )
}

function BigAction({ children, icon, loading, onClick }: { children: ReactNode; icon: ReactNode; loading?: boolean; onClick: () => void }) {
  return (
    <Button className="min-h-12 border-transparent bg-white px-5 text-base font-semibold text-black hover:bg-white/90" icon={icon} loading={loading} onClick={onClick}>{children}</Button>
  )
}

function Section({ title, count, icon, note, children }: { title: string; count: number; icon: ReactNode; note?: string; children: ReactNode }) {
  return (
    <section>
      <h2 className="mb-2 flex flex-wrap items-center gap-2 text-sm font-semibold text-muted">{icon}{title} <Badge>{count}</Badge>
        {note && <span className="font-normal">{note}</span>}</h2>
      <Card>{children}</Card>
    </section>
  )
}

function Empty({ children }: { children: ReactNode }) {
  return <p className="p-4 text-sm text-muted">{children}</p>
}

function Stat({ icon, label, value }: { icon: ReactNode; label: string; value: string }) {
  return (
    <Card className="flex flex-col gap-1 p-4">
      <span className="flex items-center gap-1.5 text-xs font-medium text-muted">{icon}{label}</span>
      <span className="whitespace-nowrap font-display text-lg font-semibold tabular-nums tracking-tight text-ink sm:text-xl">{value}</span>
    </Card>
  )
}

function LiveDot({ live }: { live: boolean }) {
  return <span className="ml-1 inline-flex items-center gap-1 align-middle text-xs font-medium text-muted"><span aria-hidden className={cx('size-2 rounded-full', live ? 'bg-success' : 'bg-line')} />{live ? 'ao vivo' : 'atualiza sozinho'}</span>
}
