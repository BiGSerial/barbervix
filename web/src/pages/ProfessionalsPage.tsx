import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, Contact, MoreHorizontal, Pencil, Plus, Power, UserCheck } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { CollectionMeta, Professional, ProfessionalFormOptions, TimeBlock, WorkDay } from '../api/types'
import { can, useCurrentOrg } from '../auth/session'
import { ContractsPanel } from '../components/erp/ContractsPanel'
import { ChipSelect, Tabs, WeekEditor, type WeekDayValue } from '../components/forms'
import { ConfirmDialog, Menu, MenuItem, Modal } from '../components/overlay'
import { Avatar, Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, Loading, PageHeader, SelectField, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

type ListResponse = { data: Professional[]; meta: CollectionMeta & { form_options?: ProfessionalFormOptions } }
type Tab = 'data' | 'schedule' | 'off' | 'contract'

export function ProfessionalsPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [editing, setEditing] = useState<{ pro: Professional | null; tab: Tab } | null>(null)
  const [confirming, setConfirming] = useState<Professional | null>(null)
  useDocumentTitle('Profissionais')

  const key = ['professionals', org.id]
  const list = useQuery({ queryKey: key, queryFn: () => api.get<ListResponse>(`/organizations/${org.id}/professionals`) })
  const canCreate = list.data?.meta.allowed_actions.includes('create')
  const target = editing ?? (params.get('novo') && canCreate ? { pro: null, tab: 'data' as Tab } : null)
  const closeSheet = () => { setEditing(null); if (params.has('novo')) setParams({}, { replace: true }) }
  const refresh = () => {
    void client.invalidateQueries({ queryKey: key })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  const setStatus = useMutation({
    mutationFn: ({ pro, status }: { pro: Professional; status: Professional['status'] }) => api.patch(`/organizations/${org.id}/professionals/${pro.id}`, { status }),
    onSuccess: (_r, { pro, status }) => {
      setConfirming(null)
      refresh()
      if (status === 'inactive') toast.success(`${pro.display_name} foi desativado(a).`, { action: { label: 'Desfazer', onClick: () => setStatus.mutate({ pro, status: 'active' }) } })
      else toast.success(`${pro.display_name} está ativo(a).`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <>
      <PageHeader title="Profissionais" description="Quem atende, onde, o que faz e em quais horários."
        action={canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing({ pro: null, tab: 'data' })}>Novo profissional</Button>} />

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <EmptyState icon={<Contact className="size-6" />} title="Cadastre quem atende"
          description="Cada profissional aparece na agenda e no painel com o nome que você escolher."
          action={canCreate && <Button onClick={() => setEditing({ pro: null, tab: 'data' })}>Cadastrar profissional</Button>} />
      ) : (
        <ul className="grid gap-3 md:grid-cols-2">
          {list.data.data.map((p) => (
            <Card as="li" key={p.id} className={cx('flex items-start gap-4 p-4', p.status === 'inactive' && 'opacity-60')}>
              <Avatar name={p.display_name} size="lg" />
              <div className="min-w-0 flex-1">
                <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">
                  {p.display_name}
                  {p.status === 'inactive' && <Badge>Desativado</Badge>}
                  {p.member && <Badge tone="brand"><UserCheck className="size-3" aria-hidden /> Tem acesso</Badge>}
                </p>
                <p className="truncate text-sm text-muted">{p.units.map((u) => u.name).join(', ')}</p>
                <p className="mt-1 line-clamp-2 text-sm text-muted">
                  {p.services.length === 0 ? 'Nenhum serviço ainda' : p.services.map((s) => s.name).join(' · ')}
                </p>
                {p.allowed_actions.includes('schedule') && (
                  <Button variant="ghost" size="sm" className="-ml-3 mt-1" icon={<CalendarClock className="size-4" aria-hidden />} onClick={() => setEditing({ pro: p, tab: 'schedule' })}>
                    Expediente
                  </Button>
                )}
              </div>
              {p.allowed_actions.includes('update') && (
                <Menu label={`Opções de ${p.display_name}`} trigger={(t) => <Button {...t} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                  {(close) => (
                    <>
                      <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); setEditing({ pro: p, tab: 'data' }) }}>Editar</MenuItem>
                      {p.status === 'active'
                        ? <MenuItem icon={<Power className="size-4" />} tone="danger" onSelect={() => { close(); setConfirming(p) }}>Desativar</MenuItem>
                        : <MenuItem icon={<Power className="size-4" />} onSelect={() => { close(); setStatus.mutate({ pro: p, status: 'active' }) }}>Reativar</MenuItem>}
                    </>
                  )}
                </Menu>
              )}
            </Card>
          ))}
        </ul>
      )}

      {list.data && target && (
        <ProfessionalSheet orgId={org.id} pro={target.pro} initialTab={target.tab} options={list.data.meta.form_options}
          onClose={closeSheet} onSaved={refresh} />
      )}
      <ConfirmDialog open={!!confirming} onOpenChange={(o) => !o && setConfirming(null)}
        title={`Desativar ${confirming?.display_name ?? ''}?`}
        description="Deixa de aparecer para novos agendamentos. Histórico e expediente ficam guardados."
        confirmLabel="Desativar" loading={setStatus.isPending}
        onConfirm={() => confirming && setStatus.mutate({ pro: confirming, status: 'inactive' })} />
    </>
  )
}

function ProfessionalSheet({ orgId, pro, initialTab, options, onClose, onSaved }: {
  orgId: string; pro: Professional | null; initialTab: Tab; options?: ProfessionalFormOptions; onClose: () => void; onSaved: () => void
}) {
  const [current, setCurrent] = useState<Professional | null>(pro)
  const canEdit = !current || current.allowed_actions.includes('update')
  const [tab, setTab] = useState<Tab>(initialTab === 'data' && !canEdit ? 'off' : initialTab)
  const canSchedule = current?.allowed_actions.includes('schedule')
  const canContracts = can(useCurrentOrg(), 'contracts.manage')

  return (
    <Modal open size="xl" onOpenChange={(o) => !o && onClose()} title={current ? current.display_name : 'Novo profissional'}
      description={current ? undefined : 'Depois de salvar, você define o expediente.'}>
      {current && (
        <Tabs value={tab} onChange={setTab} tabs={[
          ...(canEdit ? [{ value: 'data' as Tab, label: 'Dados' }] : []),
          ...(canSchedule ? [{ value: 'schedule' as Tab, label: 'Expediente' }] : []),
          { value: 'off', label: 'Folgas' },
          ...(canContracts ? [{ value: 'contract' as Tab, label: 'Vínculo' }] : []),
        ]} />
      )}
      {tab === 'data' && canEdit && options && (
        <ProfessionalForm orgId={orgId} pro={current} options={options} onSaved={(p, created) => {
          onSaved()
          setCurrent(p)
          toast.success(created ? `${p.display_name} cadastrado(a). Agora defina o expediente.` : 'Alterações salvas.')
          if (created && p.allowed_actions.includes('schedule')) setTab('schedule')
        }} />
      )}
      {tab === 'schedule' && current && <ScheduleEditor orgId={orgId} pro={current} onSaved={onSaved} />}
      {tab === 'off' && current && <ProfessionalTimeOff orgId={orgId} pro={current} />}
      {tab === 'contract' && current && canContracts && <ContractsPanel orgId={orgId} professionalId={current.id} />}
    </Modal>
  )
}

function ProfessionalForm({ orgId, pro, options, onSaved }: {
  orgId: string; pro: Professional | null; options: ProfessionalFormOptions; onSaved: (p: Professional, created: boolean) => void
}) {
  const [name, setName] = useState(pro?.display_name ?? '')
  const [memberId, setMemberId] = useState(pro?.member?.id ?? '')
  const [unitIds, setUnitIds] = useState<string[]>(pro?.units.map((u) => u.id) ?? (options.units.length === 1 ? [options.units[0].id] : []))
  const [services, setServices] = useState<Record<string, number | null>>(
    () => Object.fromEntries((pro?.services ?? []).map((s) => [s.id, s.custom_duration_min])))
  const members = pro?.member ? [pro.member, ...options.members] : options.members

  const save = useMutation({
    mutationFn: () => {
      const body = {
        display_name: name, membership_id: memberId || null, unit_ids: unitIds,
        services: Object.entries(services).map(([service_id, duration_min]) => ({ service_id, duration_min })),
      }
      return pro ? api.patch<{ data: Professional }>(`/organizations/${orgId}/professionals/${pro.id}`, body)
        : api.post<{ data: Professional }>(`/organizations/${orgId}/professionals`, body)
    },
    onSuccess: (res) => onSaved(res.data, !pro),
  })
  const errors = fieldErrors(save.error)
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const toggle = (list: string[], id: string) => (list.includes(id) ? list.filter((x) => x !== id) : [...list, id])

  return (
    <form onSubmit={submit} className="grid gap-[calc(var(--gap)*1.5)] lg:grid-cols-2 lg:gap-x-8">
      <div className="flex flex-col gap-[calc(var(--gap)*1.5)]">
      <ErrorAlert error={save.error} />
      <TextField label="Nome de exibição" placeholder='Ex.: "João S."' required autoFocus={!pro} value={name}
        onChange={(e) => setName(e.target.value)} error={errors.display_name} hint="É o que aparece na agenda, para o cliente e no painel da TV." />
      <SelectField label="Acesso ao sistema (opcional)" value={memberId} onChange={(e) => setMemberId(e.target.value)} error={errors.membership_id}
        hint="Vincule a uma pessoa da equipe para ela ver a própria agenda.">
        <option value="">Sem acesso vinculado</option>
        {members.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
      </SelectField>
      <ChipSelect legend="Atende em" options={options.units} selected={unitIds} onToggle={(id) => setUnitIds((l) => toggle(l, id))} error={errors.unit_ids} />
      </div>
      <fieldset className="flex flex-col gap-2">
        <legend className="mb-2 text-sm font-medium text-ink">Serviços que faz</legend>
        {options.services.length === 0 && <p className="text-sm text-muted">Cadastre os serviços primeiro, em Serviços.</p>}
        {options.services.map((s) => {
          const on = s.id in services
          return (
            <div key={s.id} className={cx('flex flex-wrap items-center gap-3 rounded-xl border px-3 py-2', on ? 'border-brand-text bg-brand-soft' : 'border-line')}>
              <label className="flex min-h-9 flex-1 cursor-pointer items-center gap-3">
                <input type="checkbox" className="size-5 accent-[var(--brand)]" checked={on}
                  onChange={() => setServices((cur) => { const n = { ...cur }; if (on) delete n[s.id]; else n[s.id] = null; return n })} />
                <span className="font-medium text-ink">{s.name}</span>
              </label>
              {on && (
                <select aria-label={`Duração de ${s.name} para este profissional`} value={services[s.id] ?? ''}
                  onChange={(e) => setServices((cur) => ({ ...cur, [s.id]: e.target.value === '' ? null : Number(e.target.value) }))}
                  className="min-h-9 rounded-lg border border-line bg-surface px-2 text-sm text-ink">
                  <option value="">Padrão ({s.duration_min} min)</option>
                  {[10, 15, 20, 25, 30, 35, 40, 45, 50, 60, 75, 90, 120].map((m) => <option key={m} value={m}>{m} min</option>)}
                </select>
              )}
            </div>
          )
        })}
      </fieldset>
      <div className="flex justify-end lg:col-span-2">
        <Button type="submit" loading={save.isPending}>{pro ? 'Salvar' : 'Cadastrar e definir expediente'}</Button>
      </div>
    </form>
  )
}

type ScheduleResponse = { data: { unit: { id: string; name: string }; days: WorkDay[]; unit_hours: { weekday: number; intervals: { start: string; end: string }[] }[]; allowed_actions: string[] } }

function ScheduleEditor({ orgId, pro, onSaved }: { orgId: string; pro: Professional; onSaved: () => void }) {
  const [unitId, setUnitId] = useState(pro.units[0]?.id ?? '')
  const schedule = useQuery({
    queryKey: ['schedule', orgId, pro.id, unitId],
    queryFn: () => api.get<ScheduleResponse>(`/organizations/${orgId}/professionals/${pro.id}/schedule?unit_id=${unitId}`),
    enabled: !!unitId,
  })
  if (pro.units.length === 0) return <EmptyState icon={<CalendarClock className="size-6" />} title="Sem unidade" description="Inclua ao menos uma unidade nos dados do profissional." />

  return (
    <div className="flex flex-col gap-4">
      {pro.units.length > 1 && (
        <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>
          {pro.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </SelectField>
      )}
      {schedule.isPending ? <Loading /> : schedule.error ? <ErrorAlert error={schedule.error} /> : (
        <WeekForm key={`${unitId}-${schedule.dataUpdatedAt}`} orgId={orgId} pro={pro} unitId={unitId} data={schedule.data.data} onSaved={onSaved} />
      )}
    </div>
  )
}

function WeekForm({ orgId, pro, unitId, data, onSaved }: { orgId: string; pro: Professional; unitId: string; data: ScheduleResponse['data']; onSaved: () => void }) {
  const client = useQueryClient()
  const [days, setDays] = useState<WeekDayValue[]>(data.days)
  const hoursText = (weekday: number) => {
    const i = data.unit_hours.find((h) => h.weekday === weekday)?.intervals ?? []
    return i.map((x) => `${x.start}–${x.end}`).join(', ')
  }
  const anyUnitHours = data.unit_hours.some((h) => h.intervals.length > 0)
  const firstOpen = data.unit_hours.find((h) => h.intervals.length > 0)?.intervals[0]

  const save = useMutation({
    mutationFn: () => api.put<ScheduleResponse>(`/organizations/${orgId}/professionals/${pro.id}/schedule`, {
      unit_id: unitId, days: days.map(({ weekday, work, breaks }) => ({ weekday, work, breaks })),
    }),
    onSuccess: (res) => {
      client.setQueryData(['schedule', orgId, pro.id, unitId], res)
      onSaved()
      toast.success('Expediente salvo.')
    },
  })

  return (
    <div className="flex flex-col gap-4">
      {anyUnitHours ? (
        <p className="text-sm text-muted">
          Funcionamento de {data.unit.name}: {data.unit_hours.filter((h) => h.intervals.length).map((h) => `${['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][h.weekday]} ${hoursText(h.weekday)}`).join(' · ')}
        </p>
      ) : (
        <p className="rounded-xl bg-warn-soft p-3 text-sm text-warn">{data.unit.name} ainda não tem horário de funcionamento. Cadastre em Unidades para a agenda respeitar.</p>
      )}
      <ErrorAlert error={save.error} />
      <WeekEditor days={days} onChange={setDays} withBreaks emptyLabel="Folga" defaultInterval={firstOpen ?? { start: '09:00', end: '18:00' }} />
      {data.allowed_actions.includes('update') && <Button loading={save.isPending} onClick={() => save.mutate()}>Salvar expediente</Button>}
    </div>
  )
}

function ProfessionalTimeOff({ orgId, pro }: { orgId: string; pro: Professional }) {
  const blocks = useQuery({
    queryKey: ['time-blocks', orgId, 'pro', pro.id],
    queryFn: () => api.get<{ data: TimeBlock[] }>(`/organizations/${orgId}/time-blocks?professional_id=${pro.id}`),
  })
  return (
    <div className="flex flex-col gap-3">
      {blocks.isPending ? <Loading /> : blocks.error ? <ErrorAlert error={blocks.error} /> : blocks.data.data.length === 0 ? (
        <p className="text-muted">Nenhuma folga ou bloqueio nos próximos 90 dias.</p>
      ) : (
        <ul className="flex flex-col gap-2">
          {blocks.data.data.map((b) => (
            <li key={b.id} className="rounded-xl border border-line p-3">
              <p className="font-medium text-ink">{b.kind_label}</p>
              <p className="text-sm text-muted">{b.period_label}{b.unit ? ` · ${b.unit.name}` : ''}</p>
            </li>
          ))}
        </ul>
      )}
      <Link to={`../folgas-e-bloqueios?novo=1&profissional=${pro.id}`} relative="path" className="self-start">
        <Button variant="secondary" tabIndex={-1} icon={<Plus className="size-4" aria-hidden />}>Lançar folga ou férias</Button>
      </Link>
    </div>
  )
}
